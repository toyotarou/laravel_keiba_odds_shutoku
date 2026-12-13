"""修正版37　通常の両役と復旧に共通の方針IDが必要。原本と出力先も検査。"""
from collections import Counter
from itertools import product
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit("実行例　python3 -B checks37/schema37.py .")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "checks35"))
from schema_extra import template, DIALECT_CASES, FILES, R24, V62, write_pair


def examples(ok, dialect):
    # 右側の制約を満たす境界値を残すか、ちょうど外す。二進浮動小数の積算は使わない。
    prefix = "prefixItems" if "2020-12" in dialect else "items"
    extra = "items" if prefix == "prefixItems" else "additionalItems"
    return {
        "十進の間隔": ({"type": "number", "minimum": 0.21, "multipleOf": 0.2},
                         {"maximum": 0.4 if ok else 0.39}),
        "複数の倍数": ({"type": "number", "minimum": 0.01, "multipleOf": 0.12},
                         {"multipleOf": 0.18, "maximum": 0.36 if ok else 0.35}),
        "整数と小数の倍数": ({"type": "integer", "minimum": 1, "multipleOf": 0.6},
                               {"maximum": 3 if ok else 2}),
        "広い整数範囲": ({"type": "integer", "minimum": 1, "multipleOf": 500},
                           {"maximum": 500 if ok else 499}),
        "負の開区間": ({"type": "number", "exclusiveMinimum": -0.6, "multipleOf": 0.1},
                         {"exclusiveMaximum": -0.49 if ok else -0.5}),
        "ゼロのみ": ({"type": "number", "exclusiveMinimum": -0.01, "multipleOf": 0.1},
                       {"exclusiveMaximum": 0.01, "not": {"const": 1 if ok else 0}}),
        "型の禁止": ({"type": "string"}, {"not": {"type": "integer" if ok else "string"}}),
        "代替型": ({"type": ["integer", "string"], "minimum": 7},
                     {"not": {"type": "string"}, "maximum": 7 if ok else 6}),
        "整数除外": ({"type": "number", "minimum": 1, "multipleOf": 0.5},
                     {"not": {"type": "integer"}, "maximum": 1.5 if ok else 1.4}),
        "整数除外と上限なし": ({"type": "number", "minimum": 1, "multipleOf": 0.5 if ok else 2},
                                {"not": {"type": "integer"}}),
        "整数除外と両側無限": ({"type": "number", "multipleOf": 0.1 if ok else 0.4},
                                {"multipleOf": 0.5, "not": {"type": "integer"}}),
        "配列要素": ({"const": [9]}, {"items": {"maximum": 9 if ok else 8}}),
        "JSONの重複": ({"enum": [[1, True if ok else 1.0]]}, {"uniqueItems": True}),
        "配列の位置": ({"const": ["id", 9]},
                        {prefix: [{"type": "string"}], extra: {"maximum": 9 if ok else 8}}),
        "配列の包含": ({"const": [2, 3]}, {"contains": {"const": 2 if ok else 1}}),
    }


def run():
    errors, counts = Counter(), Counter()
    with TemporaryDirectory() as tmp:
        src = Path(tmp) / "original"
        src.mkdir()
        for d, version, ok in product(DIALECT_CASES, (R24, V62), (True, False)):
            for name, (left, right) in examples(ok, d[0]).items():
                normal, recovery = [template(d, version, r) for r in (False, True)]
                if version == R24:
                    normal["allOf"] = [{"if": {"properties": {"ai_role": {"const": "1st"}}},
                                        "then": {"properties": {"mode_policy_id": left}},
                                        "else": {"properties": {"mode_policy_id": right}}}]
                else:
                    normal["properties"]["mode_policy_id"] = left
                    recovery["properties"]["mode_policy_id"] = right
                    recovery["required"].append("mode_policy_id")
                data = [json.dumps(x).encode() for x in (normal, recovery)]
                for file, raw in zip(FILES, data):
                    (src / file).write_bytes(raw)
                out = Path(tmp) / str(counts["原本保持"])
                try:
                    write_pair(src, out, strict=True, require_full=True)
                except ValueError as exc:
                    assert not out.exists()
                    if ok and not errors[name]:
                        print("正常例を拒否", name, d[0], exc)
                    made = False
                else:
                    assert sorted(p.name for p in out.iterdir()) == sorted(FILES)
                    for file in FILES:
                        assert isinstance(json.loads((out / file).read_bytes()), dict)
                    made = True
                assert data == [(src / file).read_bytes() for file in FILES]
                counts["原本保持"] += 1
                counts["作成" if made else "停止"] += 1
                if made != ok:
                    errors[name] += 1
    print("方針IDの型・倍数・配列", dict(counts), "不一致", sum(errors.values()), dict(errors))
    return int(bool(errors) or counts["原本保持"] != 180)


if __name__ == "__main__":
    raise SystemExit(run())
