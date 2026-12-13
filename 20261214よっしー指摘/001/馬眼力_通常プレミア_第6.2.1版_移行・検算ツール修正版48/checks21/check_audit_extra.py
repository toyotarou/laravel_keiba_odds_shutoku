"""複合監査の省略・明示値、所属馬のID下限、条件を満たさない監査中の馬も照合する。"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "schema"))
from test_migration11 import source, answer
from test_ref import DIALECT_CASES
from patch_ref import IDS, patch


def schema(d, recovery, case):
    uri, engine, defs = d
    doc = source(d, recovery, "base")
    row = doc["properties"]["horses"]["items"]
    row["properties"]["audit"] = {"type": "boolean"}
    if case == "mandatory":
        row["required"].append("audit")
    enabled = {"required": ["audit"]}
    if case != "presence":
        enabled["properties"] = {"audit": {"type": "boolean", "enum": [True]}}
    # Tier B は監査中も else に入る。ここに一律で参考馬の例外を付けてはいけない。
    tier_a = {"properties": {"tier": {"const": "A"}}}
    eligible = {"properties": {"eligibility": {"const": "ELIGIBLE"}}}
    ordinary = {"if": eligible, "then": {"properties": {IDS: {"minItems": 1}}}}
    condition = {"allOf": [enabled, tier_a]}
    if case == "shared":
        doc[defs] = {"active": condition, "ordinary": ordinary}
        condition = {"$ref": f"#/{defs}/active"}
        ordinary = {"$ref": f"#/{defs}/ordinary"}
    row["allOf"].append({"if": condition, "then": {"properties": {IDS: {"minItems": 2}}},
                         "else": ordinary})
    engine.check_schema(doc)
    before = deepcopy(doc)
    new = patch(doc, recovery)
    assert doc == before and new.get(defs) == before.get(defs)
    engine.check_schema(new)
    return engine(new)


def exercise(d, recovery, case, counts):
    check = schema(d, recovery, case)

    def verify(packet, expect, label):
        err = next(check.iter_errors(packet), None)
        assert (err is None) == expect, (case, d[0], recovery, label, err and err.message)
        counts["ok" if expect else "rejected"] += 1

    for role, state in product(("1st", "2nd"), ("full",) if recovery else ("full", "stop")):
        item = answer(recovery, 17, role, state)
        if case == "mandatory":
            for h in item["horses"]:
                h["audit"] = False
        ref = item["horses"][-1]
        assert ref["band"] == "REF" and not ref[IDS]
        for flag in (None, False, True, 0, 1):
            if flag is None:
                ref.pop("audit", None)
                expect = case != "mandatory"
            else:
                ref["audit"] = flag
                expect = flag is False and case != "presence"
            verify(item, expect, (role, state, "REF", flag))
        if case == "presence":
            ref.pop("audit")
        else:
            ref["audit"] = False
        for b in ("A", "B", "D"):
            packet = deepcopy(item)
            h = next(h for h in packet["horses"] if h["band"] == b)
            h[IDS] = []
            verify(packet, False, (role, state, b, "no IDs"))
            h[IDS] = ["e"]
            h["audit"] = True
            verify(packet, h["tier"] != "A", (role, state, b, "one ID"))
            if h["tier"] == "A":
                h[IDS].append("f")
                verify(packet, True, (role, state, b, "two IDs"))


total = Counter()
for case in ("split", "shared", "mandatory", "presence"):
    group = Counter()
    for dialect, recovery in product(DIALECT_CASES, (False, True)):
        exercise(dialect, recovery, case, group)
    print(case, dict(group), flush=True)
    total.update(group)
print("複合監査と順位用IDの照合", dict(total))
assert total == dict(ok=324, rejected=576)
