"""python3 -B checks29/check_ref29.py 展開先
Tier A/B に同じ定義を重ねた例と、監査の有効時に [] を許すか否かを照合する。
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
from test_migration11 import source, answer
from test_ref import DIALECT_CASES


def field(**fields):
    return {"properties": fields}


def duplicate(old, label):
    row = old["properties"]["horses"]["items"]
    copy_to = row["allOf"][0]["then"]["properties"]
    if "band" in label:
        origin = row["properties"]["band"]
        origin.update(type="string", maxLength=1)
        nested = copy_to["band"] = deepcopy(origin)
        nested["enum"].reverse()
        if "typed" in label:
            nested["type"] = ["string"]
        if "repeated" in label:
            first = row["allOf"][0]
            first["then"]["required"] = ["band", "eligibility"]
            second = deepcopy(first)
            second["then"]["required"].reverse()
            second["then"]["properties"]["band"]["enum"].reverse()
            second["then"]["properties"]["band"]["type"] = ["string"]
            if "custom" in label:
                second["then"]["properties"]["evidence"]["maxItems"] = 1
            row["allOf"].append(second)
        elif "custom" in label:
            nested["enum"].remove("D")
    if "reason" in label:
        origin = row["properties"]["nonselect_reason"]
        nested = copy_to["nonselect_reason"] = deepcopy(origin)
        code = nested["anyOf"][1]["properties"]["code"]
        code["enum"].reverse()
        code["title"] = "非選出理由"
        if "typed" in label:
            nested["anyOf"][1]["type"] = ["object"]
        if "custom" in label:
            code["enum"].remove("NO_EVIDENCE")


# 最初の4例は全て下限2件と同じ。後半は空配列も許す独自条件。
strict = {
    "const_or": {"anyOf": [{"minItems": 2}, {"const": ["e", "f"]}]},
    "enum_or": {"anyOf": [{"enum": [["e", "f"], ["f", "e"]]}, {"minItems": 2}]},
    "not_enum": {"allOf": [{"not": {"enum": [["e"], []]}}, {"not": {"minItems": 1, "maxItems": 1}}]},
    "if_enum": {"if": {"enum": [["e"], []]}, "then": False, "else": {"minItems": 2}},
}
custom = {
    "enum_empty": {"anyOf": [{"minItems": 2}, {"enum": [[], ["f", "e"]]}]},
    "not_const": {"not": {"const": ["e"]}},
    "one_empty": {"oneOf": [{"const": ["e"]}, {"enum": [[], ["f", "e"]]}]},
}


def audit(old, defs, label):
    rule = (strict | custom)[label]
    row = old["properties"]["horses"]["items"]
    row["properties"]["audit"] = {"type": "boolean"}
    old[defs] = {"audit_ids": deepcopy(rule)}
    on = {"required": ["audit"], **field(audit={"const": True})}
    off = {"required": ["audit"], **field(audit={"const": False})}
    regular = {"if": field(eligibility={"const": "ELIGIBLE"}), "then": field(**{IDS: {"minItems": 1}})}
    limit = field(**{IDS: {"$ref": "#/" + defs + "/audit_ids"}})
    row["allOf"].append({"if": off, "then": regular, "else": {"if": on, "then": limit}})


def run(dialect, rec, label, counts):
    _, engine, defs = dialect
    old = source(dialect, rec, "base")
    audited = label in strict or label in custom
    if audited:
        audit(old, defs, label)
        for n in range(6):
            valid = engine(old[defs]["audit_ids"]).is_valid(list("efghj"[:n]))
            if label in strict:
                assert valid == (n >= 2)
            else:
                # 先頭から e, f, ... の順に与えるので ["f", "e"] との一致はない。
                assert valid == (n <= 1 if label == "one_empty" else n != 1)
            counts["array_checks"] += 1
    else:
        duplicate(old, label)
    engine.check_schema(old)
    original = deepcopy(old)
    try:
        new = patch(old, rec)
    except ValueError as exc:
        assert original == old
        if "custom" in label and "Tier A/B" in str(exc):
            counts["custom_stop"] += 1
        else:
            counts["wrong_stop"] += 1
        return
    assert original == old and old.get(defs) == new.get(defs)
    assert "custom" not in label
    engine.check_schema(new)
    counts["schemas"] += 1
    validator = engine(new)
    for role, state in product(("1st", "2nd"), ("full",) if rec else ("full", "stop")):
        normal = answer(rec, 16, role, state)
        before = deepcopy(normal)
        before.update(zip(VERSION_KEYS, V62))
        if not rec:
            del before["validation_issues"]
        engine(old).validate(before)
        validator.validate(normal)
        normal["horses"][0][IDS] = []
        assert not validator.is_valid(normal)
        counts["controls"] += 3
        for n in (17, 18):
            packet = answer(rec, n, role, state)
            ref = packet["horses"][-1]
            assert ref["band"] == "REF" and ref[IDS] == [] and ref["evidence"]
            for flag in ((None, False, True) if audited else (None,)):
                if flag is not None:
                    ref["audit"] = flag
                expected = flag is None or (label in strict if flag is False else label in custom)
                if validator.is_valid(packet) != expected:
                    counts["wrong_reject" if expected else "wrong_accept"] += 1
                else:
                    counts["ok" if expected else "denied"] += 1
            ref.pop("audit", None)
            ref[IDS] = ["e"]
            assert not validator.is_valid(packet)
            counts["ref_ids_denied"] += 1


total = Counter()
for label in ("band", "reason", "band_reason_typed", "repeated_band",
              "custom_band", "custom_reason", "custom_repeated_band", *strict, *custom):
    counts = Counter()
    for d, rec in product(DIALECT_CASES, (False, True)):
        if rec and "reason" in label:
            continue
        run(d, rec, label, counts)
    print(label, dict(counts), flush=True)
    total.update(counts)
print("Tier A/B の重複定義と監査の空配列", dict(total))
assert total == dict(schemas=60, custom_stop=15, array_checks=252, controls=558, ok=624,
                     denied=252, ref_ids_denied=372)
