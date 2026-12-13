"""15レースの保存単勝と検査用の合成回答。 python3 -B check_equivalent19.py 展開先 [php]"""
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

cases=parse_cases((root/'odds_15.json').read_bytes())
assert len(cases)==15 and sum(len(v) for v in cases.values())==207
records=[example(key, odds, role, state) for (key,odds),role,state in
         product(cases.items(), ('1st','2nd'), ('full','partial','stop'))]
raw=''.join(json.dumps(t)+'\n' for t in records)
out=subprocess.run([php,str(root/'php'/'cross.php')], input=raw, capture_output=True, text=True, check=True)
assert int(out.stdout)==len(records)==90
print('PHP 90組の通常・復旧を受理。検査用の合成回答。旧版・移行後のスキーマ検査には定義対象欄を投影。')
# 上の合成回答と項目抽出は修正版19の check_saved18.py と同じ。
# 同じ意味の条件を異なる書き方で置き、旧・移行後の両方を比較する。
def rules():
    enabled={'properties':{'selection_enabled':{'const':True}}}
    both={'properties':{'selection_enabled':{'type':'boolean'}}}
    version={'properties':{'prompt_version':{'maxLength':57}}}
    nonempty={'properties':{'validation_issues':{'minItems':1}}}
    arr={'type':'array','anyOf':[{'const':[]},{'minItems':1}]}
    return {
        'control':version,
        'both_lengths':{'if':enabled,'then':version,'else':version},
        'active_length':{'if':enabled,'then':version},
        'active_min':{'if':enabled,'then':nonempty},
        'empty_union':{'if':{'properties':{'validation_issues':arr}},'then':version},
        'control_cap':{'maxProperties':22},
        'bool_cap':{'if':both,'then':{'maxProperties':22}},
        'control_names':{'propertyNames':{'not':{'const':'validation_issues'}}},
        'bool_names':{'if':both,'then':{'propertyNames':{'not':{'const':'validation_issues'}}}},
    }
def inspect(d,case,counter):
    uri,engine,_=d
    docs=[source(d,rec,'base') for rec in (False,True)]
    docs[0]['allOf']=[rules()[case]]
    stops=case.endswith(('_cap','_names'))
    with tempfile.TemporaryDirectory() as temp:
        src=Path(temp)
        dst=src/'out'
        raw={}
        for rec,(name,doc) in enumerate(zip(FILES,docs)):
            engine.check_schema(doc)
            oldcheck=engine(doc)
            for role,state in product(('1st','2nd'),('full',) if rec else (('full','stop') if stops else ('full','short','stop'))):
                old=answer(rec,16,role,state)
                old.update(zip(VERSION_KEYS,V62))
                if not rec and not old['validation_issues']: old.pop('validation_issues')
                oldcheck.validate(old)
                counter['old_ok']+=1
            raw[name]=json.dumps(doc).encode()
            (src/name).write_bytes(raw[name])
        p=subprocess.run([sys.executable,'-B',str(root/'schema'/'patch_ref.py'),str(src),str(dst)],capture_output=True,text=True)
        assert all((src/name).read_bytes()==saved for name,saved in raw.items())
        if p.returncode:
            assert p.returncode==2 and not dst.exists(),p.stderr
            counter['stopped']+=1
            return
        assert sorted(i.name for i in dst.iterdir())==sorted(FILES)
        counter['written']+=1
        new,rec=[json.loads((dst/name).read_bytes()) for name in FILES]
        engine.check_schema(new)
        engine.check_schema(rec)
        normal=engine(new)
        recovery=engine(rec)
        for f,a,r in records:
            recovery.validate(project_fields(r,rec))
            counter['recovery_ok']+=1
            projection=project_fields(a,new)
            assert set(projection)==set(NORMAL_KEYS)
            error=next(normal.iter_errors(projection),None)
            key=('enabled' if a['selection_enabled'] else 'stop')+('_bad' if error else '_ok')
            if error and not counter[key]:
                print('例',case,key,f['race_id'],f['ai_role'],error.json_path,error.validator,error.validator_value)
            counter[key]+=1
problems=[]
for case in rules():
    counts=Counter()
    for d in DIALECT_CASES: inspect(d,case,counts)
    print(case, dict(counts),flush=True)
    if case.endswith(('_cap','_names')):
        if counts['stopped']!=3: problems.append(case)
    elif counts['enabled_ok']!=180 or counts['stop_ok']!=90:
        problems.append(case)
print('要確認',problems)
sys.exit(int(bool(problems)))
