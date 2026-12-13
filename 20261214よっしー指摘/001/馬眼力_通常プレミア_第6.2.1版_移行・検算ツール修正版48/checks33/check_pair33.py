"""共通の頭数と全馬の配置・配分で通常／復旧の2本が同時に使えるかを検算する。"""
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


def change(d, docs, name, ok):
    normal, rec = docs
    a, b = [doc["properties"] for doc in docs]
    def rows(p, *rules):
        key = "prefixItems" if "2020-12" in d[0] else "items"
        p["horses"].setdefault("allOf", []).append({key: list(rules)})
    def require(**columns):
        for col in columns:
            if col not in rec["required"]:
                rec["required"].append(col)
        b.update(columns)

    if name == "後続行の型":
        # 通常の2行目は任意だが、復旧の頭数と組み合わせて必要になる。
        rows(a, {}, {"properties": {"score_status": {"type": "integer"}}})
        require(N={"const": 1 if ok else 2})
    elif name == "後続行の上限":
        rows(b, {}, {}, {"maxProperties": 17})
        a["horses"]["minItems"] = 2 if ok else 3
    elif name == "後続行の点数":
        rows(a, {}, {"properties": {"scores": {"properties": {"V5": {"const": 5}}}}})
        b["horses"]["minItems"] = 1 if ok else 2
    elif name == "配列長の否定":
        a["horses"]["not"] = {"maxItems": 6}
        b["horses"]["maxItems"] = 7 if ok else 6
    elif name == "配列長の選択":
        a["horses"]["anyOf"] = [{"maxItems": 6}, {"minItems": 13}]
        require(N={"const": 13 if ok else 7})
    elif name == "一帯の実頭数":
        rows(a, *[{"properties": {"band": {"enum": ["A"]}}}] * 7)
        a["horses"]["maxItems"] = 7
        b["horses"]["minItems"] = 6 if ok else 7
    elif name == "二帯の実頭数":
        rows(b, *[{"properties": {"band": {"enum": ["A", "B"]}}}] * 13)
        b["horses"]["maxItems"] = 13
        a["horses"]["minItems"] = 12 if ok else 13
    elif name == "同じ馬番の帯":
        a["horses"].update(minItems=7, maxItems=7)
        def horse(i, band):
            return {"properties": {"horse_no": {"const": i}, "band": {"enum": [band]}}}
        rows(a, horse(18, "A"), horse(5, "B"))
        rows(b, horse(5, "B" if ok else "A"), horse(18, "A" if ok else "B"))
    elif name == "配分の欄数":
        a["quota"] = {"maxProperties": 3 if ok else 2}
    elif name == "配分の帯名":
        a["role_quota"] = {"propertyNames": {"enum": list("ABD" if ok else "ABC")}}
    elif name == "凍結時刻":
        require(input_freeze_at={"const": "09:00" if ok else "\u200b　"})
    elif name == "任意の識別欄":
        b["input_freeze_at"] = {"const": ""}
        if not ok:
            rec["required"].append("input_freeze_at")
    elif name == "役割と枠":
        a["horses"]["minItems"] = 16
        require(selection_enabled={"const": True}, ai_role={"const": "2nd"},
                role_cap={"const": 5 if ok else 7})
    elif name == "停止時の枠":
        require(selection_enabled={"const": False}, role_quota={"const": None if ok else dict(A=1, B=0, D=0)})
    elif name == "配分モード":
        a["allocation_mode"] = {"pattern": "^FIRM$"}
        require(selection_enabled={"const": True}, allocation_mode={"const": "FIRM" if ok else "VOLATILE"})
    elif name == "正式判定":
        a["mode"] = {"const": "FIRM"}
        require(mode_status={"const": "CONFIRMED" if ok else "PROVISIONAL"})
    elif name == "暫定のS":
        a["mode_status"] = {"const": "PROVISIONAL"}
        require(S={"const": None if ok else 0})
    elif name == "収集時のモデル版":
        require(model_version={"const": None if ok else "old"})
    elif name == "任意の配分":
        a["mode"] = {"const": "FIRM"}
        b["mode"] = {"const": "MIXED"}
        if not ok:
            rec["required"].append("mode")
    elif name == "役割別の頭数":
        normal["allOf"] = [{"if": {"properties": {"ai_role": {"const": "1st"}}},
                            "then": {"properties": {"horses": {"minItems": 14}}}}]
        require(N={"const": 14 if ok else 13})
    elif name == "役割別のモード":
        normal["allOf"] = [{"if": {"properties": {"ai_role": {"const": "2nd"}}},
                            "then": {"properties": {"allocation_mode": {"enum": ["FIRM", None]}}}}]
        require(selection_enabled={"const": True}, allocation_mode={"const": "FIRM" if ok else "MIXED"})
    else:
        raise AssertionError(name)


labels = ("後続行の型", "後続行の上限", "後続行の点数", "配列長の否定", "配列長の選択",
          "一帯の実頭数", "二帯の実頭数", "同じ馬番の帯", "配分の欄数", "配分の帯名",
          "凍結時刻", "任意の識別欄", "役割と枠", "停止時の枠", "配分モード", "正式判定",
          "任意の配分", "役割別の頭数", "役割別のモード", "暫定のS", "収集時のモデル版")
stats, errors = Counter(), Counter()
with TemporaryDirectory() as temp:
    src = Path(temp) / "入力"
    src.mkdir()
    for d, version, name, ok in product(DIALECT_CASES, (R24, V62), labels, (False, True)):
        docs = [template(d, version, rec) for rec in (False, True)]
        change(d, docs, name, ok)
        before = [json.dumps(doc).encode() for doc in docs]
        for file, blob in zip(FILES, before):
            (src / file).write_bytes(blob)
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
print("頭数・位置別の必須欄・所属帯・凍結条件", dict(stats), "不一致", sum(errors.values()), dict(errors))
assert not errors and stats == {"原本保持": 252, "正常移行": 126, "両方停止": 126}
