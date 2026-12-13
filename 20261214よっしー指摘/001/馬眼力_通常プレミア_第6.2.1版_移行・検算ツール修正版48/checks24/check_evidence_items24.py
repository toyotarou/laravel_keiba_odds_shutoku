"""python3 -B checks24/check_evidence_items24.py 展開先
同じ必須項目の繰り返しと任意項目にだけ掛かる条件を分け、通常・停止・復旧で確認。
"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import IDS, V62, VERSION_KEYS, patch
from test_migration11 import source, answer
from test_ref import DIALECT_CASES


def setup(dialect, rec, form):
    doc = source(dialect, rec, "base")
    defs = dialect[2]
    common = {"type":"object", "required":["evidence_id"],
              "properties":{"evidence_id":{"type":"string", "minLength":1}}}
    doc[defs] = {
        "ev": common,
        "list": {"type":"array", "items": {"allOf": [{"$ref":f"#/{defs}/ev"}]}},
        "check": {"type":["object"], "allOf":[{"required":["evidence_id"]},
                   {"properties":{"evidence_id":{"type":"string","minLength":1}}}]}
    }
    row = doc["properties"]["horses"]["items"]
    row["properties"]["evidence"] = {"allOf":[{"$ref":f"#/{defs}/list"}]}
    if form=="optional":
        predicate = {"contains":{"required":["memo"]}}
    elif form=="particular":
        predicate = {"contains":{"properties":{"evidence_id":{"const":"special"}}}}
    elif form=="items":
        predicate = {"items":{"$ref":f"#/{defs}/check"}, "minItems":1}
    else:
        predicate = {"contains":{"$ref":f"#/{defs}/check"}}
    test = {"properties":{"eligibility":{"const":"ELIGIBLE"},"evidence":predicate}}
    extra = {"if":test, "then":{"properties":{IDS:{"minItems":1}}}}
    if form=="overlay":
        doc["allOf"] = [{"properties":{"horses":{"items":{"allOf":[extra]}}}}]
    else:
        row["allOf"].append(extra)
    return doc


def check(dialect, rec, form, counts):
    uri, engine, defs = dialect
    old = setup(dialect, rec, form)
    before = deepcopy(old)
    engine.check_schema(old)
    new = patch(old,rec)
    assert old == before and old[defs] == new[defs]
    engine.check_schema(new)
    validate = engine(new)
    for role, status in product(("1st","2nd"), ("full",) if rec else ("full","stop")):
        base = answer(rec,16,role,status)
        original = deepcopy(base)
        original.update(zip(VERSION_KEYS,V62))
        if not rec:
            del original["validation_issues"]
        engine(old).validate(original)
        validate.validate(base)
        counts["control"] += 1
        base["horses"][0][IDS]=[]
        assert not validate.is_valid(base)
        counts["ranked_no_id"] += 1
        for n in (17,18):
            data = answer(rec,n,role,status)
            ref = data["horses"][-1]
            assert ref["band"]=="REF" and ref[IDS]==[]
            validate.validate(data)
            counts["reference"] += 1
            # 通常の ID に加えて任意欄・特定値を実際に設定したときだけ独自条件が有効。
            ev = ref["evidence"][0]
            ev.update(memo="test", evidence_id="special")
            err = next(validate.iter_errors(data),None)
            if form in ("optional","particular"):
                assert err and err.validator=="minItems" and err.json_path.endswith("."+IDS)
                counts["custom_rejected"] += 1
            else:
                assert err is None, (uri,form,err.message)
                counts["extra_valid"] += 1
            del ev["evidence_id"]
            assert any(e.validator=="required" and "evidence_id" in e.message for e in validate.iter_errors(data))
            counts["missing_evidence_id"] += 1


totals = Counter()
for d, rec, form in product(DIALECT_CASES,(False,True),("items","contains","overlay","optional","particular")):
    check(d,rec,form,totals)
print("根拠の必須欄・任意欄・共有参照・重複条件を照合",dict(totals))
assert totals == dict(control=90,ranked_no_id=90,reference=180,custom_rejected=72,
                      extra_valid=108,missing_evidence_id=180)
