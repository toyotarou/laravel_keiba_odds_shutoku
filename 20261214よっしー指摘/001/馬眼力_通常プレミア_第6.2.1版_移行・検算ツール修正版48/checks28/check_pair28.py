"""固定値・同じレースの1頭ずつの欠測・末席・停止をPHPでも照合。実回答・本番環境は使わない。"""
from collections import Counter
from copy import deepcopy
from hashlib import sha256
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory
import json
import subprocess
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
php = sys.argv[2] if len(sys.argv) > 2 else "php"
sys.path[:0] = [str(root),str(root/"schema")]
from verify_all import trial
from verify_62 import HORSE
from patch_ref import FILES, R24, V62, VERSION_KEYS
from test_ref import DIALECT_CASES
from test_migration11 import source
from yellow_621 import CAPS, parse_cases, project
import quota_checks as qc

MODES = ["FIRM","MIXED","VOLATILE"]
ROWS = HORSE.split(",")
FAMILIES = ("ability","market","gap","win_place","similar_value")
BANDS = "ABD"
counts = Counter()
decisions = Counter()
php_probe = r'''
use App\Support\Baganriki\Bands621 as B;
require $argv[1];
$n=0;
while (($line=fgets(STDIN))!==false) {
    [$f,$a,$r]=json_decode($line,true,64,JSON_THROW_ON_ERROR);
    B::checkYellowInput($f);
    B::checkReply($f,$a);
    B::checkRecovery($f,$r);
    ++$n;
}
echo $n;
'''


def packet(rid, view, role, m, partial):
    enabled = m is not None
    n = len(view["rows"])
    goal, q, _ = qc.allocate(qc.BASE,n,m if enabled else 1)
    own = q if role=="1st" else qc.second(q,5)
    f,a,r = trial(rid,view,own if enabled else None,role,partial)
    for obj in (f,a):
        obj.update(mode=MODES[m] if enabled else "UNKNOWN",
                   mode_status="CONFIRMED" if enabled else "UNRESOLVED",
                   allocation_mode=MODES[m] if enabled else None,mode_policy_id="test28",
                   target_count=goal,role_cap=sum(own) if enabled else 0,learning_stage="COLLECT_ONLY",
                   quota=dict(zip(BANDS,q)) if enabled else None)
    f["input_freeze_at"]="2026-11-08T09:00:00+09:00"  # 試験値
    f["yellow_expected_v2"]=dict(basis="PREMIUM_YELLOW_ROUTED_6M_V2",race_id=rid,
        input_freeze_at=f["input_freeze_at"],method_by_band=dict.fromkeys(BANDS,"CAL_3IN_ALL_V6"),
        valid_counts=view["valid_counts"],rows=view["rows"])
    digest=sha256(json.dumps(f,sort_keys=True).encode()).hexdigest()
    for obj in (f,a,r):
        obj["snapshot_hash"]=digest
    return f,a,r


def fill_fields(triple):
    f,a,r = deepcopy(triple)
    for h in a["horses"]:
        horse=h["horse_no"]
        h["rank_reason"]=h["evidence_rank_reason"]="参考馬" if h["band"]=="REF" else "検算用の比較"
        h.update(explanation="検算用の資料を照合",family_review={},counterevidence=[],evidence=[],tier="A")
        for family in FAMILIES:
            ok=family in ("ability","market")
            code="e1" if family=="ability" else "e2"
            ref=f"h{horse}_{family}"
            refs=[ref] if family!="market" else [ref+"_12",ref+"_9",ref+"_6"]
            h["family_review"][family]=dict(status="SUPPORTED" if ok else "NO_SUPPORT",
                source_refs=refs,evidence_ids=[code] if ok else [],reason="試験用の資料を照合")
            if not ok:
                continue
            e=dict(evidence_id=code,family=family,dependency_group=ref,source_refs=refs,
                   facts=[dict(source_ref=s,value=v) for s,v in zip(refs,[9,8,6])],
                   observation="検算用の能力資料",interpretation="試験用の支持")
            if family=="market":
                if horse%2:
                    e.update(market_claim=dict(kind="ACCELERATION",metric="win_odds"),observation="支持加速（12→9→6分）")
                else:
                    e.update(market_claim=dict(kind="OTHER",metric=None),observation="市場比較（支持加速を根拠にしない）")
            h["evidence"].append(e)
        h["score_evidence"]={key:dict(source_refs=[f"h{horse}_{key}"] if val is not None else [],
                                      reason="試験用の資料" if val is not None else "検算用の欠測")
                             for key,val in h["scores"].items()}
        if h["score_status"]=="partial":
            a["validation_issues"].append(dict(code="TEST",severity="INFO",field="H4",horse_no=horse,reason="一部欠測"))
        assert set(h)==set(ROWS)
    r["horses"]=[{k:v for k,v in h.items() if k not in ("public_candidate","nonselect_reason")} for h in a["horses"]]
    return f,a,r


def check_php(packets):
    blob="".join(json.dumps(t,ensure_ascii=False)+"\n" for t in packets).encode()
    p=subprocess.run([php,"-r",php_probe,str(root/"php"/"Bands621.php")],input=blob,capture_output=True)
    assert p.returncode==0 and int(p.stdout)==len(packets), (p.stdout[:650],p.stderr[:650])


def all_masks(examples):
    """各帯と参考馬、完全から全欠測まで。欠測した帯だけ根拠順位に戻す。"""
    for template in (examples[0],examples[8]):
        assert template[1]["allocation_mode"]=="FIRM"
        for b in ("A","B","D","REF"):
            ix=next(i for i,h in enumerate(template[1]["horses"]) if h["band"]==b)
            batch=[]
            for mask in range(128):
                f,a,r=deepcopy(template)
                h=a["horses"][ix]
                for bit,k in enumerate(CAPS):
                    if mask & (1 << bit):
                        h["scores"][k]=None
                        h["score_evidence"][k]=dict(source_refs=[],reason="試験用の欠測")
                known=[k for k,v in h["scores"].items() if v is not None]
                total=sum(h["scores"][k] for k in known)
                h.update(score_status="partial" if mask else "complete", total_score=None if mask else total,
                         observed_sum=total,observed_cap=sum(CAPS[k] for k in known))
                if mask:
                    a["validation_issues"]=[dict(horse_no=h["horse_no"],code="TEST",reason="試験用の欠測",
                                                 severity="INFO",field="scores")]
                    if b!="REF":
                        for row in a["horses"]:
                            if row["band"]==b:
                                row["rank_basis"]="EVIDENCE"
                        a["selection_ranks"][b]=a["band_ranks"][b].copy()
                        if 0<a["role_quota"][b]<len(a["band_ranks"][b]):
                            a["yellow_reviews"][b]["decision"]="EVIDENCE_BASIS"
                        a["public_candidates"]=[i for k in BANDS for i in a["selection_ranks"][k][:a["role_quota"][k]]]
                        for row in a["horses"]:
                            if row["band"]!=b:
                                continue
                            pick=row["horse_no"] in a["public_candidates"]
                            row.update(public_candidate=pick,nonselect_reason=None if pick else
                                       dict(code="BAND_QUOTA",reason="枠外"))
                r["horses"]=[{k:v for k,v in item.items() if k not in ("public_candidate","nonselect_reason")}
                             for item in a["horses"]]
                batch.append((f,a,r))
            check_php(batch)
            counts["欠測組合せ"]+=len(batch)
    assert counts["欠測組合せ"]==1024


def make(d, version, rec):
    doc=source(d,rec,"base")
    fields=doc["properties"]
    for key,val in zip(VERSION_KEYS,version):
        fields[key]={"const":val,"maxLength":len(val)}
    if rec:
        fields.update(rank_sources={},ai_role={},race_id={},snapshot_hash={})
        doc["required"]=list(fields)
    row=fields["horses"]["items"]
    for key in ROWS:
        if rec and key in ("nonselect_reason","public_candidate"):
            continue
        row["properties"].setdefault(key,{})
    # 原本に全項目の定義はあるが必須の指定が不完全、という条件。
    doc["additionalProperties"]=False
    d[1].check_schema(doc)
    return doc


def negative(v,reply,rec):
    def reject(data):
        assert not v.is_valid(data)
        counts["異常拒否"]+=1
    h=reply["horses"][0]
    def one(**kw):
        reject(dict(reply,horses=[{**h,**kw}]+reply["horses"][1:]))
    for key in h:
        corrupt=h.copy()
        del corrupt[key]
        reject(dict(reply,horses=[corrupt]+reply["horses"][1:]))
    market=h["evidence"][1]
    for k in market:
        bad=market.copy()
        del bad[k]
        one(evidence=[h["evidence"][0],bad])
    one(evidence=[{**h["evidence"][0],"market_claim":market["market_claim"]},market])
    one(evidence=[h["evidence"][0],dict(market,observation="別の文言")])
    one(evidence=[h["evidence"][0],dict(market,facts=market["facts"][:1])])
    one(horse_no=19)
    one(observed_cap=87)
    one(total_score=None)
    one(score_status="partial")
    one(counterevidence=[{},{}])
    for key in CAPS:
        one(score_evidence={**h["score_evidence"],key:{"reason":"既知点に参照なし","source_refs":[]}})
    if not rec:
        reject(dict(reply,validation_issues=[{"horse_no":1}]))
        reject(dict(reply,yellow_reviews={}))
        reject(dict(reply,shortfalls=[{"band":"REF"}]))
    else:
        reject(dict(reply,rank_sources={"A":None,"B":None,"REF":None}))


def cli(d,version,records):
    with TemporaryDirectory() as tmp:
        src=Path(tmp)/"原本 設定"
        src.mkdir()
        dst=Path(tmp)/"一括出力"
        raw={name:json.dumps(make(d,version,bool(i))).encode("utf-8-sig") for i,name in enumerate(FILES)}
        for name,b in raw.items():
            (src/name).write_bytes(b)
        cmd=[sys.executable,"-B","-S",str(root/"schema/patch_ref.py"),"--strict",str(src),str(dst)]
        p=subprocess.run(cmd,capture_output=True)
        assert p.returncode==0,p.stderr.decode()
        counts["ペア移行"]+=1
        migrated={name:(dst/name).read_bytes() for name in FILES}
        for i,fn in enumerate(FILES):
            sch=json.loads(migrated[fn])
            d[1].check_schema(sch)
            validator=d[1](sch)
            for record in records:
                validator.validate(record[i+1])
                counts["復旧" if i else "通常"]+=1
            negative(validator,records[0][i+1],bool(i))
        assert subprocess.run(cmd,capture_output=True).returncode==2
        assert all((dst/name).read_bytes()==b for name,b in migrated.items())
        assert all((src/name).read_bytes()==b for name,b in raw.items())
        for idx in (0,1):
            bad=make(d,version,bool(idx))
            del bad["properties"]["horses"]["items"]["properties"]["horse_no"]
            (src/FILES[idx]).write_text(json.dumps(bad),encoding="utf-8")
            invalid=Path(tmp)/"不完全"
            proc=subprocess.run([*cmd[:-1],str(invalid)],capture_output=True)
            assert proc.returncode==2 and not invalid.exists() and FILES[idx] in proc.stderr.decode()
            (src/FILES[idx]).write_bytes(raw[FILES[idx]])
            counts["抜粋停止"]+=1


saved=parse_cases((root/"odds_15.json").read_bytes())
examples=[]
for rid,odds in saved.items():
    for missing in [(),*((h,) for h in odds)]:
        view=project(odds,missing)
        records=[packet(rid,view,*opts) for opts in product(("1st","2nd"),(0,1,2,None),(False,True))]
        for f,a,r in records:
            decisions.update(v["decision"] for v in a["yellow_reviews"].values())
        check_php(records)
        counts["PHP"]+=len(records)
        if not missing and len(odds)==18 and not examples:
            examples=[fill_fields(t) for t in records]
assert len(examples)==16
check_php(examples)
all_masks(examples)
examples=json.loads(json.dumps(examples))
for d,version in product(DIALECT_CASES,(R24,V62)):
    cli(d,version,examples)
print("保存単勝・1頭ずつの黄色欠測・両役・4状態・採点2状態",dict(counts))
print("3,552組の各帯の判定",dict(decisions))
print("全欄を補った試験回答16組でもPHP照合。3規格・2版で旧原本の不変・再出力防止を確認。")
assert counts["PHP"]==3552 and sum(decisions.values())==10656
assert counts["通常"]==counts["復旧"]==96 and counts["抜粋停止"]==12
