"""修正版11 共有条件と必須項目の追試。実行例 python3 -B checks/check_shared11.py . --php php
成功なら有効応答を受け入れ、非対応なら移行を停止することを確認。書き出した矛盾は終了値1。
"""
from argparse import ArgumentParser
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory
import json, subprocess, sys
if not __debug__: raise SystemExit('最適化を無効にしてください')
args=ArgumentParser(description=__doc__)
args.add_argument('folder',type=Path)
args.add_argument('--php',default='php')
opt=args.parse_args()
root=opt.folder.resolve()
sys.path[:0]=[str(root),str(root/'schema')]
from verify_all import trial
from yellow_621 import project
from patch_ref import NORMAL_KEYS, VERSION_KEYS, V62, FILES, IDS, write_pair
from test_ref import sample, DIALECT_CASES

def make(n,role,on):
    q=(3,3,1) if role=='1st' else (1,3,1)
    f,a,r=trial(f'M{n}',project({19-k:k+1 for k in range(1,n+1)}),q if on else None,role,False)
    for ob in (f,a):
        ob.update(mode='MIXED' if on else 'UNKNOWN',mode_status='CONFIRMED' if on else 'UNRESOLVED',
                  allocation_mode='MIXED' if on else None,mode_policy_id='test',quota=dict(A=3,B=3,D=1) if on else None,
                  role_cap=sum(q) if on else 0,target_count=7,learning_stage='COLLECT_ONLY',snapshot_hash='0'*64)
    assert len(a)==23 and set(a)==set(NORMAL_KEYS)
    return f,a,r

cases={(n,role,on):make(n,role,on) for n,role,on in product((16,17,18),('1st','2nd'),(True,False))}
proc=subprocess.run([opt.php,str(root/'php/cross.php')],check=True,stdout=subprocess.PIPE,
        input=''.join(json.dumps(data)+'\n' for data in cases.values()).encode())
assert int(proc.stdout)==len(cases)==12
print('PHPで12組を確認。通常の最上位は23項目。馬行と復旧は試験対象の欄に限定。')

def fixture(dialect,rec,kind):
    uri,engine,defs=dialect
    d=sample(rec)
    d['$schema']=uri
    d['$id']='https://fixture.invalid/'+FILES[rec]
    d[defs]={}
    p=d['properties']
    row=p['horses']['items']
    if not rec:
        for name in NORMAL_KEYS: p.setdefault(name,{})
        d['required']=[k for k in NORMAL_KEYS if k!='validation_issues']
        d['additionalProperties']=False
    def ref(name,rule):
        assert name not in d[defs]
        d[defs][name]=rule
        return {'$ref':f'#/{defs}/{name}'}
    def link(name,rule):
        return ref(name+'2',ref(name+'1',rule))
    if kind=='version_suffix':
        d['patternProperties']={'_version$':{'maxLength':57}}
        if rec: p['other_version']={}
    if kind=='eligible_shared':
        holder=link('rankReq',{'minItems':1})
        row['properties']['old_ids']=holder
        row['allOf'].append({'if':{'properties':{'eligibility':{'const':'ELIGIBLE'}},'required':['eligibility']},
                             'then':{'properties':{IDS:holder}}})
    if kind=='other_ref':
        row['properties']['other_band']={'$ref':'#/properties/horses/items/properties/band'}
    if kind=='nested_id':
        row['$id']='https://fixture.invalid/horses.json'
        row[defs]={'limit':{'minItems':1}}
        d[defs]['limit']={'minItems':2}
        row['allOf'].append({'properties':{IDS:{'$ref':f'#/{defs}/limit'}}})
    if rec: return d
    if kind in ('shared','shared_allOf'):
        for k in ('shortfalls','validation_issues','public_candidates'):
            items={'type':'integer','minimum':1,'maximum':18} if k=='public_candidates' else {'type':'object'}
            old={'type':'array','items':items,'minItems':1,'uniqueItems':True}
            mapped=link(k,old)
            row['properties']['other_'+k]=mapped
            if k!='validation_issues': d['required'].remove(k)
            if kind=='shared': p[k]=mapped
            else: d.setdefault('allOf',[]).append({'properties':{k:mapped}})
    if kind=='quotas':
        quotas=link('old_quota',{'type':'object','required':['A','B','D'],'additionalProperties':False,
                 'properties':{b:{'type':'integer','minimum':0} for b in 'ABD'}})
        p.update(quota=quotas,role_quota=quotas,role_cap=link('old_cap',{'type':'integer','minimum':1}),
                 allocation_mode=link('old_mode',{'type':'string','enum':['MIXED','FIRM','VOLATILE']}))
        for k in ('quota','role_quota','role_cap','allocation_mode'):d['required'].remove(k)
    schema='dependencies' if defs=='definitions' else 'dependentSchemas'
    if kind in ('extra_name','min24','false_schema','max22','max23','optional','min24_direct','allOf_ref'):
        p['other']={'type':'boolean'}
        extra={'extra_name':{'required':['other']},'min24':{'minProperties':24},
               'false_schema':False,'max22':{'maxProperties':22},'max23':{'maxProperties':23},
               'optional':{'maxProperties':10},'allOf_ref':{'properties':{'validation_issues':{'minItems':1}}}}
        if kind=='min24_direct':
            d['minProperties']=24
        elif kind=='allOf_ref':
            d['allOf']=[link('inner',extra[kind])]
        else:
            trigger='other' if kind=='optional' else 'validation_issues'
            d[schema]={trigger:{'allOf':[link('inner',extra[kind])]}}
    return d

def project_fields(s,obj):
    out=deepcopy({k:obj[k] for k in s['properties'] if k in obj})
    fields=s['properties']['horses']['items']['properties']
    out['horses']=[{k:h[k] for k in fields if k in h} for h in obj['horses']]
    return out

def check(dialect,kind,ct):
    uri,engine,defs=dialect
    stop_kind=kind in ('extra_name','min24','false_schema','max22','min24_direct','other_ref')
    old=[fixture(dialect,i,kind) for i in (0,1)]
    with TemporaryDirectory() as td:
        src,out=Path(td),Path(td)/'converted'
        blobs={}
        for i,s in enumerate(old):
            engine.check_schema(s)
            checker=engine(s)
            blobs[FILES[i]]=json.dumps(s).encode()
            (src/FILES[i]).write_bytes(blobs[FILES[i]])
            for (n,role,on),data in cases.items():
                if n!=16 or (i and not on):continue
                ob=project_fields(s,data[i+1])
                ob.update(zip(VERSION_KEYS,V62))
                if not i:
                    ob.pop('validation_issues')
                    if kind=='min24_direct':ob.update(validation_issues=[{}],other=True)
                    if kind in ('shared','shared_allOf'):
                        ob.pop('shortfalls')
                        if not on:ob.pop('public_candidates')
                    if not on and kind=='quotas':
                        for name in ('quota','role_quota','role_cap','allocation_mode'):ob.pop(name)
                checker.validate(ob)
                ct['old']+=1
        try:write_pair(src,out)
        except ValueError as exc:
            assert not out.exists() and str(exc)
            if ct['stop']==0:print(kind,'STOP',str(exc)[:180])
            ct['stop']+=1
            if kind in ('control','max23','optional'):ct['error']+=1
            return
        finally:assert all((src/k).read_bytes()==v for k,v in blobs.items())
        if stop_kind: ct['unexpected_write']+=1
        ct['written']+=1
        for i,s in enumerate(old):
            new=json.loads((out/FILES[i]).read_bytes())
            engine.check_schema(new)
            assert new.get(defs)==s.get(defs),('共有元変更',kind,uri,i)
            checker=engine(new)
            for (n,role,on),data in cases.items():
                if i and not on:continue
                obj=project_fields(s,data[i+1])
                error=next(checker.iter_errors(obj),None)
                if error:
                    if not ct['rejected']: print(kind,'正規の入力が拒否',error.json_path,error.validator,error.message[:100])
                    ct['error']+=1;ct['rejected']+=1
                    continue
                ct['ok']+=1
                def reject(v,key):
                    if checker.is_valid(v):
                        if not ct['wrong']:print(kind,'誤受理',key)
                        ct['error']+=1;ct['wrong']+=1
                    else:ct['correct']+=1
                if kind=='version_suffix' and i:reject(dict(obj,other_version='x'*58),'other_version')
                if kind=='eligible_shared':
                    bad=deepcopy(obj);bad['horses'][0]['old_ids']=[]
                    reject(bad,'old_ids')
                if i:continue
                if kind in ('shared','shared_allOf'):
                    for name in ('shortfalls','validation_issues','public_candidates'):
                        bad=deepcopy(obj);bad['horses'][0]['other_'+name]=[]
                        reject(bad,'other_'+name)
                        reject(dict(obj,**{name:[False]}),name+'の要素')
                        reject(dict(obj,**{name:None}),name+'の空値')
                if kind=='quotas' and on:
                    for name,val in (('quota',None),('role_quota',None),('quota',{'A':0,'D':1}),
                                     ('role_cap',0),('allocation_mode',None),('allocation_mode','UNKNOWN')):
                        reject(dict(obj,**{name:val}),name)
                if kind in ('max23','optional'):reject(dict(obj,other=True),'other')
counts=Counter()
for kind in ('control','shared','shared_allOf','quotas','version_suffix','eligible_shared','nested_id','other_ref',
             'extra_name','min24','false_schema','max22','max23','optional','min24_direct','allOf_ref'):
    group=Counter()
    for dialect in DIALECT_CASES:check(dialect,kind,group)
    assert group['stop']==(3 if kind in ('extra_name','min24','false_schema','max22','min24_direct','other_ref') else 0), (kind,group)
    counts.update(group)
    print(kind,dict(group))
assert counts['old']==288 and counts['written']==30 and counts['ok']==540 and counts['correct']==900 and counts['stop']==18, counts
print('共有定義・連動条件の48構成。正常540件を受理、不正900件を拒否、18構成は書出し前に停止。')
sys.exit(1 if counts['error'] or counts['unexpected_write'] else 0)
