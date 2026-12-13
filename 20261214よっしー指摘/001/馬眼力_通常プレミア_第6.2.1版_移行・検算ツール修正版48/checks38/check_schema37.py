"""修正版37の厳密移行の追加検査。python3 -B check_schema37.py 展開フォルダ を実行。
実データや本番設定は使わない。合成した通常・復旧原本で作成可否と作成後の回答を別に検査。
"""
import json
import sys
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory
from collections import Counter
if len(sys.argv) != 2 or not __debug__:
    raise SystemExit("python3 -B check_schema37.py 展開フォルダ")
ROOT = Path(sys.argv[1]).resolve()
sys.path[:0] = [str(ROOT / "checks35"), str(ROOT)]
from schema_extra import template, DIALECT_CASES, R24, V62, FILES, write_pair
from verify_all import trial
from yellow_621 import project, summary
from patch_ref import ROW_FIELDS

def example():
    _,a,r = trial("検算用", project({i:i+1 for i in range(1,9)}), (2,2,0), "1st", False)
    a.update(snapshot_hash="a"*64, mode="MIXED", mode_status="CONFIRMED", allocation_mode="MIXED",
             mode_policy_id=[1], learning_stage="COLLECT_ONLY", target_count=4, role_cap=4,
             quota={"A":2,"B":2,"D":0})
    a["yellow_reviews"]["A"]["decision"]="EVIDENCE_BASIS"
    a["public_candidates"]=[]
    for b in "ABD":
        a["selection_ranks"][b]=a["band_ranks"][b].copy()
        a["public_candidates"]+=a["selection_ranks"][b][:a["quota"][b]]
    for row in a["horses"]:
        selected = row["horse_no"] in a["public_candidates"]
        row.update(rank_basis="EVIDENCE",rank_reason="検算",evidence_rank_reason="検算",explanation="検算",
                   counterevidence=[],family_review={}, public_candidate=selected,
                   nonselect_reason=None if selected else {"code":"BAND_QUOTA","reason":"検算"})
        row["evidence"]=[dict(evidence_id="e1",family="ability",dependency_group="着順",source_refs=["着順"],
            interpretation="検算",observation="検算用の着順",facts=[dict(source_ref="着順",value=2)])]
        row["scores"]=dict.fromkeys(row["scores"])
        row.update(summary(row["scores"]))
        row["score_evidence"]={key:dict(source_refs=[],reason="未確認") for key in row["scores"]}
        for k in ("ability","market","gap","similar_value","win_place"):
            support = k=="ability"
            row["family_review"][k]=dict(status="SUPPORTED" if support else "DATA_MISSING",
              source_refs=["着順"] if support else [],evidence_ids=["e1"] if support else [],reason="検算")
    r.update(snapshot_hash="a"*64,mode_policy_id=[1],horses=[{k:h[k] for k in ROW_FIELDS} for h in a["horses"]])
    return a,r

def originals(d,v,case,ok):
    a,b=[template(d,v,x) for x in (False,True)]
    p,q=a["properties"],b["properties"]
    row=p["horses"]["items"]["properties"]
    if case=="方針ID":
        p["mode_policy_id"]={"type":"array","minItems":1,"items":{"type":"integer"}}
        q["mode_policy_id"]={"type":"array","items":{"type":"integer" if ok else "string"}}
        b["required"].append("mode_policy_id")
    elif case=="既知点":
        row["observed_cap"]={"const":0}
        row["observed_sum"]={"const":0 if ok else 86}
    elif case=="部分欠測":
        row["score_status"]={"const":"partial"}
        row["total_score"]={"type":"null" if ok else "integer"}
    return a,b

def run(d,v,case,ok):
    with TemporaryDirectory() as tmp:
        src=Path(tmp)/"original";src.mkdir()
        dst=Path(tmp)/"generated"
        for name,schema in zip(FILES, originals(d,v,case,ok)):
            (src/name).write_text(json.dumps(schema),encoding="utf8")
        try:
            write_pair(src,dst,strict=True,require_full=True)
        except ValueError as exc:
            assert not dst.exists()
            if ok: print(exc)
            return False,None
        a,r=example()
        if not ok and case=="既知点":
            for row in a["horses"]: row["observed_sum"]=86
        if not ok and case=="部分欠測":
            for row in a["horses"]: row["total_score"]=0
        validators=[d[1](json.loads((dst/name).read_bytes())) for name in FILES]
        accepted=tuple(m.is_valid(x) for m,x in zip(validators,(a,r)))
        if ok and not accepted[0]:
            for fault in validators[0].iter_errors(a):print(fault.message[:300],fault.json_path,list(fault.schema_path)[:20])
        if case=="方針ID":
            other=tuple(m.is_valid(dict(x,mode_policy_id=["a"])) for m,x in zip(validators,(a,r)))
            assert other==(False,not ok)
        assert accepted==((True,True) if ok else (True,False) if case=="方針ID" else (False,True)),accepted
        return True,accepted

counts=Counter()
for d,v,case,ok in product(DIALECT_CASES,(R24,V62),("方針ID","既知点","部分欠測"),(True,False)):
    made, accepted=run(d,v,case,ok)
    counts[case,ok,made]+=1
    print(d[0],"第24稿" if v==R24 else "6.2版",case,"作成期待",ok,"作成実績",made,"通常・復旧の回答受理",accepted,flush=True)
print("全組数",sum(counts.values()),"不一致",sum(n for (_,ok,made),n in counts.items() if made!=ok),dict(counts))
raise SystemExit(int(any(ok!=made for _,ok,made in counts)))
