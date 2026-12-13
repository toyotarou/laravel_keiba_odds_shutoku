"""修正版23の複合試験。python3 -B check_cross23.py 展開先
旧設定は同梱の7項目版サンプルから合成。原本と出力先は一時フォルダ内のみ。
"""
from collections import Counter
from copy import deepcopy
from itertools import product
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "schema"))
from patch_ref import FILES, IDS, R24, V62, VERSION_KEYS, write_pair
from test_migration11 import source, answer
from test_ref import DIALECT_CASES

roles = ("1st", "2nd")
counts, errors = Counter(), Counter()


def fields(**rules):
    return {"properties": rules}


def limits(role, active, block):
    # 上限と要素検査は役割別。下限1件だけが移行対象。
    issues = {"allOf": [
        {"minItems": 1}, {"maxItems": 2 if role == "2nd" else 3},
        {"items": {"type": "object", "required": ["code"]}},
    ]}
    rule = fields(validation_issues=issues)
    if role == "2nd":
        rule["properties"]["prompt_version"] = {"maxLength": 57}
    rule["maxProperties"] = 22 if role == "2nd" and active is block else 23
    return rule


def settings(dialect, ids, rec, inverted, block=None):
    doc = source(dialect, rec, "base")
    for key, value in zip(VERSION_KEYS, ids):
        doc["properties"][key]["const"] = value
    row = doc["properties"]["horses"]["items"]
    row["properties"]["audit"] = {"type": "boolean"}
    row["properties"]["evidence"]["items"] = {"type": "object"}
    off = dict(fields(audit={"const": False}), required=["audit"])
    need_id = fields(**{IDS: {"minItems": 1}})
    audit = ({"if": {"not": off}, "else": need_id} if inverted else
             {"if": off, "then": need_id, "else": True})
    evidence = ({"minItems": 1, "items": {"type": ["object"]}} if inverted else
                {"contains": {"type": ["object"]}})
    valid = fields(eligibility={"const": "ELIGIBLE"}, evidence=evidence)
    ranked = {"if": valid, "then": fields(**{IDS: {"minItems": 1, "maxItems": 2, "uniqueItems": True}})}
    row["allOf"].extend([audit, ranked] if inverted else [ranked, audit])
    if not rec:
        doc["properties"].update(ai_role={"enum": list(roles)}, mode={"type": "string"},
                                 target_count={"type": ["integer", "null"]})
        second = fields(ai_role={"const": "2nd"})
        on = fields(selection_enabled={"const": True}, mode={"type": "string"},
                    target_count={"type": ["integer", "null"]}, horses={"type": "array"})
        on["patternProperties"] = {"quota$": {"type": "object"}}
        branch = {role: {"if": on, "then": limits(role, True, block),
                         "else": limits(role, False, block)} for role in roles}
        doc["allOf"] = [{"if": {"not": second}, "then": branch["1st"], "else": branch["2nd"]}
                        if inverted else
                        {"if": second, "then": branch["2nd"], "else": branch["1st"]}]
    return doc


def expect(validator, packet, label, expected):
    error = next(validator.iter_errors(packet), None)
    counts[label] += 1
    if (error is None) != expected:
        if not errors[label]:
            print("不一致例", label, (error.json_path, error.validator, error.validator_value)
                  if error else "誤受理", flush=True)
        errors[label] += 1


def check_pair(dialect, ids, inverted, block):
    _, engine, _ = dialect
    with TemporaryDirectory() as temp:
        src = Path(temp)
        dst = src / "new"
        original = {}
        for rec, name in enumerate(FILES):
            doc = settings(dialect, ids, rec, inverted, block)
            engine.check_schema(doc)
            before = engine(doc)
            for role, state in product(roles, ("full",) if rec else ("full", "stop")):
                packet = answer(rec, 16, role, state)
                packet.update(zip(VERSION_KEYS, ids))
                packet["horses"][0]["audit"] = False
                if not rec:
                    del packet["validation_issues"]
                before.validate(packet)
                counts["old_valid"] += 1
            original[name] = json.dumps(doc).encode()
            (src / name).write_bytes(original[name])
        try:
            write_pair(src, dst, require_full=True)
        except ValueError as exc:
            assert FILES[0] in str(exc) and not dst.exists(), str(exc)
            if block is None or "maxProperties" not in str(exc):
                if not errors["bad_stop"]:
                    print("中止理由を確認", str(exc), flush=True)
                errors["bad_stop"] += 1
            else:
                counts["blocked"] += 1
            return
        finally:
            assert all((src / name).read_bytes() == data for name, data in original.items())
        if block is not None:
            errors["unexpected_write"] += 1
            return
        assert sorted(p.name for p in dst.iterdir()) == sorted(FILES)
        counts["written"] += 1
        for rec, name in enumerate(FILES):
            new = json.loads((dst / name).read_bytes())
            engine.check_schema(new)
            after = engine(new)
            for role, state in product(roles, ("full",) if rec else ("full", "stop")):
                item = answer(rec, 18, role, state)
                ref, ordinary = item["horses"][-1], item["horses"][0]
                assert ref["band"] == "REF" and ref["evidence"] and ref[IDS] == []
                expect(after, item, "recovery" if rec else state, True)
                ref["audit"] = True
                expect(after, item, "true_allowed", True)
                ref["audit"] = False
                expect(after, item, "false_rejected", False)
                del ref["audit"]
                for h, key, value in ((ref, IDS, ["e"]), (ref, "evidence", []),
                                      (ordinary, IDS, []), (ordinary, IDS, ["e", "e"]),
                                      (ordinary, IDS, ["e", "f", "g"])):
                    saved = h[key]
                    h[key] = value
                    expect(after, item, "bad_horse", False)
                    h[key] = saved
                if rec:
                    continue
                for n in range(1, 5):
                    issues = [{"code": f"C{i}"} for i in range(n)]
                    valid = n <= (2 if role == "2nd" else 3)
                    expect(after, dict(item, validation_issues=issues),
                           "within_limit" if valid else "above_limit", valid)
                expect(after, dict(item, validation_issues=[{}]), "bad_issue", False)
                incomplete = deepcopy(item)
                del incomplete["validation_issues"]
                expect(after, incomplete, "missing_issue", False)


for args in product(DIALECT_CASES, (R24, V62), (False, True), (None, True, False)):
    check_pair(*args)
print("役割・枠・診断・参考馬・監査の複合検査", dict(counts), "不一致", dict(errors))
if errors:
    raise SystemExit(1)
assert counts == dict(old_valid=216, blocked=24, written=12, full=24, stop=24,
                      recovery=24, true_allowed=72, false_rejected=72, bad_horse=360,
                      within_limit=120, above_limit=72, bad_issue=48, missing_issue=48)
