"""修正版31。厳密移行後の順位、末席、候補の連結、診断と復旧。全件試験用の回答。"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path[:0] = [str(root), str(root / "schema")]
from patch_ref import patch, ROW_FIELDS, VERSION_KEYS, R24, V62
from test_ref import DIALECT_CASES
from test_migration11 import source
from verify_all import trial
from yellow_621 import project, summary

counts = Counter()
errors = Counter()


def validator(d, rec, ver):
    doc = source(d, rec, "base")
    p = doc["properties"]
    for name, value in zip(VERSION_KEYS, ver, strict=True):
        p[name]["const"] = value
    for name in ROW_FIELDS:
        p["horses"]["items"]["properties"].setdefault(name, {})
    if rec:
        p.update(rank_sources={}, race_id={}, ai_role={}, snapshot_hash={})
        doc["required"] = list(p)
    old = deepcopy(doc)
    engine = d[1](patch(doc, rec, strict=True))
    assert old == doc
    return engine


def sample(role, rec, on=True):
    q = (3 if role == "1st" else 1, 3, 1)
    _, a, r = trial("検算", project({18-i: i+2 for i in range(17)}), q if on else None, role, False)
    a.update(target_count=7, role_cap=sum(q) if on else 0, quota=dict(A=3, B=3, D=1) if on else None,
             mode="MIXED" if on else "UNKNOWN", allocation_mode="MIXED" if on else None,
             mode_status="CONFIRMED" if on else "UNRESOLVED", mode_policy_id="検算", learning_stage="COLLECT_ONLY")
    x = r if rec else a
    x["snapshot_hash"] = "1"*64
    for h in x["horses"]:
        h.update(rank_reason="比較", explanation="検算", evidence_rank_reason="比較", counterevidence=[])
        h["scores"].update(H2=0, H5=0)
        h.update(summary(h["scores"]))
        h["score_evidence"] = {k: dict(source_refs=[k], reason="検算") for k in h["scores"]}
        h["family_review"] = {k: dict(status="NO_SUPPORT", source_refs=[k], reason="検算", evidence_ids=[])
                              for k in ("ability", "market", "gap", "win_place", "similar_value")}
        h["family_review"]["ability"].update(status="SUPPORTED", evidence_ids=["e1"])
        h["evidence"][0].update(family="ability", dependency_group="能力", source_refs=["ability"],
                                facts=[dict(source_ref="ability", value=1)], observation="観測", interpretation="検算")
    return x


def check(v, x, error="正常"):
    counts[error] += 1
    if v.is_valid(x) != (error == "正常"):
        errors[error] += 1


def publish(x):
    x["public_candidates"] = [h for b, q in x["role_quota"].items() for h in x["selection_ranks"][b][:q]]
    for h in x["horses"]:
        if h["band"] == "REF" or h["eligibility"] != "ELIGIBLE":
            continue
        chosen = h["horse_no"] in x["public_candidates"]
        h.update(public_candidate=chosen, nonselect_reason=None if chosen else dict(code="BAND_QUOTA", reason="枠外"))


def probe(v, role):
    x = sample(role, False)
    check(v, x)
    check(v, dict(x, mode_policy_id=123))  # 原本が型を決めていない転記欄
    check(v, dict(x, mode_policy_id="\u200b　"), "判定方針の空欄")
    issue = dict(code="試験", reason="検算", field=None, severity="INFO")
    for h in (None, 18, 2, 1):
        check(v, dict(x, validation_issues=[dict(issue, horse_no=h)]), "欠番の診断" if h == 1 else "正常")
    check(v, dict(x, public_candidates=x["public_candidates"][::-1]), "公開順")
    stop = sample(role, False, False)
    check(v, stop)
    stop["selection_ranks"]["D"].reverse()
    check(v, stop, "停止中の入替")
    for b, q in x["role_quota"].items():
        for key in ("incumbent", "challenger"):
            y = deepcopy(x)
            y["yellow_reviews"][b][key] = 2  # 参考馬
            check(v, y, "末席と次点")
        y = deepcopy(x)
        rev = y["yellow_reviews"][b]
        rev["decision"] = "KEEP" if rev["decision"] == "SWAP" else "SWAP"
        check(v, y, "入替忘れ")
        order = y["selection_ranks"][b]
        order[q-1], order[q] = order[q], order[q-1]
        publish(y)
        check(v, y)  # 強化順位から判定を再計算する工程は PHP が担当する
        order[-1], order[-2] = order[-2], order[-1]
        publish(y)
        check(v, y, "比較外の入替")
        y = deepcopy(x)
        y["selection_ranks"][b] = y["band_ranks"][b].copy()
        y["yellow_reviews"][b]["decision"] = "EVIDENCE_BASIS"
        rows = [h for h in y["horses"] if h["band"] == b]
        for row in rows:
            row["rank_basis"] = "EVIDENCE"
        rows[0]["scores"]["H4"] = None
        rows[0].update(summary(rows[0]["scores"]))
        publish(y)
        check(v, y)
        y["evidence_band_ranks"][b].reverse()
        check(v, y, "根拠順位の逆転")
    # A帯とB帯が順に不足する例。通常の候補順は下位帯の枠を前に詰めて連結する。
    for b, e in (("A", 0), ("B", 1)):
        q = x["role_quota"][b]
        for name in ("selection_ranks", "band_ranks", "evidence_band_ranks"):
            x[name][b] = x["band_ranks"][b][:e]
        x["yellow_reviews"][b] = dict(incumbent=None, challenger=None, decision="NO_BOUNDARY")
        x["shortfalls"].append(dict(band=b, requested=q, eligible=e, missing=q-e, reason="不足"))
        for h in x["horses"]:
            if h["band"] == b and h["horse_no"] not in x["band_ranks"][b]:
                h.update(tier="C", eligibility="NO_EVIDENCE", rank_basis="NOT_RANKED", evidence=[],
                         evidence_rank_evidence_ids=[], public_candidate=False,
                         nonselect_reason=dict(code="NO_EVIDENCE", reason="検算"))
                h["family_review"]["ability"].update(status="NO_SUPPORT", evidence_ids=[])
                h["scores"]["H1"] = 0
                h.update(summary(h["scores"]))
        publish(x)
        check(v, x)
        y = deepcopy(x)
        removed = y["public_candidates"].pop()
        h = next(h for h in y["horses"] if h["horse_no"] == removed)
        h.update(public_candidate=False, nonselect_reason=dict(code="BAND_QUOTA", reason="枠外"))
        check(v, y, "不足時の候補欠落")


for d, ver in product(DIALECT_CASES, (R24, V62)):
    role = "1st" if ver == R24 else "2nd"
    rec = validator(d, True, ver)
    r = sample(role, True)
    check(rec, r)
    check(rec, dict(r, public_candidates=[]), "復旧の公開欄")
    probe(validator(d, False, ver), role)
print("厳密移行後の順位・末席・候補・診断・復旧", dict(counts), "計", sum(counts.values()))
print("不一致", dict(errors), "計", sum(errors.values()))
assert not errors
