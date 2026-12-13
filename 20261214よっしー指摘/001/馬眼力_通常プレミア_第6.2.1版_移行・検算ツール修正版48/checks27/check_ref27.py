"""python3 -B checks27/check_ref27.py 展開先
参考馬の順位用IDと好走根拠、監査規定の維持を合成した通常・停止・復旧例で照合する。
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

COMMON = ("item_type", "nested_notes", "eligibility_length", "eligibility_pattern", "row_type")
EXTRA = ("value", "source_limit", "horse_number")
STRICT = ("nested_flag", "nested_test", "required", "with_types", "choice")
CUSTOM = ("other_field", "other_required", "other_value")


def props(**values):
    return {"properties": values}


def setup(d, rec, label):
    doc = source(d, rec, "base")
    row = doc["properties"]["horses"]["items"]
    row["properties"].update(horse_no={"type": "integer"}, audit={"type": "boolean"},
                             audit_copy={"type": "boolean"})
    row["required"].append("horse_no")
    low = props(**{IDS: {"minItems": 1}})
    eligible = props(eligibility={"const": "ELIGIBLE"})
    normal = {"if": eligible, "then": low}
    if label in COMMON + EXTRA:
        token = {"type": "string", "minLength": 1}
        fact = {"type": "object", "required": ["source_ref", "value"],
                **props(source_ref=token, value={"type": "number"})}
        ev = {"type": "object", "required": ["evidence_id", "source_refs", "facts"],
              **props(evidence_id=token,
                      source_refs={"type": "array", "minItems": 1, "items": token},
                      facts={"type": "array", "minItems": 1, "items": fact})}
        row["properties"]["evidence"] = {"type": "array", "items": ev}
        match = deepcopy(ev)
        facts = match["properties"]["facts"]["items"]
        if label == "item_type":
            facts["type"] = ["object"]
        elif label == "nested_notes":
            facts["properties"]["value"].update(title="観測値", examples=[0])
            facts["required"].reverse()
        elif label == "eligibility_length":
            eligible["properties"]["eligibility"].update(minLength=1, maxLength=20)
        elif label == "eligibility_pattern":
            eligible["properties"]["eligibility"] = {"type": "string", "pattern": "^ELIGIBLE$"}
        elif label == "row_type":
            eligible["properties"]["horse_no"] = {"type": ["integer"]}
        elif label == "value":
            facts["properties"]["value"]["const"] = 9
        elif label == "source_limit":
            match["properties"]["source_refs"]["minItems"] = 2
        elif label == "horse_number":
            eligible["properties"]["horse_no"] = {"const": 17}
        eligible["properties"]["evidence"] = {"contains": match}
        row["allOf"].append(normal)
        return doc

    on = {"required": ["audit"], **props(audit={"const": True})}
    off = {"required": ["audit"], **props(audit={"const": False})}
    strict = props(**{IDS: {"minItems": 2}})
    maximum = props(**{IDS: {"maxItems": 1}})
    if label == "nested_flag":
        on = {"if": {"required": ["audit"]}, "then": props(audit={"const": True}), "else": False}
    elif label == "nested_test":
        on = {"required": ["audit"], **props(audit={"if": {"const": False}, "then": False})}
    elif label == "choice":
        strict = {"anyOf": [{"not": {"required": [IDS, "tier"], **maximum}},
                            props(**{IDS: {"minItems": 3}})]}
    else:
        maximum.update(required=[IDS, "tier", "rank_basis"])
        if label == "with_types":
            maximum["properties"].update(rank_basis={"type": ["string"]}, horse_no={"type": "integer"})
        elif label == "other_field":
            maximum["properties"]["audit_copy"] = {"const": True}
        elif label == "other_required":
            maximum["required"].append("audit_copy")
        elif label == "other_value":
            maximum["properties"]["rank_basis"] = {"const": "SCORE"}
        strict = {"not": maximum}
    active = {"if": on, "then": strict}
    clause = ({**active, "else": normal} if label in STRICT else
              {"if": off, "then": normal, "else": active})
    row["allOf"].append(clause)
    return doc


def sample(rec, n, role, state):
    data = answer(rec, n, role, state)
    for i, row in enumerate(data["horses"], 1):
        row["horse_no"] = i
        for j, ev in enumerate(row["evidence"]):
            key = str(j)
            ev.update(source_refs=[key], facts=[{"source_ref": key, "value": 1}])
    return data


def run(d, rec, label, counts):
    _, validator, _ = d
    old = setup(d, rec, label)
    validator.check_schema(old)
    original = deepcopy(old)
    before = validator(old)
    try:
        new = patch(old, rec)
    except ValueError as exc:
        if not counts["conversion_error"]:
            print("移行中止", label, str(exc))
        counts["conversion_error"] += 1
        return
    assert old == original
    validator.check_schema(new)
    check = validator(new)
    counts["schemas"] += 1

    for role, state in product(("1st", "2nd"), ("full",) if rec else ("full", "stop")):
        data = sample(rec, 16, role, state)
        previous = deepcopy(data)
        previous.update(zip(VERSION_KEYS, V62))
        if not rec:
            del previous["validation_issues"]
        before.validate(previous)
        check.validate(data)
        data["horses"][0][IDS] = []
        assert not check.is_valid(data)
        counts["control"] += 1
        for n in (17, 18):
            if n == 18 and label == "horse_number":
                continue
            for flag in ((None, False, True) if label in STRICT + CUSTOM else (None,)):
                data = sample(rec, n, role, state)
                h = data["horses"][-1]
                assert h["band"] == "REF" and not h[IDS] and h["evidence"]
                if flag is not None:
                    h["audit"] = flag
                if label == "other_field":
                    h["audit_copy"] = False
                if label == "value":
                    h["evidence"][0]["facts"][0]["value"] = 9
                if label == "source_limit":
                    h["evidence"][0]["source_refs"].append("other")
                    h["evidence"][0]["facts"].append({"source_ref": "other", "value": 3})
                expected = label not in EXTRA and (flag is None or flag == (label in CUSTOM))
                error = next(check.iter_errors(data), None)
                if (error is None) != expected:
                    if not counts["wrong"]:
                        print("不一致", label, n, flag, error and (error.json_path, error.validator))
                    counts["wrong"] += 1
                elif expected:
                    counts["accepted"] += 1
                    if label in COMMON:
                        h["evidence"][0]["facts"] = []
                        assert not check.is_valid(data)
                        counts["empty_fact_rejected"] += 1
                else:
                    counts["rejected"] += 1


total = Counter()
for name in COMMON + EXTRA + STRICT + CUSTOM:
    group = Counter()
    for dialect, recovery in product(DIALECT_CASES, (False, True)):
        run(dialect, recovery, name, group)
    print(name, dict(group), flush=True)
    total.update(group)
print("参考馬の条件・好走根拠・監査", dict(total))
assert total == dict(schemas=96, control=288, accepted=756, rejected=378, empty_fact_rejected=180)
