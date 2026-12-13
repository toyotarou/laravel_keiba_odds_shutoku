"""同じ凍結入力に対する、役割・停止と復旧、方針IDの共通条件を原本2本から確認。"""
from collections import Counter
from itertools import product
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit("実行例　python3 -B checks36/schema36.py .")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "checks35"))
from schema_extra import template, DIALECT_CASES, FILES, R24, V62, write_pair


def prop(**kw):
    return {"properties": kw}


def fixed(v):
    return {"const": v}


def roles(left, right):
    return {"if": prop(ai_role=fixed("1st")), "then": left, "else": right}


def examples(ok):
    # 片役だけでは成立する。共通の型と範囲で同じ識別子を指定できるか。
    return {
        "整数上下限": ({"type": "integer", "maximum": 7}, {"minimum": 7 if ok else 8}),
        "整数空区間": ({"type": "integer", "exclusiveMinimum": -2},
                       {"exclusiveMaximum": 0 if ok else -1}),
        "小数の端点": ({"type": "number", "maximum": 7.25},
                      {"exclusiveMinimum": 7 if ok else 7.25}),
        "倍数の境界": ({"type": "integer", "minimum": 6, "multipleOf": 4},
                      {"maximum": 8 if ok else 7}),
        "文字数": ({"type": "string", "minLength": 3}, {"maxLength": 3 if ok else 2}),
        "空文字列": ({"type": "string"}, {"maxLength": 1 if ok else 0}),
        "配列件数": ({"type": "array", "minItems": 2}, {"maxItems": 2 if ok else 1}),
        "オブジェクト": ({"type": "object", "required": ["a"]},
                       {"required": ["b"], "maxProperties": 2 if ok else 1}),
        "代替型": ({"type": ["integer", "null"], "minimum": 8},
                  {"maximum": 7, "not": {"type": "string" if ok else "null"}}),
    }


def originals(d, version, case, ok):
    a, b = [template(d, version, r) for r in (False, True)]
    ap, bp = a["properties"], b["properties"]
    if case in examples(ok):
        a["allOf"] = [roles(*(prop(mode_policy_id=x) for x in examples(ok)[case]))]
    elif case in ("anyOf", "oneOf"):
        a[case] = [prop(ai_role=fixed(r), race_id=fixed(rid))
                   for r, rid in (("1st", "阪神11R"), ("2nd", "阪神11R" if ok else "中京11R"))]
    elif case == "必須欄依存":
        ap["horses"]["minItems"] = 8
        bp["N"] = {}
        b["allOf"] = [{"if": {"required": ["horses"]},
                       "then": {"required": ["N"], **prop(N=fixed(8 if ok else 7))}}]
    elif case == "復旧ハッシュ":
        def digest(ch):
            return prop(snapshot_hash=fixed(ch*64))
        a["allOf"] = [roles(digest("a"), digest("b"))]
        b["allOf"] = [roles(digest("a" if ok else "b"), digest("a"))]
    elif case == "復旧頭数":
        ap["horses"].update(minItems=8, maxItems=8)
        bp["N"] = {}
        b["required"].append("N")
        b["allOf"] = [roles(prop(N=fixed(7)), prop(N=fixed(8 if ok else 9)))]
    elif case == "復旧馬番":
        ap["horses"].update(minItems=8, maxItems=8)
        def numbers(x):
            return prop(horses={"items": prop(horse_no={"minimum": x, "maximum": x+7})})
        a["allOf"] = [numbers(1)]
        b["allOf"] = [roles(numbers(9), numbers(1 if ok else 9))]
    elif case == "選出時だけの不一致":
        a["allOf"] = [{"if": prop(selection_enabled=fixed(True)),
                       "then": prop(race_id=fixed("阪神11R")), "else": prop(race_id=fixed("中京11R"))}]
        bp["race_id"] = fixed("阪神11R" if ok else "中京11R")
    elif case == "停止専用の復旧":
        a["allOf"] = [{"if": prop(selection_enabled=fixed(True)),
                       "then": prop(horses={"minItems": 8}), "else": prop(horses={"maxItems": 7})}]
        bp.update(N=fixed(7), mode_status={})
        b["required"] += ["N", "mode_status"]
        b["allOf"] = [roles(prop(mode_status=fixed("UNRESOLVED")), prop(N=fixed(6)))]
        if not ok:
            bp["ai_role"] = fixed("2nd")
    else:
        raise AssertionError(case)
    return a, b


def run():
    cases = (*examples(True), "anyOf", "oneOf", "必須欄依存", "復旧ハッシュ", "復旧頭数", "復旧馬番",
             "選出時だけの不一致", "停止専用の復旧")
    counts, errors = Counter(), Counter()
    with TemporaryDirectory() as tmp:
        src = Path(tmp) / "original"
        src.mkdir()
        for i, (d, version, case, ok) in enumerate(product(DIALECT_CASES, (R24, V62), cases, (True, False))):
            target = Path(tmp) / str(i)
            data = [json.dumps(x).encode() for x in originals(d, version, case, ok)]
            for key, raw in zip(FILES, data):
                (src / key).write_bytes(raw)
            try:
                write_pair(src, target, strict=True, require_full=True)
            except ValueError as exc:
                assert not target.exists()
                if ok and case not in errors:
                    print("正常例を拒否", d[0], case, exc)
                made = False
            else:
                assert sorted(p.name for p in target.iterdir()) == sorted(FILES)
                for key in FILES:
                    assert isinstance(json.loads((target / key).read_bytes()), dict)
                made = True
            assert data == [(src / key).read_bytes() for key in FILES]
            counts["原本保持"] += 1
            counts["作成" if made else "停止"] += 1
            if made != ok:
                errors[case] += 1
    print("方針ID・役割別分岐と復旧", dict(counts), "不一致", sum(errors.values()), dict(errors))
    return int(bool(errors) or counts["原本保持"] != 204)


if __name__ == "__main__":
    raise SystemExit(run())
