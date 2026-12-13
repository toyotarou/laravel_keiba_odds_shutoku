"""python3 -B checks26/check_state26.py 展開先
2ndの共通条件を別の書き方で繰り返した場合と、対象を絞った場合を検査する。
"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import V62, VERSION_KEYS, patch
from test_migration11 import source, answer
from test_ref import DIALECT_CASES

STATUS = ["CONFIRMED", "PROVISIONAL", "UNRESOLVED"]
counts = Counter()


def props(**fields):
    return {"properties": fields}


def schema(dialect, name, limited):
    doc = source(dialect, False, "base")
    fields = doc["properties"]
    match = {"ai_role": {"const": "2nd"}}
    if name in ("range", "exclusive"):
        bounds = ({"minimum": 0, "maximum": 1} if name == "range" else
                  {"exclusiveMinimum": -1, "exclusiveMaximum": 2})
        fields["role_quota"] = {"type": ["object", "null"], "required": list("ABD"),
                                **props(D={"type": "integer", **bounds})}
        match["selection_enabled"] = {"const": True}
        guard = {"oneOf": [{"const": 0}, {"const": 1}]}
        if limited:
            # 0とfalseは別の値。混戦の1だけで成立する。
            guard["oneOf"][0]["const"] = False
        match["role_quota"] = props(D=guard)
    else:
        defs = dialect[2]
        doc[defs] = {v: {"const": v} for v in STATUS}
        branches = [{"$ref": f"#/{defs}/{v}"} for v in STATUS]
        if name == "nested":
            branches = [{"allOf": [r, {"type": "string"}]} for r in branches]
        op = "oneOf" if name == "ref" else "anyOf"
        fields["mode_status"] = {"type": "string", op: branches}
        match["mode_status"] = {"enum": STATUS[:2] if limited else STATUS}
    return doc, props(**match)


def packets(n):
    for role, state in product(("1st", "2nd"), ("full", "stop", "firm")):
        data = answer(False, n, role, "full" if state == "firm" else state)
        if state == "firm":
            quota = dict(A=5, B=2, D=0)
            own = dict(quota, A=5 if role == "1st" else 3)
            picks = [h for b in "ABD" for h in data["band_ranks"][b][:own[b]]]
            data.update(mode="FIRM", allocation_mode="FIRM", quota=quota,
                        role_quota=own, public_candidates=picks)
            for i, horse in enumerate(data["horses"], 1):
                if horse["band"] != "REF":
                    horse.update(public_candidate=i in picks,
                                 nonselect_reason=None if i in picks else {"code": "BAND_QUOTA"})
        yield data


def check(dialect, name, case):
    uri, engine, _ = dialect
    limited = case == "partial"
    doc, guard = schema(dialect, name, limited)
    effect = props(validation_issues={"minItems": 1, "maxItems": 2})
    if case == "cap":
        effect = {"maxProperties": 22}
    elif case == "common":
        effect["properties"]["prompt_version"] = {"maxLength": 57}
    doc["allOf"] = [{"if": guard, "then": effect}]
    engine.check_schema(doc)
    before = engine(doc)
    for item in packets(16):
        item.update(zip(VERSION_KEYS, V62))
        del item["validation_issues"]
        before.validate(item)
        counts["old"] += 1
    saved = deepcopy(doc)
    try:
        out = patch(doc)
    except ValueError as exc:
        assert case == "cap" and "maxProperties" in str(exc) and "2nd" in str(exc), exc
        counts["blocked"] += 1
        return
    finally:
        assert saved == doc
    if case == "cap":
        counts["missed_cap"] += 1
        return
    engine.check_schema(out)
    validator = engine(out)
    condition = engine(guard)
    for item in packets(18):
        active = condition.is_valid(item)
        for size in (0, 1, 2, 3):
            issues = [{"code": str(i)} for i in range(size)]
            error = next(validator.iter_errors(dict(item, validation_issues=issues)), None)
            expected = not active or (size <= 2 and (size > 0 or not limited))
            if expected:
                counts["accepted" if error is None else "bad_" + error.validator] += 1
            elif error is None:
                counts["unexpected_accept"] += 1
            else:
                assert error.json_path == "$.validation_issues", (uri, name, case, error)
                assert error.validator == ("minItems" if size == 0 else "maxItems")
                counts["kept_min" if size == 0 else "kept_max"] += 1


for dialect, name, test in product(DIALECT_CASES, ("range", "exclusive", "ref", "nested"),
                                   ("cap", "common", "partial")):
    check(dialect, name, test)
print("2ndの枠の範囲と共通候補の参照、独自条件の維持", dict(counts))
assert counts == dict(old=216, blocked=12, accepted=510, kept_min=18, kept_max=48)
