"""展開先を引数にして移行CLIを実行し、終了値・出力ペア・再実行時の原本を確認。"""
import sys,json,subprocess
from pathlib import Path
from tempfile import TemporaryDirectory
if not __debug__: raise SystemExit("最適化を外してください")
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root/'schema'))
from test_migration11 import source,answer
from test_ref import DIALECT_CASES
from patch_ref import FILES,VERSION_KEYS
from itertools import product
from collections import Counter
stats=Counter()
for d in DIALECT_CASES:
    uri,engine,defs=d
    for scenario in ('combined','miss','extra','cap','bad_items','alias','rec','duplicate','guarded','dependent','role','all23','recursive'):
        normal,rec=[source(d,i,'version' if scenario=='all23' else 'combined') for i in [False,True]]
        row=normal['properties']['horses']['items']
        if scenario=='miss':
            del normal['properties']['shortfalls']
        if scenario=='extra': normal=source(d,False,'dependency')
        if scenario=='cap':normal['minProperties']=24
        if scenario=='bad_items':normal['properties']['public_candidates']['items']=False
        if scenario=='alias':
            for doc in (normal,rec):
                doc[defs]={}
                for name in VERSION_KEYS:
                    doc[defs][name]=doc['properties'][name]
                    doc['properties'][name]={'$ref':f'#/{defs}/'+name}
                hh=doc['properties']['horses']['items']
                pred=hh['allOf'][-1]
                doc[defs]['isEligible']=pred['if']
                pred['if']={'$ref':f'#/{defs}/isEligible'}
        if scenario=='rec':rec=source(d,True,'external')
        if scenario=='guarded':normal['allOf'].append({'additionalProperties':False,'properties':{'validation_issues':{}}})
        if scenario=='dependent':
            keyword='dependencies' if defs=='definitions' else 'dependentSchemas'
            normal[keyword]={'validation_issues':{'properties':{'shortfalls':{'minItems':1}}}}
        if scenario=='role':
            for field in ('quota','role_quota'):
                normal['properties'][field]={'anyOf':[{'type':'object','required':['A','B','D']},{'type':'null'}]}
            normal['properties']['allocation_mode']={'enum':['FIRM','MIXED','VOLATILE',None]}
        if scenario=='recursive':
            normal[defs]={'loop':{'allOf':[{'$ref':f'#/{defs}/loop'}]}}
            normal['allOf'].append({'$ref':f'#/{defs}/loop'})
        with TemporaryDirectory() as tmp:
            src=Path(tmp)/'in'
            out=Path(tmp)/'out'
            src.mkdir()
            saved={}
            for filename,s in zip(FILES,(normal,rec)):
                engine.check_schema(s)
                saved[filename]=json.dumps(s).encode()
                (src/filename).write_bytes(saved[filename])
            def run():
                return subprocess.run([sys.executable,'-B',str(root/'schema/patch_ref.py'),str(src),str(out)],capture_output=True,text=True)
            if scenario=='duplicate':out.mkdir()
            proc=run()
            assert all((src/f).read_bytes()==b for f,b in saved.items())
            if scenario in ('miss','extra','cap','bad_items','rec','duplicate','guarded','recursive'):
                assert proc.returncode==2 and "Traceback" not in proc.stderr and (not out.exists() if scenario!='duplicate' else not list(out.iterdir())),(scenario,proc)
                if scenario=='extra':assert 'validation_summary' in proc.stderr
                stats['stop']+=1
                continue
            assert not proc.returncode,(scenario,proc)
            stats['written']+=1
            unchanged=[(out/f).read_bytes() for f in FILES]
            assert run().returncode==2 and [(out/f).read_bytes() for f in FILES]==unchanged
            for i,b in enumerate(unchanged):
                new=json.loads(b)
                engine.check_schema(new)
                assert new.get(defs)==(normal,rec)[i].get(defs)
                chk=engine(new)
                for n,role,state in product((16,17,18),('1st','2nd'),('full',) if i else ('full','empty','short','stop')):
                    data=answer(bool(i),n,role,state)
                    chk.validate(data)
                    stats['accepted']+=1
                    if not i:
                        for fld in ['validation_issues','shortfalls','public_candidates','allocation_mode']:
                            wrong=dict(data)
                            del wrong[fld]
                            assert not chk.is_valid(wrong)
                            stats['rejected']+=1
                        for fields in ({'extra':True},{'role_cap':1 if state=='stop' else 0},{'allocation_mode':'UNKNOWN'}):
                            assert not chk.is_valid({**data,**fields})
                            stats['rejected']+=1
assert stats == dict(written=15, accepted=450, rejected=2520, stop=24),stats
print('移行CLIの39構成。15構成で正常450件を受理、不正2,520件を拒否。24構成で停止し、再実行時の上書きなし。')
