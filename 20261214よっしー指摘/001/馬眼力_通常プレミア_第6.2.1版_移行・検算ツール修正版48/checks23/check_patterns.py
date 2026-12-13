"""Run python3 -B check_patterns.py PATH_TO_UNZIPPED_22 . Old schemas and responses are synthetic."""
import sys,json,subprocess,itertools
from pathlib import Path
from collections import Counter
from tempfile import TemporaryDirectory
root=Path(sys.argv[1]).resolve()
sys.path[:0]=[str(root/'schema')]
from test_ref import DIALECT_CASES
from test_migration11 import source,answer
from patch_ref import VERSION_KEYS,V62,FILES
if not __debug__: raise SystemExit('assertions required')
def fields(**kw): return {'properties':kw}
def cases():
    for pattern in [False,True]:
        for active in [False,True]:
            guard=fields(selection_enabled={'const':active})
            typ={'type':'object' if active else 'null'}
            if pattern:
                guard.update(patternProperties={'quota$':typ})
            else:
                guard['properties'].update(quota=typ,role_quota=typ)
            limits={'max22':{'maxProperties':22},'v57':fields(prompt_version={'maxLength':57}),'diag':fields(validation_issues={'minItems':1})}
            for label,limit in limits.items():
                yield ('pattern' if pattern else 'control')+('_on_' if active else '_off_')+label, {'if':guard,'then':limit}, (), label=='max22'
        typ={'type':'object'}
        yield ('pattern' if pattern else 'control')+'_legacy_quota',{'if':fields(selection_enabled={'const':False}),'then': {'patternProperties':{'quota$':typ}} if pattern else fields(quota=typ,role_quota=typ)},('quota','role_quota'),True

def test(d,label,rule,removed,require_stop,stats):
    _,engine,_=d
    with TemporaryDirectory() as temp:
        src=Path(temp)
        dst=src/'new'
        orig={}
        for rec,fn in enumerate(FILES):
            doc=source(d,rec,'base')
            if not rec:
                doc['allOf']=[rule]
                for k in removed:doc['required'].remove(k)
            engine.check_schema(doc)
            for role,state in itertools.product(('1st','2nd'),('full',) if rec else ('full','stop')):
                packet=answer(rec,16,role,state)
                packet.update(zip(VERSION_KEYS,V62))
                if not rec:
                    del packet['validation_issues']
                    if state=='stop':
                        for k in removed:del packet[k]
                engine(doc).validate(packet)
                stats['old_valid']+=1
            orig[fn]=json.dumps(doc).encode()
            (src/fn).write_bytes(orig[fn])
        p=subprocess.run([sys.executable,'-B',str(root/'schema'/'patch_ref.py'),str(src),str(dst)],capture_output=True,text=True)
        assert all((src/fn).read_bytes()==data for fn,data in orig.items())
        if p.returncode:
            assert p.returncode==2 and not dst.exists() and FILES[0] in p.stderr,p.stderr
            stats['correct_stop' if require_stop else 'bad_stop']+=1
            return
        assert sorted(f.name for f in dst.iterdir())==sorted(FILES)
        stats['bad_write' if require_stop else 'write']+=1
        for rec,fn in enumerate(FILES):
            doc=json.loads((dst/fn).read_bytes())
            engine.check_schema(doc)
            for role,state in itertools.product(('1st','2nd'),('full',) if rec else ('full','stop')):
                packet=answer(rec,18,role,state)
                err=next(engine(doc).iter_errors(packet),None)
                key='rec' if rec else state
                if err:
                    if not stats['bad_'+key]:print('rejected',label,role,state,err.json_path,err.validator,err.validator_value)
                    stats['bad_'+key]+=1
                else:stats['ok_'+key]+=1
bad=[]
for spec in cases():
    counts=Counter()
    for d in DIALECT_CASES:test(d,*spec,counts)
    print(spec[0],dict(counts))
    if any(k.startswith('bad_') for k in counts):bad.append(spec[0])
print('Failed:',len(bad),bad)
sys.exit(bool(bad))
