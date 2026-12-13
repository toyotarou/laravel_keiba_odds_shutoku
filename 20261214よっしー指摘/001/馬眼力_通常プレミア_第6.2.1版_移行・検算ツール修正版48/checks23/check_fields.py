"""python3 -B check_fields.py PATH_TO_UNZIPPED_22 . All schemas, scores and responses are synthetic."""
import sys,json,itertools
from pathlib import Path
from tempfile import TemporaryDirectory
from collections import Counter
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root/'schema'))
from test_ref import DIALECT_CASES
from test_migration11 import source,answer
from patch_ref import FILES,VERSION_KEYS,V62,write_pair
if not __debug__: raise SystemExit("assertions required")
def fields(**kw):return {"properties":kw}
def cases():
    for on in (True,False):
        for name,guard in (('control',{}),('mode',{'mode':{'type':'string'}}),('target',{'target_count':{'type':['integer','null']}})):
            for label,rule in [('max22',{'maxProperties':22}),('v57',fields(prompt_version={'maxLength':57})),('diag',fields(validation_issues={'minItems':1,'maxItems':2}))]:
                yield name+'_'+label,on,guard,rule,label=='max22'
        yield 'diag_allOf',on,{},fields(validation_issues={'allOf':[{'minItems':1},{'maxItems':2}]}),False
def run(d,spec,s):
    label,on,guard,rule,should_stop=spec
    uri,v,_=d
    with TemporaryDirectory() as temp:
        src=Path(temp)
        dst=src/'out'
        raw={}
        for rec,fn in enumerate(FILES):
            doc=source(d,rec,'base')
            if not rec:
                # Redundant field types in the guard are already guaranteed in the old and new schemas.
                doc['properties'].update(mode={'type':'string'},target_count={'type':['integer','null']})
                doc['allOf']=[{'if':fields(selection_enabled={'const':on},**guard),'then':rule}]
            v.check_schema(doc)
            for role,state in itertools.product(('1st','2nd'),('full',) if rec else ('full','stop')):
                a=answer(rec,16,role,state)
                a.update(zip(VERSION_KEYS,V62))
                if not rec: del a['validation_issues']
                v(doc).validate(a)
                s['old_ok']+=1
            raw[fn]=json.dumps(doc).encode()
            (src/fn).write_bytes(raw[fn])
        try:
            write_pair(src,dst,require_full=True)
        except ValueError as e:
            assert not dst.exists() and FILES[0] in str(e),str(e)
            s['stop_ok' if should_stop else 'bad_stop']+=1
            return
        finally:
            assert all((src/f).read_bytes()==b for f,b in raw.items())
        s['bad_write' if should_stop else 'write']+=1
        assert sorted(p.name for p in dst.iterdir())==sorted(FILES)
        for rec,fn in enumerate(FILES):
            doc=json.loads((dst/fn).read_bytes())
            v.check_schema(doc)
            validator=v(doc)
            for role,state in itertools.product(('1st','2nd'),('full',) if rec else ('full','stop')):
                a=answer(rec,18,role,state)
                if rec or (state=='full')!=on:
                    validator.validate(a)
                    s['recovery_ok' if rec else 'other_ok']+=1
                    continue
                err=next(validator.iter_errors(a),None)
                if err:
                    if not s['bad_packet']:print('rejected',label,on,role,state,err.json_path,err.validator,err.validator_value)
                    s['bad_packet']+=1
                else:s['packet_ok']+=1
                if 'diag' in label:
                    issue=answer(False,18,role,'short')['validation_issues']
                    for n in (1,2,3):
                        assert validator.is_valid(dict(a,validation_issues=issue*n))==(n<=2)
                        s['diag_limits_ok']+=1

bad=[]
for spec in cases():
    s=Counter()
    for d in DIALECT_CASES:run(d,spec,s)
    print(spec[:2],dict(s),flush=True)
    if any(k.startswith('bad_') for k in s):bad.append(spec[:2])
print('Failed:',len(bad),bad)
sys.exit(bool(bad))
