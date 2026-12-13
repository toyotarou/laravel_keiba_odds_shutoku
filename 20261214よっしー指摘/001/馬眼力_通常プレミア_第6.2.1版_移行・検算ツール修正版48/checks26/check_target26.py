"""python3 -B checks26/check_target26.py 展開先
共通の目標頭数と2ndの条件に繰り返した目標頭数を照合する。
"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import V62, VERSION_KEYS, normal_condition, patch
from test_migration11 import source, answer
from test_ref import DIALECT_CASES

counts = Counter()


def fields(**kw):
    return {"properties": kw}


def check(dialect, enabled, kind):
    uri, engine, defs = dialect
    doc = source(dialect, False, "base")
    guard = fields(ai_role={"const": "2nd"}, selection_enabled={"const": enabled},
                   target_count={"type": "integer", "minimum": 4, "maximum": 7})
    rule = {"type": "integer", "minimum": 4, "maximum": 7}
    if kind == "ref":
        doc[defs] = {"target": rule}
        rule = {"$ref": f"#/{defs}/target"}
    if kind == "range":
        rule = {"type": "integer", "minimum": 1, "maximum": 7}
    if kind == "nullable":
        rule = {"type": ["integer", "null"], "minimum": 4, "maximum": 7}
    doc["properties"]["target_count"] = rule
    limited = kind == "range" or (not enabled and kind == "nullable")
    for case in (("issues",) if limited else ("issues", "cap")):
        effect = fields(validation_issues={"minItems": 1, "maxItems": 2})
        if case == "cap":
            effect = {"maxProperties": 22}
        doc["allOf"] = [{"if": guard, "then": effect}]
        engine.check_schema(doc)
        saved = deepcopy(doc)
        old = answer(False, 16, "2nd", "full" if enabled else "stop")
        old.update(zip(VERSION_KEYS, V62))
        del old["validation_issues"]
        engine(doc).validate(old)
        counts["old"] += 1
        try:
            out = patch(doc)
        except ValueError as exc:
            assert case == "cap" and "2nd" in str(exc) and "maxProperties" in str(exc)
            counts["blocked"] += 1
            continue
        finally:
            assert doc == saved
        if case == "cap":
            counts["missed_cap"] += 1
            continue
        engine.check_schema(out)
        validator = engine(out)
        for role in ("1st", "2nd"):
            item = answer(False, 18, role, "full" if enabled else "stop")
            active = role == "2nd"
            for size in (0, 1, 2, 3):
                data = dict(item, validation_issues=[{"code": str(i)} for i in range(size)])
                expected = not active or (size <= 2 and (size > 0 or not limited))
                if validator.is_valid(data) != expected:
                    counts["bad_answer"] += 1
                else:
                    counts["accepted" if expected else "rejected"] += 1
        # 無条件に指定されていない最小頭数は仮定しない。
        if limited:
            assert normal_condition(guard, doc, uri, enabled=enabled, role="2nd") is None
            counts["partial"] += 1


for args in product(DIALECT_CASES, (True, False), ("base", "ref", "nullable", "range")):
    check(*args)
print("目標頭数の範囲・停止時のnull・1〜3頭が許される条件", dict(counts))
assert counts == dict(old=39, blocked=15, accepted=159, rejected=33, partial=9)
