"""python3 -B check_clean19.py 展開先 [php]。運用中の設定は使用しない。"""
import sys, json, subprocess, tempfile
from collections import Counter
from itertools import product
from pathlib import Path
if not __debug__:raise SystemExit('最適化なしで実行してください')
root=Path(sys.argv[1]).resolve()
php=sys.argv[2] if len(sys.argv)>2 else 'php'
sys.path[:0]=[str(root),str(root/'schema')]
from verify_all import trial
from yellow_621 import project
import quota_checks as qc
from test_migration11 import source,answer
from test_ref import DIALECT_CASES
from patch_ref import FILES,VERSION_KEYS,NORMAL_KEYS,R24,V62,V621

def record(n,role,mode):
    state=('FIRM','MIXED','VOLATILE','PROVISIONAL','STOP')[mode]
    on=mode!=4
    m=mode if mode<3 else 1
    mode_id=('FIRM','MIXED','VOLATILE')[m]
    q=qc.allocate(qc.BASE,n,m)[1]
    own=q if role=='1st' else qc.second(q,5)
    # 低い人気の馬ほど馬番を小さくする。欠番がある時も18番を含む。
    odds={19-i:1+i for i in range(1,n+1)}
    f,a,r=trial(f'CASE_{n}_{state}',project(odds),own if on else None,role,mode==3)
    for obj in (f,a):
        obj.update(mode=mode_id if mode<3 else 'UNKNOWN',mode_status='CONFIRMED' if mode<3 else 'PROVISIONAL' if on else 'UNRESOLVED',
          allocation_mode=mode_id if on else None,mode_policy_id='test',target_count=sum(q),role_cap=sum(own) if on else 0,
          quota=dict(zip('ABD',q)) if on else None,learning_stage='COLLECT_ONLY',snapshot_hash='1'*64)
    for data in (a,r):
        for h in data['horses']:
            h['evidence'][0]['family']='ability'
            if h['band']=='REF' and h['horse_no']==2:
                h['tier']='A'
                h['evidence'].append({'evidence_id':'e2','family':'market'})
    if mode==3:
        a['validation_issues']=[dict(code='TEST',severity='INFO',horse_no=None,field=None,reason='試験')]
    assert set(a)==set(NORMAL_KEYS) and len(a)==23
    assert all(h>max(n-16,0) for h in a['public_candidates'])
    assert all(h['band']==('REF' if h['horse_no']<3 else 'D' if h['horse_no']<7 else 'B' if h['horse_no']<13 else 'A') for h in f['runners'])
    return f,a,r

def view(data,doc):
    fields=doc['properties']
    row=fields['horses']['items']['properties']
    result={k:data[k] for k in fields}
    result['horses']=[{k:h[k] for k in row} for h in data['horses']]
    return result

records=[record(*case) for case in product(range(1,19),('1st','2nd'),range(5))]
run=subprocess.run([php,str(root/'php/cross.php')], input=''.join(json.dumps(t)+'\n' for t in records),
                   capture_output=True,text=True)
assert run.returncode==0 and int(run.stdout)==len(records)==180,run.stderr
print("PHP 1～18頭・両役・5状態の通常と復旧",len(records),"組受理",flush=True)
total=Counter()
for d,(version,ids) in product(DIALECT_CASES,(('r24',R24),('6.2',V62),('6.2.1',V621))):
    uri,engine,_=d
    stats=Counter()
    with tempfile.TemporaryDirectory() as tmp:
        src=Path(tmp)
        out=src/'new'
        raw={}
        for rec,name in enumerate(FILES):
            s=source(d,rec,'base')
            for field,value in zip(VERSION_KEYS,ids):s['properties'][field]['const']=value
            engine.check_schema(s)
            for role in ('1st','2nd'):
                old=answer(rec,16,role,'full')
                old.update(zip(VERSION_KEYS,ids))
                if not rec:old.pop('validation_issues')
                engine(s).validate(old)
                stats['old_ok']+=1
            raw[name]=json.dumps(s).encode()
            (src/name).write_bytes(raw[name])
        run=subprocess.run([sys.executable,'-B',str(root/'schema/patch_ref.py'),str(src),str(out)],text=True,capture_output=True)
        assert run.returncode==0,run.stderr
        assert all((src/name).read_bytes()==data for name,data in raw.items())
        stats['pairs']+=1
        for rec,name in enumerate(FILES):
            doc=json.loads((out/name).read_bytes())
            engine.check_schema(doc)
            v=engine(doc)
            for case in records:
                p=view(case[1+rec],doc)
                if not rec:assert set(p)==set(NORMAL_KEYS)
                v.validate(p)
                stats['recovery_ok' if rec else 'normal_ok']+=1
                if not rec:
                    p.pop('validation_issues')
                    assert not v.is_valid(p)
                    stats['missing_issue_rejected']+=1
    print(uri,version,dict(stats),flush=True)
    total.update(stats)
print('TOTAL',dict(total))
assert total==dict(old_ok=36,pairs=9,normal_ok=1620,recovery_ok=1620,missing_issue_rejected=1620)
