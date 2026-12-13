"""参考馬の監査を Tier・根拠件数別に照合。python3 -B checks28/check_ref28.py 展開先"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import IDS, VERSION_KEYS, V62, patch
from test_migration11 import source, answer
from test_ref import DIALECT_CASES


def props(**fields):
    return {"properties": fields}


def audit_rule(kind, defs):
    # 真のときだけ監査を適用。重ねた条件がこの馬にかからないときは、
    # 偽のとき限定の個別規定を元のまま残す。
    maximum = {IDS: {"maxItems": 1}}
    strict = props(**{IDS: {"minItems": 2}})
    dependency = "dependencies" if defs == "definitions" else "dependentSchemas"
    return {
        "eligibility": {"not": props(eligibility={"const": "ELIGIBLE"}, **maximum)},
        "tier": {"not": props(tier={"enum": ["B", "A"]}, **maximum)},
        "evidence": {"not": props(evidence={"minItems": 1}, **maximum)},
        "flag": {"not": {"required": ["audit"], **props(audit={"const": True}, **maximum)}},
        "choice": {"anyOf": [strict, props(eligibility={"const": "NO_EVIDENCE"})]},
        "exclusive": {"oneOf": [strict, props(evidence={"maxItems": 0})]},
        "dependency": {dependency: {"audit": strict}},
        "only_A": {"not": props(tier={"const": "A"}, **maximum)},
        "only_two": {"not": props(evidence={"minItems": 2}, **maximum)},
        "independent": {"not": props(tier={"const": "A"})},
        "extra": {"not": props(other_flag={"const": True}, **maximum)},
    }[kind]


def setup(d, rec, kind):
    old = source(d, rec, "base")
    row = old["properties"]["horses"]["items"]
    low = props(**{IDS: {"minItems": 1}})
    eligible = props(eligibility={"const": "ELIGIBLE"})
    ordinary = {"if": eligible, "then": low}
    if kind in ("enum_order", "enum_narrow"):
        fact = {"type": "object", "required": ["value"], **props(value={"enum": ["x", "y"]})}
        ev = {"type": "object", "required": ["facts", "evidence_id"],
              **props(evidence_id={"type": "string"}, facts={"type": "array", "items": fact})}
        row["properties"]["evidence"] = {"type": "array", "items": ev}
        match = deepcopy(ev)
        allowed = ["y", "x"] if kind == "enum_order" else ["x"]
        match["properties"]["facts"]["items"]["properties"]["value"]["enum"] = allowed
        eligible["properties"]["evidence"] = {"contains": match}
        row["allOf"].append(ordinary)
        return old

    row["properties"].update(audit={"type": "boolean"}, other_flag={"type": "boolean"})
    on = {"required": ["audit"], **props(audit={"const": True})}
    off = {"required": ["audit"], **props(audit={"const": False})}
    branch = {"if": on, "then": audit_rule(kind, d[2])}
    if kind in ("only_A", "only_two", "independent", "extra"):
        branch = {"if": off, "then": ordinary, "else": branch}
    else:
        branch["else"] = ordinary
    row["allOf"].append(branch)
    return old


def sample(rec, n, role, mode, kind):
    packet = answer(rec, n, role, mode)
    if kind.startswith("enum"):
        for h in packet["horses"]:
            for ev in h["evidence"]:
                # 18頭時のもう1頭の参考馬は個別の x 条件に入れない。
                ev["facts"] = [{"value": "y"}]
    return packet


def run(d, rec, kind, totals):
    _, engine, defs = d
    old = setup(d, rec, kind)
    saved = deepcopy(old)
    engine.check_schema(old)
    new = patch(old, rec)
    assert saved == old
    engine.check_schema(new)
    validator = engine(new)
    totals["schemas"] += 1
    for role, mode in product(("1st", "2nd"), ("full",) if rec else ("full", "stop")):
        normal = sample(rec, 16, role, mode, kind)
        before = deepcopy(normal)
        before.update(zip(VERSION_KEYS, V62))
        if not rec:
            del before["validation_issues"]
        engine(old).validate(before)
        validator.validate(normal)
        normal["horses"][0][IDS] = []
        assert not validator.is_valid(normal)
        totals["controls"] += 3
        for n in (17, 18):
            q = sample(rec, n, role, mode, kind)
            h = q["horses"][-1]
            assert h["band"] == "REF" and h["evidence"] and h[IDS] == []
            if kind.startswith("enum"):
                for value in ("x", "y", "z"):
                    for ev in h["evidence"]:
                        ev["facts"][0]["value"] = value
                    check(validator, q, value == "y" or (value == "x" and kind == "enum_order"), totals)
                continue
            # Tier と件数の相関を崩した例も作る。Tier B で複数根拠がある場合を含む。
            if kind == "only_two" and n == 18 and h["tier"] == "B":
                h["evidence"].append({"evidence_id": "f"})
            if kind == "extra":
                h["other_flag"] = False
            limited = {"only_A": h["tier"] == "A", "only_two": len(h["evidence"]) >= 2,
                       "independent": False, "extra": False}.get(kind, True)
            for flag in (None, False, True):
                if flag is not None:
                    h["audit"] = flag
                expected = flag is None or (limited if not flag else not limited)
                if kind == "independent" and flag:
                    expected = h["tier"] != "A"
                check(validator, q, expected, totals)


def check(validator, packet, expected, totals):
    error = next(validator.iter_errors(packet), None)
    if (error is None) != expected:
        totals["wrong_reject" if expected else "wrong_accept"] += 1
    else:
        totals["ok" if expected else "denied"] += 1


total = Counter()
for label in ("eligibility", "tier", "evidence", "flag", "choice", "exclusive", "dependency",
              "only_A", "only_two", "independent", "extra", "enum_order", "enum_narrow"):
    group = Counter()
    for dialect, recovery in product(DIALECT_CASES, (False, True)):
        run(dialect, recovery, label, group)
    print(label, dict(group), flush=True)
    total.update(group)
print("参考馬の監査と根拠の列挙", dict(total))
assert not total["wrong_reject"] and not total["wrong_accept"]
assert total["schemas"] == 78 and total["controls"] == 702 and total["ok"] + total["denied"] == 1404
