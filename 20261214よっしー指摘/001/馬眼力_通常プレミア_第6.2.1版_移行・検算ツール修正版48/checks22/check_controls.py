"""Usage: python3 -B check_controls.py PATH_TO_UNPACKED_REV21
3規格で選出時・停止時に必ず成立する条件と旧制限を組み合わせる。問題検出時は終了値1。
書出しは一時フォルダ内のみ。入力は同梱試験を基に作る合成スキーマ。
"""
from collections import Counter
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory
import json, subprocess, sys

if not __debug__: raise SystemExit('最適化なしで実行してください')
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root/'schema'))
from test_ref import DIALECT_CASES
from test_migration11 import source, answer
from patch_ref import V62, VERSION_KEYS, FILES

def rule(name, on, check):
    guard={'selection_enabled':{'const':on}}
    if name=='role_cap':
        guard[name]={'minimum':1} if on else {'const':0}
    elif name in ('quota','role_quota'):
        guard[name]={'type':'object' if on else 'null'}
    limits={'cap':{'maxProperties':22},
            'version':{'properties':{'prompt_version':{'maxLength':57}}},
            'issues':{'properties':{'validation_issues':{'minItems':1}}}}
    return {'if':{'properties':guard},'then':limits[check]}

def examine(d, field, on, check, stats):
    uri, engine, _=d
    with TemporaryDirectory() as td:
        src=Path(td)
        dst=src/'out'
        raw={}
        for rec,fn in enumerate(FILES):
            doc=source(d,rec,'base')
            if not rec:
                doc['allOf']=[rule(field,on,check)]
            engine.check_schema(doc)
            for role, state in product(('1st','2nd'), ('full',) if rec else ('full','stop')):
                old=answer(rec,16,role,state)
                old.update(zip(VERSION_KEYS,V62))
                if not rec: old.pop('validation_issues')
                engine(doc).validate(old)
                stats['old_ok']+=1
            raw[fn]=json.dumps(doc).encode()
            (src/fn).write_bytes(raw[fn])
        p=subprocess.run([sys.executable,'-B',str(root/'schema/patch_ref.py'),str(src),str(dst)],capture_output=True,text=True)
        assert all((src/fn).read_bytes()==data for fn,data in raw.items())
        if p.returncode:
            assert p.returncode==2 and check=='cap' and 'maxProperties' in p.stderr and not dst.exists(), p.stderr
            stats['expected_stop']+=1
            return
        assert sorted(p.name for p in dst.iterdir())==sorted(FILES)
        stats['written']+=1
        if check=='cap': stats['unexpected_write']+=1
        for rec,fn in enumerate(FILES):
            doc=json.loads((dst/fn).read_text())
            engine.check_schema(doc)
            v=engine(doc)
            for role,state in product(('1st','2nd'), ('full',) if rec else ('full','stop')):
                a=answer(rec,18,role,state)
                err=next(v.iter_errors(a),None)
                if rec or (state=='full')!=on:
                    assert err is None
                    stats['recovery_ok' if rec else 'opposite_ok']+=1
                elif err:
                    key='rejected_'+err.validator
                    if not stats[key]: print('例',field,uri,on,role,err.json_path,err.validator,err.validator_value)
                    stats[key]+=1
                else:
                    stats['target_ok']+=1

total=Counter()
for field in ('control','role_cap','quota','role_quota'):
    stats=Counter()
    for d,on,check in product(DIALECT_CASES,(True,False),('cap','version','issues')):
        examine(d,field,on,check,stats)
    print(field,dict(stats),flush=True)
    total.update(stats)
print('TOTAL',dict(total))
sys.exit(int(bool(total['unexpected_write'] or any(k.startswith('rejected_') for k in total))))
