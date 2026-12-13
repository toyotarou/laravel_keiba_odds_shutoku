"""python3 -B check_edges23.py 展開先
既知の根拠条件と、単独の監査条件の同値表現を通常・停止・復旧で照合する。
"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys
if not __debug__: raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import IDS, patch
from test_migration11 import source, answer
from test_ref import DIALECT_CASES

off = {"required": ["audit"], "properties": {"audit": {"enum": [False]}}}
limit = {"properties": {IDS: {"minItems": 1}}}

def rules(defs):
    # 形が異なっても明示的な偽だけに制約が掛かる。反対側は適用される追加条件なし。
    for name, empty in (
        ("empty", {}), ("annotation", {"title": "監査のない側"}),
        ("all", {"allOf": [True, {"type": ["object"]}]}),
        ("zero", {"properties": {IDS: {"type": "array", "minItems": 0}}}),
        ("ref", {"$ref": "#/" + defs + "/empty"}),
        ("never", {"if": False, "then": limit}),
        ("unreachable", {"if": off, "then": limit}),
    ):
        yield name, {"if": off, "then": limit, "else": empty}, (True,False,True)
        yield name+"_inverse", {"if": {"not": off}, "else": limit, "then": empty}, (True,False,True)

    for name, evidence in (
        ("declared", {"contains":{"type":["object"]},"minContains":1,"maxContains":5}),
        ("composite", {"contains":{"allOf":[{"type":["object"]}, {"not":{"type":"string"}}]}}),
        ("union", {"minItems":1, "items":{"anyOf":[{"type":["object"]},False]}}),
        ("typed_ref", {"contains":{"$ref":"#/"+defs+"/object_type"}}),
        ("nested", {"allOf":[{"contains":{"type":["object"]}},{"minContains":2}]}),
    ):
        pred={"properties":{"eligibility":{"const":"ELIGIBLE"},"evidence":evidence}}
        # 監査有効時の追加制約を設け、falseの単独制限と区別する。
        ordinary={"if":pred,"then":limit}
        on={"required":["audit"],"properties":{"audit":{"const":True}}}
        strict={"if":pred,"then":{"properties":{IDS:{"minItems":2}}}}
        yield name, {"if":on,"then":strict,"else":ordinary}, (True,True,False)
        yield name+"_inverse", {"if":{"not":on},"then":ordinary,"else":strict}, (True,True,False)

total=Counter()
errors=Counter()
for d,rec in product(DIALECT_CASES,(False,True)):
    uri,engine,defs=d
    examples=[]
    for role,state in product(("1st","2nd"),("full",) if rec else ("full","stop")):
        examples.append(answer(rec,17,role,state))
    for label, rule, expected in rules(defs):
        old=source(d,rec,"base")
        old[defs]={"empty":{"allOf":[{},True]},"object_type":{"type":["object"]}}
        row=old["properties"]["horses"]["items"]
        row["properties"]["audit"]={"type":"boolean"}
        row["properties"]["evidence"]["items"]={"type":"object"}
        row["allOf"].append(deepcopy(rule))
        before=deepcopy(old)
        new=patch(old,rec)
        assert old==before and old[defs]==new[defs]
        engine.check_schema(new)
        val=engine(new)
        for pkt in examples:
            h=pkt["horses"][-1]
            assert h["band"]=="REF" and h[IDS]==[] and h["evidence"]
            for flag,ok in zip((None,False,True),expected):
                if flag is None:h.pop("audit",None)
                else:h["audit"]=flag
                got=val.is_valid(pkt)
                if got!=ok:errors[(label,str(flag),ok)]+=1
                total["accept" if ok else "reject"]+=1
print("参考馬と監査の別表記",dict(total),"不一致",dict(errors))
assert total==dict(accept=864,reject=432)
if errors:raise SystemExit(1)
