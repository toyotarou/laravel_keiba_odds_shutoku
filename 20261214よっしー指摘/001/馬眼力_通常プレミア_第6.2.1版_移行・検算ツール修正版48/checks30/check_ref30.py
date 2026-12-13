"""通常・復旧の共通条件と参考馬の例外、監査分岐を合成した回答で検査する。"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
ROOT = Path(sys.argv[1]).resolve()
sys.path[:0] = [str(ROOT), str(ROOT / "schema")]
from patch_ref import IDS, patch, V62, VERSION_KEYS
from test_migration11 import source, answer
from test_ref import DIALECT_CASES
from verify_62 import HORSE
from verify_all import trial
from yellow_621 import project

totals = Counter()
failures = Counter()


def props(**members):
    return {"properties": members}


def limit(n):
    return props(**{IDS: {"minItems": n}})


def packet(n, role, on, recovery):
    q = (3, 3, 1) if role == "1st" else (1, 3, 1)
    _, a, r = trial("試験", project({i: i+1 for i in range(1, n+1)}), q if on else None, role, False)
    a.update(mode="MIXED" if on else "UNKNOWN", allocation_mode="MIXED" if on else None,
             mode_status="CONFIRMED" if on else "UNRESOLVED", target_count=7,
             role_cap=sum(q) if on else 0, quota=dict(A=3, B=3, D=1) if on else None,
             mode_policy_id="試験", learning_stage="COLLECT_ONLY")
    a["snapshot_hash"] = r["snapshot_hash"] = "b"*64
    data = r if recovery else a
    for h in data["horses"]:
        h.update(rank_reason="試験", evidence_rank_reason="試験", explanation="試験", counterevidence=[])
        h["score_evidence"] = {k: dict(source_refs=[k], reason="試験") for k in h["scores"]}
        h["evidence"][0].update(family="ability", dependency_group="能力", source_refs=["資料"],
                                facts=[dict(source_ref="資料", value=1)], observation="観測", interpretation="試験")
        h["family_review"] = {k: dict(status="NO_SUPPORT", source_refs=["資料"], reason="試験", evidence_ids=[])
                              for k in ("ability", "market", "gap", "win_place", "similar_value")}
        h["family_review"]["ability"].update(status="SUPPORTED", evidence_ids=["e1"])
    return data


def build(d, rec, group):
    doc = source(d, rec, "base")
    row = doc["properties"]["horses"]["items"]
    tier = row["allOf"][0]["then"]["properties"]
    if rec:
        doc["properties"].update(rank_sources={}, race_id={}, snapshot_hash={}, ai_role={})
        doc["required"] = list(doc["properties"])
    for k in HORSE.split(","):
        if not rec or k not in ("nonselect_reason", "public_candidate"):
            row["properties"].setdefault(k, {})
    row["required"] = list(row["properties"])
    if group == "basis":
        tier["rank_basis"] = {"type": ["string"]}
    elif group == "typed":
        twin = deepcopy(row["allOf"][0])
        tier[IDS].update(type=["array"])
        row["allOf"].append(twin)
    elif group == "custom":
        tier[IDS].update(type="array", maxItems=1)
    elif group == "absent":
        row["allOf"].append({"if": {"not": {"required": ["eligibility"]}}, "else": limit(1)})
    elif group == "one":
        row["allOf"].append({"if": {"oneOf": [{"required": ["tier"]}, False]}, "then": limit(1)})
    else:
        maximum = 17 if group == "partial" else 18
        common = props(eligibility={"const": "ELIGIBLE"}, horse_no={"type": "number", "minimum": 1,
                       "maximum": maximum}, band={"minLength": 1}, rank_basis={"maxLength": 10})
        row["allOf"].append({"if": common, "then": limit(1)})
    return doc


def strict_case(d, rec, group):
    old = build(d, rec, group)
    _, engine, _ = d
    engine.check_schema(old)
    saved = deepcopy(old)
    try:
        new = patch(old, rec, strict=True)
    except ValueError as exc:
        assert saved == old
        if group != "custom" or "Tier A/B" not in str(exc):
            failures[group + "_stop"] += 1
        else:
            totals["独自制約停止"] += 1
        return
    assert saved == old and group != "custom"
    engine.check_schema(new)
    totals["厳密移行"] += 1
    check = engine(new)
    for role, on in product(("1st", "2nd"), (True,) if rec else (True, False)):
        sample = packet(16, role, on, rec)
        previous = deepcopy(sample)
        previous.update(zip(VERSION_KEYS, V62))
        if not rec:
            del previous["validation_issues"]
        engine(old).validate(previous)
        check.validate(sample)
        sample["horses"][0][IDS] = []
        assert not check.is_valid(sample)
        totals["通常馬"] += 3
        n = 17 if role == "1st" else 18
        sample = packet(n, role, on, rec)
        if check.is_valid(sample) != (group != "partial"):
            failures[group] += 1
        else:
            totals["馬番限定の維持" if group == "partial" else "参考馬受理"] += 1
        sample["horses"][-1][IDS] = ["e1"]
        assert not check.is_valid(sample)
        totals["参考馬の順位ID拒否"] += 1


def audit_case(d, rec, group):
    # 任意の監査欄を持つ抜粋。実際の全欄版には試験用の監査欄を追加しない。
    old = source(d, rec, "base")
    row = old["properties"]["horses"]["items"]
    row["properties"]["audit"] = {"type": "boolean"}
    on = {"required": ["audit"], **props(audit={"const": True})}
    off = {"required": ["audit"], **props(audit={"const": False})}
    restrict = {"if": props(rank_basis={"const": "SCORE"}), "then": limit(2),
                "else": limit(3) if group == "both" else True}
    if group == "array":
        restrict = props(**{IDS: {"anyOf": [{"minItems": 2}, {"not": {"minLength": 1}}]}})
    row["allOf"].append({"if": off, "then": limit(1), "else": {"if": on, "then": restrict}})
    engine = d[1]
    engine.check_schema(old)
    check = engine(patch(old, rec))
    for role, state, n, flag in product(("1st", "2nd"), ("full",) if rec else ("full", "stop"),
                                        (17, 18), (None, False, True)):
        sample = answer(rec, n, role, state)
        if flag is not None:
            sample["horses"][-1]["audit"] = flag
        expected = flag is None or (flag is True) == (group == "single")
        if check.is_valid(sample) != expected:
            failures[group] += 1
        else:
            totals["監査受理" if expected else "監査拒否"] += 1


for dialect, recovery in product(DIALECT_CASES, (False, True)):
    for label in ("basis", "typed", "custom", "absent", "one", "common", "partial"):
        strict_case(dialect, recovery, label)
    for label in ("both", "single", "array"):
        audit_case(dialect, recovery, label)
print("参考馬・通常馬・独自監査", dict(totals), "不一致", dict(failures))
assert not failures
assert totals == dict(厳密移行=36, 独自制約停止=6, 通常馬=324, 参考馬受理=90, 馬番限定の維持=18,
                      参考馬の順位ID拒否=108, 監査受理=216, 監査拒否=108)
