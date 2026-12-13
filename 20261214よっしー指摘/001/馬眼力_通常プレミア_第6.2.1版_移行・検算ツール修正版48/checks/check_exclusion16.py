"""python3 -B checks/check_exclusion16.py <展開先>。通常の23欄を同時に返せるかを確認。"""
from collections import Counter
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory
import json
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from test_ref import DIALECT_CASES
from patch_ref import FILES, V62, VERSION_KEYS, write_pair
from test_migration11 import source, answer

X, Y = "validation_issues", "shortfalls"
UNSAFE = ("exclude", "one", "else", "nested", "linked", "any")
CONTROL = ("permit_both", "optional", "value", "switch", "either", "one_value")

def settings(d, case):
    doc = source(d, False, "base")
    doc["required"].remove(Y)
    defs = d[2]
    via = "dependencies" if defs == "definitions" else "dependentSchemas"
    pair = {"required":[X,Y]}
    present = [{"required":[X]},{"required":[Y]}]
    flag = {"properties":{"selection_enabled":{"const":True}}}
    cases = {
        "exclude":{"not":pair},
        "one":{"oneOf":present},
        "else":{"if":{"not":present[0]},"else":{"maxProperties":22}},
        "nested":{"not":{"allOf":present}},
        "linked":{via:{"horses":{"not":{"$ref":f"#/{defs}/pair"}}}},
        "any":{"anyOf":[{"not":present[0]}, {"not":present[1]}]},
        "permit_both":{"not":{"required":[X,Y,"legacy_note"]}},
        "optional":{"oneOf":[{"required":["horses"]},{"required":["legacy_note"]}]},
        "value":{"not":{"required":[X],"properties":{X:{"minItems":10}}}},
        "switch":{"if":{"not":present[0]},"then":{"maxProperties":22}},
        "either":{"anyOf":present},
        "one_value":{"oneOf":[flag,{"not":flag}]},
    }
    doc[defs]={"pair":pair}
    doc["allOf"]=[cases[case]]
    return doc,source(d,True,"base")

def check(d,case,totals):
    _, engine, defs=d
    docs=settings(d,case)
    with TemporaryDirectory() as tmp:
        src=Path(tmp)
        dst=src/"result"
        before={}
        for i,(name,doc) in enumerate(zip(FILES,docs)):
            engine.check_schema(doc)
            before[name]=json.dumps(doc).encode()
            (src/name).write_bytes(before[name])
            for omit in ((None,) if i else (X,Y)):
                old=answer(bool(i),16,"1st","full")
                old.update(zip(VERSION_KEYS,V62))
                if omit:
                    old[X]=[{"code":"TEST"}]
                    del old[omit]
                engine(doc).validate(old)
                totals["old"]+=1
        try:
            write_pair(src,dst,require_full=True)
        except ValueError as exc:
            assert not dst.exists() and FILES[0] in str(exc), str(exc)
            totals["stop" if case in UNSAFE else "false_stop"]+=1
            return
        finally:
            assert all((src/name).read_bytes()==raw for name,raw in before.items())
        totals["missed" if case in UNSAFE else "written"]+=1
        for i,name in enumerate(FILES):
            new=json.loads((dst/name).read_bytes())
            assert new.get(defs)==docs[i].get(defs)
            engine.check_schema(new)
            validator=engine(new)
            for role,state in product(("1st","2nd"),("full",) if i else ("full","short","stop")):
                row=answer(bool(i),18,role,state)
                if not validator.is_valid(row):
                    totals["refused"]+=1
                else:
                    totals["recovery" if i else "normal"]+=1
                    if not i:
                        for field in (X,Y):
                            bad=dict(row)
                            del bad[field]
                            assert not validator.is_valid(bad)
                            totals["invalid"]+=1

result=Counter()
for case in UNSAFE+CONTROL:
    stats=Counter()
    for dialect in DIALECT_CASES:
        check(dialect,case,stats)
    print(case,dict(stats),flush=True)
    result.update(stats)
print("合計",dict(result))
assert result==dict(old=108,stop=18,written=18,normal=108,recovery=36,invalid=216),result
