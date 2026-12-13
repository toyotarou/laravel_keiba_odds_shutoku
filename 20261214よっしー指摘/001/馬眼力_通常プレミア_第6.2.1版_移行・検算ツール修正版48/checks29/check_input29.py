"""厳密移行の入力定義・参照を検査。試験用の原本には通常／復旧の全欄を入れる。"""
from collections import Counter
from itertools import product
from pathlib import Path
import json
import subprocess
import sys
import tempfile

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root/"schema"))
from patch_ref import FILES, R24, V62, VERSION_KEYS, write_pair
from test_migration11 import source
from test_ref import DIALECT_CASES

BASE_ROW = ("horse_no,band,tier,eligibility,family_review,evidence,counterevidence,scores,score_evidence,"
            "score_status,total_score,observed_sum,observed_cap,rank_basis,rank_reason,evidence_rank_evidence_ids,"
            "evidence_rank_reason,explanation").split(",")
stats = Counter()
failures = Counter()


def template(d, version, rec):
    doc = source(d, rec, "base")
    fields = doc["properties"]
    for name, value in zip(VERSION_KEYS, version):
        fields[name] = {"const":value}
    if rec:
        fields.update(rank_sources={}, ai_role={}, race_id={}, snapshot_hash={})
        doc["required"] = list(fields)
    props = fields["horses"]["items"]["properties"]
    for k in BASE_ROW:
        props.setdefault(k, {})
    doc["additionalProperties"] = False
    doc[d[2]] = {"integer": {"type":"integer"}, "yes": True,
                 "node": {"properties":{"child":{"$ref": f"#/{d[2]}/node"}}}}
    doc["examples"] = [{"type": "error", "$ref":"#missing"}]
    doc["properties"]["horses"]["items"]["properties"]["horse_no"] = {"$ref": f"#/{d[2]}/integer"}
    return doc


def exercise(d, version, rec):
    defs = d[2]
    number = f"#/{defs}/integer"
    ident = {"$id":"#number"} if defs == "definitions" else {"$anchor":"number"}
    alias = "#/properties/horses/items/properties/horse_no"
    cases = {
        "名前付き参照": {"$ref":"#number"}, "真の定義": {"$ref":f"#/{defs}/yes"},
        "連鎖参照": {"$ref": f"#/{defs}/second"},
        "任意の注釈": {"type":"integer", "default":{"$ref":"#bad"}, "examples":[{"allOf":[]}]},
        "未定義の名前": {"$ref":"#missing"}, "文字列参照": {"$ref":"#/required/0"},
        "循環": {"$ref":alias}, "相互循環": {"$ref":f"#/{defs}/reverse"},
        "allOf循環": {"allOf":[{"$ref":alias}]}, "不明な型": {"type":"ineger"},
        "型の重複": {"type":["integer","integer"]}, "真偽の下限": {"minimum":True},
        "負の件数": {"minItems":-1}, "小数の件数": {"maxProperties":2.5},
        "必須重複": {"required":["x","x"]}, "枝の型": {"allOf":[1]},
        "空分岐": {"oneOf":[]}, "重複禁止の型": {"uniqueItems":1},
        "プロパティの型": {"properties":{"x":1}}, "倍数ゼロ": {"multipleOf":0},
    }
    valid = {"名前付き参照", "真の定義", "連鎖参照", "任意の注釈"}
    with tempfile.TemporaryDirectory() as tmp:
        src = Path(tmp)/"旧 設定"
        src.mkdir()
        for kind, rule in cases.items():
            docs = [template(d, version, j) for j in (0,1)]
            doc = docs[rec]
            doc[defs]["integer"].update(ident)
            doc[defs]["second"] = {"$ref":number}
            doc[defs]["reverse"] = {"$ref":alias}
            doc["properties"]["horses"]["items"]["properties"]["horse_no"] = rule
            original = {}
            for f, record in zip(FILES, docs):
                original[f] = json.dumps(record,ensure_ascii=False).encode("utf-8-sig")
                (src/f).write_bytes(original[f])
            dst = Path(tmp)/kind
            if kind in {"未定義の名前", "名前付き参照"}:
                test = subprocess.run([sys.executable, "-B", "-S", str(root/"schema"/"patch_ref.py"),
                    "--strict",str(src),str(dst)], capture_output=True, text=True)
                ok = test.returncode == 0
                assert ok or (test.returncode == 2 and FILES[rec] in test.stderr and "Traceback" not in test.stderr),test
            else:
                try:
                    write_pair(src,dst,require_full=True,strict=True)
                except ValueError as exc:
                    assert FILES[rec] in str(exc),exc
                    ok = False
                else:
                    ok = True
            assert all((src/f).read_bytes()==content for f,content in original.items())
            if not ok:
                assert not dst.exists()
            else:
                assert sorted(p.name for p in dst.iterdir())==sorted(FILES)
            if ok != (kind in valid):
                failures[kind] += 1
            elif ok:
                for f in FILES:
                    sch = json.loads((dst/f).read_bytes())
                    d[1].check_schema(sch)
                    assert sch["examples"] == [{"type":"error", "$ref":"#missing"}]
                    chk = d[1](sch)
                    key = sch["properties"]["horses"]["items"]["properties"]["horse_no"]
                    assert chk.evolve(schema=key).is_valid(1)
                stats["正常移行"] += 1
            else:
                stats["異常を両方の出力前に停止"] += 1
            stats["原本保持"] += 1


for args in product(DIALECT_CASES,(R24,V62),(0,1)):
    exercise(*args)
print("厳密移行　3規格×2版×通常・復旧", dict(stats))
print("期待と不一致",sum(failures.values()), dict(failures))
assert not failures and stats["正常移行"] == 48 and stats["異常を両方の出力前に停止"] == 192
