"""修正版19。個別Tier・監査・公開候補の条件を重ね、通常と復旧の保護を確認する。"""
import json
import sys
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1] if len(sys.argv)>1 else ".").resolve()/"schema"))
from patch_ref import FILES, IDS, V62, VERSION_KEYS, write_pair
from test_migration11 import answer, source
from test_ref import DIALECT_CASES


def build(d, rec, guard):
    doc = source(d, rec, "base")
    row = doc["properties"]["horses"]["items"]
    props, rules = row["properties"], row["allOf"]
    props["audit"] = {"type":"boolean"}
    defs = doc.setdefault(d[2], {})
    defs["idLimit"] = {"minItems":1}
    ids = {"$ref":f"#/{d[2]}/idLimit", "description":"順位用の最小件数"}
    for t, test, count in (("A", {"const":"A"}, 2), ("B", {"enum":["B"]}, 1)):
        # 1個ずつのTierに課した好走根拠の下限は残す。順位IDの下限だけ移す。
        rules.append({"if":{"properties":{"tier":{"allOf":[test, {"type":"string"}]}}},
                      "then":{"properties":{IDS:deepcopy(ids), "evidence":{"minItems":count}}}})
    predicate = {"properties":{"eligibility":{"const":"ELIGIBLE"},
                               "audit":{} if guard=="empty" else {"const":True}}}
    if guard=="required":
        predicate["required"] = ["audit"]
    rules.append({"if":predicate, "then":{"properties":{IDS:deepcopy(ids)}}})
    if not rec:
        defs["oldReason"] = deepcopy(props["nonselect_reason"])
        prior = {"properties":{"nonselect_reason":{"$ref":f"#/{d[2]}/oldReason"}}}
        when = {"allOf":[{"properties":{"public_candidate":{"const":False}}},
                         {"properties":{"tier":{"enum":["B","A"]}}}]}
        rules.append({"if":when, "then":prior, "else":deepcopy(prior)})
    return doc


def exercise(d, guard, counts):
    _, engine, defs = d
    docs = [build(d, rec, guard) for rec in (False, True)]
    with TemporaryDirectory() as tmp:
        src = Path(tmp)
        dst = src/"out"
        raw = {}
        for rec, (name, doc) in enumerate(zip(FILES, docs)):
            engine.check_schema(doc)
            for role in ("1st","2nd"):
                old = answer(rec,16,role,"full")
                old.update(zip(VERSION_KEYS, V62))
                if not rec:
                    old.pop("validation_issues")
                engine(doc).validate(old)
                counts["old"] += 1
            raw[name] = json.dumps(doc).encode()
            (src/name).write_bytes(raw[name])
        write_pair(src,dst,require_full=True)
        counts["written"] += 1
        assert all((src/name).read_bytes() == blob for name,blob in raw.items())
        for rec, name in enumerate(FILES):
            new = json.loads((dst/name).read_bytes())
            engine.check_schema(new)
            assert new[defs] == docs[rec][defs]
            validator = engine(new)
            for n,role,state in product((17,18),("1st","2nd"),("full",) if rec else ("full","stop")):
                data = answer(rec,n,role,state)
                # 先頭の参考馬に対する誤拒否や、配列の末尾だけを見てしまう実装も調べる。
                horses = data["horses"]
                horses.insert(0, horses.pop())
                ref = horses[0]
                assert ref["band"] == "REF"
                for audit in (None, False, True):
                    if audit is not None:
                        ref["audit"] = audit
                    if audit is True and guard != "empty":
                        assert not validator.is_valid(data), (d[0],guard,rec,n,role,state)
                        counts["audit_rejected"] += 1
                    else:
                        validator.validate(data)
                        counts["recovery" if rec else "normal"] += 1
                del ref["audit"]
                for slot, field, value in ((0,IDS,["e"]), (1,IDS,[]), (0,"evidence",ref["evidence"][:-1])):
                    invalid = deepcopy(data)
                    invalid["horses"][slot][field] = value
                    assert not validator.is_valid(invalid), (d[0],guard,field,role)
                    counts["bad_rejected"] += 1
                for tier,status in (("C","NO_EVIDENCE"),("UNVERIFIED","UNVERIFIED")):
                    ref.update(tier=tier, eligibility=status, evidence=[])
                    validator.validate(data)
                    counts["recovery" if rec else "normal"] += 1
                    if not rec:
                        invalid = deepcopy(data)
                        invalid["horses"][0]["nonselect_reason"]["code"] = status
                        assert not validator.is_valid(invalid), (d[0],guard,tier,state)
                        counts["bad_reason_rejected"] += 1

totals = Counter()
for condition in ("empty","value","required"):
    stats = Counter()
    for dialect in DIALECT_CASES:
        exercise(dialect,condition,stats)
    totals.update(stats)
    print(condition,dict(stats),flush=True)
print("TOTAL",dict(totals))
assert totals == dict(old=36,written=9,normal=312,recovery=156,audit_rejected=72,
                      bad_rejected=324,bad_reason_rejected=144)
