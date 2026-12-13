"""python3 -B cross_guard.py EXTRACTED_PATH [php]
PHP and migration checks on 15 saved races. Respondent data and scores are synthetic.
"""
import sys, json, tempfile, subprocess
from pathlib import Path
from collections import Counter
from itertools import product
root=Path(sys.argv[1]).resolve()
php=sys.argv[2] if len(sys.argv)>2 else "php"
sys.path[:0]=[str(root/'schema'),str(root)]
from test_ref import DIALECT_CASES
from test_migration11 import source,answer
from patch_ref import FILES, VERSION_KEYS, V62, write_pair
from verify_all import trial
import quota_checks as q, yellow_621 as y
if not __debug__: raise SystemExit('checks require assertions')
def test_input(rid, odds, role, on):
    goal, quota, _=q.allocate(q.BASE, len(odds), 1)
    own=quota if role=="1st" else q.second(quota,5)
    f,a,r=trial(rid,y.project(odds),own if on else None,role,False)
    for obj in (f,a):
        obj.update(snapshot_hash='0'*64, mode="MIXED" if on else "UNKNOWN",
                   mode_status="CONFIRMED" if on else "UNRESOLVED", mode_policy_id="test",learning_stage="COLLECT_ONLY",
                   quota=dict(zip('ABD',quota)) if on else None, target_count=goal, role_cap=sum(own) if on else 0,
                   allocation_mode="MIXED" if on else None)
    for item in (a,r):
        for horse in item['horses']:
            for ev,family in zip(horse['evidence'],('ability','market')):
                ev['family']=family
    return f,a,r
def extract(item, schema):
    props=schema["properties"]
    out={k:item[k] for k in props}
    out['horses']=[{k:h[k] for k in props['horses']['items']['properties']} for h in item['horses']]
    return out
races=y.parse_cases((root/'odds_15.json').read_bytes())
records=[test_input(rid,odds,role,on) for (rid,odds),role,on in product(races.items(),['1st','2nd'],[True,False])]
results=subprocess.run([php,str(root/'php/cross.php')],input=''.join(json.dumps(x)+'\n' for x in records),text=True,capture_output=True,check=True)
assert int(results.stdout)==len(records)==60
print('Saved odds', len(races), 'races', sum(map(len,races.values())), 'horses. PHP accepted',len(records),'normal+recovery pairs.')
rules={'cap':{'maxProperties':22},'v57':{'properties':{'prompt_version':{'maxLength':57}}},'diag':{'properties':{'validation_issues':{'minItems':1,'maxItems':2}}}}
failed=[]
for min0 in (False,True):
    for tag,rule in rules.items():
        counts=Counter()
        for d in DIALECT_CASES:
            eng=d[1]
            with tempfile.TemporaryDirectory() as tmp:
                src=Path(tmp)
                dst=src/'out'
                for rec,fn in enumerate(FILES):
                    doc=source(d,rec,'base')
                    if not rec:
                        a_rule={'type':'integer'}
                        if min0: a_rule['minimum']=0
                        doc['properties']['role_quota']={'type':['object','null'],'required':['A','B','D'],'properties':{k:{'type':'integer','minimum':0} for k in 'ABD'}}
                        doc['allOf']=[{'if':{'properties':{'selection_enabled':{'const':True},'ai_role':{'const':'2nd'},'role_quota':{'type':'object','properties':{'A':a_rule}}}},'then':rule}]
                    eng.check_schema(doc)
                    for role,state in product(['1st','2nd'],['full'] if rec else ['full','stop']):
                        old=answer(rec,16,role,state)
                        old.update(zip(VERSION_KEYS,V62))
                        if not rec: del old['validation_issues']
                        eng(doc).validate(old)
                        counts['old_ok']+=1
                    (src/fn).write_text(json.dumps(doc))
                try:write_pair(src,dst,require_full=True)
                except ValueError as exc:
                    assert tag=='cap' and 'maxProperties' in str(exc) and not dst.exists(),str(exc)
                    counts['stopped']+=1
                    continue
                counts['written']+=1
                schema=json.loads((dst/FILES[0]).read_bytes())
                eng.check_schema(schema)
                after=eng(schema)
                for f,a,r in records:
                    err=next(after.iter_errors(extract(a,schema)),None)
                    if f["ai_role"]=="2nd" and f['selection_enabled']:
                        counts['rejected_'+err.validator if err else 'valid']+=1
                    else:
                        assert err is None, err
                        counts['controls_ok']+=1
        print('Guard contains minimum=0' if min0 else 'Guard type only',tag,dict(counts),flush=True)
        if (tag=="cap" and counts["stopped"]!=3) or (tag!="cap" and counts["valid"]!=45):
            failed.append((min0,tag))
print("不一致の条件",failed)
sys.exit(int(bool(failed)))
