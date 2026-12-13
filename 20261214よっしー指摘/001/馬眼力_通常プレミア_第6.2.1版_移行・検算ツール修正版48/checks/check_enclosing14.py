"""python3 -B checks/check_enclosing14.py release"""
from collections import Counter
from copy import deepcopy
from itertools import product
import json,sys,subprocess
from pathlib import Path
from tempfile import TemporaryDirectory
if not __debug__:raise SystemExit("最適化なしで実行してください")
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root/'schema'))
from test_ref import DIALECT_CASES
from test_migration11 import source,answer
from patch_ref import VERSION_KEYS,FILES,V62,IDS
def fixture(d,rec,kind):
    doc=source(d,rec,"combined")
    defs=d[2]
    h=doc["properties"]["horses"]
    row=h["items"]
    def shared(name,obj):
        doc.setdefault(defs,{})[name]=deepcopy(obj)
        return {"$ref":f"#/{defs}/{name}","description":"制限を共有"}
    if kind.startswith("band"):
        rule={"properties":{"band":shared("allowed",row["properties"]["band"])}}
    elif kind.startswith("ids"):
        rule={"properties":{IDS:shared("rankIDs",{"minItems":1})}}
    elif rec:return doc
    else:
        nr=row["properties"]["nonselect_reason"]
        reason=shared("why",nr)
        rule={"properties":{"nonselect_reason":reason}}
    if kind.endswith("_row"):
        row["allOf"].append(rule)
    elif kind.endswith("_horses"):
        h["allOf"]=[{"items":rule}]
    elif kind.endswith("_root"):
        doc.setdefault("allOf",[]).append({"properties":{"horses":{"items":rule}}})
    elif kind.endswith("_candidate"):
        row["allOf"].append({"if":{"properties":{"public_candidate":{"const":False}}},
                             "then":rule})
    elif kind.endswith("_mandatory"):
        branch=nr["anyOf"][1]
        branch["required"].append("reason")
        branch["properties"]["reason"]={"type":"string"}
        dep="dependencies" if defs=="definitions" else "dependentSchemas"
        nr[dep]={"reason":reason}
    elif kind in ("why_annotated","why_identical"):
        row["properties"]["nonselect_reason"]=dict(reason,description="理由本体")
        row["allOf"][0]["then"]["properties"]["nonselect_reason"]=dict(reason,description="重複欄" if kind=="why_annotated" else "理由本体")
    return doc
def data(rec,n,role,state):
    a=answer(rec,n,role,state)
    for row in a["horses"]:
        if row.get("nonselect_reason") is not None:
            row["nonselect_reason"]["reason"]="確認例"
    return a
def run(d,kind,t):
    uri,engine,defs=d
    with TemporaryDirectory() as folder:
        src=Path(folder); dst=src/"out"
        old=[]
        for i,name in enumerate(FILES):
            doc=fixture(d,i,kind)
            engine.check_schema(doc)
            x=data(i,16,"1st","full")
            x.update(zip(VERSION_KEYS,V62))
            if not i: del x["shortfalls"],x["validation_issues"]
            engine(doc).validate(x)
            old.append(doc)
            (src/name).write_text(json.dumps(doc),encoding="utf-8")
        p=subprocess.run([sys.executable,"-B",str(root/"schema"/"patch_ref.py"),str(src),str(dst)],capture_output=True,text=True)
        assert all(json.loads((src/name).read_bytes())==old[i] for i,name in enumerate(FILES))
        if p.returncode:
            assert not dst.exists()
            if not t["stopped"]:print(kind,"STOP",p.stderr.splitlines()[-1])
            t["stopped"]+=1
            return
        t["written"]+=1
        for i,name in enumerate(FILES):
            doc=json.loads((dst/name).read_bytes())
            engine.check_schema(doc)
            assert doc.get(defs)==old[i].get(defs)
            validator=engine(doc)
            for n,role,mode in product((16,17,18),("1st","2nd"),("full",) if i else ("full","short","empty","stop")):
                x=data(i,n,role,mode)
                e=next(validator.iter_errors(x),None)
                label="recovery" if i else "normal"
                t[label]+=1
                if e:
                    if not t[label+"_ng"]:print(kind,label,n,role,mode,e.json_path,list(e.absolute_schema_path),e.message[:100])
                    t[label+"_ng"]+=1
                    t["n"+str(n)]+=1
                    t[mode]+=1
                else:
                    x["horses"][0][IDS]=[] if mode!="empty" else ["e"]
                    assert not validator.is_valid(x)
                    t["bad_blocked"]+=1
total=Counter()
for kind in ("why_row","why_horses","why_root","why_candidate","why_mandatory","why_identical","why_annotated","band_row","band_horses","band_root","ids_row","ids_horses"):
    t=Counter()
    for d in DIALECT_CASES:run(d,kind,t)
    print(kind,dict(t),flush=True)
    total.update(t)
print(dict(total))
assert total == dict(written=36, normal=864, bad_blocked=1080, recovery=216),total
