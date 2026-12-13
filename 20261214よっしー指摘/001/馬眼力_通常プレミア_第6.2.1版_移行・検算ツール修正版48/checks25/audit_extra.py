"""python3 -B audit_extra.py 展開先
独自監査の判定・共有制約・反転を照合する。個別値に依存する制限と、空のIDを許す枝は切替の根拠にしない。
"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化を無効にしてください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import IDS, V62, VERSION_KEYS, patch
from test_ref import DIALECT_CASES
from test_migration11 import source, answer


def fields(**kw):
    return {"properties": kw}


def setting(dialect, rec, label, inverted):
    _, engine, defs = dialect
    source_doc = source(dialect, rec, "base")
    row = source_doc["properties"]["horses"]["items"]
    row["properties"]["audit"] = {"type": "boolean"}
    row["properties"]["rank_basis"]["type"] = "string"
    row["properties"]["audit_copy"] = {"type": "boolean"}
    source_doc[defs] = {
        "off": {"allOf": [{"type": ["boolean"]}, {"enum": [False]}]},
        "limit": {"maxItems": 1},
        "typed": {"type": ["string"]},
    }
    link = lambda key: {"$ref": "#/" + defs + "/" + key}
    off = {"required": ["audit"], "patternProperties": {"^audit$": link("off")}}
    # 通常側にも明示した false のときだけ独自下限を設ける。
    old_limit = fields(**{IDS: {"minItems": 1}})
    on = {"required": ["audit", "rank_basis"], "patternProperties": {
        "^audit$": {"const": True}, "^rank_basis$": link("typed")},
        **fields(band={"type":"string"}, scores={"type":"object"}, **{IDS:{"type":"array"}})}
    strict = {"not": link("limit")}
    if label == "positive":
        pass
    elif label == "union":
        strict = {"anyOf": [strict, {"minItems": 3}]}
    elif label == "specific":
        # SCORE のときだけ厳格な監査を行う。参考馬は NOT_RANKED なので、
        # SCORE への制約を、監査無効時の独自条件を緩める理由にしてはならない。
        on["properties"]["rank_basis"] = {"type": "string", "const": "SCORE"}
    elif label == "with_empty":
        strict = {"oneOf": [strict, {"const": []}]}
    elif label == "not_floor":
        strict = {"not": {"minItems": 1, "maxItems": 1}}
    elif label == "other_flag":
        on["patternProperties"]["^audit_copy$"] = {"const": True}
        on["required"].append("audit_copy")
    else:
        raise ValueError(label)
    extra = {"if": on, "then": {"patternProperties": {"^" + IDS + "$": strict}}}
    pair = ({"if": {"not": off}, "then": extra, "else": old_limit} if inverted
            else {"if": off, "then": old_limit, "else": extra})
    row["allOf"].append(pair)
    engine.check_schema(source_doc)
    saved = deepcopy(source_doc)
    updated = patch(source_doc, rec)
    assert source_doc == saved and saved[defs] == updated[defs]
    engine.check_schema(updated)
    return engine(source_doc), engine(updated)


def run(dialect, rec, label, inverted, totals):
    old, new = setting(dialect, rec, label, inverted)
    for role, state in product(("1st", "2nd"), ("full",) if rec else ("full", "stop")):
        a = answer(rec, 16, role, state)
        a.update(zip(VERSION_KEYS, V62))
        if not rec:
            del a["validation_issues"]
        h = a["horses"][0]
        h["audit_copy"] = True
        h["audit"] = False
        old.validate(a)
        h["audit"] = True
        assert not old.is_valid(a)
        h["evidence"] = [{"evidence_id": "e"}, {"evidence_id": "f"}]
        h[IDS] = ["e", "f"]
        old.validate(a)
        totals["old"] += 3

        packet = answer(rec, 16, role, state)
        h = packet["horses"][0]
        h["audit"] = False
        new.validate(packet)
        h["audit"] = h["audit_copy"] = True
        assert not new.is_valid(packet)
        h[IDS] = []
        h["audit"] = False
        assert not new.is_valid(packet)
        totals["ordinary"] += 3

        for flag in (None, False, True):
            packet = answer(rec, 17, role, state)
            ref = packet["horses"][-1]
            assert ref["band"] == "REF" and ref[IDS] == []
            ref["audit_copy"] = False
            if flag is not None:
                ref["audit"] = flag
            strict = label in ("positive", "union")
            expected = flag is None or (strict if flag is False else not strict)
            error = next(new.iter_errors(packet), None)
            assert expected == (error is None), (dialect[0], rec, label, inverted, role, state,
                                                flag, error and error.message)
            if error:
                assert error.json_path.endswith("." + IDS)
                if flag is False:
                    assert error.validator == "minItems" and error.validator_value == 1
            totals["accepted" if expected else "rejected"] += 1


total = Counter()
for label in ("positive", "union", "specific", "with_empty", "not_floor", "other_flag"):
    results = Counter()
    for d, rec, inverted in product(DIALECT_CASES, (False, True), (False, True)):
        run(d, rec, label, inverted, results)
    total.update(results)
    print(label, dict(results), flush=True)
print("独自監査の追加照合", dict(total))
assert total == dict(old=648, ordinary=648, accepted=432, rejected=216)
