"""修正版10。診断欄・順位用ID・所属に重なる旧条件を実ファイルで照合する。"""
from copy import deepcopy
from itertools import product

from patch_ref import IDS, VERSION_KEYS, V62, need
from test_ref import DIALECT_CASES, sample
from test_migration7 import packet
from test_migration10 import run_pair


def config(rec, kind):
    doc = sample(rec)
    row = doc["properties"]["horses"]["items"]
    then = row["allOf"][0]["then"]
    if not rec:
        issues = {"type": "array", "minItems": 1, "maxItems": 2,
                  "items": {"type": "object"}, "uniqueItems": True}
        doc["patternProperties"] = {"_issues$": issues}
        if kind == "double":
            doc["patternProperties"]["^validation_issues$"] = {"minItems": 1}
        if kind == "unknown":
            issues["contains"] = {"type": "object"}
    row["properties"]["other_ids"] = {"type": "array"}
    row["properties"]["other_band"] = {"type": "string"}
    row["patternProperties"] = {"band$": {"maxLength": 1}, "^rank_basis$": {"maxLength": 8}}
    if kind == "double":
        row["patternProperties"]["^band$"] = {"type": "string", "pattern": "^[ABD]$"}
    holder = row if kind == "row" else then
    rule = {"minItems": 1, "type": "array"}
    if kind == "unknown" and rec:
        rule["minItems"] = 2
    holder["patternProperties"] = {"_ids$": rule, **holder.get("patternProperties", {})}
    if kind == "nested":
        row["allOf"].append({"patternProperties": {"^band$": {"maxLength": 1}}})
    if kind == "complex":
        row["patternProperties"]["^(other_)?band$"] = {"maxLength": 1}
    return doc


def check():
    total = good = bad = stops = 0
    for dialect, rec, kind in product(DIALECT_CASES, (False, True),
                                      ("row", "then", "double", "nested", "unknown", "complex")):
        fail = kind in ("unknown", "complex")
        def inspect(validator, old):
            nonlocal good, bad
            if old:
                data = packet(rec, 16, tier="A")
                data.update(zip(VERSION_KEYS, V62))
                data.pop("validation_issues", None)
                if kind == "unknown" and rec:
                    for row in data["horses"]:
                        row[IDS] = ["e", "f"]
                validator.validate(data)
                return

            def reject(obj):
                nonlocal bad
                need(not validator.is_valid(obj), f"{kind} 制限の消失")
                bad += 1

            for size, first, tier, on in product((16, 17, 18), (False, True), ("A", "B"),
                                                 (True,) if rec else (True, False)):
                data = packet(rec, size, first, tier, on)
                validator.validate(data)
                good += 1
            data = packet(rec, 18, True, "A")
            data["horses"][0].update(other_ids=["1"], other_band="B")
            if not rec:
                data["other_issues"] = [{"x": 1}]
                data["validation_issues"] = [{"x": 1}]
            validator.validate(data)
            good += 1
            if not rec:
                for values in (None, [0], [{}]*2, [{}, {"n": 1}, {"n": 2}]):
                    reject(dict(data, validation_issues=values))
                reject(dict(data, other_issues=[]))
                reject(dict(data, **{"validation_issues\n": []}))
                missing = data.copy()
                del missing["validation_issues"]
                reject(missing)
            for index, field, value in ((0, IDS, ["e"]), (2, IDS, []), (0, "band", "REFX"),
                                        (0, "other_band", "REF"), (0, "other_ids", []),
                                        (0, "rank_basis", "SCORE"), (0, "evidence", [])):
                wrong = deepcopy(data)
                wrong["horses"][index][field] = value
                reject(wrong)

        run_pair(dialect, rec, config(rec, kind), inspect, fail, kind)
        total += 1
        stops += int(fail)
    need((total, stops, good, bad) == (36, 12, 456, 252),
         f"重複制約試験数が不一致 {total} {stops} {good} {bad}")
    print(f"診断・所属・順位IDの重複制約{total}構成。{total-stops}構成で正常{good}件を受理、"
          f"不正{bad}件を拒否。独自制約{stops}構成で出力前停止。")


if __name__ == "__main__":
    check()
