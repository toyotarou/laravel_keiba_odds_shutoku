"""python3 -B checks29/check_state29.py 展開先
順位表の個別条件を保ち、目標頭数・役割枠に矛盾する候補数や不足帯数を推定から外す。
"""
from collections import Counter
from itertools import product
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import FILES, V62, VERSION_KEYS, normal_condition, write_pair
from test_migration11 import source, answer
from test_ref import DIALECT_CASES

counts, errors = Counter(), Counter()
TABLES = ("band_ranks", "evidence_band_ranks", "selection_ranks")


def fields(**values):
    return {"properties": values}


def check(key, ok):
    counts[key] += 1
    if not ok:
        errors[key] += 1


def limits(role, narrow):
    cap = 5 if role == "2nd" else 7
    for name, key, edge in (("target_count", "public_candidates", 4), ("role_cap", "shortfalls", 2)):
        yield {"if": fields(**{name: {"maximum": edge}}),
               "then": fields(**{key: {"maxItems": edge - int(narrow)}})}
    yield {"if": fields(shortfalls={"minItems": 1}),
           "then": fields(public_candidates={"maxItems": cap - 1 - int(narrow)})}


def cases(role, narrow):
    for name, band in zip(TABLES, "ABD", strict=True):
        rule = {"uniqueItems": True}
        if name != "band_ranks" or narrow:
            rule["items"] = ({"type": "integer", "minimum": 1, "maximum": 17 if narrow else 18}
                             if name != "selection_ranks" else
                             {"oneOf": [{"maximum": 9}, {"minimum": 11 if narrow else 10}]})
        yield fields(**{name: fields(**{band: rule})})
    yield from limits(role, narrow)


def test(dialect, role, pred, case):
    uri, engine, defs = dialect
    narrow = case == "partial"
    doc = source(dialect, False, "base")
    doc[defs] = {"guard": pred}
    guard = {"allOf": [fields(selection_enabled={"const": True}, ai_role={"const": role}),
                       {"$ref": f"#/{defs}/guard"}]}
    effect = {"maxProperties": 22} if case == "block" else fields(
        validation_issues={"minItems": 1, "maxItems": 2})
    if case == "both":
        effect["properties"]["prompt_version"] = {"maxLength": 57}
    doc["allOf"] = [{"if": guard, "then": effect} if role == "1st"
                    else {"if": {"not": guard}, "else": effect}]
    engine.check_schema(doc)
    old = answer(False, 16, role, "full")
    old.update(zip(VERSION_KEYS, V62))
    del old["validation_issues"]
    engine(doc).validate(old)
    for on in (True, False):
        actual = normal_condition(guard, doc, uri, enabled=on, role=role)
        expected = (None if narrow else True) if on else False
        check("判定", actual is expected)
    with TemporaryDirectory() as directory:
        src = Path(directory)
        dst = src / "pair"
        data = [json.dumps(obj).encode() for obj in (doc, source(dialect, True, "base"))]
        for name, raw in zip(FILES, data, strict=True):
            (src / name).write_bytes(raw)
        try:
            write_pair(src, dst, require_full=True)
        except ValueError as err:
            assert case == "block" and "maxProperties" in str(err) and role in str(err), str(err)
            check("上限22で両方停止", not dst.exists())
            return
        finally:
            assert all((src / name).read_bytes() == raw for name, raw in zip(FILES, data, strict=True))
        if case == "block":
            check("上限22で両方停止", False)
            return
        out = json.loads((dst / FILES[0]).read_bytes())
        assert out[defs] == doc[defs]
        engine.check_schema(out)
        new = engine(out)
    for state in ("full", "empty", "short", "stop"):
        packet = answer(False, 18, role, state)
        applies = state != "stop" and engine(pred).is_valid(packet)
        for size in (0, 1, 2, 3):
            item = dict(packet, validation_issues=[{"code": str(i)} for i in range(size)])
            issue = next(new.iter_errors(item), None)
            if applies and (size > 2 or (narrow and size == 0)):
                detail = "上限" if size else "個別下限"
                check(detail, issue is not None and issue.json_path == "$.validation_issues"
                      and issue.validator == ("maxItems" if size else "minItems"))
            else:
                check("正常", issue is None)


for d, r in product(DIALECT_CASES, ("1st", "2nd")):
    uri, engine, _ = d
    # 3表の全帯で、特定馬番だけの条件と空配列に限った条件を独立に照合する。
    for name, band, on in product(TABLES, "ABD", (True, False)):
        for elem in (True, False, {"enum": list(range(1, 19))}, {"minimum": 2}, {"maximum": 17}):
            pred = fields(**{name: fields(**{band: {"items": elem, "uniqueItems": True}})})
            validator = engine(pred)
            possible = {validator.is_valid({name: {band: a}}) for a in ([], [1], [18], [1, 18])}
            needed = possible.pop() if len(possible) == 1 else None
            check("順位表", normal_condition(pred, {}, uri, enabled=on, role=r) is needed)
    for kind in ("block", "both", "partial"):
        for predicate in cases(r, kind == "partial"):
            test(d, r, predicate, kind)
print("順位表と役割枠の連動条件", dict(counts), "不一致", dict(errors))
assert not errors
assert counts["判定"] == 216 and counts["順位表"] == 540 and counts["上限22で両方停止"] == 36
assert counts["正常"] + counts["個別下限"] + counts["上限"] == 1152
