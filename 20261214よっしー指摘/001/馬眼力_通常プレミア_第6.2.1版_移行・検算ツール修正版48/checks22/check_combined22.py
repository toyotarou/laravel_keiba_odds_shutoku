"""修正版22。選出枠・診断・根拠件数・監査を同じ移行元に重ね、ファイルを再読込して検査する。"""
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


def settings(d, recovery, original_ids):
    doc = source(d, recovery, "base")
    defs = d[2]
    for k, value in zip(VERSION_KEYS, original_ids):
        doc["properties"][k]["const"] = value
    row = doc["properties"]["horses"]["items"]
    row["properties"]["audit"] = {"type": "boolean"}
    eligible = {"properties": {"eligibility": {"const": "ELIGIBLE"},
                               "evidence": {"type": "array", "not": {"maxItems": 0}}}}
    audit = {"required": ["audit"], "properties": {"audit": {"const": True}}}
    doc[defs] = {"ordinary": {"if": eligible, "then": {"properties": {
        IDS: {"minItems": 1, "maxItems": 2, "uniqueItems": True}}}}}
    row["allOf"].append({
        "if": {"not": {"allOf": [audit, eligible]}},
        "then": {"$ref": f"#/{defs}/ordinary"},
        "else": {"properties": {IDS: {"minItems": 2}}},
    })
    if not recovery:
        # 「選出可かつ全体枠がある」か「役割枠が0で両枠がnull」は全回答で成立。
        on = {"properties": {"selection_enabled": {"const": True},
                             "role_cap": {"type": "integer", "exclusiveMinimum": 0, "maximum": 7},
                             "quota": {"type": "object", "required": ["A", "B", "D"]},
                             "role_quota": {"not": {"type": "null"}},
                             "allocation_mode": {"enum": ["FIRM", "MIXED", "VOLATILE"]}}}
        off = {"properties": {"selection_enabled": {"const": False},
                              "role_cap": {"const": 0}, "quota": {"type": "null"},
                              "role_quota": {"const": None}, "shortfalls": {"const": []},
                              "public_candidates": {"not": {"contains": {}}}}}
        doc.update({"if": {"anyOf": [on, off]}, "then": {"maxProperties": 23}})
        doc[defs]["limits"] = {"properties": {
            "prompt_version": {"maxLength": 57},
            "validation_issues": {"minItems": 1, "maxItems": 2, "items": {"required": ["code"]}},
        }}
        doc["allOf"] = [{
            "if": {"allOf": [{"not": on}, off]},
            "then": {"$ref": f"#/{defs}/limits"}, "else": {"$ref": f"#/{defs}/limits"},
        }]
    return doc


def check(d, original_ids, counts):
    uri, engine, defs = d
    with TemporaryDirectory() as tmp:
        src = Path(tmp)
        out = src / "result"
        old = [settings(d, rec, original_ids) for rec in (False, True)]
        for rec, name in enumerate(FILES):
            engine.check_schema(old[rec])
            for role, state in product(("1st", "2nd"), ("full",) if rec else ("full", "stop")):
                prev = answer(rec, 16, role, state)
                prev.update(zip(VERSION_KEYS, original_ids))
                if not rec:
                    del prev["validation_issues"]
                engine(old[rec]).validate(prev)
                counts["old"] += 1
            (src / name).write_text(json.dumps(old[rec]), encoding="utf-8")
        saved = [(src / name).read_bytes() for name in FILES]
        write_pair(src, out, require_full=True)
        counts["written"] += 1
        assert sorted(p.name for p in out.iterdir()) == sorted(FILES)
        for rec, name in enumerate(FILES):
            new = json.loads((out / name).read_bytes())
            engine.check_schema(new)
            assert new[defs] == old[rec][defs]
            v = engine(new)
            states = ("full",) if rec else ("full", "short", "stop")
            for n, role, state in product((16, 17, 18), ("1st", "2nd"), states):
                item = answer(rec, n, role, state)
                v.validate(item)
                counts["recovery" if rec else "normal"] += 1
                if n > 16:
                    modified = deepcopy(item)
                    ref = modified["horses"][-1]
                    assert ref["band"] == "REF" and ref["evidence"] and ref[IDS] == []
                    ref["audit"] = False
                    v.validate(modified)
                    counts["audit_off"] += 1
                    ref["audit"] = True
                    assert not v.is_valid(modified)
                    counts["audit_blocked"] += 1
                if not rec:
                    for issues in ([{}], [{"code": "TEST"}] * 3):
                        assert not v.is_valid(dict(item, validation_issues=issues))
                        counts["bad_issues"] += 1
        # 上限だけを22にした場合は通常と復旧をどちらも出力しない。
        bad = deepcopy(old[0])
        bad["then"]["maxProperties"] = 22
        assert saved == [(src / n).read_bytes() for n in FILES]
        (src / FILES[0]).write_text(json.dumps(bad), encoding="utf-8")
        failed = src / "blocked"
        try:
            write_pair(src, failed, require_full=True)
        except ValueError as exc:
            assert FILES[0] in str(exc) and "maxProperties" in str(exc) and not failed.exists(), exc
            counts["blocked_pairs"] += 1
        else:
            raise AssertionError("上限22の設定を出力しました")


total = Counter()
for dialect, ids in product(DIALECT_CASES, (V62, R24)):
    check(dialect, ids, total)
print("選出枠・診断・根拠件数・監査の同時移行", dict(total))
assert total == dict(old=36, written=6, normal=108, recovery=36, audit_off=96,
                     audit_blocked=96, bad_issues=216, blocked_pairs=6)
