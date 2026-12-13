"""全欄版で必須条件を再掲した場合と、個別の条件が残る場合の参考馬を検査する。"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "schema"))
from patch_ref import IDS, ROW_FIELDS, R24, V62, VERSION_KEYS, patch, check_schema_input
from test_migration11 import answer, source
from test_ref import DIALECT_CASES

counts, errors = Counter(), Counter()
score_names = ["H1", "H2", "H3", "H4", "H5", "V2", "V5"]
families = ["ability", "market", "gap", "win_place", "similar_value"]
common = {
    "合計": {"total_score": {"type": ["null", "integer"], "minimum": 0, "maximum": 86}},
    "合計分岐": {"total_score": {"anyOf": [{"type": "null"}, {"type": "integer", "minimum": 0, "maximum": 86}]}},
    "状態": {"score_status": {"oneOf": [{"const": "partial"}, {"const": "complete"}]}},
    "採点": {"scores": {"type": "object", "minProperties": 7, "maxProperties": 7,
                         "propertyNames": {"enum": score_names}}},
    "採点根拠": {"score_evidence": {"required": score_names[::-1]}},
    "5系統": {"family_review": {"required": families, "minProperties": 5, "maxProperties": 5}},
    "反証": {"counterevidence": {"type": "array", "maxItems": 1}},
    "説明": {k: {"type": "string", "minLength": 1} for k in ("rank_reason", "evidence_rank_reason", "explanation")},
}
# 行ごとの値に依存する制限。監査対象であれば参考馬でも例外を作らない。
special = {
    "完了限定": {"total_score": {"type": "integer"}},
    "欠測限定": {"total_score": {"type": "null"}},
    "説明2文字": {"explanation": {"minLength": 2}},
    "反証なし": {"counterevidence": {"maxItems": 0}},
    "馬番限定": {"horse_no": {"const": 17}, "scores": {"required": score_names}},
}


def make_validator(d, rec, ver, rule):
    doc = source(d, rec, "base")
    p = doc["properties"]
    p.update((name, {"const": value}) for name, value in zip(VERSION_KEYS, ver))
    if rec:
        p.update(rank_sources={}, ai_role={}, race_id={}, snapshot_hash={})
        doc["required"] = list(p)
    row = p["horses"]["items"]
    for name in ROW_FIELDS:
        row["properties"].setdefault(name, {})
    doc[d[2]] = {"branch 1": {"properties": rule}}
    row["allOf"].append({"if": {"$ref": f"#/{d[2]}/branch%201"},
                         "then": {"properties": {IDS: {"minItems": 1}}}})
    before = deepcopy(doc)
    out = patch(doc, rec, strict=True)
    assert before == doc and out[d[2]] == doc[d[2]]
    counts["原本と共有条件維持"] += 1
    # 移行した馬行の判定を分離し、全体の配分や順位表に影響させずに検査する。
    return d[1](out).evolve(schema=out["properties"]["horses"]["items"])


def make_row(rec, number, partial):
    h = answer(rec, 18, "2nd", "full")["horses"][number - 1]
    h.update(horse_no=number, rank_reason="根拠", evidence_rank_reason="根拠", explanation="説明",
             family_review={name: {} for name in families}, counterevidence=[],
             score_evidence={k: {"source_refs": [k], "reason": "根拠"} for k in score_names},
             score_status="complete", observed_sum=0, observed_cap=86, total_score=0)
    if partial:
        h["scores"]["V5"] = None
        h.update(score_status="partial", total_score=None, observed_cap=82)
    return h


for d, rec, ver in product(DIALECT_CASES, (False, True), (R24, V62)):
    rows = {(n, missing): make_row(rec, n, missing) for n, missing in product((1, 17, 18), (False, True))}
    for key, rule in {**common, **special}.items():
        valid = make_validator(d, rec, ver, rule)
        for (n, missing), row in rows.items():
            if key in common:
                assert d[1]({"properties": rule}).is_valid(row)
            expected = n == 1 or key in common or not d[1]({"properties": rule}).is_valid(row)
            if valid.is_valid(row) != expected:
                errors[key] += 1
            counts["通常馬" if n == 1 else "参考馬受理" if expected else "独自条件で拒否"] += 1
            wrong = {**row, IDS: [] if n == 1 else ["e"]}
            assert not valid.is_valid(wrong)
            counts["順位ID異常拒否"] += 1
print("参考馬の共通条件・個別条件", dict(counts), "不一致", sum(errors.values()), dict(errors))
assert counts["原本と共有条件維持"] == 156 and counts["順位ID異常拒否"] == 936

# 他規格用に残したキーワードで定義した名前を、有効なアンカーとして扱わない。
anchors = Counter()
for (uri, validator, defs), state in product(DIALECT_CASES, ("有効", "非対応のみ", "併記", "重複")):
    named = {"type": "integer", **({"$id": "#number"} if defs == "definitions" else {"$anchor": "number"})}
    doc = {"$schema": uri, defs: {}, "properties": {"horse_no": {"$ref": "#number"}}}
    if state != "非対応のみ":
        doc[defs]["number"] = named
    if state in ("非対応のみ", "併記"):
        inactive = {"allOf": [deepcopy(named)]}
        if "2020-12" in uri:
            doc["additionalItems"] = inactive
        else:
            doc["prefixItems"] = [inactive]
            doc[defs]["note"] = {"$anchor" if defs == "definitions" else "$dynamicAnchor": "number"}
    if state == "重複":
        doc[defs]["duplicate"] = deepcopy(named)
    expected = state in ("有効", "併記")
    if expected:
        assert validator(doc).is_valid({"horse_no": 1})
        assert not validator(doc).is_valid({"horse_no": "1"})
    try:
        check_schema_input(doc)
    except ValueError as exc:
        assert "number" in str(exc)
        ok = False
    else:
        ok = True
    if ok != expected:
        errors[state] += 1
    else:
        anchors[state] += 1
print("規格別のアンカー", dict(anchors), "全体の不一致", sum(errors.values()), dict(errors))
assert not errors and sum(anchors.values()) == 12
