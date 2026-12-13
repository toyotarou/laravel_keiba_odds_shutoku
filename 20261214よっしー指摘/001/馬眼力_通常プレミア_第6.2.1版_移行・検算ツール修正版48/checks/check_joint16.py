"""python3 -B checks/check_joint16.py . [PHP]。保存単勝と合成回答で今回の修正を一緒に照合。"""
from collections import Counter
from copy import deepcopy
from itertools import product
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root=Path(sys.argv[1]).resolve()
sys.path[:0]=[str(root), str(root/"schema")]
php=sys.argv[2] if len(sys.argv)>2 else "php"
from verify_all import trial
from yellow_621 import parse_cases, project
import quota_checks as qc
from test_ref import DIALECT_CASES
from test_migration11 import source, answer
from patch_ref import FILES, IDS, V62, VERSION_KEYS, NORMAL_KEYS, write_pair


def packet(race,odds,role,status):
    on=status!="UNRESOLVED"
    q=qc.allocate(qc.BASE,len(odds),1)[1]
    own=q if role=="1st" else qc.second(q,5)
    f,a,r=trial(race,project(odds),own if on else None,role,False)
    for obj in (f,a):
        obj.update(mode="MIXED" if status=="CONFIRMED" else "UNKNOWN",mode_status=status,
                   allocation_mode="MIXED" if on else None,mode_policy_id="test_copy",
                   target_count=sum(q),role_cap=sum(own) if on else 0,
                   quota=dict(zip("ABD",q)) if on else None,learning_stage="COLLECT_ONLY",
                   snapshot_hash="0"*64)
    for obj in (a,r):
        for horse in obj["horses"]:
            for item,family in zip(horse["evidence"],("ability","market")):
                item["family"]=family
    assert set(a)==set(NORMAL_KEYS)
    return f,a,r


def migration(d,conflict):
    docs=[source(d,i,"base") for i in (False,True)]
    for doc in docs:
        row=doc["properties"]["horses"]["items"]
        row["properties"]["audit"]={"type":"boolean"}
        main=row["allOf"][0]
        other=deepcopy(main)
        other["if"]={"type":["object"],"properties":{"tier":{"allOf":[{"type":"string"},{"enum":["B","A"]}]}}}
        other["then"]["description"]="重複したTier規則"
        row["allOf"].append(other)
        row["allOf"].append({"if":{"required":["audit"],"properties":{"eligibility":{"const":"ELIGIBLE"}}},
                             "then":{"properties":{IDS:{"minItems":1}}}})
    primary=docs[0]
    row=primary["properties"]["horses"]["items"]
    reason=deepcopy(row["properties"]["nonselect_reason"])
    row["allOf"].append({"if":{"properties":{"public_candidate":{"const":False},
                                              "tier":{"enum":["A","B"]}}},
                         "then":{"properties":{"nonselect_reason":reason}}})
    primary["required"].remove("shortfalls")
    must=["shortfalls","validation_issues"]
    primary["properties"]["legacy"]={"type":"boolean"}
    primary["allOf"]=[{"not":{"required":must if conflict else must+["legacy"]}}]
    return docs


def extract(data,schema):
    keys=schema["properties"]
    fields=keys["horses"]["items"]["properties"]
    out={k:v for k,v in data.items() if k in keys}
    out["horses"]=[{k:v for k,v in h.items() if k in fields} for h in data["horses"]]
    return out


def check(d,conflict,records,ct):
    docs=migration(d,conflict)
    engine=d[1]
    with TemporaryDirectory() as folder:
        src=Path(folder)
        dst=src/"new"
        raw={}
        for i,(filename,doc) in enumerate(zip(FILES,docs)):
            engine.check_schema(doc)
            old=answer(i,16,"1st","full")
            old.update(zip(VERSION_KEYS,V62))
            if not i:
                del old["validation_issues"]
            engine(doc).validate(old)
            raw[filename]=json.dumps(doc).encode()
            (src/filename).write_bytes(raw[filename])
        try:
            write_pair(src,dst,require_full=True)
        except ValueError as exc:
            assert conflict and not dst.exists() and "not" in str(exc),str(exc)
            ct["stopped"]+=1
            return
        finally:
            assert all((src/k).read_bytes()==v for k,v in raw.items())
        assert not conflict
        ct["written"]+=1
        for i,name in enumerate(FILES):
            schema=json.loads((dst/name).read_bytes())
            engine.check_schema(schema)
            validator=engine(schema)
            for packet in records:
                obj=extract(packet[1+i],schema)
                if not i:
                    assert len(obj)==23
                for h in obj["horses"]:
                    if h["band"]!="REF":
                        h["audit"]=True
                validator.validate(obj)
                ct["recovery" if i else "normal"]+=1
                for h in obj["horses"]:
                    if h["band"]=="REF":
                        assert h[IDS]==[]
                        h["audit"]=True
                        assert not validator.is_valid(obj)
                        del h["audit"]
                        ct["audit_rejected"]+=1

cases=parse_cases((root/"odds_15.json").read_text())
assert len(cases)==15 and sum(map(len,cases.values()))==207
records=[packet(k,v,role,status) for (k,v),role,status in product(cases.items(),("1st","2nd"),
         ("CONFIRMED","PROVISIONAL","UNRESOLVED"))]
p=subprocess.run([php,str(root/"php"/"cross.php")],input="".join(json.dumps(t)+"\n" for t in records),
                 capture_output=True,text=True,check=True)
assert int(p.stdout)==len(records)==90
ct=Counter(php=len(records))
for d in DIALECT_CASES:
    for conflict in (True,False):
        check(d,conflict,records,ct)
assert ct==dict(php=90,stopped=3,written=3,normal=270,recovery=270,audit_rejected=144),ct
print("保存単勝15レース207頭・両役・確定/暫定/停止・移行3規格",dict(ct))
