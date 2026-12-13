"""修正版19。配列の件数・内容によって変わる制限を残し、確定する条件だけを移す。"""
from collections import Counter
from pathlib import Path
from tempfile import TemporaryDirectory
import json
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1] if len(sys.argv) > 1 else ".").resolve()
sys.path.insert(0, str(root / "schema"))
from patch_ref import FILES, V62, VERSION_KEYS, write_pair
from test_migration11 import source, answer
from test_ref import DIALECT_CASES

X, Y = "validation_issues", "shortfalls"


def guard(rule):
    return {"required": [X], "properties": {X: rule}}


def forbid(field):
    return {"propertyNames": {"not": {"const": field}}}


def settings(dialect):
    defs = dialect[2]
    link = {"$ref": f"#/{defs}/alias", "description": "診断の型"}
    fixed = guard(link)
    limit = {"properties": {"prompt_version": {"maxLength": 57}, X: {"minItems": 1}}}
    ranges = [{"maxItems": 2}, {"minItems": 3}]
    item = {"contains": {"properties": {"code": {"const": "BLOCK"}}, "required": ["code"]}}
    # 期待値は配列長0, 1, 2, 3, 1の順。最後の1件だけ code=BLOCK。
    # None は全ての正しい応答を禁止するため、設定2ファイルとも出力しない。
    return [
        ("全件を覆う排他的な区間", {"if": guard({"oneOf": ranges}), "then": False}, None),
        ("重なる区間の和", {"if": guard({"anyOf": [{"maxItems": 2}, {"minItems": 2}]}),
                          "then": forbid(Y)}, None),
        ("注釈付きの二段参照", {"if": fixed, "then": False}, None),
        # Draft 7は $ref の隣の制限を無視。後続2規格は同時に適用する。
        ("参照の隣の下限", {"if": guard({**link, "minItems": 2}), "then": False},
         None if defs == "definitions" else "11001"),
        ("必須欄の名前が全経路で禁止", {"anyOf": [forbid(X), forbid(Y)]}, None),
        ("不成立が確定した条件のelse", {"if": {"not": fixed}, "else": limit}, "11111"),
        ("参照を使った成立条件", {"if": fixed, "then": limit}, "11111"),
        ("必須欄の名前を許す経路", {"anyOf": [forbid(X), forbid("legacy")]}, "11111"),
        ("任意欄だけに依存", {"if": {"required": ["legacy"]}, "then": limit}, "11111"),
        ("区間の隙間", {"if": guard({"anyOf": [{"maxItems": 1}, {"minItems": 3}]}),
                      "then": False}, "00100"),
        ("排他的な区間の重なり", {"if": guard({"oneOf": [{"maxItems": 2}, {"minItems": 2}]}),
                              "then": False}, "00100"),
        ("件数で変わる項目名の禁止", {"if": guard({"minItems": 2}), "then": forbid(Y)}, "11001"),
        ("内容で変わる最低件数", {"if": guard(item), "then": {"properties": {Y: {"minItems": 1}}}},
         "11110"),
    ]


def check(dialect, label, rule, expected, counts):
    uri, engine, defs = dialect
    normal, recovery = [source(dialect, rec, "base") for rec in (False, True)]
    normal["properties"]["legacy"] = {"type": "boolean"}
    normal[defs] = {
        "alias": {"$ref": f"#/{defs}/list", "title": "配列の定義"},
        "list": {"type": "array", "minItems": 0},
    }
    normal["allOf"] = [rule]
    with TemporaryDirectory() as tmp:
        src, dst = Path(tmp), Path(tmp) / "out"
        inputs = {}
        for rec, (name, doc) in enumerate(zip(FILES, (normal, recovery))):
            engine.check_schema(doc)
            old = answer(bool(rec), 16, "1st", "full")
            old.update(zip(VERSION_KEYS, V62))
            if not rec:
                del old[X]
            engine(doc).validate(old)
            inputs[name] = json.dumps(doc).encode()
            (src / name).write_bytes(inputs[name])
        try:
            write_pair(src, dst, require_full=True)
        except ValueError as exc:
            assert expected is None and not dst.exists() and FILES[0] in str(exc), (uri, label, str(exc))
            counts["出力前停止"] += 1
            return
        finally:
            assert all((src / k).read_bytes() == raw for k, raw in inputs.items())
        assert expected is not None, (uri, label, "矛盾する設定を出力しました")
        assert sorted(p.name for p in dst.iterdir()) == sorted(FILES)
        migrated, restored = [json.loads((dst / name).read_bytes()) for name in FILES]
        assert migrated[defs] == normal[defs]
        for doc in (migrated, restored):
            engine.check_schema(doc)
        engine(restored).validate(answer(True, 18, "2nd", "full"))
        counts["正常移行"] += 1
        validator = engine(migrated)
        packet = answer(False, 18, "1st", "full")
        for index, n in enumerate((0, 1, 2, 3, 1)):
            packet[X] = [{"code": "BLOCK" if index == 4 else f"OK{i}"} for i in range(n)]
            allowed = expected[index] == "1"
            error = next(validator.iter_errors(packet), None)
            assert (error is None) == allowed, (uri, label, index, str(error)[:200])
            counts["正常回答受理" if allowed else "禁止回答拒否"] += 1
        packet[X] = [{"code": f"OK{i}"} for i in range(expected.index("1"))]
        validator.validate(packet)
        for missing in (X, Y):
            assert not validator.is_valid({k: v for k, v in packet.items() if k != missing})


if __name__ == "__main__":
    total = Counter()
    for d in DIALECT_CASES:
        for case in settings(d):
            check(d, *case, total)
    print("配列条件と旧制限の保持", dict(total), "全構成で原本不変")
    assert total == dict(出力前停止=13, 正常移行=26, 正常回答受理=93, 禁止回答拒否=37)
