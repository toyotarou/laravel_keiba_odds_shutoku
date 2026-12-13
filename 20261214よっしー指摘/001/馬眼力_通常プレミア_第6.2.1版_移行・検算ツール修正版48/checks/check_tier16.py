"""python3 -B checks/check_tier16.py .　重複した Tier A/B 条件と定義差を検査する。"""
from collections import Counter
from copy import deepcopy
from itertools import product
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化を外してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import FILES, IDS, V62, VERSION_KEYS, write_pair
from test_migration11 import source, answer
from test_ref import DIALECT_CASES

GOOD = ("base", "duplicate", "typed", "split", "shared", "combined")
BAD = ("limit", "optional", "narrow", "mixed")

def make(d, rec, case):
    doc = source(d, rec, "base")
    row = doc["properties"]["horses"]["items"]
    first = row["allOf"][0]
    tier = first["if"]["properties"]
    if case in ("typed", "combined"):
        first["if"]["type"] = ["object"] if case == "combined" else "object"
    if case in ("split", "combined"):
        tier["tier"] = {"allOf": [{"type": ["string"]}, {"enum": ["B","A"]}]}
    if case == "combined":
        prop = first["then"]["properties"]
        prop["band"] = deepcopy(row["properties"]["band"])
        if not rec:
            prop["nonselect_reason"] = deepcopy(row["properties"]["nonselect_reason"])
    if case in ("base", "typed", "split"):
        return doc
    second = deepcopy(first)
    second["if"]["required"] = ["tier"]
    if case == "optional":
        second["if"]["required"].append("audit")
        row["properties"]["audit"] = {"type": "boolean"}
    if case == "limit":
        second["then"]["properties"][IDS]["minItems"] = 2
    if case == "narrow":
        second["then"]["properties"]["evidence"]["maxItems"] = 1
    if case == "mixed":
        second["then"]["properties"]["eligibility"]["const"] = "NO_EVIDENCE"
    if case == "shared":
        doc[d[2]] = {"tierRule":second["then"]}
        second["then"] = {"$ref":f"#/{d[2]}/tierRule","description":"同じ定義を再利用"}
    if case == "combined":
        second["then"]["description"] = "説明は別々に保持"
    row["allOf"].append(second)
    return doc

def check(d, case, counts):
    _, engine, defs = d
    with TemporaryDirectory() as folder:
        src=Path(folder)
        dst=src/"new"
        docs=[make(d, i, case) for i in (False, True)]
        saved={}
        for i,name in enumerate(FILES):
            engine.check_schema(docs[i])
            if case in GOOD:
                old=answer(i,16,"1st","full")
                old.update(zip(VERSION_KEYS,V62))
                if not i:
                    del old["validation_issues"]
                engine(docs[i]).validate(old)
                counts["old"]+=1
            saved[name]=json.dumps(docs[i],ensure_ascii=False).encode()
            (src/name).write_bytes(saved[name])
        try:
            write_pair(src,dst,require_full=True)
        except ValueError as exc:
            assert not dst.exists() and FILES[0] in str(exc), exc
            counts["stopped" if case in BAD else "unexpected_stop"]+=1
            return
        finally:
            assert all((src/k).read_bytes()==v for k,v in saved.items())
        assert case in GOOD, case
        counts["written"]+=1
        for i,name in enumerate(FILES):
            out=json.loads((dst/name).read_bytes())
            engine.check_schema(out)
            assert out.get(defs)==docs[i].get(defs)
            rules=out["properties"]["horses"]["items"]["allOf"]
            if case in ("duplicate","combined","shared"):
                assert all(rule["then"]["properties"][IDS]=={} for rule in rules[:2])
            if case=="combined":
                assert rules[1]["then"]["description"]=="説明は別々に保持"
            val=engine(out)
            for n,role,state in product((16,17,18),("1st","2nd"),("full",) if i else ("full","stop")):
                data=answer(i,n,role,state)
                val.validate(data)
                counts["recovery" if i else "normal"]+=1
                for index,key,bad in [(0,IDS,[]), (0,"evidence",[])] + (
                    [(-1,IDS,["e"]),(-1,"evidence",[])] if n>16 else []):
                    invalid=deepcopy(data)
                    invalid["horses"][index][key]=bad
                    assert not val.is_valid(invalid)
                    counts["blocked"]+=1

totals=Counter()
for case in GOOD+BAD:
    here=Counter()
    for d in DIALECT_CASES:
        check(d,case,here)
    print(case,dict(here),flush=True)
    totals.update(here)
print("TOTAL",dict(totals),flush=True)
sys.exit(int(totals!=dict(old=36,stopped=12,written=18,normal=216,recovery=108,blocked=1080)))
