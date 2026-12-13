"""python3 -B check_prompt_fields.py 展開先 [php]
保存単勝15Rから両役・選出と停止の検査用回答を合成。
移行元は同梱の試験用定義。PHP検査を通した同じデータの対象欄を移行後に照合。
第6.2.1版で必須の項目の条件を追加し、2ndだけの分岐に与える影響を検査する。対照は役割だけを条件にする。失敗時は終了値1。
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
def props(**kw): return {"properties":kw}
guards={
"control":props(ai_role={"const":"2nd"}),
"learning_stage":props(ai_role={"const":"2nd"},learning_stage={"const":"COLLECT_ONLY"}),
"horses":props(ai_role={"const":"2nd"},horses={"type":"array","minItems":1}),
"snapshot_hash":props(ai_role={"const":"2nd"},snapshot_hash={"type":"string","minLength":64,"maxLength":64}),
}
tests=[]
for k,guard in guards.items():
    tests.extend([(k+"_max22",guard,{"maxProperties":22},True),
                  (k+"_version",guard,props(prompt_version={"maxLength":57}),False),
                  (k+"_issues",guard,props(validation_issues={"minItems":1}),False)])
def run(d,name,guard,limit,block,c):
    uri,engine,_=d
    with TemporaryDirectory() as td:
        src=Path(td)
        dst=src/"pair"
        saved={}
        for rec,fn in enumerate(FILES):
            sch=source(d,rec,"base")
            if not rec:
                sch["properties"]["horses"].update(type="array",minItems=1,maxItems=18)
                sch["properties"]["learning_stage"].update(type="string",const="COLLECT_ONLY")
                sch["properties"]["snapshot_hash"].update(type="string",minLength=64,maxLength=64)
                sch["properties"]["target_count"]["type"]="integer"
                sch["properties"]["ai_role"]["enum"]=["1st","2nd"]
                sch["allOf"]=[{"if":guard,"then":limit}]
            engine.check_schema(sch)
            for role,state in product(("1st","2nd"),("full",) if rec else ("full","stop")):
                old=answer(rec,16,role,state)
                old.update(zip(VERSION_KEYS,V62))
                if not rec:del old["validation_issues"]
                engine(sch).validate(old)
                c["old_ok"]+=1
            saved[fn]=json.dumps(sch).encode()
            (src/fn).write_bytes(saved[fn])
        proc=subprocess.run([sys.executable,"-B",str(root/"schema"/"patch_ref.py"),str(src),str(dst)],
                            capture_output=True,text=True)
        assert all((src/fn).read_bytes()==content for fn,content in saved.items())
        if proc.returncode:
            assert proc.returncode==2 and not dst.exists() and FILES[0] in proc.stderr,proc.stderr
            c["stopped" if block else "bad_stop"]+=1
            return
        c["bad_write" if block else "written"]+=1
        assert sorted(p.name for p in dst.iterdir())==sorted(FILES)
        for rec,fn in enumerate(FILES):
            new=json.loads((dst/fn).read_bytes())
            engine.check_schema(new)
            val=engine(new)
            for f,a,r in records:
                pkt=subset(r if rec else a, new)
                if not rec: assert set(pkt)==set(NORMAL_KEYS)
                error=next(val.iter_errors(pkt),None)
                label="recovery" if rec else a["ai_role"]
                if error and not c["bad_"+label]:
                    print("例",name,uri,f["race_id"],label,f["selection_enabled"],
                          error.json_path,error.validator,error.validator_value)
                c[("bad_" if error else "ok_")+label]+=1

failed=[]
for case in tests:
    c=Counter()
    for d in DIALECT_CASES:run(d,*case,c)
    print(case[0], dict(c), flush=True)
    if any(k.startswith("bad_") for k in c):failed.append(case[0])
print("不一致の条件",failed)
sys.exit(int(bool(failed)))
