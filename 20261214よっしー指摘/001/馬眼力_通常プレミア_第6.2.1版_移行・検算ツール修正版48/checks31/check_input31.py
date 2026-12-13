"""通常・復旧の必須識別欄と、頭数・役割・判定が同時に成立するかを原本2種・3規格で照合。"""
from collections import Counter
from itertools import product
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化を解除してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "schema"))
from patch_ref import FILES, ROW_FIELDS, R24, V62, VERSION_KEYS, write_pair
from test_migration11 import source
from test_ref import DIALECT_CASES


def template(d, version, recovery):
    doc = source(d, recovery, "base")
    fields = doc["properties"]
    for key, value in zip(VERSION_KEYS, version):
        fields[key] = {"const": value}
    if recovery:
        fields.update(rank_sources={}, race_id={}, snapshot_hash={}, ai_role={})
        doc["required"] = list(fields)
    for key in ROW_FIELDS:
        fields["horses"]["items"]["properties"].setdefault(key, {})
    doc[d[2]] = {"digest": {"const": "af"*32}, "bad": {"const": "GG"*32},
                 "target": {"maximum": 5}}
    return doc


def cases(d, rec):
    def link(name):
        return {"$ref": f"#/{d[2]}/{name}"}

    good = {
        "識別子": {"race_id": {"enum": ["", "中山11"]}, "snapshot_hash": link("digest")},
        "参照先の和": {"snapshot_hash": {"anyOf": [link("bad"), link("digest")]}},
        "形式と否定": {"snapshot_hash": {"not": link("bad"), "pattern": "^[a-f0-9]{64}$"}},
    }
    bad = {
        "空白だけ": {"race_id": {"const": "　\u200b"}},
        "長さ": {"race_id": {"minLength": 8, "allOf": [{"maxLength": 7}]}},
        "識別子空": {"race_id": {"maxLength": 0}},
        "不正なハッシュ": {"snapshot_hash": {"const": "Z"*64}},
        "ハッシュの長さ": {"snapshot_hash": {"oneOf": [{"const": "f"*63}, {"const": "b"*65}]}},
        "共有先の形式": {"snapshot_hash": link("bad")},
        "ハッシュの否定": {"snapshot_hash": {"allOf": [link("digest"), {"not": link("digest")}]}},
    }
    if rec:
        good.update({"役割省略可": {"ai_role": False}})
        bad.update({"役割の型": {"ai_role": {"type": "boolean"}},
                    "役割の値": {"ai_role": {"enum": ["first", "second"]}}})
    else:
        good.update({
            "境界の13頭": {"horses": {"minItems": 13, "maxItems": 13}, "target_count": link("target")},
            "頭数と枠": {"horses": {"minItems": 16}, "target_count": {"const": 7},
                        "quota": {"properties": {"D": {"const": 1}}}},
            "暫定": {"mode_status": {"const": "PROVISIONAL"}, "mode": {"const": "UNKNOWN"}},
            "停止可": {"mode_status": {"enum": ["UNRESOLVED", "CONFIRMED"]}},
            "両役の配分": {"role_quota": {"properties": {"A": {"minimum": 4}}}},
            "欠測を許可": {"target_count": {"enum": [7, None]}, "horses": {"minItems": 16}},
        })
        bad.update({
            "16頭の目標上限": {"horses": {"minItems": 16}, "target_count": link("target")},
            "13頭以下の目標下限": {"horses": {"maxItems": 13}, "target_count": {"minimum": 7}},
            "1頭の目標": {"horses": {"maxItems": 1}, "target_count": {"minimum": 2}},
            "必ず選出不能": {"mode_status": {"const": "UNRESOLVED"}},
            "暫定なのに確定": {"mode_status": {"const": "PROVISIONAL"}, "mode": {"const": "FIRM"}},
            "暫定と長さ": {"mode_status": {"enum": ["PROVISIONAL", "UNRESOLVED"]}, "mode": {"minLength": 8}},
            "判定値空白": {"mode": {"enum": [" ", "\u200b"]}},
            "判定状態": {"mode_status": {"maxLength": 0}},
            "学習段階": {"learning_stage": {"type": "integer"}},
            "全体D枠": {"quota": {"properties": {"D": {"minimum": 2}}}},
            "本人B枠": {"role_quota": {"properties": {"B": {"minimum": 4}}}},
            "2ndのA枠": {"role_quota": {"properties": {"A": {"minimum": 5}}}},
            "頭数とD枠": {"horses": {"maxItems": 12}, "quota": {"properties": {"D": {"const": 1}}}},
            "全体枠と本人枠": {"quota": {"properties": {"D": {"const": 1}}},
                           "role_quota": {"properties": {"D": {"const": 0}}}},
        })
    for ok, group in ((True, good), (False, bad)):
        for name, props in group.items():
            yield name, props, ok


counts, errors = Counter(), Counter()
with TemporaryDirectory() as temp:
    src = Path(temp) / "原本"
    src.mkdir()
    for d, ver, rec in product(DIALECT_CASES, (R24, V62), (0, 1)):
        for label, props, expected in cases(d, rec):
            docs = [template(d, ver, i) for i in (0, 1)]
            doc = docs[rec]
            if label == "役割省略可":
                doc["required"].remove("ai_role")
            for name, value in props.items():
                if name == "horses":
                    doc["properties"][name].update(value)
                else:
                    doc["properties"][name] = value
            before = [json.dumps(item).encode("utf-8-sig") for item in docs]
            for name, raw in zip(FILES, before):
                (src / name).write_bytes(raw)
            dst = Path(temp) / f"出力{counts['原本保持']}"
            if label in ("16頭の目標上限", "識別子空"):
                test = subprocess.run([sys.executable, "-B", "-S", str(root/"schema"/"patch_ref.py"),
                                       "--strict", str(src), str(dst)], text=True, capture_output=True)
                ok = test.returncode == 0
                assert ok or (test.returncode == 2 and FILES[rec] in test.stderr and "Traceback" not in test.stderr)
            else:
                try:
                    write_pair(src, dst, require_full=True, strict=True)
                except ValueError as exc:
                    assert FILES[rec] in str(exc), (label, exc)
                    ok = False
                else:
                    ok = True
            assert [(src / n).read_bytes() for n in FILES] == before
            counts["原本保持"] += 1
            if ok:
                assert sorted(p.name for p in dst.iterdir()) == sorted(FILES)
                result = json.loads((dst/FILES[rec]).read_bytes())
                assert result[d[2]] == doc[d[2]]
                if label == "参照先の和":
                    d[1].check_schema(result)
            else:
                assert not dst.exists()
            if ok != expected:
                errors[label] += 1
            else:
                counts["正常移行" if ok else "異常で両方停止"] += 1
print("設定の識別欄・状態・枠と頭数", dict(counts), "不一致", sum(errors.values()), dict(errors))
assert not errors and counts == {"原本保持": 258, "正常移行": 78, "異常で両方停止": 180}
