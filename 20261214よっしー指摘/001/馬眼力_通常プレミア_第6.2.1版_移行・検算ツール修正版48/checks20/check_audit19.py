"""python3 -B check_audit19.py 展開先。合成原本だけを使う。"""
from itertools import product
from pathlib import Path
import sys,json,tempfile,subprocess
from collections import Counter

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
totals=Counter()
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root/'schema'))
from test_ref import DIALECT_CASES
from test_migration11 import source,answer
from patch_ref import IDS, FILES, V62, VERSION_KEYS

def settings(d,rec,kind):
    doc=source(d,rec,'base')
    row=doc['properties']['horses']['items']
    row['properties']['audit']={'type':'boolean','default':False}
    if kind=='mandatory': row['required'].append('audit')
    ids={'properties':{IDS:{'minItems':1}}}
    el={'properties':{'eligibility':{'const':'ELIGIBLE'}}}
    audit={'properties':{'audit':{'const':True}}}
    guard={'properties':{**el['properties'],**audit['properties']}}
    nested={'if':el,'then':ids}
    strict={'required':['audit'],**guard}
    cases={
        'base':nested,
        'optional':{'if':guard,'then':ids},
        'required_in_if':{'if':strict,'then':ids},
        'mandatory':{'if':strict,'then':ids},
        'else':{'if':{'required':['audit'],**audit},'then':ids,'else':nested},
        'omitted':{'if':audit,'then':nested},
    }
    row['allOf'].append(cases[kind])
    return doc

def example(rec,n,role,state,kind,value):
    a=answer(rec,n,role,state)
    for h in a['horses']:
        if value is not None:
            h['audit']=value
        elif kind=='mandatory':
            h['audit']=False
    return a

for kind in ('base','optional','required_in_if','mandatory','else','omitted'):
    stats=Counter()
    for d in DIALECT_CASES:
        uri,engine,_=d
        with tempfile.TemporaryDirectory() as temp:
            src=Path(temp); dst=src/'new'
            saved={}
            for rec,name in enumerate(FILES):
                old=settings(d,rec,kind)
                engine.check_schema(old)
                for role,flag in product(('1st','2nd'), (True,False,None)):
                    packet=example(rec,16,role,'full',kind,flag)
                    packet.update(zip(VERSION_KEYS,V62))
                    if not rec: del packet['validation_issues']
                    engine(old).validate(packet)
                    stats['old_ok']+=1
                saved[name]=json.dumps(old).encode()
                (src/name).write_bytes(saved[name])
            run=subprocess.run([sys.executable,'-B',str(root/'schema'/'patch_ref.py'),str(src),str(dst)], text=True,capture_output=True)
            assert all((src/n).read_bytes()==b for n,b in saved.items())
            assert run.returncode==0,run.stderr
            stats['written']+=1
            for rec,name in enumerate(FILES):
                schema=json.loads((dst/name).read_bytes())
                engine.check_schema(schema)
                v=engine(schema)
                for n,role,state,flag in product((16,17,18), ('1st','2nd'), ('full',) if rec else ('full','stop'), (False,True) if kind=='mandatory' else (None,False,True)):
                    packet=example(rec,n,role,state,kind,flag)
                    expect=(n==16 or kind=='base' or flag is not True)
                    err=next(v.iter_errors(packet),None)
                    if bool(err)==expect:
                        label=('recovery' if rec else 'normal')+('_bad_accept' if err is None else '_bad_reject')+'_'+str(flag)
                        if not stats[label]: print(kind,label,uri,n,role,state, (err.json_path,err.message) if err else 'accepted')
                        stats[label]+=1
                    else:
                        stats['ok_'+str(n)]+=1
    print(kind,dict(stats),flush=True)

    for k,v in stats.items():
        category = ('wrong_accept' if '_bad_accept_' in k else 'wrong_reject' if '_bad_reject_' in k else
                    'expected' if k.startswith('ok_') else k)
        totals[category]+=v
print("TOTAL",dict(totals))
assert totals['old_ok']==216 and totals['written']==18
assert totals['expected']+totals['wrong_reject']+totals['wrong_accept']==918
sys.exit(int(bool(totals['wrong_reject'] or totals['wrong_accept'])))
