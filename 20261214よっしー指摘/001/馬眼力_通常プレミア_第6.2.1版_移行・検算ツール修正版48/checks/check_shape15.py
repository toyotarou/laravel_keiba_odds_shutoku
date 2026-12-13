"""python3 -B check_shape15.py <展開先>。必須キーの存在だけで成立する if 配下の停止時の null。"""
from pathlib import Path
from tempfile import TemporaryDirectory
from copy import deepcopy
from collections import Counter
from itertools import product
import sys,json
if not __debug__: raise SystemExit("最適化なしで実行してください")
sys.path.insert(0,str(Path(sys.argv[1]).resolve()/'schema'))
from test_ref import DIALECT_CASES
from test_migration11 import source,answer
from patch_ref import FILES,V62,VERSION_KEYS,write_pair
def run(d,key,shape):
    _,engine,_=d
    doc=source(d,False,'base')
    doc['required'].remove(key)
    kind='string' if key=='allocation_mode' else 'object'
    active={'pattern':'^(FIRM|MIXED|VOLATILE)$'} if kind=='string' else {'required':['A','B','D']}
    rule={'type':kind,'oneOf':[active,{'type':'null'}]}
    doc['if']={'required':['horses'],**shape}
    doc['then']={'properties':{key:rule}}
    engine.check_schema(doc)
    samples=[answer(False,16,role,state) for role in ('1st','2nd') for state in ('stop','ok')]
    for data in samples:
        old=deepcopy(data);old.update(zip(VERSION_KEYS,V62));del old['validation_issues']
        if not old['selection_enabled']:del old[key]
        engine(doc).validate(old)
    counts=Counter()
    with TemporaryDirectory() as tmp:
        src=Path(tmp); dst=src/'out'
        for name,raw in zip(FILES,[doc,source(d,True,'base')]):
            (src/name).write_text(json.dumps(raw))
        write_pair(src,dst,require_full=True)
        out=json.loads((dst/FILES[0]).read_text())
        engine.check_schema(out)
        for data in samples:
            err=next(engine(out).iter_errors(data),None)
            if data['selection_enabled']:assert not err
            elif err:assert err.json_path=='$.'+key
            counts[('enabled' if data['selection_enabled'] else 'disabled')+('_ng' if err else '_ok')]+=1
    return counts
for shape in ({'type':'object'},{'type':['object']},{'properties':{}},{'properties':{'horses':{}}}):
    results=sum((run(d,k,shape) for d,k in product(DIALECT_CASES,('quota','role_quota','allocation_mode'))),Counter())
    print(shape,dict(results),flush=True)
    assert results == dict(disabled_ok=18, enabled_ok=18), results
