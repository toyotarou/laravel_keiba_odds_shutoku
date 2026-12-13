"""修正版21の checks21/check_audit.py を基にした同値条件の照合。問題検出時は終了値1。
python3 -B check_audit_equivalence.py 試験対象の展開先 [--r24]
監査欄はテスト用に追加した任意の欄。運用データは使用しない。
"""
import json
import subprocess
import sys
from pathlib import Path
from collections import Counter
from itertools import product
from tempfile import TemporaryDirectory
if not __debug__:
    raise SystemExit('最適化なしで実行してください')
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root/'schema'))
from test_migration11 import source,answer
from test_ref import DIALECT_CASES
from patch_ref import FILES,IDS,V62,VERSION_KEYS
from patch_ref import R24
old_ids = R24 if '--r24' in sys.argv[2:] else V62
print('移行前の版',old_ids[1],flush=True)


def original(d,rec,case):
    schema=source(d,rec,'base')
    row=schema['properties']['horses']['items']
    row['properties']['audit']={'type':'boolean'}
    eligible={'properties':{'eligibility':{'const':'ELIGIBLE'}}}
    enabled={'required':['audit'],'properties':{'audit':{'const':True}}}
    ordinary={'if':eligible,'then':{'properties':{IDS:{'minItems':1}}}}
    extra={'properties':{IDS:{'minItems':2}}}
    if case=='nested':
        branch={'if':enabled,'then':{'if':eligible,'then':extra},'else':ordinary}
    else:
        condition={'required':['audit'],'properties':{**enabled['properties'],**eligible['properties']}}
        # 監査が明示的に真かつ適格の場合のみ、追加の監査制約を課す。
        if case=='inverted':
            branch={'if':{'not':condition},'then':ordinary,'else':extra}
        elif case=='negative_flag':
            # audit は boolean 型なので、audit が存在し真であることの同値な表現。
            test={'not':{'properties':{'audit':{'const':False}}}}
            branch={'if':{'allOf':[test,eligible]},'then':extra,'else':ordinary}
        else:
            branch={'if':condition,'then':extra,'else':ordinary}
        # 旧スキーマで欠損／真／偽のすべてと適格・不適格で両分岐の意図が同一か確認。
        for flag,el in product((None,False,True),('ELIGIBLE','NO_EVIDENCE','UNVERIFIED')):
            h={'eligibility':el}
            if flag is not None:h['audit']=flag
            predicted=d[1](branch['if']).is_valid(h)
            strict=branch['then' if predicted else 'else']==extra
            assert strict==(flag is True and el=='ELIGIBLE')
    row['allOf'].append(branch)
    return schema

def exercise(case,d,t):
    uri,engine,_=d
    with TemporaryDirectory() as tmp:
        src=Path(tmp)
        dst=src/'new'
        saved={}
        for rec,filename in enumerate(FILES):
            old=original(d,rec,case)
            for k,x in zip(VERSION_KEYS,old_ids):old["properties"][k]["const"]=x
            engine.check_schema(old)
            v=engine(old)
            for role,flag in product(('1st','2nd'),(None,False,True)):
                a=answer(rec,16,role,'full')
                if not rec:a.pop('validation_issues')
                a.update(zip(VERSION_KEYS,old_ids))
                for h in a['horses']:
                    if flag is not None:h['audit']=flag
                    if flag:
                        if len(h['evidence'])==1:h['evidence'].append({'evidence_id':'f'})
                        h[IDS]=['e','f']
                v.validate(a)
                t['old_ok']+=1
            saved[filename]=json.dumps(old).encode()
            (src/filename).write_bytes(saved[filename])
        proc=subprocess.run([sys.executable,'-B',str(root/'schema/patch_ref.py'),str(src),str(dst)],
                            capture_output=True,text=True)
        assert all((src/n).read_bytes()==saved[n] for n in FILES)
        assert proc.returncode==0,proc.stderr
        t['written']+=1
        for rec,filename in enumerate(FILES):
            doc=json.loads((dst/filename).read_bytes())
            engine.check_schema(doc)
            v=engine(doc)
            for n,role,state,flag in product((16,17,18),('1st','2nd'),('full',) if rec else ('full','stop'),(None,False,True)):
                a=answer(rec,n,role,state)
                refs=[h for h in a['horses'] if h['band']=='REF']
                assert len(refs)==n-16
                for h in refs:
                    assert h['evidence'] and h[IDS]==[]
                    if flag is not None:h['audit']=flag
                err=next(v.iter_errors(a),None)
                label='recovery' if rec else state
                if n==16:
                    key='control16_bad' if err else 'control16_ok'
                elif flag is True:
                    key='audit_rejected' if err else 'audit_leak'
                else:
                    key=('wrong_reject_' if err else 'valid_')+label+('_absent' if flag is None else '_false')
                if err and not t[key] and key.startswith('wrong_reject_'):
                    print('例',case,key,n,uri,err.json_path,err.validator,err.validator_value,list(err.absolute_schema_path))
                t[key]+=1

failed=[]
for case in ('combined','inverted','negative_flag'):
    counts=Counter()
    for d in DIALECT_CASES:exercise(case,d,counts)
    ok=(counts['control16_ok']==54 and counts['audit_rejected']==36
        and sum(v for k,v in counts.items() if k.startswith('valid_'))==72)
    print('OK' if ok else 'NG',case,dict(counts),flush=True)
    if not ok:failed.append(case)
print('要確認',failed)
sys.exit(int(bool(failed)))
