"""python3 -B checks26/check_ref26.py 展開先
共通の根拠配列を反復した場合と、より厳しい独自条件を通常・停止・復旧で検査する。
"""
import sys
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import IDS, V62, VERSION_KEYS, patch
from test_migration11 import source, answer
from test_ref import DIALECT_CASES

SHARED = ("source_refs", "facts", "complete", "layer", "member", "broader")
LIMITED = ("narrower", "different_scope", "special")


def props(**values):
    return {"properties": values}


def schema(d, rec, kind, method):
    old = source(d, rec, "base")
    defs = d[2]

    def link(name):
        return {"$ref": f"#/{defs}/{name}"}

    refs = {"type": "array", "minItems": 1, "maxItems": 4,
            "uniqueItems": True, "items": link("token")}
    facts = {"type": "array", "minItems": 1, "maxItems": 4,
             "items": {"type": "object", "required": ["source_ref", "value"],
                       **props(source_ref=link("token"), value={"type":"number"})}}
    ev = {"type": "object", "required": ["evidence_id"],
          **props(evidence_id={"type": "string", "minLength": 1})}
    if kind != "facts":
        ev["properties"]["source_refs"] = refs
        ev["required"].append("source_refs")
    if kind != "source_refs":
        ev["properties"]["facts"] = facts
        ev["required"].append("facts")
    if kind in ("complete", "layer", "special"):
        ev.update(additionalProperties=False, minProperties=3,
                  patternProperties={"^evidence_id$": {"maxLength": 20}})
        ev["if"] = props(evidence_id={"const": "x"})
        ev["then"] = props(source_refs={"minItems": 2})
    old[defs] = {"token": {"type": "string", "minLength": 1},
                 "ev": ev, "alias": link("ev")}
    row = old["properties"]["horses"]["items"]
    row["properties"]["evidence"] = {"type": "array", "items": link("ev")}
    match = link("ev")
    if kind == "layer":
        match = {"allOf": [link("alias"), {"required": ["facts"]}]}
    elif kind == "member":
        match = props(source_refs=deepcopy(refs), facts=deepcopy(facts))
    elif kind == "broader":
        match = props(source_refs={"minItems": 0, "maxItems": 5}, facts={"minItems": 1})
    elif kind == "narrower":
        match = {"allOf": [link("ev"), props(source_refs={"minItems": 2})]}
    elif kind == "special":
        match = {"allOf": [link("ev"), props(evidence_id={"pattern": "^special"})]}
    elif kind == "different_scope":
        # 同じ #/.../token でも、内側の $id が別なら元の文字列条件と異なる。
        match = {"$id": "https://example.invalid/filter.json",
                 defs: {"token": {"type": "string", "pattern": "^special"}},
                 **props(source_refs=deepcopy(refs))}
        match = {"allOf": [match]}
    test = {"contains": match} if method == "contains" else {"items": match, "minItems": 1}
    row["allOf"].append({"if": props(eligibility={"const": "ELIGIBLE"}, evidence=test),
                          "then": props(**{IDS: {"minItems": 1}})})
    return old


def packet(rec, role, state, n, kind):
    data = answer(rec, n, role, state)
    for h in data["horses"]:
        for j, ev in enumerate(h["evidence"]):
            token = "t" + str(j)
            if kind != "facts":
                ev["source_refs"] = [token]
            if kind != "source_refs":
                ev["facts"] = [{"source_ref": token, "value": j + 1}]
    return data


def run(d, rec, kind, method, counts):
    uri, engine, defs = d
    old = schema(d, rec, kind, method)
    original = deepcopy(old)
    engine.check_schema(old)
    new = patch(old, rec)
    engine.check_schema(new)
    assert old == original and new[defs] == old[defs]
    validator = engine(new)
    counts["schemas"] += 1
    for role, state in product(("1st", "2nd"), ("full",) if rec else ("full", "stop")):
        base = packet(rec, role, state, 16, kind)
        before = deepcopy(base)
        before.update(zip(VERSION_KEYS, V62))
        if not rec:
            del before["validation_issues"]
        engine(old).validate(before)
        validator.validate(base)
        counts["control"] += 1
        base["horses"][0][IDS] = []
        assert not validator.is_valid(base)
        counts["missing_rank_id"] += 1
        for n in (17, 18):
            data = packet(rec, role, state, n, kind)
            ref = data["horses"][-1]
            assert ref["band"] == "REF" and ref[IDS] == []
            error = next(validator.iter_errors(data), None)
            if error:
                assert error.json_path.endswith("." + IDS) and error.validator == "minItems"
                counts["bad_" + kind] += 1
                continue
            counts["reference_ok"] += 1
            if kind in LIMITED:
                for j, ev in enumerate(ref["evidence"]):
                    if kind == "special":
                        ev["evidence_id"] = "special" + str(j)
                    elif kind == "narrower":
                        ev["source_refs"].append("other")
                        ev["facts"].append({"source_ref": "other", "value": 3})
                    else:
                        ev["source_refs"][0] = ev["facts"][0]["source_ref"] = "special" + str(j)
                err = next(validator.iter_errors(data), None)
                assert err and err.validator == "minItems" and err.json_path.endswith("." + IDS), (
                    uri, kind, method, role, state, err)
                counts["custom_rejected"] += 1
            else:
                field = "facts" if kind == "facts" else "source_refs"
                ref["evidence"][0][field] = []
                assert any(e.validator == "minItems" and e.json_path.endswith("." + field)
                           for e in validator.iter_errors(data))
                counts["empty_rejected"] += 1


totals = Counter()
for d, rec, kind, method in product(DIALECT_CASES, (False, True), SHARED + LIMITED, ("contains", "items")):
    run(d, rec, kind, method, totals)
print("好走根拠の配列・事実・参照先・個別条件", dict(totals))
assert totals == dict(schemas=108, control=324, missing_rank_id=324,
                      reference_ok=648, custom_rejected=216, empty_rejected=432)
