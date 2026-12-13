"""python3 -B checks/check_cross15.py release [php]  1〜18頭×1st・2nd×停止/選出。"""
import sys, json, subprocess, tempfile
from pathlib import Path
from copy import deepcopy as clone
from collections import Counter
from itertools import product
if not __debug__:raise SystemExit("Pythonの最適化を外してください")
root=Path(sys.argv[1]).resolve()
sys.path[:0]=[str(root),str(root/'schema')]
php=sys.argv[2] if len(sys.argv)>2 else 'php'
from verify_all import trial
from yellow_621 import project
import quota_checks as qc
from test_migration11 import source
from test_ref import DIALECT_CASES
from patch_ref import V62,VERSION_KEYS,NORMAL_KEYS,FILES,IDS

def record(n,role,on):
    q=qc.allocate(qc.BASE,n,1)[1]
    own=q if role=='1st' else qc.second(q,5)
    f,a,r=trial('R'+str(n),project({19-i:i+1 for i in range(1,n+1)}),own if on else None,role,False)
    for obj in (f,a):
        obj.update(mode='MIXED' if on else 'UNKNOWN',mode_status='CONFIRMED' if on else 'UNRESOLVED',
                   allocation_mode='MIXED' if on else None,mode_policy_id='test',target_count=sum(q),
                   role_cap=sum(own) if on else 0,quota=dict(zip('ABD',q)) if on else None,
                   learning_stage='COLLECT_ONLY',snapshot_hash='0'*64)
    for obj in (a,r):
        for h in obj['horses']:
            h['evidence'][0]['family']='ability'
            if h['band']=='REF':
                # 馬番②・①を17・18番人気とし、Tier AとBを両方通す。
                if role=='1st':
                    h['tier']='A'
                    h['evidence'].append({'evidence_id':'e2','family':'market'})
                assert h[IDS]==[] and h['rank_basis']=='NOT_RANKED'
                if 'public_candidate' in h:assert not h['public_candidate']
    assert len(a)==23 and set(a)==set(NORMAL_KEYS)
    return f,a,r
records={key:record(*key) for key in product(range(1,19),('1st','2nd'),(False,True))}
p=subprocess.run([php,str(root/'php/cross.php')],text=True,capture_output=True,
                 input=''.join(json.dumps(v)+'\n' for v in records.values()))
assert p.returncode==0 and int(p.stdout)==72,p
print('PHP accepted pairs',p.stdout.strip(),flush=True)

def schema(d,i,kind):
    doc=source(d,bool(i),'base')
    row=doc['properties']['horses']['items']
    fields=row['properties']
    if kind.startswith('cap') and not i:
        doc['required'].remove('shortfalls')
        cond={'type':'object','required':['validation_issues']}
        if kind=='cap_array':cond['type']=['object']
        if kind=='cap_note':cond['properties']={'validation_issues':{'description':'診断一覧'}}
        doc['allOf']=[{'if':cond,'then':{'maxProperties':23 if kind=='cap23' else 22}}]
    if kind.startswith('tier'):
        extra=clone(row['allOf'][0])
        if kind=='tier_wrapped':
            row['allOf'].append({'allOf':[extra]})
        else:
            if kind=='tier_typed':extra['if']['properties']['tier']['type']='string'
            doc['properties']['horses']['allOf']=[{'items':extra}]
    if kind.startswith('reason') and not i:
        reason=fields['nonselect_reason']
        obj=reason['anyOf'][1]
        obj['properties']['reason']={'type':'string','minLength':1}
        obj['required'].append('reason')
        copy=clone(reason)
        if kind=='reason_dependency':
            keyword='dependencies' if d[2]=='definitions' else 'dependentSchemas'
            row['allOf'].append({'properties':{'nonselect_reason':{keyword:{'reason':copy}}}})
        else:
            predicate={'type':'boolean','const':False}
            if kind=='reason_split':
                predicate={'allOf':[{'type':'boolean'},{'const':False}]}
            row['allOf'].append({'if':{'properties':{'public_candidate':predicate}},
                                 'then':{'properties':{'nonselect_reason':copy}}})
    return doc

def subset(original,doc):
    fields=doc['properties']
    row=fields['horses']['items']['properties']
    v={k:original[k] for k in fields}
    v['horses']=[{k:h[k] for k in row} for h in original['horses']]
    return v

def probe(d,kind,counts):
    uri,engine,defs=d
    with tempfile.TemporaryDirectory() as tmp:
        src=Path(tmp); dst=src/'out'
        docs=[schema(d,i,kind) for i in (0,1)]
        for i,(filename,s) in enumerate(zip(FILES,docs)):
            engine.check_schema(s)
            v=engine(s)
            for (n,role,on),values in records.items():
                if n not in (1,16):continue
                old=subset(values[i+1],s)
                old.update(zip(VERSION_KEYS,V62))
                if not i:del old['validation_issues']
                v.validate(old)
                counts['old_ok']+=1
            (src/filename).write_text(json.dumps(s))
        p=subprocess.run([sys.executable,'-B',str(root/'schema/patch_ref.py'),str(src),str(dst)],text=True,capture_output=True)
        assert all(json.loads((src/k).read_text())==s for k,s in zip(FILES,docs))
        conflict=kind in ('cap22','cap_array','cap_note')
        if p.returncode:
            assert not dst.exists() and p.returncode==2 and FILES[0] in p.stderr,p
            counts['stop']+=1
            if not conflict:counts['false_stop']+=1
            return
        counts['written']+=1
        if conflict:counts['unsafe']+=1
        for i,name in enumerate(FILES):
            out=json.loads((dst/name).read_text())
            engine.check_schema(out)
            v=engine(out)
            label='recovery' if i else 'normal'
            for (n,role,on),values in records.items():
                test=subset(values[i+1],out)
                if not i:assert len(test)==23
                counts[label]+=1
                err=next(v.iter_errors(test),None)
                if err:
                    if not counts[label+'_ng']:
                        print('EXAMPLE',kind,uri,label,n,role,on,err.json_path,list(err.absolute_schema_path),err.validator)
                    counts[label+'_ng']+=1
                    counts['n17_18' if n>16 else 'n1_16']+=1
                    counts['enabled' if on else 'disabled']+=1
                elif n in (16,17,18):
                    bad=clone(test)
                    bad['horses'][0][IDS]=[]
                    assert not v.is_valid(bad)
                    counts['blocked']+=1

failed=False
for kind in ('cap23','cap22','cap_array','cap_note','tier_plain','tier_typed','tier_wrapped','reason_plain','reason_split','reason_dependency'):
    counts=Counter()
    for d in DIALECT_CASES:probe(d,kind,counts)
    print('CASE',kind,dict(counts),flush=True)
    if kind in ('cap22','cap_array','cap_note'):
        assert counts == dict(old_ok=48,stop=3), counts
    else:
        assert counts == dict(old_ok=48,written=3,normal=216,recovery=216,blocked=72), counts
    failed |= any(counts[k] for k in ('normal_ng','recovery_ng','unsafe','false_stop'))
sys.exit(int(failed))
