"""通常と復旧の片方ずつは成立しても、同じ凍結入力に使えない設定の移行を止める。"""
from collections import Counter
from itertools import product
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化を解除してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root/"schema"))
from patch_ref import FILES, ROW_FIELDS, R24, V62, VERSION_KEYS, write_pair
from test_migration11 import source
from test_ref import DIALECT_CASES


def build(d, ver, rec):
    s = source(d, rec, "base")
    p = s["properties"]
    for k, val in zip(VERSION_KEYS, ver):
        p[k] = {"const": val}
    if rec:
        p.update(rank_sources={}, ai_role={}, race_id={}, snapshot_hash={})
        s["required"] = list(p)
    for k in ROW_FIELDS:
        p["horses"]["items"]["properties"].setdefault(k, {})
    return s


def change(d, docs, case, ok):
    n, r = docs
    a, b = n["properties"], r["properties"]
    if case == "頭数":
        a["horses"]["minItems"] = 16
        b["horses"]["maxItems"] = 16 if ok else 15
    elif case == "頭数参照":
        n.setdefault(d[2], {})["size"] = {"minItems": 13}
        a["horses"]["allOf"] = [{"$ref": "#/"+d[2]+"/size"}]
        r.setdefault("allOf", []).append({"properties":{"horses":{"maxItems":13 if ok else 12}}})
    elif case == "馬番集合":
        a["horses"]["minItems"] = 5
        for p, start in ((a, 1), (b, 3 if ok else 4)):
            p["horses"]["items"]["properties"]["horse_no"] = {"enum": list(range(start,start+7))}
    elif case == "馬番の個数":
        a["horses"]["minItems"] = 7
        b["horses"]["items"]["properties"]["horse_no"] = {"minimum":12 if ok else 13}
    elif case == "識別子":
        a["race_id"] = {"anyOf":[{"const":"R1"},{"const":"R2"}]}
        b["race_id"] = {"enum":["R3", "R1" if ok else "R4"]}
    elif case == "識別子の参照":
        a["race_id"] = {"pattern": "^R[1-3]$"}
        r.setdefault(d[2], {})["id"] = {"const": "R3" if ok else "R4"}
        b["race_id"] = {"$ref": "#/"+d[2]+"/id"}
    elif case == "識別子の長さ":
        a["race_id"] = {"maxLength":12}
        b["race_id"] = {"minLength":12 if ok else 13}
    elif case == "凍結ハッシュ":
        a["snapshot_hash"] = {"enum":["a"*64,"b"*64]}
        b["snapshot_hash"] = {"const": ("b" if ok else "c")*64}
    elif case == "任意欄":
        # 省略が許される欄を、両方に必須な項目として扱わない。
        r["required"].remove("race_id")
        a["race_id"] = {"const":"R1"}
        b["race_id"] = {"const":"R2"}
    elif case == "限定条件":
        a["horses"]["minItems"] = 14
        r.setdefault("allOf", []).append({"if":{"properties":{"ai_role":{"const":"1st"}}},
                                          "then":{"properties":{"horses":{"maxItems":13}}}})
    else:
        raise AssertionError(case)


stats, miss = Counter(), Counter()
pairs = [(case, ok) for case in ("頭数","頭数参照","馬番集合","馬番の個数","識別子","識別子の参照","識別子の長さ","凍結ハッシュ")
         for ok in (True,False)] + [("任意欄",True), ("限定条件",True)]
with TemporaryDirectory() as folder:
    src = Path(folder)/"入力"
    src.mkdir()
    for i, (d, ver, (case, ok)) in enumerate(product(DIALECT_CASES, (R24,V62), pairs)):
        docs = [build(d, ver, rec) for rec in (False,True)]
        change(d, docs, case, ok)
        blobs = [json.dumps(x).encode() for x in docs]
        for path, blob in zip(FILES,blobs):
            (src/path).write_bytes(blob)
        out = Path(folder)/str(i)
        try:
            write_pair(src, out, strict=True, require_full=True)
        except ValueError as exc:
            assert not out.exists(), (case,exc)
            written = False
        else:
            assert all((out/f).is_file() for f in FILES)
            written = True
        assert blobs == [(src/f).read_bytes() for f in FILES]
        stats["原本保持"] += 1
        if written != ok:
            miss[case] += 1
        else:
            stats["正常移行" if ok else "両方停止"] += 1
print("通常と復旧の共通の凍結条件", dict(stats), "不一致", sum(miss.values()), dict(miss))
assert not miss and stats == {"原本保持":108, "正常移行":60, "両方停止":48}
