"""同じ凍結入力で両役の転記欄と通常・復旧の馬番／所属が同時に成立するかを検算。"""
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


def template(d, version, rec):
    doc = source(d, rec, "base")
    p = doc["properties"]
    for name, value in zip(VERSION_KEYS, version):
        p[name] = {"const": value}
    if rec:
        p.update(rank_sources={}, race_id={}, ai_role={}, snapshot_hash={})
        doc["required"] = list(p)
    for name in ROW_FIELDS:
        p["horses"]["items"]["properties"].setdefault(name, {})
    return doc


def inputs(d, version, case, ok):
    normal, rec = [template(d, version, r) for r in (False, True)]
    a, b = [doc["properties"] for doc in (normal, rec)]

    def roles(one, two, enabled=None):
        rule = {"if": {"properties": {"ai_role": {"const": "1st"}}},
                "then": {"properties": one}, "else": {"properties": two}}
        if enabled is not None:
            rule = {"if": {"properties": {"selection_enabled": {"const": enabled}}}, "then": rule}
        normal["allOf"] = [rule]

    def rows(p, data):
        keyword = "prefixItems" if "2020-12" in d[0] else "items"
        p["horses"].update(maxItems=len(data), minItems=len(data))
        p["horses"]["allOf"] = [{keyword: [
            {"properties": {"horse_no": {"enum": ns}, "band": {"enum": bands}}} for ns, bands in data]}]

    if case == "両役のレースID":
        roles({"race_id": {"enum": ["阪神11R", "中京11R"]}},
              {"race_id": {"const": "中京11R" if ok else "中山11R"}})
    elif case == "復旧と両役の共通ID":
        roles({"race_id": {"enum": ["a", "b"]}}, {"race_id": {"enum": ["b", "c"]}})
        b["race_id"] = {"enum": ["a", "b" if ok else "c"]}
    elif case == "両役の状態":
        roles({"mode_status": {"const": "CONFIRMED"}},
              {"mode_status": {"const": "CONFIRMED" if ok else "PROVISIONAL"}})
    elif case == "正式判定と暫定":
        roles({"mode": {"const": "UNKNOWN" if ok else "FIRM"}},
              {"mode_status": {"const": "PROVISIONAL"}})
    elif case == "方針ID":
        roles({"mode_policy_id": {"const": "現行"}},
              {"mode_policy_id": {"const": "現行" if ok else "旧式"}})
    elif case == "数値の方針ID":
        roles({"mode_policy_id": {"enum": [7, 8]}},
              {"mode_policy_id": {"const": 8 if ok else 9}})
    elif case == "停止時の転記目標":
        roles({"target_count": {"const": 0}}, {"target_count": {"const": 0 if ok else None}}, False)
    elif case == "停止時の配分モード":
        roles({"allocation_mode": {"enum": ["FIRM", None]}},
              {"allocation_mode": {"const": "FIRM" if ok else "MIXED"}}, False)
    elif case == "停止時の頭数":
        roles({"horses": {"minItems": 14}}, {"horses": {"maxItems": 14 if ok else 13}}, False)
        # 復旧は選出時の7頭だけ。通常の停止時は14頭でもよい。
        b.update(N={"const": 7}, selection_enabled={"const": True})
        rec["required"].extend(["N", "selection_enabled"])
    elif case == "停止時専用の復旧":
        # 復旧を7頭の停止時に限定しても、通常の選出時には8頭以上を受け付けられる。
        normal["allOf"] = [{"if": {"properties": {"selection_enabled": {"const": True}}},
                            "then": {"properties": {"horses": {"minItems": 8}}},
                            "else": {"properties": {"horses": {"maxItems": 7 if ok else 6}}}}]
        b.update(N={"const": 7}, selection_enabled={"const": False})
        rec["required"].extend(["N", "selection_enabled"])
    elif case == "役別ハッシュ":
        roles({"snapshot_hash": {"const": "a"*64}}, {"snapshot_hash": {"const": "b"*64}})
        b["ai_role"] = {"const": "2nd"}
        b["snapshot_hash"] = {"const": ("b" if ok else "a")*64}
    elif case == "組合せから決まる所属":
        # 通常では1・2番がA、3番が唯一のB。復旧の2番目は1番の重複を避ける。
        fixed = [([n], ["A"]) for n in (4, 5, 6, 18)]
        rows(a, [([1], ["A"]), ([2], ["A"]), ([3], ["A", "B"])] + fixed)
        rows(b, fixed + [([1], ["A"]), ([1, 2 if ok else 3], ["A"]), ([2, 3], ["A", "B"])])
    elif case == "複数候補と帯の組合せ":
        # 両方の1・2行目で1、2番を使い切る。復旧で3番をBにすると通常のBと競合。
        fixed = [([n], ["A"]) for n in (4, 5, 6, 18)]
        rows(a, [([1, 2], ["A"]), ([1, 2], ["B"]), ([1, 3], ["A", "B"])] + fixed)
        rows(b, fixed + [([1, 2], ["A"]), ([1, 2], ["A", "B"]), ([1, 3], ["A" if ok else "B"])])
    else:
        raise AssertionError(case)
    return normal, rec


cases = ("両役のレースID", "復旧と両役の共通ID", "両役の状態", "正式判定と暫定", "方針ID",
         "数値の方針ID", "停止時の転記目標", "停止時の配分モード", "停止時の頭数",
         "停止時専用の復旧", "役別ハッシュ", "組合せから決まる所属", "複数候補と帯の組合せ")
stats, errors = Counter(), Counter()
with TemporaryDirectory() as temp:
    src = Path(temp) / "原本"
    src.mkdir()
    for d, version, name, ok in product(DIALECT_CASES, (R24, V62), cases, (False, True)):
        before = [json.dumps(doc).encode() for doc in inputs(d, version, name, ok)]
        for filename, blob in zip(FILES, before):
            (src / filename).write_bytes(blob)
        with TemporaryDirectory(dir=temp) as folder:
            dst = Path(folder) / "設定"
            try:
                write_pair(src, dst, strict=True, require_full=True)
            except ValueError as exc:
                assert not dst.exists(), (name, exc)
                if ok:
                    print("正常例の拒否", name, exc)
                written = False
            else:
                assert sorted(f.name for f in dst.iterdir()) == sorted(FILES)
                written = True
        assert before == [(src / f).read_bytes() for f in FILES]
        stats["原本保持"] += 1
        if ok == written:
            stats["正常移行" if ok else "両方停止"] += 1
        else:
            errors[name] += 1
print("同一の凍結入力を使う両役の判定・馬番と帯の対応", dict(stats), "不一致", sum(errors.values()), dict(errors))
assert not errors and stats == {"原本保持": 156, "正常移行": 78, "両方停止": 78}
