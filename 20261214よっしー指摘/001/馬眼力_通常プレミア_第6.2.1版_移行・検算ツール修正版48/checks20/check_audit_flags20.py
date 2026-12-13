"""追加フラグの否定・単独禁止と分岐ごとの保持を確認する。"""
from pathlib import Path
from copy import deepcopy
import sys
if not __debug__:raise SystemExit("最適化なしで実行してください")
sys.path.insert(0,str(Path(sys.argv[1])/'schema'))
from test_migration11 import source,answer
from test_ref import DIALECT_CASES
from patch_ref import IDS,patch
from itertools import product
flag={'properties':{'audit':{'const':True}}}
strict={**flag,'required':['audit']}
ids={'properties':{IDS:{'minItems':1}}}
default={'if':{'properties':{'eligibility':{'const':'ELIGIBLE'}}},'then':ids}
tests=[
    ({'if':strict,'then':False,'else':default},[True,True,False]),
    ({'if':strict,'then':ids,'else':False},[False,False,False]),
    ({'if':flag,'then':False},[False,True,False]),
    ({'if':flag,'then':ids,'else':default},[True,True,False]),
    ({'if':{'properties':{'audit':{'const':False}}},'then':ids},[True,False,True]),
    ({'if':{'required':['audit']},'then':ids,'else':default},[True,False,False]),
]
n=0
for (when,verdict),d,rec in product(tests,DIALECT_CASES,[True,False]):
    old=source(d,rec,'base')
    row=old['properties']['horses']['items']
    row['properties']['audit']={'type':'boolean'}
    row['allOf'].append(deepcopy(when))
    doc=patch(old,rec)
    val=d[1](doc)
    for flag,expect in zip((None,False,True),verdict):
        q=answer(rec,18,'1st','full')
        if flag is not None:
            for h in q['horses']:h['audit']=flag
        assert val.is_valid(q)==expect, (when,flag,expect)
        n+=1
print('OK',n)
