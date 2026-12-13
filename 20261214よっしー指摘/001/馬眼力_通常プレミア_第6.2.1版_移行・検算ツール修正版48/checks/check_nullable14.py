"""停止用の明示 null、分岐の逆順、共有定義、危険な分岐の停止を検査。"""
from pathlib import Path
import sys
from copy import deepcopy
if not __debug__: raise SystemExit('最適化を外してください')
sys.path.insert(0, str(Path(sys.argv[1]).resolve()/'schema'))
from test_ref import DIALECT_CASES
from patch_ref import adjust_stop_rule
n = bad = 0
for uri, engine, defs in DIALECT_CASES:
    for key in ('quota','role_quota','allocation_mode'):
        mode=key=='allocation_mode'
        kind='string' if mode else 'object'
        guard={'pattern':'^(FIRM|MIXED|VOLATILE)$'} if mode else {'required':['A','B','D']}
        scope={defs:{'active':guard,'disabled':{'const':None},'confused':{'type':'null'}}}
        link=lambda name: {'$ref':f'#/{defs}/{name}'}
        for active in [guard,link('active'),{**guard,'type':[kind,'null']}]:
            for branch in [{'const':None},{'type':'null','description':'disabled'},{'enum':[None]},link('disabled')]:
                for choices in [[active,branch],[branch,active]]:
                    old={'type':kind,'oneOf':choices}
                    before=deepcopy((scope,old))
                    new=adjust_stop_rule(old,key,'test',scope=scope)
                    assert 'oneOf' in new and (scope,old)==before
                    doc={'$schema':uri,**scope,'properties':{'field':new,'other':link('active')}}
                    engine.check_schema(doc)
                    v=engine(doc)
                    assert v.is_valid({'field':None,'other':None})
                    assert v.is_valid({'field':'MIXED' if mode else dict(A=1,B=2,D=0)})
                    assert not v.is_valid({'field':'INVALID' if mode else {'A':1}})
                    n+=1
        for choices in [[guard,guard],[guard,{'type':'null','enum':[1]}],
                        [link('confused'),{'const':None}],[{'type':'array'},{'const':None}],
                        [{'allOf':[guard]},{'type':'null'}],[{'$id':'other'}, {'const':None}],
                        [{'type':kind,'$ref':f'#/{defs}/active'}, {'const':None}],
                        [{'$ref':'https://invalid.invalid/test'}, {'const':None}],
                        [{'not':{'type':kind}}, {'const':None}]]:
            try:adjust_stop_rule({'oneOf':choices},key,'test',scope=scope)
            except ValueError:bad+=1
            else:raise AssertionError(choices)
print('PASS migrated', n, 'stopped', bad)

assert (n,bad)==(216,81)
