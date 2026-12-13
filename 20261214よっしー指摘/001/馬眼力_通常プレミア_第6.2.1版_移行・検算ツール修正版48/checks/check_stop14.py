"""照合用。python3 -B checks/check_stop14.py <展開先> [PHPのパス]。通常の最上位23項目に限定した合成例。"""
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
# 旧設定は選出停止で枠を省略できる。新版では同じ項目を必ず明示し null にする。
def fixture(d, key, case):
    docs=[source(d,rec,"base") for rec in (False,True)]
    doc=docs[0]
    doc["required"].remove(key)
    t="string" if key=="allocation_mode" else "object"
    branch={"pattern":"^(FIRM|MIXED|VOLATILE)$"} if t=="string" else {"required":["A","B","D"]}
    if case=="typed":
        branch["type"]=t
    if case=="shared":
        doc[d[2]]={"active":branch}
        branch={"$ref":f"#/{d[2]}/active","description":"選出時の枠"}
    union="anyOf" if case=="either" else "oneOf"
    doc["properties"][key]={"type":t,union:[branch,{"type":"null"}]}
    return docs

def view(schema, data):
    v={k:data[k] for k in schema["properties"]}
    fields=schema["properties"]["horses"]["items"]["properties"]
    v["horses"]=[{k:h[k] for k in fields} for h in v["horses"]]
    return v

def run(d,key,case):
    uri,engine,defs=d
    counts=Counter()
    docs=fixture(d,key,case)
    with TemporaryDirectory() as tmp:
        src=Path(tmp); dst=src/"new"
        originals={}
        for i,name in enumerate(FILES):
            doc=docs[i]
            engine.check_schema(doc)
            validator=engine(doc)
            for (n,role,on), row in rs.items():
                if n not in (1,8,12,16): continue
                v=view(doc,row[i+1])
                v.update(zip(VERSION_KEYS,V62))
                if not i:
                    del v["validation_issues"]
                    if not on: del v[key]
                validator.validate(v)
                counts["old"]+=1
            originals[name]=json.dumps(doc,ensure_ascii=False).encode()
            (src/name).write_bytes(originals[name])
        proc=subprocess.run([sys.executable,"-B",str(root/"schema/patch_ref.py"),str(src),str(dst)],capture_output=True,text=True)
        assert all((src/f).read_bytes()==raw for f,raw in originals.items())
        if proc.returncode:
            assert not dst.exists()
            print(uri,key,case,"STOP",proc.stderr[-200:])
            counts["stop"]+=1
            return counts
        counts["written"]+=1
        for i,name in enumerate(FILES):
            doc=json.loads((dst/name).read_bytes())
            engine.check_schema(doc)
            assert doc.get(defs)==docs[i].get(defs)
            validator=engine(doc)
            for (n,role,on), row in rs.items():
                v=view(doc,row[i+1])
                tag="recovery" if i else ("on" if on else "off")
                counts[tag]+=1
                if not i:
                    assert len(v)==23 and set(v)==set(NORMAL_KEYS)
                err=next(validator.iter_errors(v),None)
                if err:
                    if not counts[tag+"_ng"]:
                        print(uri,key,case,tag,n,role,err.json_path,err.message)
                    counts[tag+"_ng"]+=1
                if not i and on:
                    bad={**v,key:None}
                    assert not validator.is_valid(bad)
                    bad={**v,key:"bad" if key=="allocation_mode" else {"A":1}}
                    assert not validator.is_valid(bad)
                    counts["bad_rejected"]+=2
                if not i and not on:
                    bad={k:q for k,q in v.items() if k!=key}
                    assert not validator.is_valid(bad)
                    counts["bad_rejected"]+=1
        return counts

if __name__=="__main__":
    total=Counter()
    for key,case in product(("quota","role_quota","allocation_mode"),("typed","implicit","either","shared")):
        counts=sum((run(d,key,case) for d in DIALECT_CASES),Counter())
        print("RESULT",key,case,dict(counts),flush=True)
        total.update(counts)
    print("TOTAL",dict(total))
    assert total == dict(old=1152, written=36, off=1296, bad_rejected=3888, on=1296, recovery=2592),total
