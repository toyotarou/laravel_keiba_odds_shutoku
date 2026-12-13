"""python3 -B checks/check_order16.py .　同じ参照と件数上限の順番を逆転させて照合。"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from test_ref import DIALECT_CASES
from test_migration11 import source, answer
from patch_ref import patch, V62, VERSION_KEYS

totals=Counter()
for d,reverse,cap,target in product(DIALECT_CASES,(False,True),(22,23),(22,23)):
    uri,engine,defs=d
    original=source(d,False,'base')
    original[defs]={'limit':{'maxProperties':target}}
    pair=[('$ref',f'#/{defs}/limit'),('maxProperties',cap)]
    original['allOf']=[dict(pair[::-1] if reverse else pair)]
    engine.check_schema(original)
    sample=answer(False,16,'1st','full')
    sample.update(zip(VERSION_KEYS,V62))
    del sample['validation_issues']
    engine(original).validate(sample)
    before=deepcopy(original)
    forbidden=target<23 or (defs!='definitions' and cap<23)
    try:
        migrated=patch(original)
    except ValueError as exc:
        assert forbidden and 'maxProperties' in str(exc),(uri,reverse,cap,target,str(exc))
        totals['stopped']+=1
    else:
        assert not forbidden,(uri,reverse,cap,target)
        engine.check_schema(migrated)
        for role,state in product(('1st','2nd'),('full','stop')):
            engine(migrated).validate(answer(False,18,role,state))
            totals['valid']+=1
        totals['written']+=1
    assert original==before
assert totals==dict(stopped=16,written=8,valid=32),totals
print('3規格・参照の記述順と上限を照合',dict(totals))
