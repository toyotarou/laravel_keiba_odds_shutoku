"""正式判定・状態と識別子を、変換前の制約と変換後の検査の両側で確認する。"""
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
from test_migration11 import source
from test_ref import DIALECT_CASES
from verify_all import trial
from yellow_621 import project, summary


def template(d, ver):
    doc = source(d, False, "base")
    p = doc["properties"]
    for key, value in zip(VERSION_KEYS, ver):
        p[key] = {"const": value}
    for key in ROW_FIELDS:
        p["horses"]["items"]["properties"].setdefault(key, {})
    return doc


def packet(role):
    _, a, _ = trial("検算", project({18: 2}), (1, 0, 0), role, False)
    a.update(target_count=1, role_cap=1, quota=dict(A=1, B=0, D=0), snapshot_hash="1"*64,
             mode="MIXED", allocation_mode="MIXED", mode_status="CONFIRMED",
             mode_policy_id="検算", learning_stage="COLLECT_ONLY")
    h = a["horses"][0]
    h.update(rank_reason="比較", explanation="検算", evidence_rank_reason="比較", counterevidence=[])
    h.update(summary(h["scores"]))
    h["score_evidence"] = {k: dict(source_refs=[k], reason="検算") for k in h["scores"]}
    h["family_review"] = {k: dict(status="NO_SUPPORT", source_refs=[k], reason="検算", evidence_ids=[])
                          for k in ("ability", "market", "gap", "win_place", "similar_value")}
    h["family_review"]["ability"].update(status="SUPPORTED", evidence_ids=["e1"])
    h["evidence"][0].update(family="ability", dependency_group="能力", source_refs=["ability"],
                            facts=[dict(source_ref="ability", value=1)], observation="観測", interpretation="検算")
    return a


def rules(d):
    for name, value, ok in [
        ("mode", "FIRM", True), ("mode", "MIXED", True), ("mode", "VOLATILE", True),
        ("mode", "UNKNOWNN", False), ("mode", "FIRM ", False),
        ("mode_status", "CONFIRMED", True), ("mode_status", "UNRESOLVED ", False),
        ("mode_status", "PROVISIONL", False), ("mode_status", "unresolved", False),
        ("mode_policy_id", "か\u3099", True), ("mode_policy_id", 100, True),
        ("mode_policy_id", "\u3099", False), ("mode_policy_id", "\u200b", False),
        ("race_id", "\u0300", False), ("race_id", "阪神11", True)
    ]:
        yield {name: value}, ok
    yield {"mode": "UNKNOWN", "mode_status": "PROVISIONAL"}, True
    yield {"mode": "UNKNOWN", "mode_status": "UNRESOLVED"}, False


stats, errors = Counter(), Counter()


def verify(area, kind, actual, expected):
    stats[area + ("正常" if expected else "異常")] += 1
    if actual != expected:
        errors[area + str(kind)] += 1


for d, ver in product(DIALECT_CASES, (R24, V62)):
    doc = template(d, ver)
    validator = d[1](patch(doc, strict=True))
    cases = list(rules(d))
    for role in ("1st", "2nd"):
        a = packet(role)
        for change, ok in cases:
            verify("回答", change, validator.is_valid({**a, **change}), ok)
    for change, ok in cases:
        test = deepcopy(doc)
        test[d[2]] = {k: {"const": v} for k, v in change.items()}
        for k in change:
            test["properties"][k] = {"$ref": f"#/{d[2]}/{k}"}
        saved = deepcopy(test)
        try:
            patch(test, strict=True)
        except ValueError:
            actual = False
        else:
            actual = True
        assert test == saved
        verify("設定", change, actual, ok)
    for field, rule, ok in [
        ("mode_status", {"pattern": "^UNRESOLVED$"}, False),
        ("mode_status", {"enum": ["CONFIRMED", "誤記"]}, True),
        ("mode", {"not": {"enum": ["MIXED", "FIRM", "VOLATILE", "UNKNOWN"]}}, False),
        ("mode_policy_id", {"enum": ["　", 0]}, True),
        ("mode_policy_id", {"anyOf": [{"const": ""}, {"const": "　"}]}, False)
    ]:
        test = deepcopy(doc)
        test["properties"][field] = rule
        try:
            patch(test, strict=True)
        except ValueError:
            actual = False
        else:
            actual = True
        verify("設定", rule, actual, ok)
print("正式判定・状態・識別子", dict(stats), "合計", sum(stats.values()), "不一致", sum(errors.values()), dict(errors))
assert not errors and sum(stats.values()) == 336
