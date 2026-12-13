"""python3 -B check_evidence_forms.py 展開先
好走根拠の有無を表す条件を組み替え、適格な参考馬と通常馬の順位用IDを照合する。
"""
import sys
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import patch, IDS
from test_migration11 import source, answer
from test_ref import DIALECT_CASES


cases = {
    "empty": {"not": {"const": []}},
    "max": {"not": {"maxItems": 0}},
    "items": {"not": {"items": False}},
    "contains": {"contains": {}},
    "typed": {"type": "array", "minItems": 1},
    "typed_items": {"type": "array", "minItems": 1, "items": {"type": "object"}},
    "object": {"contains": {"type": "object"}},
    "enum": {"not": {"enum": [[]]}},
    "union": {"anyOf": [{"minItems": 1}, False]},
    "compound": {"allOf": [{"type": "array"}, {"not": {"not": {"minItems": 1}}}]},
    "unique": {"minItems": 1, "uniqueItems": True},
}

results = Counter()
for name, condition in cases.items():
    total = Counter()
    for d, rec, inv in product(DIALECT_CASES, (False, True), (False, True)):
        old = source(d, rec, 'base')
        row = old["properties"]["horses"]["items"]
        pred = {"properties": {"eligibility": {"const": "ELIGIBLE"}, "evidence": condition}}
        need = {"properties": {IDS: {"minItems": 1}}}
        rule = {"if": {"not": pred}, "else": need} if inv else {"if": pred, "then": need}
        row["allOf"].append(deepcopy(rule))
        new = patch(old, rec)
        v = d[1](new)
        for role, state in product(("1st", "2nd"), ("full",) if rec else ("full", "stop")):
            a = answer(rec, 18, role, state)
            assert a["horses"][-1]["evidence"] and a["horses"][-1][IDS] == []
            total['valid' if v.is_valid(a) else 'bad'] += 1
            a['horses'][0][IDS] = []
            total['badaccept' if v.is_valid(a) else 'reject'] += 1
    print(name, dict(total), flush=True)
    results.update(total)
print("合計", dict(results))
assert results == dict(valid=396, reject=396)
