"""全欄版の参考馬、順位ID・独自の監査条件、必須欄の共通制約を3規格で検査する。"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path[:0] = [str(root), str(root/"schema")]
from patch_ref import IDS, ROW_FIELDS, V62, VERSION_KEYS, patch
from test_migration11 import source
from test_ref import DIALECT_CASES
from verify_all import trial
from yellow_621 import project

counts, errors = Counter(), Counter()


def template(d, rec):
    doc = source(d, rec, "base")
    p = doc["properties"]
    if rec:
        p.update(rank_sources={}, ai_role={}, race_id={}, snapshot_hash={})
        doc["required"] = list(p)
    for key in ROW_FIELDS:
        p["horses"]["items"]["properties"].setdefault(key, {})
    return doc


def data(rec, role, n, on):
    q = (3 if role == "1st" else 1, 3, 1)
    view = project({i:i+1 for i in range(1, n+1)})
    _, a, r = trial("試験", view, q if on else None, role, False)
    a.update(mode="MIXED" if on else "UNKNOWN", allocation_mode="MIXED" if on else None,
             mode_status="CONFIRMED" if on else "UNRESOLVED", target_count=7,
             role_cap=sum(q) if on else 0, quota=dict(A=3, B=3, D=1) if on else None,
             mode_policy_id="試験", learning_stage="COLLECT_ONLY")
    result = r if rec else a
    result["snapshot_hash"] = "a"*64
    for h in result["horses"]:
        h.update(rank_reason="試験", evidence_rank_reason="試験", explanation="試験", counterevidence=[])
        h["score_evidence"] = {k: dict(source_refs=[k], reason="試験") for k in h["scores"]}
        h["evidence"][0].update(family="ability", dependency_group="能力", source_refs=["資料"],
                                facts=[dict(source_ref="資料", value=1)], observation="観測", interpretation="試験")
        h["family_review"] = {k: dict(status="NO_SUPPORT", source_refs=["資料"], reason="試験", evidence_ids=[])
                              for k in ("ability", "market", "gap", "win_place", "similar_value")}
        h["family_review"]["ability"].update(status="SUPPORTED", evidence_ids=["e1"])
    return result


def references(d, rec, kind):
    old = template(d, rec)
    row = old["properties"]["horses"]["items"]
    limit = {"properties": {IDS: {"minItems": 1}}}
    if kind == "必須欄の判定":
        row["allOf"].append({"if": {"required": ["horse_no", "score_status"]}, "then": limit})
    elif kind == "依存":
        row["dependencies" if d[2] == "definitions" else "dependentSchemas"] = {"horse_no": limit}
    elif kind == "Tier":
        row["allOf"][0]["if"]["required"] = ["horse_no", "tier"]
    elif kind == "共通条件":
        row["required"] = list(row["properties"])
        row["allOf"].append({"if": {"properties": {
            "score_status": {"enum": ["partial", "complete"]}, "observed_cap": {"minimum": 0, "maximum": 86},
            "observed_sum": {"type": "number"}, "explanation": {"type": "string"}}}, "then": limit})
    else:
        row["allOf"].append({"if": {"properties": {"horse_no": {"const": 17}}}, "then": limit})
    original = deepcopy(old)
    engine = d[1]
    engine.check_schema(old)
    try:
        new = patch(old, rec, strict=True)
    except ValueError:
        errors[kind+"の移行停止"] += 1
        return
    assert original == old
    if kind == "必須欄の判定":
        engine.check_schema(new)
    validator = engine(new)
    for role, on in product(("1st", "2nd"), (True,) if rec else (True, False)):
        base = data(rec, role, 16, on)
        prev = deepcopy(base)
        prev.update(zip(VERSION_KEYS, V62))
        if not rec:
            del prev["validation_issues"]
        engine(old).validate(prev)
        validator.validate(base)
        base["horses"][0][IDS] = []
        assert not validator.is_valid(base)
        counts["通常馬"] += 3
        sample = data(rec, role, 17 if role == "1st" else 18, on)
        if validator.is_valid(sample) != (kind != "個別条件"):
            errors[kind+"の誤判定"] += 1
        else:
            counts["馬番限定の維持" if kind == "個別条件" else "参考馬受理"] += 1
        sample["horses"][-1][IDS] = ["e1"]
        assert not validator.is_valid(sample)
        counts["参考馬の順位ID拒否"] += 1


def layout(d, rec):
    # 左から馬番、点数、小計、理由の順に共通条件に矛盾を入れる。
    ref = {"$ref": "#/" + d[2] + "/extra"}
    for name, field, rule, good in (
            ("否定", "horse_no", {"not": {"type": "integer"}}, False),
            ("分岐", "horse_no", {"anyOf": [{"minimum": 19}, {"maximum": 0}]}, False),
            ("重複", "horse_no", {"oneOf": [{"minimum": 1}, {"type": "integer"}]}, False),
            ("正当な限定", "horse_no", {"oneOf": [{"maximum": 17}, {"const": 18}]}, True),
            ("参照", "horse_no", {"not": ref}, False),
            ("点数", "V2", {"if": {"type": "null"}, "then": False, "else": {"minimum": 11}}, False),
            ("欠測のみ", "V2", {"if": {"type": "integer"}, "then": {"minimum": 11}}, True),
            ("既知点", "observed_sum", {"minimum": 87}, False),
            ("満点", "observed_cap", {"maximum": -1}, False),
            ("合計", "total_score", {"type": "integer", "minimum": 87}, False),
            ("状態", "score_status", {"enum": ["pending"]}, False),
            ("理由長", "rank_reason", {"maxLength": 0}, False),
            ("必須位置", "horses", {"minItems": 2}, False),
            ("任意位置", "horses", {"minItems": 1}, True),
            ("根拠の必須名", "score_evidence", {"propertyNames": {"not": {"const": "V5"}}}, False)):
        old = template(d, rec)
        old[d[2]] = {"extra": {"allOf": [{"minimum": 1}, {"maximum": 18}]}}
        fields = old["properties"]["horses"]["items"]["properties"]
        if field == "V2":
            fields = fields["scores"]["properties"]
        if field == "horses":
            fields = old["properties"]
            rule["prefixItems" if "2020-12" in d[0] else "items"] = [{}, {"maxProperties": 1}]
        fields[field].setdefault("allOf", []).append(rule)
        d[1].check_schema(old)
        before = deepcopy(old)
        try:
            patch(old, rec, strict=True)
            ok = True
        except ValueError as ex:
            assert field in str(ex), (name, ex)
            ok = False
        assert before == old
        if ok != good:
            errors[name] += 1
        else:
            counts["条件維持" if good else "矛盾停止"] += 1


for dialect, recovery in product(DIALECT_CASES, (False, True)):
    for label in ("必須欄の判定", "依存", "Tier", "共通条件", "個別条件"):
        references(dialect, recovery, label)
    layout(dialect, recovery)
print("参考馬の必須欄と共通制約", dict(counts), "不一致", sum(errors.values()), dict(errors))
assert not errors
assert counts == dict(通常馬=270, 参考馬受理=72, 馬番限定の維持=18, 参考馬の順位ID拒否=90,
                      矛盾停止=72, 条件維持=18)
