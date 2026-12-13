"""通常・復旧の共通頭数、同一の馬番集合、必須の識別欄と配分を3規格・2版で確認。"""
from collections import Counter
from itertools import product
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "schema"))
from patch_ref import FILES, ROW_FIELDS, R24, V62, VERSION_KEYS, write_pair
from test_migration11 import source
from test_ref import DIALECT_CASES


def template(d, ver, rec):
    doc = source(d, rec, "base")
    p = doc["properties"]
    for name, value in zip(VERSION_KEYS, ver):
        p[name] = {"const": value}
    if rec:
        p.update(rank_sources={}, race_id={}, ai_role={}, snapshot_hash={})
        doc["required"] = list(p)
    for name in ROW_FIELDS:
        p["horses"]["items"]["properties"].setdefault(name, {})
    return doc


def change(d, docs, case, ok):
    normal, rec = docs
    a, b = [doc["properties"] for doc in docs]
    dep = "dependencies" if d[2] == "definitions" else "dependentSchemas"

    def positions(p, rows):
        key = "prefixItems" if "2020-12" in d[0] else "items"
        p["horses"].setdefault("allOf", []).append({
            key: [{"properties": {"horse_no": {"enum": values}}} for values in rows]})

    if case == "共通頭数と目標":
        a["target_count"] = {"const": 7}
        b["horses"]["maxItems"] = 16 if ok else 15
    elif case == "共通頭数と枠":
        a["quota"] = {"properties": {"D": {"const": 1}}}
        b["horses"]["maxItems"] = 13 if ok else 12
    elif case == "目標と馬番数":
        a["target_count"] = {"minimum": 6}
        b["horses"]["items"]["properties"]["horse_no"] = {"maximum": 14 if ok else 13}
    elif case == "両役のモード":
        # 16頭の本人A枠を3に固定すると、1stは混戦か荒れ、2ndは本命しか残らない。
        a["horses"]["minItems"] = 16
        a["role_quota"] = {"properties": {"A": {"enum": [3, 5] if ok else [3]}}}
    elif case == "明示頭数":
        a["horses"]["minItems"] = 10
        b["N"] = {"enum": [0, 10 if ok else 9]}
        rec["required"].append("N")
    elif case == "任意の頭数":
        b["N"] = {"const": 0}
        if not ok:
            rec["required"].append("N")
    elif case == "馬番順不同":
        a["horses"].update(minItems=3, maxItems=3)
        positions(a, [[1], [4], [18]])
        positions(b, [[18], [1], [4 if ok else 5]])
    elif case == "重複回避":
        b["horses"].update(minItems=4, maxItems=4)
        positions(a, [[1, 2], [2, 3], [1, 3] if ok else [2], [4, 5]])
        positions(b, [[4], [3], [2], [1 if ok else 5]])
    elif case == "同じ馬番しかない":
        b["horses"]["minItems"] = 3
        positions(a, [[1, 2], [1, 2], [1, 3] if ok else [1, 2]])
    elif case == "任意の後続行":
        b["horses"]["minItems"] = 2 if ok else 3
        positions(a, [[1], [4], [1]])
    elif case == "馬番の参照":
        a["horses"].update(minItems=2, maxItems=2)
        positions(b, [[1], [2]])
        normal[d[2]] = {"second": {"const": 2 if ok else 3}}
        key = "prefixItems" if "2020-12" in d[0] else "items"
        a["horses"]["allOf"] = [{key: [{}, {"properties": {"horse_no": {"$ref": f"#/{d[2]}/second"}}}]}]
    elif case == "依存する頭数":
        a["horses"]["minItems"] = 12
        rec[dep] = {"horses": {"properties": {"horses": {"maxItems": 12 if ok else 11}}}}
    elif case == "依存して必須になるID":
        rec["required"].remove("race_id")
        a["race_id"] = {"const": "東京10"}
        b["race_id"] = {"const": "東京11"}
        rec["dependencies" if dep == "dependencies" else "dependentRequired"] = {
            "任意欄" if ok else "horses": ["race_id"]}
    elif case == "依存するハッシュ":
        a["snapshot_hash"] = {"const": "a"*64}
        rec[dep] = {"horses": {"properties": {"snapshot_hash": {"const": ("a" if ok else "b")*64}}}}
    else:
        raise AssertionError(case)


labels = ("共通頭数と目標", "共通頭数と枠", "目標と馬番数", "両役のモード", "明示頭数", "任意の頭数",
          "馬番順不同", "重複回避", "同じ馬番しかない", "任意の後続行", "馬番の参照",
          "依存する頭数", "依存して必須になるID", "依存するハッシュ")
stats, errors = Counter(), Counter()
with TemporaryDirectory() as folder:
    src = Path(folder) / "入力"
    src.mkdir()
    for i, (d, ver, label, ok) in enumerate(product(DIALECT_CASES, (R24, V62), labels, (False, True))):
        docs = [template(d, ver, rec) for rec in (False, True)]
        change(d, docs, label, ok)
        raw = [json.dumps(doc).encode() for doc in docs]
        for name, blob in zip(FILES, raw):
            (src / name).write_bytes(blob)
        dst = Path(folder) / str(i)
        try:
            write_pair(src, dst, strict=True, require_full=True)
        except ValueError as exc:
            assert not dst.exists(), (label, exc)
            if ok:
                print("正常例の拒否", label, exc)
            written = False
        else:
            assert sorted(x.name for x in dst.iterdir()) == sorted(FILES)
            for name in FILES:
                json.loads((dst / name).read_bytes())
            written = True
        assert raw == [(src / name).read_bytes() for name in FILES]
        stats["原本保持"] += 1
        if ok != written:
            errors[label] += 1
        else:
            stats["正常移行" if ok else "両方停止"] += 1
print("共通頭数・位置別馬番と必須の依存条件", dict(stats), "不一致", sum(errors.values()), dict(errors))
assert not errors and stats == {"原本保持": 168, "正常移行": 84, "両方停止": 84}
