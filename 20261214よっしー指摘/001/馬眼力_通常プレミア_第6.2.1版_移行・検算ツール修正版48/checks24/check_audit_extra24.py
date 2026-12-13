"""python3 -B check_audit_extra24.py 展開先
監査無効時の参考馬の例外を、同じ Tier・同じ根拠件数だけに限定できるかを照合する。
"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import IDS, V62, VERSION_KEYS, patch
from test_ref import DIALECT_CASES
from test_migration11 import source, answer


def require(**fields):
    return {"required": list(fields), "properties": fields}


def old_schema(d, recovery, inverted, mode):
    doc = source(d, recovery, "base")
    defs = d[2]
    doc[defs] = {"limit": {"allOf": [{"minItems": 2}, {"uniqueItems": True}]}}
    row = doc["properties"]["horses"]["items"]
    row["properties"]["audit"] = {"type": "boolean"}
    disabled = require(audit={"const": False})
    # 監査有効時は Tier B で根拠がちょうど2件か4件の場合だけ制限する。
    matches = require(audit={"const": True}, tier={"const": "B"}, evidence={
        "anyOf": [{"minItems": n, "maxItems": n} for n in (2, 4)]})
    # 通常条件も課すが、強い制限のない場合は false 固有の規定として残す。
    normal = {"if": require(eligibility={"const": "ELIGIBLE"}),
              "then": require(**{IDS: {"minItems": 1}})}
    if mode == "properties":
        strict = {"properties": {IDS: {"minItems": 2}}}
    else:
        pattern = "^" + IDS + ("$" if mode == "shared" else "_other$")
        strict = {"properties": {IDS: {"minItems": 0}},
                  "patternProperties": {"_ids$": {"type": "array"},
                                        pattern: {"$ref": f"#/{defs}/limit"}}}
    otherwise = {"if": matches, "then": strict}
    clause = ({"if": {"not": disabled}, "then": otherwise, "else":normal}
              if inverted else {"if": disabled, "then":normal, "else":otherwise})
    row["allOf"].append(clause)
    return doc


def exercise(d, recovery, inverted, mode, counts):
    uri, engine, defs = d
    doc = old_schema(d, recovery, inverted, mode)
    engine.check_schema(doc)
    old = engine(doc)
    initial = deepcopy(doc)
    new = patch(doc, recovery)
    assert doc == initial and doc[defs] == new[defs]
    engine.check_schema(new)
    check = engine(new)
    for role, state in product(("1st", "2nd"), ("full",) if recovery else ("full", "stop")):
        previous = answer(recovery, 16, role, state)
        previous.update(zip(VERSION_KEYS, V62))
        if not recovery:
            del previous["validation_issues"]
        old.validate(previous)
        counts["before"] += 1
        data = answer(recovery, 17, role, state)
        ref = data["horses"][-1]
        assert ref["band"] == "REF" and ref[IDS] == []
        for tier, n in (("A", 2), ("A", 4), ("B", 1), ("B", 2), ("B", 3), ("B", 4), ("B", 5)):
            ref["tier"] = tier
            ref["evidence"] = [{"evidence_id": str(i)} for i in range(n)]
            restricted = mode != "unrelated" and tier == "B" and n in (2, 4)
            for flag in (None, False, True):
                if flag is None:
                    ref.pop("audit", None)
                else:
                    ref["audit"] = flag
                # 監査省略は制約なし。false だけの条件は維持。true にも条件がある組だけ
                # 通常側の古い下限1を移行し、true 側の厳格な下限2は維持する。
                expected = flag is None or (restricted if flag is False else not restricted)
                err = next(check.iter_errors(data), None)
                assert (err is None) == expected, (uri, recovery, inverted, mode, role, state,
                                                  tier, n, flag, err and err.message)
                if err:
                    assert err.validator == "minItems" and err.validator_value == (2 if flag else 1)
                counts["ok" if expected else "blocked"] += 1


total = Counter()
for style in ("properties", "shared", "unrelated"):
    result = Counter()
    for dialect, rec, inverse in product(DIALECT_CASES, (False, True), (False, True)):
        exercise(dialect, rec, inverse, style, result)
    print(style, dict(result), flush=True)
    total.update(result)
print("Tier・根拠件数による監査条件の照合", dict(total))
assert total == dict(before=108, ok=1512, blocked=756)
