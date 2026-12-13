"""Run python3 -B checks/check_required14.py release. Exit 1 when an incompatible pair is written."""
import json, sys, subprocess
from itertools import product
from collections import Counter
from pathlib import Path
from tempfile import TemporaryDirectory
from copy import deepcopy
if not __debug__:
    raise SystemExit("通常のPythonで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "schema"))
from test_migration11 import source, answer
from test_ref import DIALECT_CASES
from patch_ref import FILES, VERSION_KEYS, V62, NORMAL_KEYS

# 左の3つは出力時に成立すべき条件、中央2つは必ず検出される矛盾、右側は等価な書き方での再現。
ACCEPT = ("if23", "optional22", "if_version")
STOP = ("direct22", "linked_extra", "if22", "if22_ref", "if_extra", "if_linked_extra", "if_disallow")
def build(d, name):
    docs = [source(d, i, "ids") for i in (False, True)]
    n = docs[0]
    defs = d[2]
    n["required"].remove("shortfalls")
    # 旧設定では診断なしなら validation_issues を省略。不足なしなら shortfalls を省略できる。
    # 有効な旧回答で一方だけを省略すると22項目。両方が必須となる移行後は23項目。
    dep = "dependencies" if defs == "definitions" else "dependentSchemas"
    rule = {"maxProperties": 23 if name=="if23" else 22}
    if name=="direct22":
        n["maxProperties"] = 22
    elif name=="linked_extra":
        n[dep] = {"validation_issues": {"required":["legacy_note"]}}
        n["properties"]["legacy_note"] = {"type":"string"}
    else:
        cond = {"required": ["horses"]}
        if name == "optional22":
            cond = {"required":["legacy_note"]}
            n["properties"]["legacy_note"] = {"type":"string"}
        if name in ("if_extra","if_linked_extra","if_disallow"):
            cond = {"required":["validation_issues"]}
            n["properties"]["legacy_note"] = {"type":"string"}
            rule = {"required":["legacy_note"]}
            if name=="if_linked_extra":
                rule = {dep:{"horses":rule}}
            if name=="if_disallow":
                rule = {"properties":{"shortfalls":False}}
        if name=="if22_ref":
            n[defs] = {"limit":rule, "requiredHorse":cond}
            rule={"$ref":f"#/{defs}/limit","description":"旧設定の上限"}
            cond={"$ref":f"#/{defs}/requiredHorse","description":"馬行があれば必ず成立"}
        if name=="if_version":
            rule={"properties":{"prompt_version":{"maxLength":57}}}
        n["allOf"]=[{"if":cond,"then":rule}]
    return docs

def run(d, name, counts):
    uri, engine, defs = d
    docs = build(d,name)
    with TemporaryDirectory() as f:
        src=Path(f)/"before"; src.mkdir()
        dst=src.parent/"after"
        before={}
        for i,(schema,fname) in enumerate(zip(docs,FILES)):
            engine.check_schema(schema)
            v=engine(schema)
            for role in ("1st","2nd"):
                data=answer(bool(i),16,role,"full")
                data.update(zip(VERSION_KEYS,V62))
                if not i:
                    del data["validation_issues"]
                    assert len(data)==22
                    with_issue = deepcopy(data)
                    del with_issue["shortfalls"]
                    with_issue["validation_issues"]=[{"code":"TEST"}]
                    if name in ("linked_extra","if_extra","if_linked_extra"):
                        with_issue["legacy_note"]="未移行"
                    v.validate(with_issue)
                    counts["old"]+=1
                v.validate(data)
                counts["old"]+=1
            before[fname]=json.dumps(schema,ensure_ascii=False).encode()
            (src/fname).write_bytes(before[fname])
        proc=subprocess.run([sys.executable,"-B",str(root/"schema"/"patch_ref.py"),str(src),str(dst)],
                            capture_output=True,text=True)
        assert all((src/k).read_bytes()==b for k,b in before.items())
        if proc.returncode:
            assert not dst.exists() and proc.returncode==2 and FILES[0] in proc.stderr
            counts["stop"]+=1
            if name in ACCEPT:
                counts["unexpected_stop"]+=1
            print(name,uri,"STOP",proc.stderr.strip().splitlines()[-1])
            return
        counts["written"]+=1
        if name in STOP:
            counts["unsafe_output"]+=1
        for i,filename in enumerate(FILES):
            schema=json.loads((dst/filename).read_text(encoding="utf-8"))
            engine.check_schema(schema)
            assert docs[i].get(defs)==schema.get(defs)
            if not i:
                assert set(schema["required"])==set(NORMAL_KEYS)
            v=engine(schema)
            tag="normal" if i==0 else "recovery"
            first=True
            for n,role,state in product([16,17,18],["1st","2nd"],["full"] if i else ["full","short","empty","stop"]):
                data=answer(bool(i),n,role,state)
                if not i: assert len(data)==23
                err=next(v.iter_errors(data),None)
                counts[tag]+=1
                if err:
                    counts[tag+"_ng"]+=1
                    if first:
                        print(name,uri,filename,err.json_path,list(err.absolute_schema_path),
                              err.validator,repr(err.validator_value)[:120])
                        first=False
                elif not i:
                    for key in ["shortfalls","validation_issues"]:
                        missing=deepcopy(data)
                        del missing[key]
                        assert not v.is_valid(missing)
                        counts["bad_rejected"]+=1

total=Counter()
for name in ACCEPT+STOP:
    counts=Counter()
    for d in DIALECT_CASES:
        run(d,name,counts)
    print("RESULT",name,dict(counts),flush=True)
    total.update(counts)
print("TOTAL",dict(total))
assert total == dict(old=180, written=9, normal=216, bad_rejected=432, recovery=54, stop=21),total
