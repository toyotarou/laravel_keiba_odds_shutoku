"""python3 -B check_audit26.py 展開先
馬行・順位用IDの同値な条件、空配列を許す別経路、他欄を使う独自監査を比較する。
"""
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
from patch_ref import IDS, patch, V62, VERSION_KEYS


def ids(rule):
    return {"properties": {IDS: rule}}


ordinary = {"if": {"properties": {"eligibility": {"const": "ELIGIBLE"}}},
            "then": ids({"minItems": 1})}
on = {"required": ["audit"], "properties": {"audit": {"const": True}}}
off = {"required": ["audit"], "properties": {"audit": {"const": False}}}
direct = ids({"minItems": 2})
max_one = ids({"maxItems": 1})
strict = {
    "direct": direct,
    "array_not": ids({"not": {"maxItems": 1}}),
    "object_not": {"not": max_one},
    "object_anyOf": {"anyOf": [direct, ids({"minItems": 3})]},
    "object_oneOf": {"oneOf": [ids({"minItems": 2, "maxItems": 2}), ids({"minItems": 3})]},
    "array_if": ids({"if": {"maxItems": 1}, "then": False}),
    "object_if": {"if": max_one, "then": False},
    "pattern_not": {"not": {"required": [IDS], "patternProperties": {
        "^" + IDS + "$": {"maxItems": 1}}}},
}
# 監査有効時の空配列が許される場合、false 固有の制限は解除しない。
custom = {
    "separate_field": {"not": {"properties": {
        IDS: {"maxItems": 1}, "rank_basis": {"const": "SCORE"}}}},
    "custom_anyOf": {"anyOf": [direct, {"properties": {"rank_basis": {"const": "NOT_RANKED"}}}]},
    "allowed_zero": {"oneOf": [direct, ids({"maxItems": 0})]},
    "custom_if": {"if": max_one, "then": {"properties": {"rank_basis": {"const": "NOT_RANKED"}}}},
    "other_name": {"not": {"patternProperties": {"^" + IDS + "_copy$": {"maxItems": 1}}}},
}


def run(dialect, rec, label, limit, totals):
    _, engine, defs = dialect
    is_strict = label in strict
    if is_strict:
        for n in range(6):
            assert engine(limit).is_valid({IDS: list("abcde"[:n])}) == (n >= 2)
            totals["equivalent"] += 1
    doc = source(dialect, rec, "base")
    row = doc["properties"]["horses"]["items"]
    row["properties"]["audit"] = {"type": "boolean"}
    row["properties"][IDS + "_copy"] = {"type": "array"}
    doc[defs] = {"limit": deepcopy(limit)}
    active = {"if": on, "then": {"$ref": "#/" + defs + "/limit"}}
    clause = ({**active, "else": ordinary} if is_strict else
              {"if": off, "then": ordinary, "else": active})
    row["allOf"].append(deepcopy(clause))
    engine.check_schema(doc)
    before = deepcopy(doc)
    new = patch(doc, rec)
    assert before == doc and doc[defs] == new[defs]
    engine.check_schema(new)
    verifier = engine(new)
    for role, state in product(("1st", "2nd"), ("full",) if rec else ("full", "stop")):
        old = answer(rec, 16, role, state)
        old.update(zip(VERSION_KEYS, V62))
        if not rec:
            del old["validation_issues"]
        engine(doc).validate(old)
        normal = answer(rec, 16, role, state)
        verifier.validate(normal)
        normal["horses"][0][IDS] = []
        assert not verifier.is_valid(normal)
        totals["controls"] += 3
        for n, flag in product((17, 18), (None, False, True)):
            packet = answer(rec, n, role, state)
            ref = packet["horses"][-1]
            assert ref["band"] == "REF" and ref[IDS] == [] and ref["evidence"]
            ref[IDS + "_copy"] = ["u", "v"]
            if flag is not None:
                ref["audit"] = flag
            expected = flag is None or (is_strict if flag is False else not is_strict)
            err = next(verifier.iter_errors(packet), None)
            if (err is None) != expected:
                totals["wrong_" + str(flag)] += 1
                if totals["wrong_" + str(flag)] == 1:
                    print("不一致", label, dialect[0], role, state, n, flag,
                          err and (err.json_path, err.validator, err.validator_value))
            else:
                totals["accepted" if expected else "rejected"] += 1


failed = []
overall = Counter()
for label, limit in {**strict, **custom}.items():
    counts = Counter()
    for d, rec in product(DIALECT_CASES, (False, True)):
        run(d, rec, label, limit, counts)
    if any(k.startswith("wrong_") for k in counts):
        failed.append(label)
    overall.update(counts)
    print(label, dict(counts), flush=True)
print("独自監査の馬行と順位用ID", dict(overall))
print("不一致の表現", failed)
raise SystemExit(int(bool(failed)))
