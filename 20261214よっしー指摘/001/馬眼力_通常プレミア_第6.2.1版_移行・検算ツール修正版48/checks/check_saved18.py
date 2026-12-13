"""15レースの保存単勝と検査用の合成回答。 python3 -B check_saved18.py 展開先 [php]"""
import sys, json, subprocess, tempfile
from collections import Counter
from pathlib import Path
from itertools import product
from copy import deepcopy
if not __debug__:
    raise SystemExit('最適化なしで実行してください')
root = Path(sys.argv[1]).resolve()
php = sys.argv[2] if len(sys.argv) > 2 else 'php'
sys.path[:0] = [str(root), str(root / 'schema')]
from verify_all import trial
from yellow_621 import parse_cases, project
import quota_checks as qc
from test_ref import DIALECT_CASES
from test_migration11 import source, answer
from patch_ref import FILES, IDS, VERSION_KEYS, V62, NORMAL_KEYS

def example(key, odds, role, state):
    on = state != 'stop'
    q = qc.allocate(qc.BASE, len(odds), 1)[1]
    own = q if role == '1st' else qc.second(q, 5)
    f, a, r = trial(key, project(odds), own if on else None, role, state == 'partial')
    for obj in [f,a]:
        obj.update(snapshot_hash='0'*64, mode='MIXED' if on else 'UNKNOWN',
                   mode_status='CONFIRMED' if on else 'UNRESOLVED',
                   allocation_mode='MIXED' if on else None, mode_policy_id='case18',
                   target_count=sum(q), role_cap=sum(own) if on else 0,
                   quota=dict(zip('ABD',q)) if on else None, learning_stage='COLLECT_ONLY')
    for obj in [a,r]:
        for h in obj['horses']:
            for ev, family in zip(h['evidence'], ['ability','market']):
                ev['family']=family
    assert set(a) == set(NORMAL_KEYS)
    return f, a, r

def project_fields(obj, sch):
    fields = sch['properties']
    keys = fields['horses']['items']['properties']
    part = {k:v for k,v in obj.items() if k in fields}
    part['horses'] = [{k:v for k,v in h.items() if k in keys} for h in obj['horses']]
    return part

def pair(d, variant):
    docs = [source(d, rec, 'base') for rec in (False,True)]
    name = 'validation_issues'
    if variant in ('version','zero','simple'):
        when = {'required':[name]}
        if variant != 'simple':
            when['properties']={name:{'type':'array','minItems':0}}
        restrict = {name:{'minItems':1}} if variant=='zero' else {'prompt_version':{'maxLength':57}}
        docs[0]['allOf']=[{'if':when,'then':{'properties':restrict}}]
    if variant == 'tier':
        for doc in docs:
            row = doc['properties']['horses']['items']
            for t in ('A','B'):
                row['allOf'].append({'if':{'properties':{'tier':{'const':t}}},
                    'then':{'properties':{'evidence':{'minItems':2 if t=='A' else 1},
                                           IDS:{'minItems':1}}}})
    return docs

def examine(d, variant, records, counts):
    uri, engine, _ = d
    with tempfile.TemporaryDirectory() as tmp:
        src=Path(tmp)
        dst=src/'out'
        raw={}
        for rec, (name, doc) in enumerate(zip(FILES, pair(d, variant))):
            engine.check_schema(doc)
            for role in ('1st','2nd'):
                old=answer(rec,16,role,'full')
                old.update(zip(VERSION_KEYS,V62))
                if not rec:
                    old.pop('validation_issues')
                engine(doc).validate(old)
                counts['old_ok']+=1
            raw[name]=json.dumps(doc).encode()
            (src/name).write_bytes(raw[name])
        proc=subprocess.run([sys.executable,'-B',str(root/'schema'/'patch_ref.py'),str(src),str(dst)],
                            capture_output=True,text=True)
        assert all((src/name).read_bytes()==data for name,data in raw.items())
        if proc.returncode:
            assert proc.returncode==2 and not dst.exists(), proc.stderr
            print(variant,uri,proc.stderr.strip().splitlines()[-1])
            counts['stopped']+=1
            return
        assert sorted(p.name for p in dst.iterdir())==sorted(FILES)
        counts['created']+=1
        for rec,name in enumerate(FILES):
            schema=json.loads((dst/name).read_bytes())
            engine.check_schema(schema)
            if rec and variant not in ('base','tier'):
                continue
            validator=engine(schema)
            for f, normal, recovery in records:
                part=project_fields(recovery if rec else normal,schema)
                err=next(validator.iter_errors(part),None)
                label=('recovery' if rec else 'normal')+('_rejected' if err else '_ok')
                if err and not counts[label]:
                    print(variant,name,f['race_id'],f['ai_role'],err.json_path,err.message[:120])
                counts[label]+=1
                if err:
                    counts['rejected_N'+str(f['N'])]+=1

cases=parse_cases((root/'odds_15.json').read_bytes())
assert len(cases)==15 and sum(len(v) for v in cases.values())==207
records=[example(key, odds, role, state) for (key,odds),role,state in
         product(cases.items(), ('1st','2nd'), ('full','partial','stop'))]
raw=''.join(json.dumps(t)+'\n' for t in records)
out=subprocess.run([php,str(root/'php'/'cross.php')], input=raw, capture_output=True, text=True, check=True)
assert int(out.stdout)==len(records)==90
print('PHP 90組の通常・復旧を受理。検査用の合成回答。旧版・移行後のスキーマ検査には定義対象欄を投影。')
problems=[]
for variant in ('base','simple','version','zero','tier'):
    counts=Counter()
    for d in DIALECT_CASES:
        examine(d,variant,records,counts)
    print(variant,dict(counts),flush=True)
    if (counts['stopped'] or counts['normal_ok'] != 270 or
            (variant in ('base','tier') and counts['recovery_ok'] != 270)):
        problems.append(variant)
if problems:
    print('要確認', ', '.join(problems))
    sys.exit(1)
