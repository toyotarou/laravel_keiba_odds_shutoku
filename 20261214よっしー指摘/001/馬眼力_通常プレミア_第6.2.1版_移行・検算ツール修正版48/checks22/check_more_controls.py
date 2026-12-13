"""python3 -B check_more_controls.py 展開先
枠の状態に応じて必ず成立する条件と、一部の配分だけで成立する条件を区別する。
旧設定と回答は合成。原本は一時ディレクトリ内だけに作る。
"""
import json
import sys
from collections import Counter
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import FILES, VERSION_KEYS, R24, write_pair
from test_migration11 import source, answer
from test_ref import DIALECT_CASES


def fields(**items):
    return {"properties": items}


def cases(defs):
    active = fields(selection_enabled={"const": True})
    stopped = fields(selection_enabled={"const": False})
    floor = fields(role_cap={"type": "integer", "minimum": 1, "maximum": 7})
    positive = {"not": fields(role_cap={"const": 0})}
    empty = fields(role_cap={"enum": [0]}, quota={"type": "null"}, role_quota={"const": None})
    objects = fields(quota={"type": "object"}, role_quota={"not": {"const": None}})
    cap = {"maxProperties": 22}
    old = fields(prompt_version={"maxLength": 57},
                 validation_issues={"minItems": 1, "maxItems": 2,
                                    "items": {"type": "object", "required": ["code"]}})
    yield "limit_active", {"if": {"allOf": [active, floor, objects]}, "then": cap}, "block"
    yield "limit_stop", {"if": {"anyOf": [active, positive]}, "else": cap}, "block"
    yield "limit_ref", {defs: {"stopped": empty},
                        "if": stopped, "then": {"if": {"$ref": "#/" + defs + "/stopped"}, "then": cap}}, "block"
    # 双方で到達不能な上限。停止時の0を真偽値 false と同一視しない。
    impossible = {"anyOf": [{"allOf": [active, empty]}, {"allOf": [stopped, floor]},
                            fields(role_cap={"const": False})]}
    yield "unreachable", {"if": impossible, "then": cap}, "allow"
    yield "active_not", {"if": {"not": {"allOf": [positive, objects]}}, "else": old}, "active"
    yield "stopped_all", {"if": {"allOf": [stopped, empty]}, "then": old}, "stopped"
    # 停止時の任意欄を新版で必須にしたときは、矛盾を残したまま書き出さない。
    for key, rule in (("role_cap", {"minimum": 1}), ("quota", {"type": "object"}),
                      ("role_quota", {"type": "object"})):
        yield "legacy_" + key, {"if": stopped, "then": fields(**{key: rule})}, "legacy"
    # 枠がちょうど5のときだけ診断を1件求める個別指定。正常な2ndは枠5、1stは枠7。
    special = {"allOf": [active, fields(role_cap={"const": 5})]}
    yield "only_five", {"if": special, "then": fields(validation_issues=old["properties"]["validation_issues"])}, "five"


def exercise(dialect, label, extra, mode, totals):
    _, engine, defs = dialect
    with TemporaryDirectory() as tmp:
        root = Path(tmp)
        dst = root / "new"
        saved = {}
        for rec, name in enumerate(FILES):
            doc = source(dialect, rec, "base")
            for key, value in zip(VERSION_KEYS, R24):
                doc["properties"][key]["const"] = value
            if not rec:
                doc.update(extra)
                if mode == "legacy":
                    doc["required"].remove(label.removeprefix("legacy_"))
            engine.check_schema(doc)
            before = engine(doc)
            for role, state in product(("1st", "2nd"), ("full",) if rec else ("full", "stop")):
                old = answer(rec, 16, role, state)
                old.update(zip(VERSION_KEYS, R24))
                if not rec:
                    del old["validation_issues"]
                    if mode == "legacy" and state == "stop":
                        del old[label.removeprefix("legacy_")]
                before.validate(old)
                totals["old_ok"] += 1
            saved[name] = json.dumps(doc).encode()
            (root / name).write_bytes(saved[name])

        try:
            write_pair(root, dst, require_full=True)
        except ValueError as exc:
            assert mode in ("block", "legacy") and not dst.exists() and FILES[0] in str(exc), str(exc)
            totals["blocked_" + mode] += 1
            return
        finally:
            assert all((root / f).read_bytes() == raw for f, raw in saved.items())
        assert mode != "block", "上限22の設定を出力"
        assert sorted(p.name for p in dst.iterdir()) == sorted(FILES)
        normal, recovery = [json.loads((dst / f).read_bytes()) for f in FILES]
        for schema in (normal, recovery):
            engine.check_schema(schema)
        if defs in extra:
            assert normal[defs] == extra[defs]
        validator = engine(normal)
        totals["written"] += 1
        issue = answer(False, 18, "1st", "short")["validation_issues"]

        def check(packet, valid, reason):
            error = next(validator.iter_errors(packet), None)
            assert (error is None) == valid, (reason, error and (error.json_path, error.validator))
            totals["accepted" if valid else "rejected"] += 1

        for role in ("1st", "2nd"):
            engine(recovery).validate(answer(True, 18, role, "full"))
            totals["recovery"] += 1
            for state in ("full", "stop"):
                a = answer(False, 18, role, state)
                on = state == "full"
                five = mode == "five" and a["role_cap"] == 5
                check(a, not five, (role, state, "診断なし"))
                check(dict(a, validation_issues=issue), True, "診断あり")
                if five or mode == ("active" if on else "stopped"):
                    for entries, valid in ((issue * 2, True), (issue * 3, False), ([{}], False)):
                        check(dict(a, validation_issues=entries), valid, "診断の上限と形式")
                if mode == "allow":
                    for cap in ((0, 8, False) if on else (1, False)):
                        check(dict(a, role_cap=cap), False, "役割枠の異常")
                    for key in ("quota", "role_quota"):
                        check(dict(a, **{key: None if on else {}}), False, "配分の型違い")


total = Counter()
failures = []
for dialect in DIALECT_CASES:
    for case in cases(dialect[2]):
        try:
            exercise(dialect, *case, total)
        except AssertionError as exc:
            failures.append(case[0])
            print("不一致", dialect[0], case[0], str(exc)[:160])
print("枠の否定・重複・任意欄・診断条件", dict(total), "不一致", len(failures))
if failures:
    raise SystemExit(1)
assert total["old_ok"] == 180 and total["blocked_block"] == 9
assert total["written"] + total["blocked_legacy"] == 21
