"""7項目と5系統の全馬共通条件・個別条件、規格外の配列キーワードと参照を検算。"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path[:0] = [str(root / "schema"), str(root)]
from patch_ref import IDS, ROW_FIELDS, R24, V62, VERSION_KEYS, patch, check_schema_input
from test_migration11 import source
from test_ref import DIALECT_CASES
from verify_all import trial
from yellow_621 import project, summary

counts, errors = Counter(), Counter()
caps = dict(H1=26, H2=17, H3=12, H4=11, H5=6, V2=10, V5=4)
families = ("ability", "market", "gap", "win_place", "similar_value")


def packet(rec, role, n, partial):
    view = project({i: i+1 for i in range(1, n+1)})
    quota = (3 if role == "1st" else 1, 3, 1)
    _, a, b = trial("試験", view, quota, role, False)
    a.update(mode="MIXED", allocation_mode="MIXED", mode_status="CONFIRMED", target_count=7,
             role_cap=sum(quota), quota=dict(A=3, B=3, D=1), mode_policy_id="試験", learning_stage="COLLECT_ONLY")
    doc = b if rec else a
    doc["snapshot_hash"] = "f" * 64
    for h in doc["horses"]:
        h.update(rank_reason="試験", evidence_rank_reason="試験", explanation="試験", counterevidence=[])
        if h["band"] == "REF":
            h["scores"].update(caps)
            if partial:
                h["scores"]["V5"] = None
            h.update(summary(h["scores"]))
        h["score_evidence"] = {k: dict(source_refs=[k], reason="試験") for k in caps}
        h["evidence"][0].update(family="ability", dependency_group="能力", source_refs=["資料"],
                                facts=[dict(source_ref="資料", value=1)], observation="観測", interpretation="試験")
        h["family_review"] = {k: dict(status="NO_SUPPORT", source_refs=[k], reason="試験", evidence_ids=[])
                              for k in families}
        h["family_review"]["ability"].update(status="SUPPORTED", evidence_ids=["e1"], source_refs=["資料"])
    return doc


def schema(d, rec, version, label):
    doc = source(d, rec, "base")
    p = doc["properties"]
    p.update((k, {"const": v}) for k, v in zip(VERSION_KEYS, version))
    if rec:
        p.update(rank_sources={}, ai_role={}, race_id={}, snapshot_hash={})
        doc["required"] = list(p)
    row = p["horses"]["items"]
    for key in ROW_FIELDS:
        row["properties"].setdefault(key, {})
    doc[d[2]] = {"limit " + k: {"type": ["integer", "null"], "minimum": 0, "maximum": v}
                 for k, v in caps.items()}
    tests = {k: {"$ref": f"#/{d[2]}/limit%20{k}"} for k in caps}
    shared = {"type": "object", "properties": tests, "additionalProperties": False}
    item = {"required": ["source_refs", "reason"], "type": "object",
            "properties": {"reason": {"type": "string", "minLength": 1}, "source_refs": {"type": "array"}},
            "additionalProperties": False}
    conditions = {
        "採点の全範囲": {"scores": shared},
        "採点の正規表現": {"scores": {"patternProperties": {
            "^H": {"minimum": 0, "maximum": 26}, "^V": {"oneOf": [
                {"type": "integer", "minimum": 0, "maximum": 10}, {"type": "null"}]}},
            "additionalProperties": False}},
        "採点根拠": {"score_evidence": {"properties": dict.fromkeys(caps, item), "additionalProperties": False}},
        "5系統": {"family_review": {"properties": dict.fromkeys(families, {"type": "object"}),
                                    "additionalProperties": False}},
        "既知点限定": {"scores": {"properties": {"V5": {"type": "integer"}}}},
        "欠測限定": {"scores": {"properties": {"V5": {"type": "null"}}}},
        "上限未満限定": {"scores": {"patternProperties": {"^V5$": {"maximum": 3}}}},
        "理由の独自制限": {"score_evidence": {"properties": {"H1": {
            "properties": {"reason": {"minLength": 2}}}}}},
        "系統の独自制限": {"family_review": {"properties": {"ability": {
            "properties": {"status": {"const": "SUPPORTED"}}}}}},
        "馬番限定": {"horse_no": {"const": 17}, "scores": shared},
    }
    clause = {"properties": {"eligibility": {"const": "ELIGIBLE"}, **conditions[label]}}
    row["allOf"].append({"if": clause, "then": {"properties": {IDS: {"minItems": 1}}}})
    before = deepcopy(doc)
    out = patch(doc, rec, strict=True)
    assert before == doc and out[d[2]] == doc[d[2]]
    return d[1](out), d[1](doc).evolve(schema=clause)


common = ("採点の全範囲", "採点の正規表現", "採点根拠", "5系統")
custom = ("既知点限定", "欠測限定", "上限未満限定", "理由の独自制限", "系統の独自制限", "馬番限定")
for d, rec, ver in product(DIALECT_CASES, (False, True), (R24, V62)):
    items = [packet(rec, role, n, partial) for role, n, partial in
             product(("1st", "2nd"), (17, 18), (False, True))]
    for label in common + custom:
        valid, clause = schema(d, rec, ver, label)
        row = valid.evolve(schema=valid.schema["properties"]["horses"]["items"])
        for index, item in enumerate(items):
            ref = next(h for h in item["horses"] if h["horse_no"] == len(item["horses"]))
            other = item["horses"][0]
            expected = label in common or not clause.is_valid(ref)
            if label in common:
                assert clause.is_valid(ref)
            if row.is_valid(ref) != expected:
                errors[label] += 1
            counts["参考馬受理" if expected else "個別制限で拒否"] += 1
            assert row.is_valid(other) and not row.is_valid(dict(other, **{IDS: []}))
            assert not row.is_valid(dict(ref, **{IDS: ["e1"]}))
            counts["通常馬と順位ID"] += 3
            if index in (0, 7):
                # 17頭と18頭の全回答で、参考馬の欠測がほかの帯に及ばないことも調べる。
                if valid.is_valid(item) != (label in common or not any(
                        clause.is_valid(h) for h in item["horses"] if h["band"] == "REF")):
                    errors["全回答"] += 1
                counts["全回答"] += 1

for uri, engine, defs in DIALECT_CASES:
    for label in ("未使用のID", "未使用の参照", "未使用の型", "有効なID重複", "有効な参照切れ", "有効な型異常"):
        ident = {"$id": "horse.json", "type": "integer"}
        doc = {"$schema": uri, "$id": "https://example.invalid/root.json", defs: {"horse": ident},
               "properties": {"horse_no": {"$ref": "horse.json"}}}
        expected = label.startswith("未使用")
        child = ({"$id": "horse.json", "type": "string"} if "ID" in label else
                 {"$ref": "#missing"} if "参照" in label else {"type": "invalid"})
        if expected:
            if "2020-12" in uri:
                doc["additionalItems"] = {"allOf": [child]}
            else:
                doc["prefixItems"] = [{"allOf": [child]}]
            engine.check_schema(doc)
            assert engine(doc).is_valid({"horse_no": 1}) and not engine(doc).is_valid({"horse_no": "1"})
        else:
            doc[defs]["other"] = child
        try:
            check_schema_input(doc)
        except ValueError:
            ok = False
        else:
            ok = True
        if ok != expected:
            errors[label] += 1
        counts["規格別の参照と型"] += 1

print("参考馬と規格別の参照", dict(counts), "合計", sum(counts.values()), "不一致", sum(errors.values()), dict(errors))
assert not errors and sum(counts.values()) == 4098
