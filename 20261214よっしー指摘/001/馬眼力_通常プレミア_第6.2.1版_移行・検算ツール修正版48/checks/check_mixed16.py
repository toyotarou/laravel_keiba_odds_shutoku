"""python3 -B checks/check_mixed16.py <展開先>。馬行の併記条件、監査時だけ有効な制約を確認。"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory
import sys
import json

if not __debug__:
    raise SystemExit("通常のPythonで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve()/'schema'))
from test_ref import DIALECT_CASES
from test_migration11 import source, answer
from patch_ref import FILES, IDS, V62, VERSION_KEYS, write_pair


def build(d, rec, case):
    doc = source(d, rec, 'base')
    h = doc['properties']['horses']
    row = h['items']
    fields = row['properties']
    defs = d[2]

    def ref(name, rule):
        doc.setdefault(defs, {})[name] = deepcopy(rule)
        return {'$ref':f'#/{defs}/{name}', 'description':'重複した定義'}

    if case.startswith('audit'):
        fields['audit'] = {'type':'boolean'}
        predicate = {'properties':{'eligibility':{'const':'ELIGIBLE'}}, 'required':['audit']}
        if case == 'audit_split':
            predicate = {'allOf':[{'required':['audit']}, {'properties':predicate['properties']}]}
        if case == 'audit_value':
            predicate['properties']['audit'] = {'const':True}
        row['allOf'].append({'if':predicate,'then':{'properties':{IDS:ref('minId',{'minItems':1})}}})
    elif not rec:
        prior = ref('prior',fields['nonselect_reason'])
        flag = {'public_candidate':{'const':case=='inverse'}}
        tier = {'tier':{'enum':['A','B']}}
        if case in ('typed','inverse'):
            tier = {'tier':{'type':'string'}}
        if case == 'single':
            tier = {}
        predicate = {'properties':{**flag,**tier}}
        if case == 'split':
            predicate = {'allOf':[{'properties':flag},ref('tierTest',{'properties':tier})]}
        if case == 'tiers_only':
            predicate['properties']['public_candidate'] = {'type':'boolean'}
        side = 'else' if case=='inverse' else 'then'
        row['allOf'].append({'if':predicate,side:{'properties':{'nonselect_reason':prior}}})
    return doc


def check(d, case, count):
    _, engine, defs = d
    audit = case.startswith('audit')
    with TemporaryDirectory() as temp:
        src=Path(temp)
        dst=src/'new'
        docs=[build(d, i, case) for i in (False, True)]
        saved={}
        for i, name in enumerate(FILES):
            engine.check_schema(docs[i])
            old=engine(docs[i])
            for role in ('1st','2nd'):
                val=answer(i,16,role,'full')
                val.update(zip(VERSION_KEYS,V62))
                if not i:
                    del val['validation_issues']
                if audit:
                    val['horses'][0]['audit']=True
                old.validate(val)
                count['old']+=1
            saved[name]=json.dumps(docs[i]).encode()
            (src/name).write_bytes(saved[name])
        write_pair(src,dst,require_full=True)
        assert all((src/name).read_bytes()==saved[name] for name in FILES)
        count['written']+=1
        for i, name in enumerate(FILES):
            out=json.loads((dst/name).read_text())
            engine.check_schema(out)
            assert docs[i].get(defs)==out.get(defs)
            if i and not audit:
                continue
            validator=engine(out)
            for n,role,mode in product((16,17,18),('1st','2nd'),('full',) if i else ('full','stop')):
                data=answer(i,n,role,mode)
                if audit:
                    data['horses'][0]['audit']=True
                err=next(validator.iter_errors(data),None)
                count['recovery' if i else 'normal']+=1
                if err:
                    if not count['refused']:
                        print(case,d[0],role,n,mode,err.json_path,list(err.absolute_schema_path))
                    count['refused']+=1
                    continue
                inv=deepcopy(data)
                inv['horses'][0][IDS]=[]
                assert not validator.is_valid(inv)
                count['blocked']+=1
                if n<17:
                    continue
                ref=data['horses'][-1]
                assert ref['band']=='REF' and ref['eligibility']=='ELIGIBLE' and ref[IDS]==[]
                if audit:
                    ref['audit']=True
                    count['audit_accepted' if validator.is_valid(data) else 'audit_rejected']+=1
                else:
                    ref['nonselect_reason']['code']='SELECTION_DISABLED' if mode=='full' else 'REFERENCE_ONLY'
                    assert not validator.is_valid(data)
                    count['reason_rejected']+=1


if __name__=='__main__':
    total=Counter()
    for case in ('single','mixed','split','typed','inverse','tiers_only','audit','audit_split','audit_value'):
        current=Counter()
        for d in DIALECT_CASES:
            check(d,case,current)
        total.update(current)
        print(case,dict(current),flush=True)
    print('TOTAL',dict(total))
    assert total==dict(old=108,written=27,normal=324,recovery=54,blocked=378,
                       reason_rejected=144,audit_rejected=108),total
