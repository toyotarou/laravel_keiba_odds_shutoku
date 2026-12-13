"""方針IDの必須数・依存関係を有限候補の総当たりと比較。python3 -B policy_controls.py 展開先"""
import sys
from pathlib import Path
from itertools import product
if not __debug__ or len(sys.argv) != 2:
    raise SystemExit('python3 -B policy_controls.py 展開先')
sys.path.insert(0,str(Path(sys.argv[1]).resolve()/'schema'))
from test_ref import DIALECT_CASES
from patch_ref import reference_index, check_strict_state

def can_record(a,b):
    refs = {}
    for d in (a,b):
        reference_index(d,array_dialects=refs)
    try:
        check_strict_state((a,b),{'mode_policy_id'},refs,True,'1st')
    except ValueError as e:
        if 'mode_policy_id' not in str(e):
            raise
        return False
    return True

def model(d, body):
    return {'$schema': d[0], 'properties': {'mode_policy_id': body}}

def run(d,e):
    # 通常側で x,y,z の整数だけが可能な場合、各キーの有無を全列挙できる。
    vals = [{k:1 for k,on in zip('xyz',bits) if on} for bits in product((0,1),repeat=3)]
    good, bad = 0, 0
    for count,req,kind in product(range(4),([],['x']), ('direct','chain','schema','inactive')):
        left = {'type':'object','required':req, 'properties':{k:{'type':'integer'} for k in 'xyz'},
                'minProperties':count,'additionalProperties':False}
        old = 'draft-07' in d[0]
        key = 'dependencies' if old else 'dependentRequired'
        if kind == 'direct':
            left[key] = {'x':['z']}
        elif kind == 'chain':
            left[key] = {'x':['y'],'y':['z']}
        elif kind == 'schema':
            left['dependencies' if old else 'dependentSchemas'] = {'x': {'required':['z']}}
        else:
            left['dependentRequired' if old else 'dependencies'] = {'x':['z']}
        ls = d[1](left)
        options = [v for v in vals if ls.is_valid(v)]
        for forbidden in ('','z','yz','xyz'):
            right={'type':'object','properties':{k:{'type':'string'} for k in forbidden}}
            rs = e[1](right)
            expected=any(rs.is_valid(v) for v in options)
            actual=can_record(model(d,left),model(e,right))
            if expected == actual:
                good+=1
            else:
                bad+=1
                print('不一致',d[0],e[0],left,right,expected,actual)
    return good, bad

results = [run(d,e) for d,e in product(DIALECT_CASES,repeat=2)]
print('総数',sum(sum(pair) for pair in results),'不一致',sum(pair[1] for pair in results))
sys.exit(int(any(pair[1] for pair in results)))
