"""空配列の専用条件、状態別の入れ子、型と実値の区別を検査する。"""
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
from patch_ref import patch, normal_condition

X = "validation_issues"
flag = {"properties": {"selection_enabled": {"const": False}}}
legacy = {"properties": {"prompt_version": {"maxLength": 57}}}
counts = Counter()
for d in DIALECT_CASES:
    uri, engine, defs = d
    for empty in ({"maxItems": 0}, {"const": []}, {"type": "array", "items": False}):
        old = source(d, False, "base")
        old[defs] = {"version": legacy, "empty": empty}
        link = {"$ref": f"#/{defs}/version"}
        active = {"properties": {X: {"minItems": 1}, "role_cap": {"enum": [5, 7]}}}
        stopped = {"properties": {X: {"$ref": f"#/{defs}/empty"}, "role_cap": {"const": 0}}}
        old["allOf"] = [{"if": flag, "then": {"allOf": [stopped, link]},
                         "else": {"if": flag, "then": False, "else": {"allOf": [active, link]}}}]
        saved = deepcopy(old)
        out = patch(old)
        engine.check_schema(out)
        assert saved == old and old[defs] == out[defs]
        v = engine(out)
        for role, state in product(("1st", "2nd"), ("full", "short", "stop")):
            sample = answer(False, 18, role, state)
            v.validate(sample)
            counts["valid"] += 1
            sample["role_cap"] = 4
            assert not v.is_valid(sample)
            counts["bad_cap"] += 1
        blocked = answer(False, 18, "1st", "stop")
        blocked[X] = [{"code": "ERROR"}]
        assert not v.is_valid(blocked)
        counts["nonempty_stop"] += 1

    # ID以外の値や診断内容で変わる条件は真と決めない。空配列と真偽値は型も区別する。
    for key, kind in ((X,"object"), ("shortfalls","object"), ("public_candidates","integer")):
        for rule, expect in (
            ({"items": {"type": kind}}, True),
            ({"items": {"type": "string"}}, None),
            ({"items": {"type": kind, "const": 1}}, None),
            ({"anyOf": [{"enum": [[]]}, {"minItems": 1}]}, True),
            ({"anyOf": [{"enum": [[1]]}, {"minItems": 1}]}, None),
            ({"enum": [False, 0]}, False),
            ({"const": []}, None),
        ):
            value=normal_condition({"properties": {key:rule}}, {}, uri)
            assert value is expect, (key, rule, value, expect)
            counts["array_tests"] += 1
    for rule, expect in (({"const": True},None), ({"enum": [True, False]},True),
                         ({"type":"boolean"},True), ({"enum":[1,0]},False)):
        assert normal_condition({"properties": {"selection_enabled":rule}}, {}, uri) is expect
        counts["boolean_tests"] += 1

assert counts == dict(valid=54, bad_cap=54, nonempty_stop=9, array_tests=63, boolean_tests=12)
print("選出停止時の制限と必須欄の検査", dict(counts))
