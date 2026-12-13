"""python3 -B check_protect20.py 展開先。条件別の枠・上限・診断内容と移行停止を検査する。"""
from collections import Counter
from pathlib import Path
from tempfile import TemporaryDirectory
import json
import subprocess
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "schema"))
from patch_ref import FILES, V62, VERSION_KEYS
from test_migration11 import source, answer
from test_ref import DIALECT_CASES

X = "validation_issues"
Y = "shortfalls"
arr = {"type": "array", "items": {"type": "object"}}
empty_or_more = {"type": "array", "anyOf": [{"const": []}, {"minItems": 1}]}
boolean = {"type": "boolean"}


def guard(flag, items):
    return {"required": ["selection_enabled", X],
            "properties": {"selection_enabled": flag, X: items}}


def branch(active):
    # 旧版IDと最低件数の更新後も、役割枠・配分・診断上限・型の独自条件は残す。
    return {"properties": {
        "prompt_version": {"maxLength": 57},
        X: {"minItems": 1, "maxItems": 2, "items": {"required": ["code"]}},
        "role_cap": {"enum": [5, 7]} if active else {"const": 0},
        "allocation_mode": {"const": "MIXED" if active else None},
    }}


def settings():
    banned = {"propertyNames": {"not": {"const": X}}}
    limit = {"maxProperties": 22}
    # 末尾2件は実際の診断の件数・内容で変わる制約。常時成立と誤認してはならない。
    content = {"type": "array", "items": {"type": "object", "required": ["code"],
               "properties": {"code": {"const": "INFO"}}}}
    return {
        "enabled_objects": {"if": guard({"const": True}, arr),
                            "then": branch(True), "else": branch(False)},
        "disabled_union": {"if": guard({"const": False}, empty_or_more),
                           "then": branch(False), "else": branch(True)},
        "stop_cap": {"if": guard(boolean, arr), "then": limit},
        "stop_name": {"if": {"not": guard(boolean, empty_or_more)}, "else": banned},
        "nonempty": {"if": guard({"const": True}, {"minItems": 1}),
                     "then": {"properties": {Y: {"minItems": 1}}}},
        "content": {"if": guard(boolean, content),
                    "else": {"properties": {Y: {"minItems": 1}}}},
    }


def check(dialect, label, rule):
    uri, engine, _ = dialect
    docs = [source(dialect, rec, "base") for rec in (False, True)]
    docs[0]["allOf"] = [rule]
    counts = Counter()
    with TemporaryDirectory() as tmp:
        src = Path(tmp)
        dst = src / "out"
        originals = {}
        for rec, (filename, doc) in enumerate(zip(FILES, docs)):
            engine.check_schema(doc)
            for role in ("1st", "2nd"):
                capped = label.startswith("stop_")
                a = answer(rec, 16, role, "full" if rec or capped else "short")
                a.update(zip(VERSION_KEYS, V62))
                if not rec and capped:
                    a.pop(X)
                engine(doc).validate(a)
                counts["old_ok"] += 1
            originals[filename] = json.dumps(doc).encode()
            (src / filename).write_bytes(originals[filename])
        run = subprocess.run([sys.executable, "-B", str(root / "schema/patch_ref.py"),
                              str(src), str(dst)], capture_output=True, text=True)
        assert all((src / name).read_bytes() == raw for name, raw in originals.items())
        if label.startswith("stop_"):
            assert run.returncode == 2 and FILES[0] in run.stderr and not dst.exists(), (uri, label, run.stderr)
            counts["stopped"] += 1
            return counts
        assert run.returncode == 0, (uri, label, run.stderr)
        assert sorted(p.name for p in dst.iterdir()) == sorted(FILES)
        normal, rec = [json.loads((dst / n).read_bytes()) for n in FILES]
        for doc in (normal, rec):
            engine.check_schema(doc)
        counts["created"] += 1
        checker = engine(normal)

        def verify(packet, expected, tag):
            error = next(checker.iter_errors(packet), None)
            assert (error is None) == expected, (uri, label, tag, error and error.message[:150])
            counts["valid"] += int(expected)
            counts["rejected"] += int(not expected)

        for role in ("1st", "2nd"):
            engine(rec).validate(answer(True, 18, role, "full"))
            counts["recovery"] += 1
            if label in ("nonempty", "content"):
                plain = answer(False, 18, role, "full")
                verify(plain, True, "empty")
                verify(answer(False, 18, role, "short"), True, "short")
                for code in ("INFO", "ERROR"):
                    verify(dict(plain, validation_issues=[{"code": code}]),
                           label == "content" and code == "INFO", code)
                continue
            for state in ("full", "short", "stop"):
                a = answer(False, 18, role, state)
                verify(a, True, state)
                verify(dict(a, validation_issues=[{"code": "INFO"}] * 2), True, "maximum")
                verify(dict(a, validation_issues=[{"code": "INFO"}] * 3), False, "over_maximum")
                verify(dict(a, validation_issues=[{"reason": "コード欠落"}]), False, "missing_code")
                verify(dict(a, allocation_mode="FIRM"), False, "wrong_mode")
                verify(dict(a, role_cap=4), False, "wrong_cap")
                verify(dict(a, prompt_version=V62[1]), False, "wrong_version")
        return counts


if __name__ == "__main__":
    total, failed = Counter(), []
    for label, rule in settings().items():
        group = Counter()
        for dialect in DIALECT_CASES:
            try:
                group.update(check(dialect, label, rule))
            except AssertionError as exc:
                print("不一致", label, dialect[0], str(exc)[:230])
                failed.append(label)
        print(label, dict(group), flush=True)
        total.update(group)
    print("TOTAL", dict(total), "不一致", len(failed))
    if failed:
        raise SystemExit(1)
    assert total == dict(old_ok=72, stopped=6, created=12, recovery=24, valid=102, rejected=198)
