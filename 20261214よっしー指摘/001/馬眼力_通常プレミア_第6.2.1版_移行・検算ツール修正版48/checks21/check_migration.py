"""修正版21の追加試験。python3 -B check_migration.py 展開先 [php] [--r24]
同梱の15レースを読み、合成回答で変換結果を確認する。原本と出力は一時領域内のみ。
不一致があれば終了値1。移行中止を期待するケースは、出力先ができないことも検査。
"""
import json
import subprocess
import sys
from pathlib import Path
from collections import Counter
from itertools import product
from tempfile import TemporaryDirectory
if not __debug__:
    raise SystemExit('最適化なしで実行してください')
root=Path(sys.argv[1]).resolve()
php=sys.argv[2] if len(sys.argv)>2 and sys.argv[2]!='--r24' else 'php'
sys.path[:0]=[str(root),str(root/'schema')]
from verify_all import trial
from yellow_621 import parse_cases, project
import quota_checks as qc
from test_ref import DIALECT_CASES
from test_migration11 import source, answer
from patch_ref import FILES, VERSION_KEYS, V62, NORMAL_KEYS
from patch_ref import R24
old_ids = R24 if '--r24' in sys.argv[2:] else V62
print('移行前の版',old_ids[1],flush=True)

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

off={"selection_enabled":{"const":False}}
on={"properties":{"selection_enabled":{"const":True}}}
empty={"public_candidates":{"maxItems":0}}
no_picks={"properties":{**off,**empty}}
no_missing={"properties":{**off,"shortfalls":{"const":[]}}}
version={"properties":{"prompt_version":{"maxLength":57}}}
issues={"properties":{"validation_issues":{"minItems":1}}}
always={"anyOf":[on,{"properties":empty}]}
cap={"maxProperties":22}
def tests():
    # 先頭から名称、条件の置き場所、追加する旧制約、書出し前停止を求めるか。
    return [
        ('control_plain','root',{},False),
        ('control_direct_cap','root',cap,True),
        ('control_stop','allOf',{'if':{'properties':off},'then':version},False),
        ('allOf_joint_cap','allOf',{'if':always,'then':cap},True),
        ('root_joint_cap','root',{'if':always,'then':cap},True),
        ('active_cap','allOf',{'if':on,'then':cap},True),
        ('empty_candidates_version','allOf',{'if':no_picks,'then':version},False),
        ('empty_shortfalls_issues','allOf',{'if':no_missing,'then':issues},False),
        ('both_sides_version','allOf',{'if':no_missing,'then':version,'else':version},False)
    ]
def run(d,label,location,rule,want_stop,tally):
    uri,engine,defs=d
    with TemporaryDirectory() as tmp:
        src=Path(tmp)
        dst=src/'out'
        raw={}
        for rec,filename in enumerate(FILES):
            doc=source(d,rec,'base')
            if not rec:
                doc['properties']['public_candidates']['items']={'type':'integer'}
                doc['properties']['shortfalls']['items']={'type':'object'}
                if location=='root':doc.update(rule)
                else:doc['allOf']=[rule]
            for k,x in zip(VERSION_KEYS,old_ids):doc["properties"][k]["const"]=x
            engine.check_schema(doc)
            v=engine(doc)
            for role,state in product(('1st','2nd'),('full',) if rec else ('full','stop')):
                q=answer(rec,16,role,state)
                q.update(zip(VERSION_KEYS,old_ids))
                if not rec:q.pop('validation_issues')
                v.validate(q)
                tally['old_ok']+=1
            raw[filename]=json.dumps(doc).encode()
            (src/filename).write_bytes(raw[filename])
        proc=subprocess.run([sys.executable,'-B',str(root/'schema/patch_ref.py'),str(src),str(dst)],
                            capture_output=True,text=True)
        assert all((src/f).read_bytes()==b for f,b in raw.items())
        if proc.returncode:
            assert proc.returncode==2 and FILES[0] in proc.stderr and not dst.exists(),proc.stderr
            tally['stop_before_output']+=1
            if not want_stop:print('想定外の停止',label,uri,proc.stderr[:220])
            return
        assert sorted(p.name for p in dst.iterdir())==sorted(FILES)
        tally['written']+=1
        for rec,filename in enumerate(FILES):
            doc=json.loads((dst/filename).read_bytes())
            engine.check_schema(doc)
            v=engine(doc)
            for f,a,r in records:
                p=project_fields(r if rec else a,doc)
                if not rec:assert set(p)==set(NORMAL_KEYS)
                err=next(v.iter_errors(p),None)
                name='recovery' if rec else 'active' if a['selection_enabled'] else 'disabled'
                key=name+('_rejected' if err else '_ok')
                if err and not tally[key]:
                    print('例',label,name,uri,f['race_id'],f['ai_role'],err.json_path,err.validator,err.validator_value,
                          'schema',list(err.absolute_schema_path))
                tally[key]+=1
failed=[]
for label,location,rule,want_stop in tests():
    t=Counter()
    for d in DIALECT_CASES:run(d,label,location,rule,want_stop,t)
    ok=t['stop_before_output']==3 if want_stop else (
        t['written']==3 and t['active_ok']==180 and t['disabled_ok']==90 and t['recovery_ok']==270)
    print('OK' if ok else 'NG',label,dict(t),flush=True)
    if not ok:failed.append(label)
print('要確認',failed)
sys.exit(int(bool(failed)))
