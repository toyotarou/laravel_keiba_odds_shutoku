"""移行時、通常と復旧の必須欄の連動が複数段になっている例を検査する。"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys
if not __debug__: raise SystemExit("最適化を外して実行してください")
sys.path.insert(0,str(Path(sys.argv[1]).resolve()/'schema'))
from patch_ref import patch, VERSION_KEYS, V62
from test_ref import DIALECT_CASES
from test_migration11 import source, answer

total=Counter()
for d, reverse, mode in product(DIALECT_CASES,[False,True],['optional','gate','recovery_cap','scoped','scoped_control','banned','extra','lower','closed']):
    uri, engine, defs=d
    rec=mode in ('optional','gate','recovery_cap')
    dep='dependencies' if defs=='definitions' else 'dependentSchemas'
    req='dependencies' if defs=='definitions' else 'dependentRequired'
    schema=source(d,rec,'ids')
    if rec:
        schema['properties'].update({name:{'type':'integer'} for name in ('a','b','c','audit')})
        key='audit' if mode=='optional' else 'horses'
        final={'maxProperties':6} if mode!='gate' else {'properties':{'prompt_version':{'maxLength':57}}}
        schema[defs]={'guard':{'allOf':[{'required':['a']},{'required':['b']}]},'end':final}
        schema['allOf']=[
            {'if':{'required':[key]},'then':{'required':['a']}},
            {req:{'a':['b']}},
            {'if':{'$ref':f'#/{defs}/guard','title':'必須の組'},'then':{'required':['c']}},
            {dep:{'c':{'$ref':f'#/{defs}/end','description':'最後の制約'}}}]
    else:
        schema['required'].remove('shortfalls')
        if mode.startswith('scoped'):
            # 異なる $id にある同名定義が一方だけ必須条件に当たる。
            local=mode=='scoped'
            guard=lambda known:{'required':['validation_issues' if known else 'audit']}
            schema[defs]={'guard':guard(not local)}
            schema['allOf']=[{'$id':'https://example.invalid/child.json',defs:{'guard':guard(local)},
                              'if':{'$ref':f'#/{defs}/guard'},'then':{'maxProperties':22}}]
        else:
            end={'banned':{'properties':{'horses':False}},'extra':{'required':['audit']},
                 'lower':{'minProperties':24},'closed':{'additionalProperties':False}}[mode]
            schema['allOf']=[{'if':{'required':['validation_issues']},
                  'then':{dep:{'horses':{'if':{'allOf':[{'type':'object'},{'required':['shortfalls']}]},
                                            'then':end}}}}]
    if reverse:schema['allOf'].reverse()
    engine.check_schema(schema)
    old=answer(rec,16,'1st','full')
    old.update(zip(VERSION_KEYS,V62))
    if rec and mode!='optional':old.update(a=1,b=2,c=3)
    if not rec:del old['validation_issues']
    if mode=='recovery_cap':
        # この1種だけは移行前から矛盾する復旧設定。無効な原本を出力しない。
        assert not engine(schema).is_valid(old)
    else:
        engine(schema).validate(old)
    before=deepcopy(schema)
    stop=mode not in ('gate','optional','scoped_control')
    try:
        new=patch(schema,recovery=rec)
    except ValueError as exc:
        assert stop and any(k in str(exc) for k in ('23','maxProperties','必須欄')), (uri,mode,exc)
        total['stopped']+=1
    else:
        assert not stop, (uri,mode)
        engine.check_schema(new)
        data=answer(rec,18,'2nd','full')
        if mode=='gate':data.update(a=1,b=2,c=3)
        engine(new).validate(data)
        total['accepted']+=1
    assert schema==before
assert total=={'stopped':36,'accepted':18}
print(dict(total))
