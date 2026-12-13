"""python3 -B check_conditions.py 展開先
有限値を列挙したJSON Schemaの結果と、全件一致・全件不一致・一部だけ成立の判定を照合。
"""
from collections import Counter
from itertools import product
from pathlib import Path
import sys
if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0,str(Path(sys.argv[1]).resolve()/'schema'))
from patch_ref import normal_condition
from test_ref import DIALECT_CASES


def prop(**keys):
    return {'properties': keys}


def conditions():
    checks = (
        prop(role_cap={'type':'integer','minimum':1,'maximum':7}),
        prop(role_cap={'type':'number','exclusiveMinimum':0,'exclusiveMaximum':8}),
        prop(role_cap={'const':False}),
        prop(role_cap={'type':['integer'],'enum':[0]}),
        prop(role_cap={'not':{'const':5}}),
        prop(role_cap={'multipleOf':2}),
        prop(quota={'type':'null'}),
        prop(quota={'type':'object','required':['A','B','D']}),
        prop(role_quota={'not':{'enum':[None]}}),
        prop(role_quota={'type':'object','minProperties':3,'maxProperties':3}),
        prop(assignment={'type':'null'}),
        prop(selection_enabled={'const':False}),
        prop(allocation_mode={'type':'string'}),
        prop(allocation_mode={'enum':['MIXED','FIRM','VOLATILE']}),
        prop(allocation_mode={'const':None}),
        prop(allocation_mode={'type':'string','pattern':'^MIXED$'}),
        prop(ai_role={'enum':['1st','2nd']}),
        prop(ai_role={'const':'1st'}),
    )
    for n,rule in enumerate(checks):
        yield rule
        yield {'not':rule}
        yield {'anyOf':[rule,{'not':rule}]}
        yield {'oneOf':[rule,{'not':rule}]}
        yield {'allOf':[rule,{'not':rule}]}
        yield {'if':rule,'then':checks[(n+4)%len(checks)],'else':checks[(n+9)%len(checks)]}
        yield {'allOf':[rule,checks[(n+1)%len(checks)]]}
        yield {'anyOf':[rule,checks[(n+3)%len(checks)]]}
    # 中間値を含む全ての役割枠境界を検査する。
    for threshold,op in product(range(0,9),('minimum','maximum','exclusiveMinimum','exclusiveMaximum')):
        yield prop(role_cap={op:threshold})


def records(enabled):
    modes = ['FIRM','MIXED','VOLATILE']
    for role,cap,mode in product(('1st','2nd'),range(1,8) if enabled else [0],
                                 modes if enabled else modes+[None]):
        # 今回の条件は配分内の馬数を見ない。正確な役割枠とモードは別のPHP検査で照合。
        mapping = dict(A=1,B=0,D=0) if enabled else None
        yield dict(ai_role=role,role_cap=cap,selection_enabled=enabled,allocation_mode=mode,
                   role_quota=mapping,quota=mapping)


total=Counter()
for uri,engine,defs in DIALECT_CASES:
    for enabled in (False,True):
        items=list(records(enabled))
        for test in conditions():
            obj = engine(test)
            values = {obj.is_valid(data) for data in items}
            expected = values.pop() if len(values)==1 else None
            got = normal_condition(test, {}, uri, enabled=enabled)
            assert got is expected, (uri, enabled, test, expected, got)
            total[str(expected)]+=1
print("枠の判定とJSON Schemaの独立照合",sum(total.values()),dict(total))
assert sum(total.values())==1080
