"""python3 -B checks27/check_state27.py 展開先
共通定義の選択・除外と、特定の値だけに掛かる診断の区別を検査する。
"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import normal_condition, patch, V62, VERSION_KEYS
from test_migration11 import source, answer
from test_ref import DIALECT_CASES

STATUS = ["CONFIRMED", "PROVISIONAL", "UNRESOLVED"]
counts = Counter()


def props(**names):
    return {"properties": names}


def setup(dialect, kind, limited):
    _, _, defs = dialect
    doc = source(dialect, False, "base")
    fields = doc["properties"]
    guard = dict(ai_role={"const": "2nd"})
    if kind.startswith("goal"):
        # 4～7頭を別々の範囲で記した定義。停止時の null を許せば条件は一部にしか当たらない。
        doc[defs] = {"small": {"type": "integer", "minimum": 4, "maximum": 5}}
        parts = [{"$ref": f"#/{defs}/small"},
                 {"type": "integer", "exclusiveMinimum": 5, "maximum": 7}]
        if kind == "goal_null":
            parts.append({"type": "null"})
        if kind == "goal_not":
            fields["target_count"] = {"type": "integer", "not": {"maximum": 3}}
        else:
            op = "oneOf" if kind == "goal_one" else "anyOf"
            fields["target_count"] = {op: parts}
        guard["target_count"] = {"enum": [5, 6, 7] if limited else [4, 5, 6, 7]}
        guard["role_cap"] = {"enum": [0, 4, 5]}
    elif kind.startswith("quota"):
        # 選出時は A/B/D の枠が揃ったオブジェクト、停止時は null。
        doc[defs] = {"quota": {"type": "object", "required": list("ABD"),
                               **props(D={"type": "integer", "anyOf": [
                                   {"const": 0}, {"const": 1}]})}}
        choices = [{"$ref": f"#/{defs}/quota"}, {"enum": [None]}]
        op = "oneOf" if kind == "quota_one" else "anyOf"
        fields["role_quota"] = {op: choices}
        guard["selection_enabled"] = {"const": True}
        guard["role_quota"] = props(D={"enum": [False, 1] if limited else [0, 1]})
    else:
        # 重なった oneOf では2枝に一致する値は候補から除かれる。
        values = STATUS + ["OUT"]
        if kind == "status_one":
            rule = {"oneOf": [{"enum": values}, {"const": "OUT"}]}
        else:
            rule = {"enum": values, "not": {"const": "OUT"}}
        fields["mode_status"] = {"type": "string", **rule}
        guard["mode_status"] = {"enum": STATUS[:1] if limited else STATUS}
    return doc, props(**guard)


def check(dialect, kind, case):
    uri, engine, defs = dialect
    doc, guard = setup(dialect, kind, case == "limited")
    effect = props(validation_issues={"minItems": 1, "maxItems": 2})
    if case == "cap":
        effect = {"maxProperties": 22}
    elif case == "version":
        effect = props(prompt_version={"maxLength": 57})
    doc["allOf"] = [{"if": guard, "then": effect}]
    engine.check_schema(doc)
    before = engine(doc)
    names = ("mode_status", "target_count", "role_quota")
    pool = engine({defs: doc.get(defs, {}), "properties": {k: doc["properties"][k] for k in names}})
    condition = engine(guard)
    truth = {}
    for role, on in product(("1st", "2nd"), (False, True)):
        data = answer(False, 16, role, "full" if on else "stop")
        data.update(zip(VERSION_KEYS, V62))
        del data["validation_issues"]
        before.validate(data)
        counts["old"] += 1
        if case == "cap":
            continue
        # 全候補を独立の JSON Schema 検査器に通し、個別制限を緩めていないか確認。
        possible = set()
        goals = [None, *range(8)] if kind.startswith("goal") else [7]
        slots = range(5) if kind.startswith("quota") else [1]
        labels = STATUS + ["OUT"] if kind.startswith("status") else ["CONFIRMED"]
        for goal, slot, label in product(goals, slots, labels):
            if on and not goal:
                continue
            row = dict(data, mode_status=label, target_count=goal,
                       role_cap=(goal if role == "1st" else min(5, goal)) if on else 0,
                       role_quota={"A": 2, "B": 2, "D": slot} if on else None)
            if pool.is_valid(row):
                possible.add(condition.is_valid(row))
            if len(possible) == 2:
                break
        assert possible
        expected = next(iter(possible)) if len(possible) == 1 else None
        truth[role, on] = expected
        actual = normal_condition(guard, doc, uri, enabled=on, role=role)
        counts["matches" if actual is expected else "mismatch"] += 1
    saved = deepcopy(doc)
    try:
        out = patch(doc)
    except ValueError as exc:
        assert case == "cap" and "maxProperties" in str(exc) and "2nd" in str(exc), exc
        counts["blocked"] += 1
        return
    finally:
        assert doc == saved
    if case == "cap":
        counts["missed_cap"] += 1
        return
    engine.check_schema(out)
    after = engine(out)
    for (role, on), common in truth.items():
        data = answer(False, 18, role, "full" if on else "stop")
        active = engine(guard).is_valid(data)
        for n in ((0,) if case == "version" else (0, 1, 2, 3)):
            sample = dict(data, validation_issues=[{"code": str(i)} for i in range(n)])
            ok = case == "version" or not active or (n <= 2 and (n > 0 or common is True))
            err = next(after.iter_errors(sample), None)
            if ok:
                counts["accepted" if err is None else "bad_" + err.validator] += 1
            else:
                assert err and err.json_path == "$.validation_issues"
                assert err.validator == ("minItems" if n == 0 else "maxItems")
                counts["kept_min" if n == 0 else "kept_max"] += 1


for dialect, kind in product(DIALECT_CASES, ("goal_one", "goal_any", "goal_not", "goal_null",
                                          "quota_one", "quota_any", "status_one", "status_not")):
    for case in ("issues", "limited", "version", "cap"):
        check(dialect, kind, case)
print("共通の目標頭数・枠数・判定状態の選択と除外", dict(counts))
assert counts == dict(old=384, matches=288, accepted=747, kept_max=78, kept_min=39, blocked=24)
