"""照合用。python3 -B checks/check_ranges14.py <展開先> [PHPのパス]。通常の最上位23項目に限定した合成例。"""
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
    if case.startswith('shared_'):
        return shared(case[7:])
    docs=[source(d,i,"base") for i in (False,True)]
    for i,s in enumerate(docs):
        h=s['properties']['horses']
        row=h['items']
        if case in ("limit23","limit22","legacy") and not i:
            if case=="legacy":
                s["properties"]["legacy_note"]={"type":"string"}
                s["allOf"]=[{"if":{"required":["validation_issues"]},"then":{"required":["legacy_note"]}}]
            else:
                s["allOf"]=[{"if":{"required":["horses"]},"then":{"maxProperties":int(case[-2:])}}]
        if case.startswith("band_"):
            layer={"properties":{"band":{"enum":["A","B","D"]}}}
        elif case.startswith("reason_") and i==0:
            layer={"properties":{"nonselect_reason":deepcopy(row["properties"]["nonselect_reason"])}}
        else:
            continue
        if case.endswith("_list"):
            h["allOf"]=[{"items":layer}]
        elif case.endswith("_row"):
            row["allOf"].append(layer)
        elif case.endswith("_gate"):
            row["allOf"].append({"if":{"properties":{"public_candidate":{"const":False}}},"then":layer})
    return docs
def shared(case):
    norm,rec=(source(d,i,'eligible') for i in (False,True))
    for i,s in enumerate((norm,rec)):
        row=s['properties']['horses']['items']
        def ref(name,data):
            s.setdefault('$defs',{})[name]=deepcopy(data)
            out={'$ref':'#/$defs/'+name}
            out['description']='検査用'
            return out
        if case.startswith("band"):
            rule = {"properties":{"band":ref("allowed",row["properties"]["band"])}}
        elif case.startswith("ids"):
            rule = {"properties":{"evidence_rank_evidence_ids":ref("rankIDs",{"minItems":1})}}
        elif i:
            continue
        else:
            nr=row["properties"]["nonselect_reason"]
            rule={"properties":{"nonselect_reason":ref("reason",nr)}}
        if case.endswith("_horse"):
            s["properties"]["horses"]["allOf"]=[{"items":rule}]
        elif case.endswith("_candidate"):
            row["allOf"].append({"if":{"properties":{"public_candidate":{"const":False}}},"then":rule})
        elif case.endswith("_root"):
            s.setdefault("allOf",[]).append({"properties":{"horses":{"items":rule}}})
        else:
            row["allOf"].append(rule)
    return norm,rec

def projected(obj,s):
    v={k:obj[k] for k in s['properties'] if k!='legacy_note'}
    if 'selection_enabled' in obj: assert len(v)==23 and set(v)==set(NORMAL_KEYS)
    fields=s['properties']['horses']['items']['properties']
    v['horses']=[{k:h[k] for k in fields} for h in v['horses']]
    return v
ng=0
summary=Counter()
plain=('limit23','limit22','legacy','band_row','band_list','reason_row','reason_list','reason_gate')
linked=('why_row','why_horse','why_root','why_candidate','band_row','band_horse','ids_row','ids_horse')
for case in (*plain,*('shared_'+x for x in linked)):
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
                if not i and case in plain: del v['validation_issues']
                chk.validate(v)
                stats['old']+=1
            original[name]=json.dumps(s).encode()
            (src/name).write_bytes(original[name])
        proc=subprocess.run([sys.executable,'-B',str(root/'schema/patch_ref.py'),str(src),str(out)],capture_output=True,text=True)
        assert all((src/f).read_bytes()==b for f,b in original.items())
        if proc.returncode:
            assert not out.exists()
            if case in ("limit22","legacy") and proc.returncode==2 and FILES[0] in proc.stderr:
                print(case,'STOP',proc.stderr.strip().splitlines()[-1])
                summary["stopped_before_output"]+=1
                continue
            raise SystemExit(f'{case} 移行停止 {proc.stderr[-250:]}')
        if case in ("limit22","legacy"): stats["unsafe_output"]+=1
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
                    if not stats[tag+'_ng']:print(case,tag,'first error',n,role,'enabled',on,err.json_path,list(err.absolute_schema_path),err.validator)
                    stats[tag+'_ng']+=1
                    stats['affected_'+('1_16' if n<17 else '17_18')]+=1
                    stats['stopped' if not on else 'active']+=1
                    ng+=1
        print(case,dict(stats),flush=True)
        summary.update(stats)
print("unexpected_rejections",ng)
if ng or summary['unsafe_output']:
    raise SystemExit(1)
assert summary==dict(old=1792,normal=1008,rec=1008,stopped_before_output=2),summary
print("設定14構成で通常1,008件・復旧1,008件を受理。矛盾2構成は出力前に停止。")
