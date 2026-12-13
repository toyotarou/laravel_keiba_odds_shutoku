"""照合用。python3 -B checks/check_ranges13.py <展開先> [PHPのパス]。通常の最上位23項目に限定した合成例。"""
from pathlib import Path
from itertools import product
from collections import Counter
from copy import deepcopy
import sys, json, subprocess
from tempfile import TemporaryDirectory
if not __debug__:raise SystemExit('最適化なしで実行してください')
root=Path(sys.argv[1]).resolve()
sys.path[:0]=[str(root),str(root/'schema')]
php=sys.argv[2] if len(sys.argv)>2 else 'php'
from verify_all import trial
from yellow_621 import project
import quota_checks as qc
from test_migration11 import source
from test_ref import DIALECT_CASES
from patch_ref import V62,VERSION_KEYS,NORMAL_KEYS,FILES
d=DIALECT_CASES[-1]
engine=d[1]
def record(n,role,flag):
    q=qc.allocate(qc.BASE,n,1)[1]
    cap=q if role=='1st' else qc.second(q,5)
    f,a,r=trial('R'+str(n),project({19-i:i+1 for i in range(1,n+1)}),cap if flag else None,role,False)
    for holder in (f,a):
        holder.update(mode='MIXED' if flag else 'UNKNOWN', mode_status='CONFIRMED' if flag else 'UNRESOLVED',
                      allocation_mode='MIXED' if flag else None,mode_policy_id='test',target_count=sum(q),
                      role_cap=sum(cap) if flag else 0,quota=dict(zip('ABD',q)) if flag else None,
                      learning_stage='COLLECT_ONLY',snapshot_hash='0'*64)
    for packet in (r,a):
        for h in packet['horses']:
            h['evidence'][0]['family']='ability'
            if h['band']=='REF':
                h['tier']='A'
                h['evidence'].append({'evidence_id':'e2','family':'market'})
    assert len(a)==23 and set(a)==set(NORMAL_KEYS)
    return f,a,r
rs={key:record(*key) for key in product(range(1,19),('1st','2nd'),(False,True))}
proc=subprocess.run([php,str(root/'php'/'cross.php')],text=True,capture_output=True,
                    input=''.join(json.dumps(v)+'\n' for v in rs.values()))
assert proc.returncode==0 and int(proc.stdout)==72,proc
print('PHP accepted normal + recovery pairs',proc.stdout.strip())
def schemas(case):
    norm,rec=(source(d,i,'eligible') for i in (False,True))
    for i,s in enumerate((norm,rec)):
        row=s['properties']['horses']['items']
        def ref(name,data):
            s.setdefault('$defs',{})[name]=deepcopy(data)
            out={'$ref':'#/$defs/'+name}
            if case.endswith('_doc'):out['description']='検査用'
            return out
        if case.startswith('ver'):
            s['dependentSchemas']={'horses':ref('cap',{'properties':{'prompt_version':{'maxLength':57}}})}
        if case.startswith('elig'):
            if_field=row['allOf'][-1]['if']['properties']
            if_field['eligibility']=ref('valid',if_field['eligibility'])
        if case.startswith('reason') and not i:
            branch=ref('nonselect',row['properties']['nonselect_reason'])
            if case=='reason_nested':branch={'allOf':[branch]}
            row['allOf'].append({'properties':{'nonselect_reason':branch}})
    return norm,rec
def projected(obj,s):
    v={k:obj[k] for k in s['properties']}
    fields=s['properties']['horses']['items']['properties']
    v['horses']=[{k:h[k] for k in fields} for h in v['horses']]
    return v
ng=0
summary=Counter()
for case in ('ver','ver_doc','elig','elig_doc','reason','reason_nested'):
    with TemporaryDirectory() as temp:
        src=Path(temp); out=src/'new'
        old=schemas(case)
        stats=Counter()
        original={}
        for i,(name,s) in enumerate(zip(FILES,old)):
            engine.check_schema(s)
            chk=engine(s)
            for (n,role,on),row in rs.items():
                if n>16:continue
                v=projected(row[1+i],s)
                v.update(zip(VERSION_KEYS,V62))
                chk.validate(v)
                stats['old']+=1
            original[name]=json.dumps(s).encode()
            (src/name).write_bytes(original[name])
        proc=subprocess.run([sys.executable,'-B',str(root/'schema/patch_ref.py'),str(src),str(out)],capture_output=True,text=True)
        assert all((src/f).read_bytes()==b for f,b in original.items())
        if proc.returncode:
            assert not out.exists()
            raise SystemExit(f'{case} 移行停止 {proc.stderr[-250:]}')
        for i,name in enumerate(FILES):
            migrated=json.loads((out/name).read_bytes())
            assert migrated.get("$defs")==old[i].get("$defs")
            engine.check_schema(migrated)
            chk=engine(migrated)
            tag='rec' if i else 'normal'
            for (n,role,on),row in rs.items():
                v=projected(row[1+i],migrated)
                err=next(chk.iter_errors(v),None)
                stats[tag]+=1
                if err:
                    if not stats[tag+'_ng']:print(case,tag,'first error',n,role,'enabled',on,err.json_path,err.message[:120])
                    stats[tag+'_ng']+=1
                    stats['affected_'+('1_16' if n<17 else '17_18')]+=1
                    stats['stopped' if not on else 'active']+=1
                    ng+=1
        print(case,dict(stats),flush=True)
        summary.update(stats)
if ng:
    raise SystemExit(1)
assert summary == dict(old=768,normal=432,rec=432),summary
print("1〜18頭、両役、選出可・停止。PHPで72組を受理。設定6構成で通常432件・復旧432件を受理。")
