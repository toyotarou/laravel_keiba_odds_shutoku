"""python3 -B check_evidence.py 展開先。旧版の好走根拠と順位用IDを照合。正常回答の拒否で終了1。"""
from pathlib import Path
from tempfile import TemporaryDirectory
import sys,json,subprocess,itertools
from collections import Counter
if not __debug__: raise SystemExit("最適化なしで実行してください")
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root/'schema'))
from patch_ref import FILES, NORMAL_KEYS, VERSION_KEYS, V621, V62, R24, IDS
from test_migration11 import answer, source
from test_ref import DIALECT_CASES
guards = {
 'control':dict(eligibility={'const':'ELIGIBLE'}),
 'eligible_evidence':dict(eligibility={'const':'ELIGIBLE'}, evidence={'minItems':1}),
 'tier_evidence':dict(tier={'enum':['A','B']}, evidence={'minItems':1}),
 'evidence_only':dict(evidence={'minItems':1}),
}
failures = []
for name,guard in guards.items():
 tally=Counter()
 for d,version in itertools.product(DIALECT_CASES,(V62,R24)):
    uri,engine,defs=d
    with TemporaryDirectory() as td:
       src=Path(td); dst=src/'out'
       for rec,file in enumerate(FILES):
           doc=source(d,rec,'base')
           row=doc['properties']['horses']['items']
           row['allOf'].append({'if':{'properties':guard},'then':{'properties':{IDS:{'minItems':1}}}})
           for key,value in zip(VERSION_KEYS,version):
             doc['properties'][key]['const']=value
           engine.check_schema(doc)
           for role,state in itertools.product(('1st','2nd'),('full',) if rec else ('full','stop')):
             obj=answer(rec,16,role,state)
             obj.update(zip(VERSION_KEYS,version))
             if not rec:obj.pop('validation_issues')
             engine(doc).validate(obj)
             tally['old_ok']+=1
           (src/file).write_text(json.dumps(doc))
       p=subprocess.run([sys.executable,'-B',str(root/'schema/patch_ref.py'),str(src),str(dst)],capture_output=True,text=True)
       if p.returncode:
         assert not dst.exists()
         tally['stopped']+=1
         continue
       tally['written']+=1
       for rec,file in enumerate(FILES):
        doc=json.loads((dst/file).read_text())
        engine.check_schema(doc)
        for role,state,n in itertools.product(('1st','2nd'),('full',) if rec else ('full','stop'),(16,17,18)):
         obj=answer(rec,n,role,state)
         assert n==16 or (obj['horses'][-1]['evidence'] and obj['horses'][-1][IDS]==[])
         err=next(engine(doc).iter_errors(obj),None)
         if err:assert err.validator=="minItems" and err.json_path=='$.horses[16].evidence_rank_evidence_ids',err
         tag='control_16' if n==16 else 'recovery' if rec else state
         tally[tag+('_rejected' if err else '_ok')]+=1
         if err and tally[tag+'_rejected']==1:print(name,tag,state,err.json_path,err.validator,err.validator_value)
 print(name,dict(tally),flush=True)

 if any(tally[k] != v for k,v in dict(written=6,control_16_ok=36,full_ok=24,stop_ok=24,recovery_ok=24).items()):
    failures.append(name)
print('要確認', failures)
sys.exit(int(bool(failures)))
