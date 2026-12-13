"""修正版23で見つかった分岐と参考馬の不具合を再確認。実行例 python3 -B check_ref_conditions23.py 展開先
同梱の7項目版合成例を使う。実運用原本・実回答は使用しない。問題検出時は終了値1。
"""
from pathlib import Path
from tempfile import TemporaryDirectory
from itertools import product
from collections import Counter
import json,sys
if not __debug__: raise SystemExit("最適化なしで実行してください")
sys.path.insert(0,str(Path(sys.argv[1]).resolve()/'schema'))
from test_ref import DIALECT_CASES
from test_migration11 import source,answer
from patch_ref import FILES, IDS, R24, V62, VERSION_KEYS, write_pair

def props(**fields):
    return {"properties":fields}
def cases():
    for name, rule in (("control",{"items":{}}),("items_true",{"items":True}),
                       ("min0",{"minItems":0}),("size",{"type":"array","minItems":1,"maxItems":18})):
        for key,limit in (("max22",{"maxProperties":22}),("ver57",props(prompt_version={"maxLength":57})),
                          ("diag",props(validation_issues={"minItems":1}))):
            yield "top",name+"_"+key,{"if":props(ai_role={"const":"2nd"},horses=rule),"then":limit}
    ordinary=props(**{IDS:{"minItems":1}})
    for name,test in (("control",{"type":"object"}),("required_id",{"type":"object","required":["evidence_id"]})):
        when=props(eligibility={"const":"ELIGIBLE"},evidence={"contains":test})
        yield "evidence",name,{"if":when,"then":ordinary}
    enabled={"required":["audit"],**props(audit={"const":True})}
    eligible=props(eligibility={"const":"ELIGIBLE"})
    for name,strict in (("control",props(**{IDS:{"minItems":2}})),
                        ("pattern",{"patternProperties":{"^"+IDS+"$":{"minItems":2}}})):
        yield "audit",name,{"if":enabled,"then":strict,"else":{"if":eligible,"then":ordinary}}
def tasks(rec):
    return product(("1st","2nd"),("full",) if rec else ("full","stop"))

def run(group,name,rule,d,ids,c):
    uri,engine,_=d
    with TemporaryDirectory() as tmp:
        src=Path(tmp)
        dst=src/"out"
        saved={}
        for rec,fn in enumerate(FILES):
            doc=source(d,rec,"base")
            for key,v in zip(VERSION_KEYS,ids):doc["properties"][key]["const"]=v
            rows=doc["properties"]["horses"]
            if group=="top":
                rows.update(minItems=1,maxItems=18)
                if not rec:doc["allOf"]=[rule]
            else:
                row=rows["items"]
                row["properties"]["evidence"]["items"]={"type":"object","required":["evidence_id"]}
                if group=="audit":row["properties"]["audit"]={"type":"boolean"}
                row["allOf"].append(rule)
            engine.check_schema(doc)
            validate=engine(doc).validate
            for role,state in tasks(rec):
                old=answer(rec,16,role,state)
                old.update(zip(VERSION_KEYS,ids))
                if not rec:del old["validation_issues"]
                validate(old)
                c["old_ok"]+=1
                if group=="audit":
                    h=old["horses"][0]
                    h["audit"]=False
                    validate(old)
                    h.update(audit=True,evidence=[{"evidence_id":"e"},{"evidence_id":"f"}],tier="A")
                    h[IDS]=["e","f"]
                    validate(old)
                    c["old_ok"]+=2
            saved[fn]=json.dumps(doc).encode()
            (src/fn).write_bytes(saved[fn])
        block=name.endswith("max22")
        try:write_pair(src,dst,require_full=True)
        except ValueError as exc:
            assert block and not dst.exists() and "maxProperties" in str(exc),str(exc)
            c["blocked_ok"]+=1
            return
        finally:
            assert all((src/f).read_bytes()==raw for f,raw in saved.items())
        c["bad_write" if block else "written_ok"]+=1
        for rec,fn in enumerate(FILES):
            out=json.loads((dst/fn).read_bytes())
            engine.check_schema(out)
            check=engine(out)
            for role,state in tasks(rec):
                for n in (16,17,18):
                    pkt=answer(rec,n,role,state)
                    refs=[h for h in pkt["horses"] if h["band"]=="REF"]
                    assert len(refs)==n-16 and all(h[IDS]==[] and h["evidence"] for h in refs)
                    for flag in ((None,False,True) if group=="audit" and refs else (None,)):
                        for h in refs:
                            if flag is not None:h["audit"]=flag
                        err=next(check.iter_errors(pkt),None)
                        if flag is True:
                            assert err and err.validator=="minItems" and err.validator_value==2
                            c["strict_ok"]+=1
                            continue
                        targeted=(role=="2nd" and not rec if group=="top" else
                                  n>16 and (group!="audit" or flag is False))
                        if not targeted:
                            assert err is None,err
                            c["other_ok"]+=1
                        elif err:
                            if not c["bad_"+state] and not rec:
                                print("例",group,name,uri,role,state,n,"audit",flag,err.json_path,err.validator,err.validator_value)
                            c["bad_recovery" if rec else "bad_"+state]+=1
                        else:c["ok_recovery" if rec else "ok_"+state]+=1
total=0
for group,name,rule in cases():
    c=Counter()
    for d,ids in product(DIALECT_CASES,(R24,V62)):run(group,name,rule,d,ids,c)
    print(group,name,dict(c),flush=True)
    total+=any(k.startswith("bad_") for k in c)
print("不一致があった条件数",total)
sys.exit(int(bool(total)))
