"""python3 -B check_names15.py <展開先>。必須項目名、同じ名前の定義、値に依存する条件を比較。"""
import sys
from copy import deepcopy
from collections import Counter
from itertools import product
from pathlib import Path
if not __debug__:
    raise SystemExit('最適化を外してください')
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / 'schema'))
from test_ref import DIALECT_CASES
from test_migration11 import source, answer
from patch_ref import patch, NORMAL_KEYS, VERSION_KEYS, V62

def exercise(d, variant, block):
    uri, engine, defs = d
    doc = source(d, False, 'ids')
    doc['required'].remove('shortfalls')
    marker = 'shortfalls' if block else 'audit'
    remaining = [k for k in NORMAL_KEYS if k != marker]
    guard = {'required':['validation_issues'], 'type':['object','null'],
             'properties':{'shortfalls':{'allOf':[True,{}, {'description':'記録'}]}}}
    deny = {'not':{'const':marker}}
    if variant == 'pattern':
        rule = {'pattern': '^(?!' + marker + '$)[a-z_]+$'}
    elif variant == 'any':
        rule = {'anyOf':[{'enum':remaining[:10]}, {'enum':remaining[10:]}]}
    elif variant == 'one':
        rule = {'oneOf':[{'type':'string'}, {'const':marker}]}
    elif variant == 'all':
        rule = {'allOf':[{'type':['string']}, deny]}
    elif variant == 'condition':
        rule = {'if':{'const':marker}, 'then':False, 'else':True}
    elif variant == 'scope':
        def ref(k):
            return {'$ref':f'#/{defs}/{k}'}
        doc[defs] = {'names':{'not':{'const':('audit' if block else 'shortfalls')}}}
        rule = ref('names')
    elif variant == 'via':
        doc[defs] = {'about':{'description':'不足があるときに使用'}, 'x':deny}
        guard['properties']['shortfalls']={'$ref':f'#/{defs}/about'}
        rule = {'$ref':f'#/{defs}/x'}
    else:
        assert variant == 'value'
        # 0件の許可が必須。条件が追加された場合に適用しない制限を全体に広げない。
        guard['properties']['validation_issues'] = {} if block else {'minItems':99}
        rule = {'not':{'const':'shortfalls'}}
    clause = {'if':guard, 'then':{'propertyNames':rule}}
    if variant == 'scope':
        clause.update({'$id':'https://example.invalid/fields.json', defs:{'names':deny}})
    doc['allOf']=[clause]
    engine.check_schema(doc)
    old = engine(doc)
    for key in ('shortfalls','validation_issues'):
        obj = answer(False,16,'1st','full')
        obj.update(zip(VERSION_KEYS,V62))
        obj['validation_issues']=[{'code':'TEST'}]
        del obj[key]
        old.validate(obj)
    original = deepcopy(doc)
    try:
        result = patch(doc)
    except ValueError as exc:
        assert block and 'propertyNames' in str(exc) and 'shortfalls' in str(exc), (uri,variant,exc)
        outcome = 'stopped'
    else:
        assert not block, (uri, variant)
        engine.check_schema(result)
        for state in ('full','short','stop'):
            engine(result).validate(answer(False,18,'2nd',state))
        outcome = 'written'
    assert doc == original
    return outcome

counts = Counter(exercise(d, case, block) for d,case,block in product(
    DIALECT_CASES, ('pattern','any','one','all','condition','scope','via','value'), (False,True)))
assert counts == {'stopped':24,'written':24}
print(dict(counts))
