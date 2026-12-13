"""python3 -B check_audit_tier.py 展開先
独立した監査規定と、同じ意味を持つ入れ子の規定を移行前後で比較する。
同梱の試験用部分定義で合成。監査欄は独自追加した任意の真偽値。
"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory
import json
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / 'schema'))
from patch_ref import FILES, IDS, VERSION_KEYS, V62, R24, write_pair
from test_migration11 import source, answer
from test_ref import DIALECT_CASES


def requirement(**fields):
    return {"required": list(fields), "properties": fields}


def make_rules():
    off = requirement(audit={"const": False})
    only_b = {"if": requirement(tier={"const": "B"}),
              "then": requirement(**{IDS: {"minItems": 1}})}
    only_a = {"if": requirement(audit={"const": True}, tier={"const": "A"}),
              "then": requirement(**{IDS: {"minItems": 2}})}
    # 排他的な条件。Tier Bで監査を明示的に無効としたときだけ課す制限は同じ。
    return {"separate": [{"if": off, "then":only_b}, only_a],
            "nested": [{"if": off, "then":only_b, "else":only_a}],
            "inverse": [{"if":{"not":off}, "then":only_a, "else":only_b}]}


def check_before(d):
    counts = Counter()
    engine = d[1]
    tests = [engine({"allOf":r}) for r in make_rules().values()]
    for tier,flag,n in product(("A","B","C","UNVERIFIED"), (None,False,True), range(6)):
        row = {"tier":tier, IDS: list("abcde"[:n])}
        if flag is not None:
            row["audit"] = flag
        expected = not ((tier=="A" and flag is True and n<2)
                        or (tier=="B" and flag is False and n<1))
        assert all(v.is_valid(row)==expected for v in tests)
        counts["equivalent"] += 1
    return counts


def paths(rec):
    return product(("1st","2nd"), ("full",) if rec else ("full","stop"))


def case(d, version, label, totals):
    uri, engine, _ = d
    with TemporaryDirectory() as folder:
        src = Path(folder)
        dst = src/"new"
        saved = {}
        for rec, file in enumerate(FILES):
            doc = source(d,rec,"base")
            for k,v in zip(VERSION_KEYS, version):
                doc["properties"][k]["const"] = v
            row = doc["properties"]["horses"]["items"]
            row["properties"]["audit"] = {"type":"boolean"}
            row["allOf"].extend(deepcopy(make_rules()[label]))
            engine.check_schema(doc)
            before = engine(doc)
            for role,state in paths(rec):
                old = answer(rec,16,role,state)
                old.update(zip(VERSION_KEYS,version))
                if not rec:
                    del old["validation_issues"]
                h = old["horses"][-1]
                h["audit"] = h["tier"]=="A"
                h[IDS] = [e["evidence_id"] for e in h["evidence"]]
                before.validate(old)
                totals["old_valid"]+=1
            saved[file] = json.dumps(doc).encode()
            (src/file).write_bytes(saved[file])
        write_pair(src,dst,require_full=True)
        assert all((src/k).read_bytes()==v for k,v in saved.items())
        for rec,file in enumerate(FILES):
            doc = json.loads((dst/file).read_bytes())
            engine.check_schema(doc)
            check = engine(doc)
            for role,state in paths(rec):
                check.validate(answer(rec,16,role,state))
                totals["control16"] += 1
                for n,tier,flag in product((17,18),("A","B"),(None,False,True)):
                    pkt = answer(rec,n,role,state)
                    h = pkt["horses"][-1]
                    assert h["band"]=="REF" and h[IDS]==[]
                    h["tier"] = tier
                    h["evidence"] = [{"evidence_id":x} for x in ("ef" if tier=="A" else "e")]
                    if flag is not None:
                        h["audit"] = flag
                    err = next(check.iter_errors(pkt),None)
                    path = "recovery" if rec else state
                    if tier=="B" and flag is False:
                        if err is None:
                            totals["wrong_accept_"+path]+=1
                        else:
                            assert err.validator=="minItems" and err.validator_value==1
                            totals["reject_B_off"]+=1
                    elif tier=="A" and flag is True:
                        assert err and err.validator=="minItems" and err.validator_value==2
                        totals["reject_A_on"]+=1
                    else:
                        assert err is None,(uri,label,n,tier,flag,err.message)
                        totals["allowed"]+=1

print("移行前3表現の真偽照合",sum(check_before(d)["equivalent"] for d in DIALECT_CASES))
bad=[]
for name in make_rules():
    amounts=Counter()
    for dialect, ids in product(DIALECT_CASES,(R24,V62)):
        case(dialect,ids,name,amounts)
    print(name,dict(amounts),flush=True)
    if any(key.startswith("wrong_") for key in amounts):
        bad.append(name)
print("不一致の表現",bad)
sys.exit(int(bool(bad)))
