"""旧版2種・3規格で入力の異常を通常と復旧の片方ずつに入れ、出力と原本を検査する。"""
from collections import Counter
from copy import deepcopy
from itertools import product
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path[:0] = [str(root / "schema"), str(root)]
from patch_ref import FILES, R24, V62, VERSION_KEYS, write_pair
from test_migration11 import source
from test_ref import DIALECT_CASES
from verify_62 import HORSE

checked, errors = Counter(), Counter()


def template(d, version, rec):
    doc = source(d, rec, "base")
    fields = doc["properties"]
    fields.update((key, {"const": val}) for key, val in zip(VERSION_KEYS, version))
    if rec:
        fields.update(rank_sources={}, ai_role={}, race_id={}, snapshot_hash={})
        doc["required"] = list(fields)
    for key in HORSE.split(","):
        if not rec or key not in ("public_candidate", "nonselect_reason"):
            fields["horses"]["items"]["properties"].setdefault(key, {})
    doc["examples"] = [{"$ref": "#missing", "type": "wrong", "pattern": "["}]
    doc[d[2]] = {"yes": True, "with/slash": {"type": "integer"}, "a%b": {},
                 "meta": {"const": {"$ref": "#missing"}, "readOnly": True}}
    if "2020-12" not in d[0]:
        # 各規格で未定義の語は、名前の宣言としては働かない。
        doc[d[2]]["wrong"] = {"$anchor" if d[2] == "definitions" else "$dynamicAnchor": "ghost"}
    return doc


def cases(d):
    uri, _, defs = d
    here = "#/properties/horses/items/properties/horse_no"
    target = {"$ref": here}
    normal = {
        "真偽スキーマ": {"$ref": f"#/{defs}/yes"},
        "ポインタ": {"$ref": f"#/{defs}/with~1slash"},
        "百分率": {"$ref": f"#/{defs}/a%25b"},
        "子要素再帰": {"oneOf": [{"type": "integer"}, {"type": "array", "items": target}]},
        "注釈": {"type": "integer", "examples": [{"$ref": "#bad"}],
                 "default": {"pattern": "["}, "patternProperties": {"^k$": True}},
    }
    invalid = {
        "参照先が例示": {"$ref": "#/examples/0"},
        "参照先が定数": {"$ref": f"#/{defs}/meta/const"},
        "参照先が真偽の注釈": {"$ref": f"#/{defs}/meta/readOnly"},
        "参照先が定義一覧": {"$ref": f"#/{defs}"},
        "不正な百分率": {"$ref": f"#/{defs}/a%b"},
        "空白の参照先": {"$ref": "bad path.json"},
        "anyOf循環": {"anyOf": [target, False]},
        "oneOf循環": {"oneOf": [{"allOf": [target]}, False]},
        "then循環": {"if": True, "then": target},
        "else循環": {"if": False, "else": target},
        "依存循環": {"dependencies" if defs == "definitions" else "dependentSchemas": {"x": target}},
        "pattern": {"pattern": "["},
        "patternProperties": {"patternProperties": {"*": {}}},
        "説明の型": {"description": False},
        "例示の型": {"examples": {}},
        "format": {"format": True},
        "読取専用": {"readOnly": "false"},
        "入れ子の規格": {"$schema": "https://example.invalid/bad"},
    }
    if "2020-12" not in uri:
        invalid["別規格の名前"] = {"$ref": "#ghost"}
    if defs != "definitions":
        invalid.update({"名前": {"$anchor": "1bad"}, "空の名前": {"$anchor": ""},
                        "名前付きID": {"$id": "#bad"}, "内容の型": {"contentSchema": 0},
                        "語彙の宣言": {"$vocabulary": {"urn:custom": "yes"}}})
        if "2020-12" in uri:
            normal["動的アンカー"] = {"$dynamicAnchor": "_name"}
            invalid.update({"動的アンカー": {"$dynamicAnchor": ":bad"},
                            "動的循環": {"$dynamicRef": here}})
        else:
            normal["名前の区切り"] = {"$anchor": "a:b"}
            invalid["再帰アンカー"] = {"$recursiveAnchor": "false"}
    return normal, invalid


def examine(d, version, rec):
    normal, invalid = cases(d)
    originals = [template(d, version, i) for i in (0, 1)]
    with TemporaryDirectory() as directory:
        src = Path(directory)
        for idx, (kind, rule) in enumerate([*normal.items(), *invalid.items()]):
            good = idx < len(normal)
            docs = deepcopy(originals)
            docs[rec]["properties"]["horses"]["items"]["properties"]["horse_no"] = rule
            before = {}
            for name, doc in zip(FILES, docs):
                before[name] = json.dumps(doc).encode("utf-8-sig")
                (src / name).write_bytes(before[name])
            dst = src / str(idx)
            if kind in ("ポインタ", "pattern", "参照先が例示"):
                run = subprocess.run([sys.executable, "-B", "-S", str(root / "schema" / "patch_ref.py"),
                                      "--strict", str(src), str(dst)], text=True, capture_output=True)
                ok = run.returncode == 0
                assert ok or (run.returncode == 2 and FILES[rec] in run.stderr and "Traceback" not in run.stderr), run
            else:
                try:
                    write_pair(src, dst, require_full=True, strict=True)
                except ValueError as exc:
                    assert FILES[rec] in str(exc), (kind, exc)
                    ok = False
                else:
                    ok = True
            assert all((src / f).read_bytes() == raw for f, raw in before.items())
            checked["両原本保持"] += 1
            if ok:
                assert sorted(p.name for p in dst.iterdir()) == sorted(FILES)
            else:
                assert not dst.exists()
            if ok != good:
                errors[kind] += 1
            elif good:
                output = json.loads((dst / FILES[rec]).read_bytes())
                # 全体の定義は各規格・各役の代表例で、差替えた欄は毎回照合する。
                if idx == 0 and version == R24:
                    d[1].check_schema(output)
                assert output["examples"] == docs[rec]["examples"]
                field = output["properties"]["horses"]["items"]["properties"]["horse_no"]
                d[1].check_schema(field)
                assert d[1](output).evolve(schema=field).is_valid(1)
                checked["正常移行"] += 1
            else:
                checked["異常で両方停止"] += 1


for args in product(DIALECT_CASES, (R24, V62), (0, 1)):
    examine(*args)
print("入力の参照・構文・規格", dict(checked), "不一致", sum(errors.values()), dict(errors))
assert not errors and checked["正常移行"] == 68 and checked["異常で両方停止"] == 276
