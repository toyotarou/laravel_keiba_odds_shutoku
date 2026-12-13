"""修正版19で再発させない既存条件。python3 -B checks/check_compat19.py ."""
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
from patch_ref import patch, IDS, VERSION_KEYS, V62

counts = Counter()
for d in DIALECT_CASES:
    uri, engine, defs = d
    for rec, limit in product((False, True), ({"maxItems": 0}, {"const": []},
                                             {"type": "array", "items": False})):
        doc = source(d, rec, "base")
        row = doc["properties"]["horses"]["items"]
        doc[defs] = {"empty": limit}
        unranked = {IDS: {"$ref": f"#/{defs}/empty"}, "rank_basis": {"const": "NOT_RANKED"}}
        row["allOf"][0]["else"] = {"properties": deepcopy(unranked)}
        engine.check_schema(doc)
        old = answer(rec, 16, "1st", "full")
        old.update(zip(VERSION_KEYS, V62))
        if not rec:
            del old["validation_issues"]
        engine(doc).validate(old)
        out = patch(doc, rec)
        engine.check_schema(out)
        assert out[defs] == doc[defs] and out["properties"]["horses"]["items"]["allOf"][0]["else"]["properties"] == unranked
        for tier, status in (("C", "NO_EVIDENCE"), ("UNVERIFIED", "UNVERIFIED")):
            packet = answer(rec, 17, "1st", "full")
            ref = packet["horses"][-1]
            ref.update(tier=tier, eligibility=status, evidence=[])
            engine(out).validate(packet)
            counts["非適格の参考馬"] += 1
            ref[IDS] = ["e"]
            assert not engine(out).is_valid(packet)
            counts["順位ID混入を拒否"] += 1

    for rule in ({"description": "診断欄"}, {"allOf": [{}]}, {"type": "array", "minItems": 0}):
        doc = source(d, False, "base")
        when = {"properties": {"selection_enabled": {"const": True}, "validation_issues": rule}}
        then = {"properties": {"horses": {"items": {"properties": {IDS: {"minItems": 1}}}}}}
        doc["allOf"] = [{"if": when, "then": then}]
        engine.check_schema(doc)
        old = answer(False, 16, "1st", "full")
        old.update(zip(VERSION_KEYS, V62))
        del old["validation_issues"]
        engine(doc).validate(old)
        out = patch(doc)
        engine.check_schema(out)
        for role, state in product(("1st", "2nd"), ("full", "stop")):
            packet = answer(False, 18, role, state)
            engine(out).validate(packet)
            counts["選出可否と併記"] += 1
            packet["horses"][0][IDS] = []
            assert not engine(out).is_valid(packet)
            counts["順位ID欠落を拒否"] += 1

assert all(count == 36 for count in counts.values()) and len(counts) == 4
print(dict(counts))
