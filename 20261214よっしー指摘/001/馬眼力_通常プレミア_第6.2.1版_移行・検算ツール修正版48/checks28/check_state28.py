"""python3 -B checks28/check_state28.py 展開先
公開候補と不足の上限、候補の馬番、診断上限、ハッシュに関する分岐を移行前後で照合する。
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
failures = Counter()


def props(**values):
    return {"properties": values}


def tests(role, narrow):
    cap = 5 if role == "2nd" else 7
    yield "候補上限", props(public_candidates={"maxItems": cap - int(narrow)})
    yield "不足上限", props(shortfalls={"not": {"minItems": 3 if narrow else 4}})
    yield "重複", props(public_candidates={"uniqueItems": True, **(
        {"not": {"contains": {"const": 1}}} if narrow else {})})
    yield "馬番", props(public_candidates={
        "items": {"type": "integer", "minimum": 2 if narrow else 1, "maximum": 18}})
    yield "馬番の分岐", props(public_candidates={"items": {
        "oneOf": [{"maximum": 7 if narrow else 8}, {"minimum": 9}]}})
    yield "診断上限", props(validation_issues={"maxItems": 1 if narrow else 2})
    yield "ハッシュ長", props(snapshot_hash={"minLength": 64, "maxLength": 64,
                                           **({"pattern": "^0"} if narrow else {})})
    yield "ハッシュ形式", props(snapshot_hash={"pattern": "^0" if narrow else "^[a-f0-9]{64}$"})


def check(dialect, role, case, label, test):
    uri, engine, defs = dialect
    doc = source(dialect, False, "base")
    # 参照先の診断上限は旧版から不変。診断は0件で省略可の旧版を用いる。
    doc[defs] = {"limit": {"type": "array", "maxItems": 2}, "test": test}
    doc["properties"]["validation_issues"]["allOf"] = [{"$ref": f"#/{defs}/limit"}]
    guard = {"allOf": [props(ai_role={"const": role}, selection_enabled={"const": True}),
                       {"$ref": f"#/{defs}/test"}]}
    narrow = case == "partial"
    expected = None if narrow else True
    if normal_condition(guard, doc, uri, enabled=True, role=role) is expected:
        counts["conditions"] += 1
    else:
        failures["条件判定"] += 1
    effect = {"cap": {"maxProperties": 22}, "version": props(prompt_version={"maxLength": 57}),
              "issues": props(validation_issues={"minItems": 1, "maxItems": 2}),
              "partial": props(validation_issues={"minItems": 1, "maxItems": 2})}[case]
    doc["allOf"] = [{"if": guard, "then": effect} if role == "2nd"
                    else {"if": {"not": guard}, "else": effect}]
    engine.check_schema(doc)
    before = engine(doc)
    for state in ("full", "empty", "stop"):
        old = answer(False, 16, role, state)
        old.update(zip(VERSION_KEYS, V62))
        del old["validation_issues"]
        before.validate(old)
        counts["old"] += 1
    saved = deepcopy(doc)
    try:
        new = patch(doc)
    except ValueError as exc:
        if case != "cap":
            failures["正常設定の移行停止"] += 1
            return
        if "maxProperties" not in str(exc) or role not in str(exc):
            failures["停止理由の不一致"] += 1
            return
        counts["blocked"] += 1
        return
    finally:
        assert saved == doc
    if case == "cap":
        failures["上限22の見逃し"] += 1
        return
    engine.check_schema(new)
    assert new[defs] == saved[defs]
    validator = engine(new)
    individual = engine(test)
    for state in ("full", "empty", "stop"):
        packet = answer(False, 18, role, state)
        if state == "empty":
            packet["snapshot_hash"] = "f" * 64
        for n in ((0,) if case == "version" else (0, 1, 2, 3)):
            item = dict(packet, validation_issues=[{"code": str(i)} for i in range(n)])
            limited = narrow and state != "stop" and individual.is_valid(item)
            allowed = not (limited and n == 0) and n <= 2
            err = next(validator.iter_errors(item), None)
            if allowed:
                if err:
                    failures[err.validator] += 1
                else:
                    counts["accepted"] += 1
            else:
                assert err and err.json_path == "$.validation_issues", (uri, role, label, state, n)
                assert err.validator == ("minItems" if n == 0 else "maxItems")
                counts["kept_min" if n == 0 else "kept_max"] += 1


for dialect, role, case in product(DIALECT_CASES, ("1st", "2nd"), ("cap", "version", "issues", "partial")):
    for name, rule in tests(role, case == "partial"):
        check(dialect, role, case, name, rule)
print("候補・不足・診断・ハッシュの条件", dict(counts), "不一致", dict(failures))
assert not failures
assert counts["blocked"] == 48 and counts["conditions"] == 192
assert counts["old"] == 576 and counts["kept_min"] and counts["kept_max"] == 288
assert counts["accepted"] + counts["kept_min"] + counts["kept_max"] == 1296
