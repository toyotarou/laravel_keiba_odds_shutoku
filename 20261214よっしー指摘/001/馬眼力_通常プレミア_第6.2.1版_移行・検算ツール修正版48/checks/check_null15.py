"""python3 -B checks/check_null15.py <展開先>。選出停止用の null 分岐と共有定義を3規格で照合。"""
from collections import Counter
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory
import json
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from test_ref import DIALECT_CASES
from test_migration11 import answer, source
from patch_ref import FILES, V62, VERSION_KEYS, write_pair

FIELDS = ("quota", "role_quota", "allocation_mode")
COMBINATIONS = ("oneOf", "anyOf")
NULLS = (
    {"type": ["null"]}, {"type": ["null"], "const": None},
    {"type": ["null"], "enum": [None]}, {"type": ["null"], "enum": [None], "const": None},
    {"type": "null"}, {"type": "null", "const": None}, {"enum": [None]}, {"const": None},
)
# いずれもスキーマとしては正当。null 専用でない、制約が矛盾、または両側が null。
UNSAFE = (
    {"type": ["null", "boolean"]}, {"enum": [None, False]}, {"type": ["null"], "const": 0},
    {"type": ["null"], "enum": [False]}, {"type": ["null"], "not": {"const": None}},
    {"const": None, "enum": [False]},
)
SAMPLES = [answer(False, 16, role, state) for role, state in product(("1st", "2nd"), ("ok", "stop"))]


def rule(doc, defs, key, keyword, shared, null, implicit=False, duplicate=False):
    mode = key == "allocation_mode"
    kind = "string" if mode else "object"
    active = ({"pattern": "^(FIRM|MIXED|VOLATILE)$"} if mode else {
        "required": ["A", "B", "D"], "additionalProperties": False,
        "properties": {k: {"type": "integer", "minimum": 0} for k in "ABD"},
    })
    if not implicit:
        active["type"] = [kind]
    if duplicate:
        active = {"const": None}
    choices = [active, null]
    if shared:
        for i, branch in enumerate(choices):
            ref = key + str(i)
            doc.setdefault(defs, {})[ref] = branch
            choices[i] = {"$ref": f"#/{defs}/{ref}", "description": "利用箇所"}
        choices.reverse()
    entry = {keyword: choices}
    if implicit:
        entry["type"] = [kind]
        doc["required"].remove(key)
    doc["properties"][key] = entry


def migrate(d, doc, reject=None):
    with TemporaryDirectory() as folder:
        src = Path(folder)
        dst = src / "converted"
        originals = {src / f: json.dumps(s, ensure_ascii=False).encode()
                     for f, s in zip(FILES, (doc, source(d, True, "base")))}
        for path, raw in originals.items():
            path.write_bytes(raw)
        try:
            write_pair(src, dst, require_full=True)
        except ValueError as exc:
            if not reject:
                raise
            assert reject in str(exc) and FILES[0] in str(exc) and not dst.exists(), str(exc)
            return
        finally:
            assert all(p.read_bytes() == raw for p, raw in originals.items())
        assert not reject, f"{reject} の曖昧な制約を見逃しました"
        assert {p.name for p in dst.iterdir()} == set(FILES)
        return [json.loads((dst / name).read_bytes()) for name in FILES]


def valid(d, keyword, shared, idx, counts):
    _, engine, defs = d
    doc = source(d, False, "base")
    implicit = idx in (2, 3, 6, 7)
    for key in FIELDS:
        rule(doc, defs, key, keyword, shared, NULLS[idx], implicit)
    engine.check_schema(doc)
    before = engine(doc)
    for data in SAMPLES:
        old = {**data, **dict(zip(VERSION_KEYS, V62))}
        del old["validation_issues"]
        if implicit and not data["selection_enabled"]:
            for k in FIELDS:
                del old[k]
        before.validate(old)
        counts["old"] += 1
    new, rec = migrate(d, doc)
    engine.check_schema(new)
    assert new.get(defs) == doc.get(defs)
    assert all(keyword in new["properties"][k] for k in FIELDS)
    counts["pairs"] += 1
    validator = engine(new)
    for data in SAMPLES:
        validator.validate(data)
        on = data["selection_enabled"]
        counts["on" if on else "off"] += 1
        for key in FIELDS:
            missing = dict(data)
            del missing[key]
            assert not validator.is_valid(missing)
            counts["bad"] += 1
            if key == "allocation_mode":
                values = [None, "UNKNOWN"] if on else ["UNKNOWN", False]
            elif on:
                values = [None, {"A": 1}, dict(A=1, B=-1, D=1), dict(A=1, B=2, D=1, REF=0)]
            else:
                values = [{}, dict(A=1, B=2, D=1)]
            for value in values:
                assert not validator.is_valid({**data, key: value}), (key, value)
                counts["bad"] += 1
    engine(rec).validate(answer(True, 16, "1st", "ok"))
    counts["recovery"] += 1


def main():
    counts = Counter()
    for d, keyword, shared in product(DIALECT_CASES, COMBINATIONS, (False, True)):
        for idx in range(len(NULLS)):
            valid(d, keyword, shared, idx, counts)
        for key, idx in product(FIELDS, range(len(UNSAFE) + 1)):
            doc = source(d, False, "base")
            duplicate = idx == len(UNSAFE)
            shape = NULLS[0] if duplicate else UNSAFE[idx]
            rule(doc, d[2], key, keyword, shared, shape, duplicate=duplicate)
            d[1].check_schema(doc["properties"][key])
            migrate(d, doc, reject=key)
            counts["stopped"] += 1
    assert counts == dict(pairs=96, old=384, on=192, off=192, bad=4224, recovery=96, stopped=252), counts
    print("停止用 null 分岐の照合に成功", dict(counts))


if __name__ == "__main__":
    main()
