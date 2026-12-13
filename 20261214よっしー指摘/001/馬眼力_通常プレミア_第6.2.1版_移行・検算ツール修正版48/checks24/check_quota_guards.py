"""python3 -B check_quota_guards.py 展開先。選出時2ndの付加条件。"""
import sys,json,tempfile
from pathlib import Path
from collections import Counter
from itertools import product
base=Path(sys.argv[1]).resolve()
sys.path[:0]=[str(base/'schema'),str(base)]
from test_ref import DIALECT_CASES
from test_migration11 import source,answer
from patch_ref import FILES,VERSION_KEYS,V62,write_pair
def fields(**kwargs): return {'properties':kwargs}
tests={
    'control':fields(role_quota={'type':'object','properties':{'A':{'type':'integer'}}}),
    'quota_min0':fields(role_quota={'type':'object','properties':{'A':{'type':'integer','minimum':0}}}),
    'racequota_min0':fields(quota={'type':'object','properties':{'A':{'type':'integer','minimum':0}}}),
    'horse_min1':fields(horses={'type':'array','minItems':1}),
    'horse_max18':fields(horses={'type':'array','maxItems':18}),
    'mode_min1':fields(mode={'type':'string','minLength':1}),
    'role_count':fields(role_quota={'type':'object','minProperties':3}),
    'ranks_unconditional':fields(selection_ranks={'properties':{'D':{'type':'array','minItems':0}}}),
}
rules={'cap':{'maxProperties':22},'v57':fields(prompt_version={'maxLength':57}),'diag':fields(validation_issues={'minItems':1,'maxItems':2})}
if not __debug__:raise SystemExit("最適化なしで実行してください")
failed=[]
for label,guard in tests.items():
 for rule,body in rules.items():
    counts=Counter()
    for d in DIALECT_CASES:
        eng=d[1]
        with tempfile.TemporaryDirectory() as tmp:
            src=Path(tmp);dst=src/'out'
            for rec,f in enumerate(FILES):
                doc=source(d,rec,'base')
                if not rec:
                    doc['allOf']=[{'if':{**fields(selection_enabled={'const':True},ai_role={'const':'2nd'},**guard['properties'])},'then':body}]
                    doc['properties']['horses'].update(minItems=1,maxItems=18)
                    doc['properties']['mode']={'type':'string','minLength':1}
                    for q in ['quota','role_quota']:
                        doc['properties'][q]={'type':['object','null'],'required':['A','B','D'],'properties':{k:{'type':'integer','minimum':0} for k in 'ABD'}}
                eng.check_schema(doc)
                for role,state in product(['1st','2nd'],['full'] if rec else ['full','stop']):
                    a=answer(rec,16,role,state)
                    a.update(zip(VERSION_KEYS,V62))
                    if not rec: del a['validation_issues']
                    eng(doc).validate(a)
                    counts['old_valid']+=1
                (src/f).write_text(json.dumps(doc))
            try:write_pair(src,dst,require_full=True)
            except ValueError as e:
                assert not dst.exists() and FILES[0] in str(e),str(e)
                counts['stop_ok' if rule=='cap' else 'stop_bad']+=1
                if 'maxProperties' not in str(e):print('Unexpected reason:',str(e))
                continue
            counts['write_bad' if rule=='cap' else 'write_ok']+=1
            sch=json.loads((dst/FILES[0]).read_bytes());eng.check_schema(sch);after=eng(sch)
            for role,state in product(['1st','2nd'],['full','stop']):
                a=answer(False,18,role,state)
                err=next(after.iter_errors(a),None)
                if role=='2nd' and state=='full':
                    counts['bad_'+err.validator if err else 'valid']+=1
                else: after.validate(a); counts['controls']+=1
    print(label,rule,dict(counts))
    if counts["stop_bad"] or counts["write_bad"] or any(k.startswith("bad_") for k in counts):
        failed.append((label,rule))
print("不一致の条件数",len(failed))
sys.exit(int(bool(failed)))
