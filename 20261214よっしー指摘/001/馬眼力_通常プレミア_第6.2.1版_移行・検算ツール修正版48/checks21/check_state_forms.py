"""空配列の同値表現と、片側だけ件数に依存する分岐の移行を比較する。"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "schema"))
from patch_ref import patch
from test_migration11 import source, answer
from test_ref import DIALECT_CASES


def fields(**values):
    return {"properties": values}


def guards(a, b):
    return ({"allOf": [a, b]}, {"allOf": [b, a]},
            {"not": {"anyOf": [{"not": a}, {"not": b}]}})


def validator(d, rule):
    old = source(d, False, "base")
    old["allOf"] = [rule]
    before = deepcopy(old)
    engine = d[1]
    engine.check_schema(old)
    new = patch(old)
    assert old == before
    engine.check_schema(new)
    return engine(new)


def check(d, counts):
    off = fields(selection_enabled={"const": False})
    limit = fields(prompt_version={"maxLength": 57})
    rules = ({"type": "array", "uniqueItems": True}, {"enum": [[]]},
             {"items": False}, {"maxItems": 0}, {"not": {"minItems": 1}})
    for name, test in product(("public_candidates", "shortfalls"), rules):
        for guard in guards(off, fields(**{name: test})):
            v = validator(d, {"if": guard, "then": limit})
            for state in ("stop", "full"):
                v.validate(answer(False, 18, "1st", state))
                counts["valid"] += 1

    # 同じ枝が停止時に必ず成立し、選出時は候補数・不足件数で変わる。
    # 選出時にこの枝へ到達したときだけ必要な診断1件以上の指定を維持する。
    first = fields(public_candidates={"maxItems": 0})
    second = {"anyOf": [off, fields(shortfalls={"minItems": 1})]}
    old = fields(prompt_version={"maxLength": 57},
                 validation_issues={"minItems": 1, "maxItems": 2,
                                    "items": {"type": "object", "required": ["code"]}})
    for condition, side, role in product((first, second), ("then", "else"), ("1st", "2nd")):
        pred = condition if side == "then" else {"not": condition}
        v = validator(d, {"if": pred, side: old})
        for state in ("full", "empty", "stop"):
            a = answer(False, 18, role, state)
            assert a["validation_issues"] == []
            assert v.is_valid(a) == (state != "empty"), (d[0], condition, side, role, state)
            counts["conditional_rejected" if state == "empty" else "conditional_ok"] += 1
            if state == "full":
                continue
            for issues, ok in (([{"code": "OK"}], True), ([{"code": "OK"}]*2, True),
                               ([{"code": "OK"}]*3, False), ([{}], False)):
                assert v.is_valid(dict(a, validation_issues=issues)) == ok
                counts["conditional_ok" if ok else "conditional_rejected"] += 1


total = Counter()
for dialect in DIALECT_CASES:
    check(dialect, total)
print("停止時の配列・条件の順序・反転・診断内容の照合", dict(total))
assert total == dict(valid=180, conditional_ok=144, conditional_rejected=120)
