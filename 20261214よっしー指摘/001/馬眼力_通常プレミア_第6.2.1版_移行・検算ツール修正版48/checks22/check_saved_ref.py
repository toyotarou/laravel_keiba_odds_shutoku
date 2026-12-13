"""python3 -B check_saved_ref.py 展開先 [php]
保存単勝に基づく参考馬。旧設定の通常側が順位用IDを要求していないか確認する。
監査欄は合成の任意欄。監査は省略する。通常選出・停止それぞれから復旧用も検査する。
"""
import sys, json, subprocess
from pathlib import Path
from itertools import product
from collections import Counter
from tempfile import TemporaryDirectory
if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
php = sys.argv[2] if len(sys.argv)>2 else 'php'
sys.path[:0] = [str(root), str(root/'schema')]
from patch_ref import FILES, V62, VERSION_KEYS, IDS
from test_ref import DIALECT_CASES
from test_migration11 import source,answer
from yellow_621 import parse_cases,project
from verify_all import trial
import quota_checks as qc

def build(rid, values, role, active):
    race = qc.allocate(qc.BASE,len(values),1)[1]
    own = race if role=='1st' else qc.second(race,5)
    f,a,r = trial(rid,project(values),own if active else None,role,False)
    for obj in (f,a):
        obj.update(snapshot_hash='0'*64, mode='MIXED' if active else 'UNKNOWN',
                   mode_status='CONFIRMED' if active else 'UNRESOLVED',
                   allocation_mode='MIXED' if active else None, mode_policy_id='review21',
                   target_count=sum(race), role_cap=sum(own) if active else 0,
                   quota=dict(zip('ABD',race)) if active else None, learning_stage='COLLECT_ONLY')
    for obj in (a,r):
        for row in obj['horses']:
            for ev, family in zip(row['evidence'], ('ability','market')):
                ev['family']=family
            if row['band']=='REF':
                assert row['evidence'] and row[IDS]==[] and row['rank_basis']=='NOT_RANKED'
                if obj is a:
                    assert not row['public_candidate'] and row['nonselect_reason']['code']==('REFERENCE_ONLY' if active else 'SELECTION_DISABLED')
    return f,a,r

def change(doc,case):
    eligible={'eligibility':{'const':'ELIGIBLE'}}
    ordinary={'if':{'properties':eligible},'then':{'properties':{IDS:{'minItems':1}}}}
    if case=='evidence':
        ordinary['if']['properties']['evidence']={'minItems':1}
    row=doc['properties']['horses']['items']
    if case.startswith('audit_'):
        row['properties']['audit']={'type':'boolean'}
        strict={'properties':{IDS:{'minItems':2}}}
        pred={'required':['audit'],'properties':{'audit':{'const':True},**eligible}}
        rule=({'if':pred,'then':strict,'else':ordinary} if case=='audit_control' else
              {'if':{'not':pred},'then':ordinary,'else':strict})
    else:
        rule=ordinary
    row['allOf'].append(rule)

def exercise(d,case,c):
    engine=d[1]
    with TemporaryDirectory() as td:
        src=Path(td)
        dst=src/'new'
        for rec,fn in enumerate(FILES):
            doc=source(d,rec,'base')
            change(doc,case)
            engine.check_schema(doc)
            for role,state in product(('1st','2nd'), ('full',) if rec else ('full','stop')):
                old=answer(rec,16,role,state)
                old.update(zip(VERSION_KEYS,V62))
                if not rec: old.pop('validation_issues')
                engine(doc).validate(old)
            (src/fn).write_text(json.dumps(doc),encoding='utf-8')
        subprocess.run([sys.executable,'-B',str(root/'schema/patch_ref.py'),str(src),str(dst)],
                       check=True,stdout=subprocess.PIPE)
        for rec,fn in enumerate(FILES):
            doc=json.loads((dst/fn).read_bytes())
            engine.check_schema(doc)
            v=engine(doc)
            props=doc['properties']
            keys=props['horses']['items']['properties']
            for f,a,r in dataset:
                obj=r if rec else a
                item={k:obj[k] for k in props}
                item['horses']=[{k:val for k,val in h.items() if k in keys} for h in obj['horses']]
                e=next(v.iter_errors(item),None)
                name='recovery' if rec else 'active' if f['selection_enabled'] else 'stop'
                if e:
                    if not c['bad_'+name]:
                        print('例',case, name,d[0],f['race_id'],f['ai_role'],e.json_path,e.validator,e.validator_value)
                    assert e.validator=='minItems' and e.json_path.endswith('.'+IDS)
                c[('bad_' if e else 'ok_')+name]+=1

data=parse_cases((root/'odds_15.json').read_bytes())
sample={k:v for k,v in data.items() if len(v)>16}
assert len(sample)==2
for rid,values in sample.items():
    print(rid,'参考馬',[(str(r)+'番人気',str(h)+'番',str(values[h])+'倍') for r,h in enumerate(values,1) if r>16])
dataset=[build(rid,v,role,active) for (rid,v),role,active in product(sample.items(),('1st','2nd'),(True,False))]
p=subprocess.run([php,str(root/'php/cross.php')], input=''.join(json.dumps(t)+'\n' for t in dataset),
                 text=True,capture_output=True,check=True)
assert len(dataset)==int(p.stdout)==8
print('PHP 8組を受理。採点・根拠・回答・旧設定は合成。')
failed=[]
for example in ('control','evidence','audit_control','audit_inverted'):
    counts=Counter()
    for d in DIALECT_CASES:exercise(d,example,counts)
    valid=counts==dict(ok_active=12,ok_stop=12,ok_recovery=24)
    print('OK' if valid else 'NG',example,dict(counts))
    if not valid:failed.append(example)
print('要確認',failed)
raise SystemExit(int(bool(failed)))
