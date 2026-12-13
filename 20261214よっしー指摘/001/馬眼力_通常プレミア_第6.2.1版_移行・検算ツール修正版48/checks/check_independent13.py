"""Run python3 -B checks/check_independent13.py <expanded_release>. Uses bundled synthetic fixtures."""
from collections import Counter
from copy import deepcopy
from itertools import product
import json, sys, subprocess
from pathlib import Path
from tempfile import TemporaryDirectory
if not __debug__: raise SystemExit("最適化を外して実行してください")
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root/'schema'))
from test_ref import DIALECT_CASES
from test_migration11 import source, answer
from patch_ref import FILES, VERSION_KEYS, V62

def cases(dialect, kind):
    uri,engine,defs=dialect
    norm,rec=[source(dialect,i,'combined') for i in (False,True)]
    dep='dependencies' if defs=='definitions' else 'dependentSchemas'
    for i,doc in enumerate((norm,rec)):
        row=doc['properties']['horses']['items']
        gate=row['allOf'][-1]['if']
        def ref(name, obj):
            doc.setdefault(defs,{})[name]=deepcopy(obj)
            return {'$ref':f'#/{defs}/{name}'}
        if kind.startswith('version'):
            limit=ref('cap',{'properties':{'prompt_version':{'maxLength':57}}})
            if kind=='version_annotated':
                limit.update(description='旧版IDの長さ')
            doc[dep]={'horses':limit}
        if kind.startswith('eligible'):
            pred=ref('eligible',gate['properties']['eligibility'])
            if kind=='eligible_annotated':
                pred.update(description='有効な根拠あり')
            gate['properties']['eligibility']=pred
        if kind.startswith('reason') and not i:
            nr=row['properties']['nonselect_reason']
            duplicate=ref('reason',nr)
            if kind=='reason_wrapped':
                duplicate={'allOf':[duplicate]}
            elif kind=='reason_dependent':
                duplicate={dep:{'code':duplicate}}
            row['allOf'].append({'properties':{'nonselect_reason':duplicate}})
    return norm,rec

def run(dialect,kind,total):
    uri,engine,defs=dialect
    docs=cases(dialect,kind)
    with TemporaryDirectory() as tmp:
        src=Path(tmp)
        dest=src/'new'
        before={}
        for i,(name,doc) in enumerate(zip(FILES,docs)):
            engine.check_schema(doc)
            test=engine(doc)
            for role in ('1st','2nd'):
                data=answer(bool(i),16,role,'full')
                data.update(zip(VERSION_KEYS,V62))
                if not i:
                    del data['shortfalls'],data['validation_issues']
                test.validate(data)
                total['old_accepted']+=1
            before[name]=json.dumps(doc).encode()
            (src/name).write_bytes(before[name])
        proc=subprocess.run([sys.executable,'-B',str(root/'schema/patch_ref.py'),str(src),str(dest)],capture_output=True,text=True)
        assert all((src/f).read_bytes()==b for f,b in before.items())
        if proc.returncode:
            assert not dest.exists()
            total['stopped']+=1
            print(kind,uri,'stop',proc.stderr[-190:])
            return
        total['pairs_written']+=1
        for i,name in enumerate(FILES):
            new=json.loads((dest/name).read_bytes())
            engine.check_schema(new)
            assert new.get(defs)==docs[i].get(defs)
            test=engine(new)
            field='recovery' if i else 'normal'
            for n,role,state in product((16,17,18),('1st','2nd'),('full',) if i else ('full','stop','empty','short')):
                data=answer(bool(i),n,role,state)
                err=next(test.iter_errors(data),None)
                total[field]+=1
                if err:
                    if not total[field+'_rejected']:
                        print(kind,name,uri,n,role,state,err.json_path,list(err.absolute_schema_path),err.message[:110])
                    total[field+'_rejected']+=1
                    total['n'+str(n)]+=1

summary=Counter()
for kind in ('version','version_annotated','eligible','eligible_annotated','reason','reason_wrapped','reason_dependent'):
    ct=Counter()
    for d in DIALECT_CASES:
        run(d,kind,ct)
    print(kind,dict(ct),flush=True)
    summary.update(ct)
assert summary==dict(old_accepted=84,pairs_written=21,normal=504,recovery=126),summary
print("連動条件21構成で通常504件、復旧126件をすべて受理。原本と共有定義は不変。")
