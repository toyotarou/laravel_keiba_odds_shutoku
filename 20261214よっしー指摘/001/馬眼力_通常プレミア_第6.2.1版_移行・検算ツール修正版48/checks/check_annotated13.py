"""修正版12の再現条件を厳密に検査。python3 -B checks/check_annotated13.py <展開先> [結果JSONLの新規パス]"""
from pathlib import Path
from copy import deepcopy
from itertools import product
from collections import Counter
from tempfile import TemporaryDirectory
import subprocess,sys,json
if not __debug__: raise SystemExit('最適化なしで実行してください')
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root/'schema'))
from test_migration11 import source,answer
from test_ref import DIALECT_CASES
from patch_ref import FILES,V62,VERSION_KEYS,IDS
def fixtures(d,kind):
    docs=[source(d,rec,'combined') for rec in [False,True]]
    defs=d[2]
    for rec,doc in enumerate(docs):
        def alias(name,original,description):
            doc.setdefault(defs,{})[name]=deepcopy(original)
            ref={'$ref':f'#/{defs}/{name}'}
            if description: ref['description']='照合対象'
            return ref
        row=doc['properties']['horses']['items']
        pred=row['allOf'][-1]
        if kind.startswith('if_'):
            pred['if']=alias('isEligible',pred['if'],kind=='if_note')
        elif kind.startswith('value_'):
            gate=pred['if']['properties']
            gate['eligibility']=alias('eligibleValue',gate['eligibility'],kind=='value_note')
        elif kind.startswith('length_'):
            limit={'properties':{'prompt_version':{'maxLength':57}}}
            doc.setdefault('allOf',[]).append(alias('versionLimit',limit,kind=='length_note'))
        elif kind.startswith('issues_') and not rec:
            doc['allOf'][0]=alias('requireIssues',doc['allOf'][0],kind=='issues_note')
        elif kind.startswith('reason_') and not rec:
            nr=row['properties']['nonselect_reason']
            layer=deepcopy(nr)
            if kind=='reason_one':layer['oneOf']=layer.pop('anyOf')
            if kind=='reason_direct':
                row['allOf'].append({'properties':{'nonselect_reason':layer}})
            elif kind=='reason_ref':nr['allOf']=[alias('reason',layer,False)]
            elif kind=='reason_inrow':row['allOf'].append({'properties':{'nonselect_reason':{'allOf':[layer]}}})
            else:nr['allOf']=[layer]
        elif kind=='inline':
            pred['if']['properties']['eligibility']['description']='照合対象'
    return docs

def check(kind,d,events):
    uri,engine,defs=d
    docs=fixtures(d,kind)
    cnt=Counter()
    with TemporaryDirectory() as tmp:
        src=Path(tmp)/'old';src.mkdir()
        dst=src.parent/'new'
        original={}
        for i,(doc,name) in enumerate(zip(docs,FILES)):
            engine.check_schema(doc)
            for role in ('1st','2nd'):
                data=answer(bool(i),16,role,'full')
                data.update(zip(VERSION_KEYS,V62))
                if not i:del data['shortfalls'],data['validation_issues']
                engine(doc).validate(data)
                cnt['old_ok']+=1
            original[name]=json.dumps(doc,ensure_ascii=False).encode()
            (src/name).write_bytes(original[name])
        p=subprocess.run([sys.executable,'-B',str(root/'schema'/'patch_ref.py'),str(src),str(dst)],text=True,capture_output=True)
        assert all((src/name).read_bytes()==b for name,b in original.items())
        if p.returncode:
            print(kind,uri,'STOP',p.returncode,p.stderr[-200:])
            assert not dst.exists()
            cnt['stopped']+=1
            return cnt
        cnt['cli_ok']+=1
        for i,name in enumerate(FILES):
            schema=json.loads((dst/name).read_bytes())
            engine.check_schema(schema)
            assert schema.get(defs)==docs[i].get(defs)
            checker=engine(schema)
            for n,role,mode in product((16,17,18),('1st','2nd'),('full',) if i else ('full','short','empty','stop')):
                form=answer(bool(i),n,role,mode)
                cat='recovery' if i else 'normal'
                errors=list(checker.iter_errors(form))
                cnt[cat]+=1
                if errors:
                    cnt[cat+'_ng']+=1
                    cnt['n'+str(n)]+=1
                    e=errors[0]
                    events.append(dict(case=kind,uri=uri,file=name,n=n,role=role,state=mode,
                        instance=e.json_path,condition=list(e.absolute_schema_path),message=e.message[:160]))
                else:
                    bad=deepcopy(form)
                    bad['horses'][0][IDS]=['e'] if mode=='empty' else []
                    assert not checker.is_valid(bad)
                    cnt['bad_id_blocked']+=1
    return cnt

all_events=[]
summary=Counter()
for k in ['base','inline','length_plain','length_note','issues_plain','issues_note','if_plain','if_note',
          'value_plain','value_note','reason_direct','reason_any','reason_one','reason_ref','reason_inrow']:
    errors=[]
    totals=sum((check(k,d,errors) for d in DIALECT_CASES),Counter())
    print(k,dict(totals),flush=True)
    summary.update(totals)
    if errors:
        print(' ',errors[0]['instance'],errors[0]['condition'],errors[0]['message'][:120],flush=True)
    all_events+=errors
if len(sys.argv)>2:
    with Path(sys.argv[2]).open('x',encoding='utf-8') as handle:
        for event in all_events:print(json.dumps(event,ensure_ascii=False),file=handle)
print('誤拒否の延べ件数',len(all_events))
if all_events or summary['stopped']:
    raise SystemExit(1)
assert summary == dict(old_ok=180, cli_ok=45, normal=1080, recovery=270, bad_id_blocked=1350),summary
print("修正版13　45構成すべてを出力。通常1,080件・復旧270件を受理、不正な順位用ID 1,350件を拒否。")
