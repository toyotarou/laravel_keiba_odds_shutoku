"""python3 -B checks25/check_choices25.py 展開先
同じ欄の値を複数の条件から参照する。3値全部、部分集合、選択肢が重なる oneOf を区別する。
"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from test_ref import DIALECT_CASES
from test_migration11 import source, answer
from patch_ref import patch, V62, VERSION_KEYS, normal_condition

STATUS = ("CONFIRMED", "PROVISIONAL", "UNRESOLVED")


def options(method, values):
    if method == "enum":
        return {"enum": list(values)}
    return {method: [{"const": v} for v in values]}


def guard(method, case):
    role = {"properties": {"ai_role": {"const": "2nd"}}}
    grouped = method.startswith("outer_")
    method = method.removeprefix("outer_")
    statuses = STATUS[:2] if case == "partial" else STATUS
    clauses = options(method, statuses[::-1])
    if case == "overlap":
        # PROVISIONAL と CONFIRMED は2枝が成立するので oneOf が不成立となる。
        clauses[method].append({"enum": list(STATUS[:2])})
    if grouped:
        role[method] = [{"properties": {"mode_status": item}} for item in clauses[method]]
    else:
        role["properties"]["mode_status"] = clauses
    return role


def test(dialect, style, method, case, counts):
    uri, engine, _ = dialect
    old = source(dialect, False, "base")
    old["properties"]["mode_status"] = {"type": "string", **options(style, STATUS)}
    effect = {"cap": {"maxProperties": 22}, "version": {"properties": {"prompt_version": {"maxLength": 57}}}}
    fallback = {"properties": {"validation_issues": {"minItems": 1, "maxItems": 2}}}
    condition = guard(method, case)
    old["allOf"] = [{"if": condition, "then": effect.get(case, fallback)}]
    engine.check_schema(old)
    before = engine(old)
    limited = case in ("partial", "overlap")
    for role, state in product(("1st", "2nd"), ("full", "stop")):
        data = answer(False, 16, role, state)
        data.update(zip(VERSION_KEYS, V62))
        del data["validation_issues"]
        before.validate(data)
        allowed = {engine(condition).is_valid(dict(data, mode_status=v)) for v in STATUS}
        expected = next(iter(allowed)) if len(allowed) == 1 else None
        assert normal_condition(condition, old, uri, enabled=state=="full", role=role) is expected
        counts["old"] += 1
    saved = deepcopy(old)
    try:
        new = patch(old)
    except ValueError as exc:
        assert case == "cap" and "maxProperties" in str(exc) and "2nd" in str(exc), exc
        counts["blocked"] += 1
        return
    finally:
        assert old == saved
    assert case != "cap"
    engine.check_schema(new)
    after = engine(new)
    for role, state in product(("1st", "2nd"), ("full", "stop")):
        pkt = answer(False, 18, role, state)
        for status in STATUS:
            pkt["mode_status"] = status
            active = engine(condition).is_valid(pkt)
            reject = limited and active
            err = next(after.iter_errors(pkt), None)
            assert (err is not None) == reject, (style, method, case, status, role, state, err)
            if reject:
                assert err.validator == "minItems" and err.json_path == "$.validation_issues"
                after.validate(dict(pkt, validation_issues=[{}]))
            counts["limited" if reject else "ok"] += 1


totals = Counter()
for d, style, method in product(DIALECT_CASES, ("enum", "oneOf", "anyOf"),
                               ("enum", "oneOf", "anyOf", "outer_oneOf", "outer_anyOf")):
    for case in ("cap", "version", "issues", "partial", "overlap"):
        if case == "overlap" and not method.endswith("oneOf"):
            continue
        test(d, style, method, case, totals)
print("共通列挙と条件の5表現、重なる選択肢と部分集合", dict(totals))
assert totals == dict(old=792, blocked=45, ok=1620, limited=216)
