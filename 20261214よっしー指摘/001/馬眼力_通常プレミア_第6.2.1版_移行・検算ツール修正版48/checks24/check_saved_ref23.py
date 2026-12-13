"""python3 -B check_saved_ref23.py 展開先 [php]
同梱の単勝から2件の18頭立てと13件の対照を使い、好走根拠の条件中で evidence_id 必須を繰り返すかどうかを変えて検査。
選出・停止の各入力について復旧も個別に数える。単勝・馬番以外は合成。終了値1なら不一致あり。
"""
from collections import Counter
from itertools import product
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory
if not __debug__: raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
php = sys.argv[2] if len(sys.argv)>2 else "php"
sys.path[:0] = [str(root), str(root/'schema')]
from test_ref import DIALECT_CASES
from test_migration11 import source, answer
from patch_ref import FILES, NORMAL_KEYS, V62, VERSION_KEYS
from verify_all import trial
from yellow_621 import parse_cases, project
import quota_checks as qc

def build(rid, values, role, active):
    race = qc.allocate(qc.BASE, len(values), 1)[1]
    own = race if role == "1st" else qc.second(race, 5)
    f, a, r = trial(rid, project(values), own if active else None, role, False)
    for obj in (f, a):
        obj.update(snapshot_hash="0"*64, mode="MIXED" if active else "UNKNOWN",
                   mode_status="CONFIRMED" if active else "UNRESOLVED",
                   allocation_mode="MIXED" if active else None, mode_policy_id="recheck23",
                   target_count=sum(race), role_cap=sum(own) if active else 0,
                   quota=dict(zip("ABD",race)) if active else None, learning_stage="COLLECT_ONLY")
    for obj in (a, r):
        for h in obj["horses"]:
            for ev, family in zip(h["evidence"], ["ability","market"]):
                ev["family"] = family
    assert set(a)==set(NORMAL_KEYS)
    return f,a,r

def subset(obj, doc):
    props=doc["properties"]
    row=props["horses"]["items"]["properties"]
    out={k:obj[k] for k in props}
    out["horses"]=[{k:h[k] for k in row} for h in obj["horses"]]
    return out

races=parse_cases((root/"odds_15.json").read_bytes())
records=[build(rid,values,role,active) for (rid,values),role,active in
          product(races.items(),("1st","2nd"),(True,False))]
p=subprocess.run([php,str(root/"php"/"cross.php")],input="".join(json.dumps(v)+"\n" for v in records),
                 capture_output=True,text=True,check=True)
assert len(records)==60==int(p.stdout)
print("保存単勝15R・207頭、両役、選出・停止、PHP 60組を受理。採点、回答、設定は合成。")

from patch_ref import IDS, write_pair
from copy import deepcopy
def run(d,kind,c):
    uri,engine,_=d
    with TemporaryDirectory() as td:
        src=Path(td)
        dst=src/"pair"
        for rec,fn in enumerate(FILES):
            old=source(d,rec,"base")
            row=old["properties"]["horses"]["items"]
            row["properties"]["evidence"]["items"]={"type":"object","required":["evidence_id"]}
            pred={"properties":{"eligibility":{"const":"ELIGIBLE"},
                                "evidence":{"contains":kind}}}
            row["allOf"].append({"if":pred,"then":{"properties":{IDS:{"minItems":1}}}})
            engine.check_schema(old)
            for role,state in product(("1st","2nd"),("full",) if rec else ("full","stop")):
                a=answer(rec,16,role,state)
                a.update(zip(VERSION_KEYS,V62))
                if not rec:del a["validation_issues"]
                engine(old).validate(a)
                c["old_ok"]+=1
            (src/fn).write_text(json.dumps(old),encoding="utf8")
        write_pair(src,dst,require_full=True)
        for rec,fn in enumerate(FILES):
            sch=json.loads((dst/fn).read_bytes())
            engine.check_schema(sch)
            val=engine(sch)
            for f,a,r in records:
                packet=subset(r if rec else a,sch)
                ref=[h for h in packet["horses"] if h["band"]=="REF"]
                assert all(h["evidence"] and h[IDS]==[] for h in ref)
                err=next(val.iter_errors(packet),None)
                if not ref:
                    assert err is None
                    c["no_ref_ok"]+=1
                    continue
                state="recovery" if rec else ("active" if a["selection_enabled"] else "stop")
                if err:
                    assert err.validator=="minItems" and err.validator_value==1 and err.json_path.endswith("."+IDS)
                    if not c["bad_"+state]:print("例",uri,f["race_id"],fn,state,err.json_path)
                c[("bad_" if err else "ok_")+state]+=1
                bad=deepcopy(packet)
                next(h for h in bad["horses"] if h["band"]=="A")[IDS]=[]
                assert any(e.json_path.endswith("."+IDS) and bad["horses"][e.absolute_path[1]]["band"]=="A" for e in val.iter_errors(bad))
for rid,values in races.items():
    if len(values)>16:print(rid,"17・18番人気の馬番",list(values)[16:])
errors=0
for form in ({"type":"object"},{"type":"object","required":["evidence_id"]}):
    c=Counter()
    for d in DIALECT_CASES:run(d,form,c)
    print("contains =",form,dict(c))
    assert c["no_ref_ok"]==312
    errors+=sum(v for k,v in c.items() if k.startswith("bad_"))
print("正常回答の誤拒否",errors)
sys.exit(int(bool(errors)))
