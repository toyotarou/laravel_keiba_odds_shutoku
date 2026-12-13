"""python3 -B check_state_extra.py 展開先。選出・停止を別々に検査し、件数依存の条件と区別する。"""
from collections import Counter
from itertools import product
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "schema"))
from patch_ref import FILES, V62, VERSION_KEYS
from test_migration11 import source, answer
from test_ref import DIALECT_CASES


def props(**fields):
    return {"properties": fields}


def cases(defs):
    on = props(selection_enabled={"const": True})
    off = props(selection_enabled={"const": False})
    empty = props(shortfalls={"maxItems": 0}, public_candidates={"const": []})
    cap = {"maxProperties": 22}
    ban = {"propertyNames": {"not": {"const": "validation_issues"}}}
    old = props(prompt_version={"maxLength": 57}, validation_issues={"minItems": 1, "maxItems": 2})
    def link(key):
        return {"$ref": f"#/{defs}/{key}"}

    # 選出可・停止の片側で必須23項目が成立しない。旧設定は診断省略で成立する。
    yield "block_active_name", {"if": off, "else": ban}
    yield "block_stopped_name", {"if": on, "else": ban}
    yield "block_stopped_cap", {"if": off, "then": cap}
    yield "block_nested_active", {"if": on, "then": {"if": off, "else": cap}}
    yield "block_link_stopped", {defs: {"zero": empty, "ban": ban}, "allOf": [
        {"if": on, "else": {"if": link("zero"), "then": link("ban")}}]}
    yield "block_link_active", {defs: {"on": on, "cap": cap},
                                "if": link("on"), "then": link("cap")}
    # 到達不能な拒否条件、診断・候補件数次第で真偽が変わる条件は一律停止しない。
    yield "unreachable", {"if": on, "then": {"if": off, "then": cap},
                          "else": {"if": empty, "else": ban}}
    yield "dynamic_diagnostics", {"if": {"allOf": [off, props(validation_issues={"minItems": 1})]},
                                  "then": cap}
    yield "dynamic_candidates", {"if": {"allOf": [on, props(public_candidates={"const": []})]},
                                 "then": ban}
    # 停止時だけ両配列が必ず空になる。旧版上限と診断下限だけを更新する。
    yield "nested_empty", {"if": on, "else": {"if": empty, "then": old, "else": cap}}
    yield "linked_empty", {defs: {"zero": empty, "old": old},
                           "if": {"allOf": [link("zero"), off]}, "then": link("old")}


def run(dialect, label, rule, stats):
    _, engine, defs = dialect
    with TemporaryDirectory() as tmp:
        src = Path(tmp)
        dst = src / "out"
        saved = {}
        for rec, filename in enumerate(FILES):
            doc = source(dialect, rec, "base")
            if not rec:
                doc.update(rule)
            engine.check_schema(doc)
            for role, state in product(("1st", "2nd"), ("full",) if rec else ("full", "stop")):
                old = answer(rec, 16, role, state)
                old.update(zip(VERSION_KEYS, V62))
                if not rec:
                    old.pop("validation_issues")
                engine(doc).validate(old)
                stats["old_ok"] += 1
            saved[filename] = json.dumps(doc).encode()
            (src / filename).write_bytes(saved[filename])

        p = subprocess.run([sys.executable, "-B", str(root / "schema/patch_ref.py"), str(src), str(dst)],
                           capture_output=True, text=True)
        assert all((src / name).read_bytes() == b for name, b in saved.items())
        if label.startswith("block_"):
            assert p.returncode == 2 and FILES[0] in p.stderr and not dst.exists(), (p.returncode, p.stderr)
            stats["stopped"] += 1
            return
        assert p.returncode == 0 and sorted(f.name for f in dst.iterdir()) == sorted(FILES), p.stderr
        stats["created"] += 1
        doc, rec = [json.loads((dst / f).read_bytes()) for f in FILES]
        for schema in (doc, rec):
            engine.check_schema(schema)
        if defs in rule:
            assert doc[defs] == rule[defs]
        validator = engine(doc)

        def verify(data, expected, tag):
            error = next(validator.iter_errors(data), None)
            assert (error is None) == expected, (tag, error and error.message[:120])
            stats["accepted" if expected else "rejected"] += 1

        for role in ("1st", "2nd"):
            engine(rec).validate(answer(True, 18, role, "full"))
            stats["recovery"] += 1
            for state in ("full", "short", "empty", "stop"):
                packet = answer(False, 18, role, state)
                verify(packet, not (state == "empty" and label == "dynamic_candidates"), state)
            packet = answer(False, 18, role, "stop")
            issue = answer(False, 18, role, "short")["validation_issues"]
            verify(dict(packet, validation_issues=issue), label != "dynamic_diagnostics", "診断1件")
            verify(dict(packet, shortfalls=[{}]), False, "停止時の不足あり")
            verify(dict(packet, public_candidates=[1]), False, "停止時の候補あり")
            if label in ("nested_empty", "linked_empty"):
                verify(dict(packet, validation_issues=issue * 3), False, "診断上限超過")
                verify(dict(packet, prompt_version=V62[1]), False, "旧版ID")


total = Counter()
failed = []
for d in DIALECT_CASES:
    for name, rule in cases(d[2]):
        try:
            run(d, name, rule, total)
        except AssertionError as e:
            print("不一致", d[0], name, str(e)[:200])
            failed.append(name)
print("選出状態別の上限・必須名・空配列", dict(total), "不一致", len(failed))
if failed:
    raise SystemExit(1)
assert total == dict(old_ok=198, stopped=18, created=15, recovery=30, accepted=138, rejected=96)
