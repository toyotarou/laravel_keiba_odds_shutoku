"""保存15Rを通す結合試験。単勝と馬番以外の出典・点数・時刻・凍結情報は合成。"""
from collections import Counter
from copy import deepcopy
from hashlib import sha256
from pathlib import Path
import json
import subprocess
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
php = sys.argv[2] if len(sys.argv) > 2 else "php"
sys.path[:0] = [str(root), str(root/"schema")]
from verify_all import trial
from verify_62 import REVISION
from patch_ref import FILES, ROW_FIELDS, VERSION_KEYS, V621, V62, R24
from test_migration11 import source
from test_ref import DIALECT_CASES
from yellow_621 import parse_cases, project, summary
from quota_checks import allocate, BASE, second

modes = ("FIRM", "MIXED", "VOLATILE")
counts = Counter()
reviews = Counter()


def validators(d, ver):
    # 展開先の外の新規フォルダへ書き出し、再読込した2本で照合する。
    with TemporaryDirectory() as t:
        path = Path(t)
        for rec, name in enumerate(FILES):
            doc = source(d, rec, "base")
            p = doc["properties"]
            for key, val in zip(VERSION_KEYS, ver):
                p[key]["const"] = val
            if rec:
                p.update(rank_sources={}, ai_role={}, race_id={}, snapshot_hash={})
                doc["required"] = list(p)
            for key in ROW_FIELDS:
                p["horses"]["items"]["properties"].setdefault(key, {})
            (path / name).write_text(json.dumps(doc), encoding="utf-8")
        subprocess.run([sys.executable, "-B", "-S", str(root/"schema"/"patch_ref.py"),
                        "--strict", str(path), str(path/"変換後")], check=True, stdout=subprocess.PIPE)
        counts["設定ペア"] += 1
        return [d[1](json.loads((path/"変換後"/name).read_bytes())) for name in FILES]


def details(row):
    h = str(row["horse_no"])
    row.update(tier="A", family_review={}, evidence=[], counterevidence=[],
               rank_reason="基礎順位を照合", evidence_rank_reason="根拠順位を照合",
               explanation="試験用の凍結資料を照合")
    if row["band"] == "REF":
        row["rank_reason"] = row["evidence_rank_reason"] = "参考馬のため順位外"
    score_refs = {}
    for fam, key, values in (("ability","H1",[2]), ("market","H2",[9,8,6]),
                             ("gap","H3",[]), ("win_place","H5",[6,2]), ("similar_value","H4",[])):
        refs = [f"{h}_{fam}_{i}" for i in range(len(values))] or [f"{h}_{fam}_control"]
        code = {"ability":"e1","market":"e2","win_place":"e3"}.get(fam)
        score_refs[key] = refs if row["scores"][key] is not None else []
        status = "SUPPORTED" if code else "NO_SUPPORT" if score_refs[key] else "DATA_MISSING"
        row["family_review"][fam] = dict(status=status, source_refs=score_refs[key],
                evidence_ids=[code] if code else [], reason="試験用資料")
        if code:
            entry = dict(evidence_id=code, family=fam, dependency_group=h+fam, source_refs=refs,
                         facts=[dict(source_ref=r, value=v) for r,v in zip(refs, values, strict=True)],
                         observation="観測値の検算", interpretation="照合用")
            if fam == "market":
                entry.update(market_claim=dict(kind="ACCELERATION", metric="win_odds"),
                             observation="支持加速（12→9→6分）")
            row["evidence"].append(entry)
    score_refs.update(V2=score_refs["H1"] + [h+"_price"], V5=[h+"_low",h+"_high"])
    row["score_evidence"] = {k:dict(source_refs=v, reason="照合用" if v else "検算用の欠測")
                               for k,v in score_refs.items()}


def record(rid, view, role, mode, *, saved=True):
    on = mode is not None
    target, race, _ = allocate(BASE, len(view["rows"]), mode if on else 0)
    own = race if role=="1st" else second(race, 5)
    f, a, r = trial(rid, view, own if on else None, role, mode==1)
    for obj in (f, a):
        obj.update(zip(VERSION_KEYS, V621))
        obj.update(mode=modes[mode] if on else "UNKNOWN", mode_status="CONFIRMED" if on else "UNRESOLVED",
                   allocation_mode=modes[mode] if on else None, mode_policy_id="検算30", learning_stage="COLLECT_ONLY",
                   quota=dict(zip("ABD", race)) if on else None, target_count=target, role_cap=sum(own) if on else 0)
    f.update(input_freeze_at="2026-11-08T09:00:00+09:00", prompt_text_revision=REVISION, model_version=None)
    f["yellow_expected_v2"] = dict(basis="PREMIUM_YELLOW_ROUTED_6M_V2", race_id=rid,
                input_freeze_at=f["input_freeze_at"], method_by_band=dict.fromkeys("ABD", "CAL_3IN_ALL_V6"),
                valid_counts=view["valid_counts"], rows=view["rows"])
    if role=="2nd":
        f["runners"].reverse()
        f["yellow_expected_v2"]["rows"] = view["rows"][::-1]
    digest = sha256(json.dumps(f, sort_keys=True).encode()).hexdigest()
    for item in (f,a,r):
        item["snapshot_hash"] = digest
    for row in a["horses"]:
        details(row)
        if row["score_status"]=="partial":
            a["validation_issues"].append(dict(horse_no=row["horse_no"], field="H4", code="MISSING",
                                                severity="INFO", reason="検算用の欠測"))
    r["horses"] = [{k:row[k] for k in ROW_FIELDS} for row in a["horses"]]
    if saved:
        reviews.update(y["decision"] for y in a["yellow_reviews"].values())
    return f,a,r


php_test = r'''
use App\Support\Baganriki\Bands621 as B;
require $argv[1];
$pass = $rejected = 0;
while (($line=fgets(STDIN))!==false) {
    $both=json_decode($line,true,64,JSON_THROW_ON_ERROR);
    B::checkFrozenPair($both[0][0],$both[1][0]);
    foreach ($both as [$f,$a,$r]) {
        B::checkReply($f,$a);
        B::checkRecovery($f,$r);
        $pass+=2;
        foreach (['checkReply'=>$a, 'checkRecovery'=>$r] as $method=>$answer) {
            $old=$answer['horses'][0]['family_review']['market']['status'];
            $answer['horses'][0]['family_review']['market']['status']=$old==='SUPPORTED'?'NO_SUPPORT':'SUPPORTED';
            try { B::$method($f,$answer); throw new RuntimeException('支持と根拠の矛盾を受理'); }
            catch (InvalidArgumentException $e) {
                if ($e->getMessage()!=='BANDS621_FAMILY_STATUS') throw $e;
                ++$rejected;
            }
        }
    }
}
echo json_encode([$pass,$rejected]);
'''
cases = parse_cases((root/"odds_15.json").read_bytes())
assert len(cases)==15 and sum(map(len,cases.values()))==207
engines = [validators(d,v) for d in DIALECT_CASES for v in (R24,V62)]
for i,(rid,odds) in enumerate(cases.items()):
    batch = []
    for index,mode in enumerate((0,1,2,None)):
        view = project(odds, [next(iter(odds))] if mode==2 else ())
        pair = [record(rid, view, role, mode) for role in ("1st","2nd")]
        validators_pair = engines[(i*4+index) % len(engines)]
        for f, a, r in pair:
            for engine, answer in zip(validators_pair, (a,r)):
                engine.validate(answer)
                counts["設定正常"] += 1
                bad = deepcopy(answer)
                bad["horses"][0]["family_review"]["market"]["status"] = "NO_SUPPORT"
                assert not engine.is_valid(bad)
                counts["設定拒否"] += 1
        batch.append(json.dumps(pair, ensure_ascii=False, separators=(",",":")))
    result = subprocess.run([php,"-r",php_test,str(root/"php"/"Bands621.php")],
                            input=("\n".join(batch)+"\n").encode(), capture_output=True)
    assert result.returncode==0, (rid, (result.stdout+result.stderr)[:600])
    good,bad = json.loads(result.stdout)
    counts["PHP正常"] += good
    counts["PHP拒否"] += bad
    counts["両役"] += len(batch)
print("保存単勝15レース・207頭、両役、全欄付き通常と復旧", dict(counts))
print("通常の帯別判定", dict(reviews))
assert counts=={"設定ペア":6,"両役":60,"設定正常":240,"設定拒否":240,"PHP正常":240,"PHP拒否":240}
assert all(reviews[d] for d in ["KEEP","SWAP","NO_BOUNDARY","SELECTION_DISABLED","EVIDENCE_BASIS","YELLOW_UNAVAILABLE"])

# 全馬が初出走の想定。能力の欠測を0点にせず、他の資料と根拠順位を残す。
# 全頭非適格の場合、参考馬を昇格させず、各帯の不足をそのまま記録する。

def debut(record_set, empty):
    f,a,r = record_set
    a["public_candidates"] = []
    a["shortfalls"] = []
    row_map = {h["horse_no"]: h for h in a["horses"]}
    for h in a["horses"]:
        h["evidence"] = [] if empty else h["evidence"][1:]
        h["scores"].update(H1=None, V2=None)
        h["family_review"]["ability"].update(status="DATA_MISSING",source_refs=[],evidence_ids=[])
        for key in ("H1","V2"):
            h["score_evidence"][key] = dict(source_refs=[],reason="過去走なし")
        h["public_candidate"] = False
        h["nonselect_reason"] = dict(code="REFERENCE_ONLY" if h["band"]=="REF" else
                                    "UNVERIFIED" if empty else "BAND_QUOTA", reason="検算")
        if empty:
            h.update(tier="UNVERIFIED", eligibility="UNVERIFIED")
            for fam,key in (("market","H2"),("win_place","H5")):
                h["family_review"][fam].update(status="NO_SUPPORT", evidence_ids=[])
                h["scores"][key] = 0
        excluded = h["band"]=="REF" or empty
        h["rank_basis"] = "NOT_RANKED" if excluded else "EVIDENCE"
        h["evidence_rank_evidence_ids"] = [] if excluded else ["e2"]
        h.update(summary(h["scores"]))
    for b,q in a["role_quota"].items():
        order = [] if empty else list(a["band_ranks"][b])
        for name in ("band_ranks","selection_ranks","evidence_band_ranks"):
            a[name][b]=order.copy()
        if q>len(order):
            a["shortfalls"].append(dict(band=b, requested=q, eligible=len(order), missing=q-len(order), reason="適格馬不足"))
        for number in order[:q]:
            row_map[number].update(public_candidate=True,nonselect_reason=None)
            a["public_candidates"].append(number)
        if 0 < q < len(order):
            # 末席と次点のTierが異なるときは、部分欠測よりも先に判定する。
            challenger = row_map[order[q]]
            challenger.update(tier="B", evidence=challenger["evidence"][:1])
            challenger["family_review"]["win_place"].update(status="NO_SUPPORT",evidence_ids=[])
            challenger["scores"]["H5"]=0
            challenger.update(summary(challenger["scores"]))
            a["yellow_reviews"][b]=dict(incumbent=order[q-1],challenger=order[q],decision="TIER_MISMATCH")
        else:
            a["yellow_reviews"][b]=dict(incumbent=None,challenger=None,decision="NO_BOUNDARY")
    r["horses"] = [{k:row[k] for k in ROW_FIELDS} for row in a["horses"]]
    r["base_ranks"] = deepcopy(a["band_ranks"])
    return f,a,r


extra = Counter()
for n,engine_pair in zip((4,7,12,13,16,18), engines, strict=True):
    view = project({18-i:i+2 for i in range(n)})
    # ここからの馬番・オッズは頭数境界の確認専用。
    for empty in (False, True):
        pair = [debut(record("初出走の検算",view,role,2,saved=False),empty) for role in ("1st","2nd")]
        for f,a,r in pair:
            for engine, answer in zip(engine_pair, (a,r)):
                engine.validate(answer)
            extra["全頭非適格" if empty else "能力資料なし"] += 1
            extra["Tier相違"] += sum(v["decision"]=="TIER_MISMATCH" for v in a["yellow_reviews"].values())
            extra["不足帯"] += len(a["shortfalls"])
        result = subprocess.run([php,"-r",php_test,str(root/"php"/"Bands621.php")],
                         input=json.dumps(pair).encode()+b"\n",capture_output=True)
        assert result.returncode==0 and json.loads(result.stdout)==[4,4], (n,empty,result.stdout[:400],result.stderr[:400])
assert extra["全頭非適格"]==extra["能力資料なし"]==12 and extra["Tier相違"] and extra["不足帯"]
print("別途合成した頭数境界の初出走例。通常・復旧の設定とPHPを照合",dict(extra))
