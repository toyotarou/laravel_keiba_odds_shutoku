"""日本語や記号を含む定義名をURIにしたときも、同じ定義だけを参照する。"""
from collections import Counter
from copy import deepcopy
from itertools import product
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory
from urllib.parse import quote

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root/"schema"))
from patch_ref import FILES, ROW_FIELDS, R24, V62, V621, VERSION_KEYS, write_pair
from test_migration11 import source
from test_ref import DIALECT_CASES


def template(d, ver, rec):
    doc = source(d, rec, "base")
    p = doc["properties"]
    for k, v in zip(VERSION_KEYS, ver):
        p[k] = {"const":v}
    if rec:
        p.update(rank_sources={}, ai_role={}, race_id={}, snapshot_hash={})
        doc["required"] = list(p)
    for k in ROW_FIELDS:
        p["horses"]["items"]["properties"].setdefault(k, {})
    return doc


def link(defs, name):
    return "#/" + quote(defs) + "/" + quote(name.replace("~", "~0").replace("/", "~1"))


counts, errors = Counter(), Counter()
with TemporaryDirectory() as tmp:
    src = Path(tmp) / "原本"
    src.mkdir()
    for d, ver, rec in product(DIALECT_CASES, (R24,V62), (0,1)):
        defs = d[2]
        for label, name, field in [
            ("日本語", "版 識別", "schema_version"), ("文字の%を二重変換しない", "版%20名", "prompt_version"),
            ("スラッシュとチルダ", "出走/一覧~1", "horses"), ("既存の参照", "abc", "horses"),
            ("馬行の列挙", "帯 1", "band"), ("連鎖", "グループ", "scores"),
            ("参照なし", "missing", "schema_version"), ("不正な%", "bad", "horses"),
            ("不正なUTF8", "bad", "prompt_version"), ("循環", "親", "schema_version")]:
            docs = [template(d,ver,i) for i in (0,1)]
            doc = docs[rec]
            p = doc["properties"]
            if field in ("band", "scores"):
                p = p["horses"]["items"]["properties"]
            expected = label not in ("参照なし", "不正な%", "不正なUTF8", "循環")
            doc[defs] = {name: p[field], "版 名": False}
            path = link(defs,name)
            if label == "既存の参照":
                path = f"#/{defs}/{name}"
            if label == "連鎖":
                doc[defs]["点数上限"] = {"$ref":path}
                path = link(defs, "点数上限")
            if label == "参照なし":
                path = link(defs, "別の定義")
            if label == "不正な%":
                path += "%"
            if label == "不正なUTF8":
                path += "%FF"
            if label == "循環":
                doc[defs][name] = {"$ref":path}
            p[field] = {"$ref":path}
            before = [json.dumps(item).encode("utf-8-sig") for item in docs]
            for key, data in zip(FILES,before):
                (src/key).write_bytes(data)
            dst = Path(tmp)/str(sum(counts.values()))
            try:
                write_pair(src, dst, require_full=True, strict=True)
            except ValueError as exc:
                assert FILES[rec] in str(exc), exc
                ok = False
                assert not dst.exists()
            else:
                ok = True
                result = json.loads((dst/FILES[rec]).read_bytes())
                assert result[defs] == doc[defs]
                assert tuple(result["properties"][k]["const"] for k in VERSION_KEYS) == V621
                row = result["properties"]["horses"]["items"]
                assert "REF" in row["properties"]["band"]["enum"]
                assert sorted(t.name for t in dst.iterdir()) == sorted(FILES)
            assert [(src/k).read_bytes() for k in FILES] == before
            counts["正常" if expected else "異常"] += 1
            if ok != expected:
                errors[label] += 1
print("文書内の定義参照・原本保持", dict(counts), "合計", sum(counts.values()), "不一致", sum(errors.values()), dict(errors))
assert not errors and counts == {"正常":72, "異常":48}
