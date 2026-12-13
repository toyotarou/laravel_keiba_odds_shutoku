"""python3 -B check_state_bounds24.py 展開先
旧設定で常に成立する条件と、同じ役割・選出状態でも結果が変わる条件を区別する。
通常用の合成回答で、旧上限の検出、診断0件の許可、条件付きの下限と上限の維持を確認。
"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import patch, V62, VERSION_KEYS
from test_migration11 import source, answer
from test_ref import DIALECT_CASES

STATES = list(product(("1st", "2nd"), (True, False)))
counts, failures = Counter(), Counter()


def props(**values):
    return {"properties": values}


def schema(dialect):
    doc = source(dialect, False, "base")
    fields = doc["properties"]
    fields["horses"].update(minItems=1, maxItems=18)
    fields["learning_stage"] = {"type": "string", "const": "COLLECT_ONLY"}
    fields["snapshot_hash"] = {"type": "string", "minLength": 64, "maxLength": 64}
    for key in ("quota", "role_quota"):
        fields[key] = {"type": ["object", "null"], "required": list("ABD"),
                       "properties": {b: {"type": "integer", "minimum": 0} for b in "ABD"}}
    return doc


def packet(role, on, n, alternate):
    data = answer(False, n, role, "full" if on else "stop")
    if alternate:
        data["snapshot_hash"] = "f" * 64
    if on and alternate:
        # 同じ頭数・役割のまま本命配分に切替。混戦配分では D が1、本命配分では0。
        quota = {"A": 5, "B": 2, "D": 0}
        own = dict(quota, A=5 if role == "1st" else 3)
        picks = [h for b in "ABD" for h in data["band_ranks"][b][:own[b]]]
        data.update(mode="FIRM", allocation_mode="FIRM", quota=quota,
                    role_quota=own, public_candidates=picks)
        for i, row in enumerate(data["horses"], 1):
            if row["band"] == "REF":
                continue
            row["public_candidate"] = i in picks
            row["nonselect_reason"] = None if i in picks else {"code": "BAND_QUOTA"}
    return data


def guard_for(role, on):
    quota = {"type": "object", **props(A={"type": "integer", "minimum": 0},
                                       D={"minimum": 0})} if on else {"type": "null"}
    return props(ai_role={"const": role}, selection_enabled={"const": on},
                 learning_stage={"const": "COLLECT_ONLY"},
                 snapshot_hash={"minLength": 64, "maxLength": 64},
                 horses={"type": "array", "minItems": 1, "maxItems": 18},
                 quota=quota, role_quota=quota)


def conditional(guard, effect, inverse):
    if inverse:
        return {"if": {"not": guard}, "then": True, "else": effect}
    return {"if": guard, "then": effect}


# 各ケースは同じ役割・状態でも該当する回答と該当しない回答の両方を用意。
specific = {
    ("1st", True): props(quota=props(D={"minimum": 1})),
    ("2nd", True): props(role_quota=props(A={"minimum": 2})),
    ("1st", False): props(snapshot_hash={"pattern": "^f"}),
    ("2nd", False): props(horses={"minItems": 18}),
}


def run(dialect, state, inverse):
    uri, engine, _ = dialect
    guard = guard_for(*state)
    base = schema(dialect)
    body = props(validation_issues={"minItems": 1, "maxItems": 2})
    version = props(prompt_version={"maxLength": 57})
    for name in ("conflict", "known", "partial"):
        cond = {"allOf": [guard, specific[state]]} if name == "partial" else guard
        effect = {"maxProperties": 22} if name == "conflict" else (
            {"allOf": [version, body]} if name == "known" else body)
        doc = deepcopy(base)
        doc["allOf"] = [conditional(cond, effect, inverse)]
        engine.check_schema(doc)
        old = engine(doc)
        for other in STATES:
            a = packet(*other, 16, False)
            a.update(zip(VERSION_KEYS, V62))
            del a["validation_issues"]
            old.validate(a)
            counts["old"] += 1
        original = deepcopy(doc)
        try:
            out = patch(doc)
        except ValueError as exc:
            assert name == "conflict" and "maxProperties" in str(exc), (uri, state, str(exc))
            counts["blocked"] += 1
            continue
        finally:
            assert doc == original
        if name == "conflict":
            failures["missed_conflict"] += 1
            continue
        engine.check_schema(out)
        check = engine(out)
        condition = engine(cond)
        matches = set()
        for other in STATES:
            # 対象の組では頭数とハッシュ・配分を独立に変える。他の3組は上限の波及を確認。
            variants = product((16, 18), (False, True)) if other == state else [(18, False)]
            for n, alternate in variants:
                pkt = packet(*other, n, alternate)
                active = condition.is_valid(pkt)
                if other == state:
                    matches.add(active)
                else:
                    assert not active
                for size in (0, 1, 2, 3):
                    expected = not active or (size <= 2 and (name == "known" or size >= 1))
                    data = dict(pkt, validation_issues=[{"code": str(i)} for i in range(size)])
                    error = next(check.iter_errors(data), None)
                    if (error is None) != expected:
                        failures[name, "wrong_accept" if not error else error.validator] += 1
                    elif error and (error.json_path != "$.validation_issues" or
                                    error.validator != ("minItems" if size == 0 else "maxItems")):
                        failures[name, "unexpected_rejection", error.validator] += 1
                    else:
                        counts[name + ("_accepted" if expected else "_rejected")] += 1
        assert matches == ({True, False} if name == "partial" else {True})


for d, state, inverse in product(DIALECT_CASES, STATES, (False, True)):
    run(d, state, inverse)
print("両役の選出・停止、条件の正順・反転と個別の診断件数", dict(counts), "不一致", dict(failures))
if failures:
    raise SystemExit(1)
assert counts == dict(old=288, blocked=24, known_accepted=576, known_rejected=96,
                      partial_accepted=576, partial_rejected=96)
