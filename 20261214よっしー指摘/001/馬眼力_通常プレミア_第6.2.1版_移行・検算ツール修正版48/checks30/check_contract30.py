"""厳密移行後の回答を3規格、通常・復旧、原本2版で検証する。全て試験用の入力。"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path[:0] = [str(root), str(root / "schema")]
from patch_ref import patch, R24, V62, VERSION_KEYS
from test_migration11 import source
from test_ref import DIALECT_CASES
from verify_62 import HORSE
from verify_all import trial
from yellow_621 import CAPS, project, summary
from quota_checks import allocate, BASE, second

counts, errors = Counter(), Counter()
families = ("ability", "market", "gap", "win_place", "similar_value")


def convert(d, rec, version):
    doc = source(d, rec, "base")
    columns = doc["properties"]
    for key, val in zip(VERSION_KEYS, version, strict=True):
        columns[key] = {"const": val}
    if rec:
        columns.update(rank_sources={}, ai_role={}, race_id={}, snapshot_hash={})
        doc["required"] = list(columns)
    for k in HORSE.split(","):
        if not rec or k not in ("public_candidate", "nonselect_reason"):
            columns["horses"]["items"]["properties"].setdefault(k, {})
    saved = deepcopy(doc)
    out = patch(doc, rec, strict=True)
    assert doc == saved
    d[1].check_schema(out)
    return d[1](out)


def sample(n, rec, role="1st"):
    target, race, _ = allocate(BASE, n, 1)
    q = race if role == "1st" else second(race, 5)
    # 欠番を残す。1頭立てであっても馬番18が使える。
    view = project({18-i: i+2 for i in range(n)})
    _, a, r = trial("検算", view, q, role, False)
    x = r if rec else a
    x.update(snapshot_hash="1"*64)
    if not rec:
        x.update(target_count=target, quota=dict(zip("ABD", race)), role_cap=sum(q),
                 mode="MIXED", allocation_mode="MIXED", mode_status="CONFIRMED",
                 mode_policy_id="検算", learning_stage="COLLECT_ONLY")
    for h in x["horses"]:
        h.update(rank_reason="比較", explanation="検算", evidence_rank_reason="比較",
                 score_evidence={k: dict(reason="検算", source_refs=[k]) for k in CAPS},
                 counterevidence=[], family_review={})
        for fam in families:
            h["family_review"][fam] = dict(status="NO_SUPPORT", reason="検算", source_refs=[fam], evidence_ids=[])
        h["family_review"]["ability"].update(status="SUPPORTED", evidence_ids=["e1"])
        h["evidence"] = [dict(evidence_id="e1", dependency_group="能力", family="ability", source_refs=["ability"],
                              facts=[dict(source_ref="ability", value=1)], observation="観測", interpretation="検算")]
    return x


def evaluate(v, x, label="正常"):
    counts[label] += 1
    if v.is_valid(x) != (label == "正常"):
        errors[label] += 1


def scoring(v, rec, start):
    # 各原本・通常/復旧ごとに欠測128通りを3規格に分けて検査。既知の0点を含む。
    x = sample(1, rec)
    h = x["horses"][0]
    for mask in range(start, 128, len(DIALECT_CASES)):
        pts = {k: None if mask & (1 << i) else (0 if i%2 else val) for i, (k, val) in enumerate(CAPS.items())}
        h.update(scores=pts, rank_basis="EVIDENCE" if mask else "SCORE", **summary(pts))
        evaluate(v, x)
        if mask:
            cap = h["observed_cap"]
            h["observed_cap"] = (cap + 1) % 86
            evaluate(v, x, "既知満点")
            h.update(observed_cap=cap, observed_sum=cap+1)
            evaluate(v, x, "既知点超過")
        else:
            h["total_score"] += 1
            evaluate(v, x, "合計欄")
    h.update(scores=dict(CAPS), **summary(CAPS), rank_basis="SCORE")
    evaluate(v, x)
    for i in range(7):
        h["total_score"] = 86 ^ (1 << i)
        if h["total_score"] < 86:
            evaluate(v, x, "合計欄")


def ranks(v, rec):
    x = sample(18, rec, "2nd")
    evaluate(v, x)
    for b in "ABD":
        for key in ("base_ranks",) if rec else ("band_ranks", "evidence_band_ranks", "selection_ranks"):
            order = x[key][b]
            for bad in (order[:-1], [1, *order[1:]]):
                evaluate(v, dict(x, **{key: {**x[key], b: bad}}), "順位表")
            if rec:
                evaluate(v, dict(x, base_ranks={b: None}))
                evaluate(v, dict(x, base_ranks={b: order}))
        if not rec:
            rev = dict(incumbent=None, challenger=None, decision="NO_BOUNDARY")
            evaluate(v, dict(x, yellow_reviews={**x["yellow_reviews"], b: rev}), "末席")
    if rec:
        return
    h = next(h for h in x["horses"] if h["public_candidate"])
    h.update(public_candidate=False, nonselect_reason=dict(code="BAND_QUOTA", reason="枠外"))
    evaluate(v, x, "候補フラグ")
    evaluate(v, dict(x, public_candidates=[i for i in x["public_candidates"] if i != h["horse_no"]]), "候補数")
    x = sample(7, False)
    rev = dict(incumbent=12, challenger=17, decision="KEEP")
    evaluate(v, dict(x, yellow_reviews={**x["yellow_reviews"], "B": rev}), "末席")
    copy = deepcopy(x)
    entry = copy["yellow_reviews"]["A"]
    entry["decision"] = "EVIDENCE_BASIS"
    evaluate(v, copy, "方式と末席")
    for row in copy["horses"]:
        if row["band"] == "A":
            row["rank_basis"] = "EVIDENCE"
    row = copy["horses"][0]
    row["scores"]["H4"] = None
    row.update(summary(row["scores"]))
    evaluate(v, copy)
    for decision in ("KEEP", "SWAP", "YELLOW_UNAVAILABLE"):
        entry["decision"] = decision
        evaluate(v, copy, "方式と末席")
    h = next(h for h in x["horses"] if h["band"] == "B")
    shortage = dict(band="B", requested=1, eligible=0, missing=1, reason="根拠不足")
    evaluate(v, dict(x, shortfalls=[shortage]), "余分な不足")
    for k in ("band_ranks", "evidence_band_ranks", "selection_ranks"):
        x[k]["B"] = []
    x["public_candidates"].remove(h["horse_no"])
    h.update(eligibility="NO_EVIDENCE", tier="C", rank_basis="NOT_RANKED", evidence=[],
             evidence_rank_evidence_ids=[], public_candidate=False,
             nonselect_reason=dict(code="NO_EVIDENCE", reason="根拠なし"))
    h["family_review"]["ability"].update(status="NO_SUPPORT", evidence_ids=[])
    evaluate(v, dict(x, shortfalls=[shortage]))
    evaluate(v, x, "不足なしと誤申告")
    for key in ("requested", "eligible", "missing"):
        bad = {**shortage, key: shortage[key]+1}
        evaluate(v, dict(x, shortfalls=[bad]), "不足内訳")
    evaluate(v, dict(x, shortfalls=[shortage, dict(shortage, reason="別理由")]), "不足重複")


for (index, dialect), recovery, original in product(enumerate(DIALECT_CASES), (True, False), (R24, V62)):
    engine = convert(dialect, recovery, original)
    scoring(engine, recovery, index)
    ranks(engine, recovery)
print("厳密移行後の採点・順位・末席・候補と不足", dict(counts), "計", sum(counts.values()))
print("不一致", dict(errors), "計", sum(errors.values()))
assert not errors
