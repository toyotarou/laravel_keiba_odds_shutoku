"""通常・復旧の両原本で、個別には正しいが同時には成立しない項目を検査する。"""
from collections import Counter
from copy import deepcopy
from itertools import product
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化を解除してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "schema"))
from patch_ref import FILES, ROW_FIELDS, R24, V62, VERSION_KEYS, write_pair
from test_migration11 import source
from test_ref import DIALECT_CASES


def make_pair(d, ver):
    docs = [source(d, rec, "base") for rec in (False, True)]
    for i, doc in enumerate(docs):
        p = doc["properties"]
        for key, value in zip(VERSION_KEYS, ver):
            p[key] = {"const": value}
        if i:
            p.update(rank_sources={}, ai_role={}, race_id={})
            doc["required"] = list(p)
        row = p["horses"]["items"]
        for field in ROW_FIELDS:
            row["properties"].setdefault(field, {})
    return docs


def probe(doc, d, rec, case):
    props = doc["properties"]
    row = props["horses"]["items"]
    hp = row["properties"]
    last = len(ROW_FIELDS) + (0 if rec else 2)
    linked = {"$ref": "#/" + d[2] + "/cell"}
    data = doc.setdefault(d[2], {})
    data["cell"] = {"type": ["integer", "null"]}
    if case == "正常":
        hp["scores"]["properties"]["V2"] = linked
        row["allOf"].append({"minProperties": last, "maxProperties": last})
        row["allOf"].append({"if": {"properties": {"tier": {"const": "C"}}},
                             "then": {"properties": {"evidence": {"maxItems": 0}}}})
    elif case == "正常・個別条件":
        row["allOf"].append({"if": {"properties": {"horse_no": {"const": 14}}},
                             "then": {"maxProperties": last - 1}})
        hp["scores"]["properties"]["V2"] = {"type":"integer", "minimum":10}
        hp["scores"]["properties"]["H2"] = {"maximum":-1}  # null を許可
        hp["family_review"] = {"properties":{"ability":{"required":["status"]}}}
    elif case == "馬行上限":
        row["allOf"].append({"maxProperties": last - 1})
    elif case == "馬行の余分な必須":
        row["allOf"].append({"required": ["extra"]})
    elif case == "馬行の必須禁止":
        row["allOf"].append({"properties":{"score_status":False}})
    elif case == "参照先で馬番を禁止":
        data["cell"] = False
        hp["horse_no"] = linked
    elif case == "馬番の矛盾":
        hp["horse_no"] = {"minimum": 19}
    elif case == "馬行の先頭":
        props["horses"]["allOf"] = [{"items": {"maxProperties": last-1}}]
    elif case == "頭数の上限":
        props["horses"]["allOf"] = [{"maxItems": 0}]
    elif case == "採点参照の禁止":
        data["cell"] = {"allOf":[False]}
        hp["scores"]["properties"]["V2"] = linked
    elif case == "採点上限":
        hp["scores"]["properties"]["V2"] = {"type":"integer", "minimum":11}
    elif case == "採点型の矛盾":
        hp["scores"]["properties"]["V2"] = {"type":["string","boolean"]}
    elif case == "採点根拠の型":
        hp["score_evidence"]["properties"]["V5"] = {"type":"integer"}
    elif case == "採点根拠の件数":
        hp["score_evidence"]["properties"]["V5"] = {"maxProperties":1}
    elif case == "採点の必須名":
        hp["scores"]["propertyNames"] = {"pattern":"^H"}
    elif case == "系統名":
        hp["family_review"] = {"patternProperties":{"^ab":False}}
    elif case == "系統件数":
        hp["family_review"] = {"maxProperties":4}
    elif case == "系統必須":
        hp["family_review"] = {"properties":{"market":{"required":["audit"]}}}
    elif case == "追加欄制限":
        hp["family_review"] = {"additionalProperties":False}
    elif case == "順位表":
        props["rank_sources" if rec else "band_ranks"] = {"maxProperties":2}
    elif case == "順位表の型":
        props["rank_sources" if rec else "band_ranks"] = {"type":"array"}
    else:
        raise AssertionError(case)


cases = ("正常","正常・個別条件","馬行上限","馬行の余分な必須","馬行の必須禁止","参照先で馬番を禁止",
         "馬番の矛盾","馬行の先頭","頭数の上限","採点参照の禁止","採点上限","採点型の矛盾",
         "採点根拠の型","採点根拠の件数","採点の必須名","系統名","系統件数","系統必須",
         "追加欄制限","順位表","順位表の型")
counts, errors = Counter(), Counter()
with TemporaryDirectory() as temp:
    src = Path(temp) / "入力"
    src.mkdir()
    for idx, (d, ver, rec, case) in enumerate(product(DIALECT_CASES, (R24,V62), (0,1), cases)):
        pair = make_pair(d, ver)
        probe(pair[rec], d, rec, case)
        d[1].check_schema(pair[rec])
        original = [json.dumps(doc).encode() for doc in pair]
        dst = Path(temp) / str(idx)
        for name, blob in zip(FILES, original):
            (src/name).write_bytes(blob)
        try:
            write_pair(src, dst, require_full=True, strict=True)
        except ValueError as ex:
            assert FILES[rec] in str(ex) and not dst.exists(), (case, ex)
            ok = False
        else:
            assert all((dst/f).exists() for f in FILES)
            ok = True
        assert original == [(src/name).read_bytes() for name in FILES]
        counts["原本保持"] += 1
        if ok != case.startswith("正常"):
            errors[case] += 1
        elif ok:
            d[1].check_schema(json.loads((dst/FILES[rec]).read_bytes()))
            counts["正常移行"] += 1
        else:
            counts["両方停止"] += 1
print("必須欄と共通制約", dict(counts), "不一致", sum(errors.values()), dict(errors))
assert not errors and counts == {"原本保持":252,"正常移行":24,"両方停止":228}
