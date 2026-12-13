"""python3 -B check_order_roundtrip19.py 展開先。実ファイルは使わず、一時フォルダだけに書き込む。"""
import sys, subprocess, json, random, tempfile, os
from decimal import Decimal
from collections import Counter
from pathlib import Path
from itertools import product
from copy import deepcopy
if not __debug__:raise SystemExit('最適化を無効にしてください')
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root/'schema'))
from test_ref import DIALECT_CASES
from test_migration11 import source,answer
from patch_ref import FILES,VERSION_KEYS,V62,R24
stats=Counter()
def shuffle(o, rng):
    if isinstance(o,dict):
        keys=list(o)
        if rng:rng.shuffle(keys)
        return {k:shuffle(o[k],rng) for k in keys}
    if isinstance(o,list):return [shuffle(v,rng) for v in o]
    return o
def source_pair(d,kind):
    pair=[]
    for i in range(2):
        doc=source(d,i,kind)
        doc['title']='馬眼力　'+('復旧' if i else '通常')+'・判定 🐴'
        doc['description']='か\u3099 / が　–　⑱番 "人気"\n注記と日本語'
        doc['examples']=[{'診断':["RAW_DECIMAL",True,False,None,'先頭','末尾']}]
        doc['properties']['horses']['items']['properties']['scores']['description']='採点済み。未評価は null'
        pair.append(doc)
    return pair
def encode(doc,seed):
    text=json.dumps(shuffle(doc,random.Random(seed) if seed else None),ensure_ascii=seed==7,indent=2)
    text=text.replace('"RAW_DECIMAL"','0.12345678901234567890123456789123456789')
    return (text.replace('\n','\r\n') if seed==3 else text).encode('utf-8-sig' if seed==3 else 'utf-8')
def call(src,dst,seed,expected):
    raw={p:p.read_bytes() for p in src.iterdir() if p.is_file()}
    original={p:p.read_bytes() for p in dst.iterdir()} if dst.exists() else None
    result=subprocess.run([sys.executable,'-B',str(root/'schema/patch_ref.py'),str(src),str(dst)],env=dict(os.environ,PYTHONHASHSEED=str(seed)),capture_output=True,text=True)
    assert result.returncode==expected,(result.stderr,src,dst)
    assert {p:p.read_bytes() for p in src.iterdir() if p.is_file()}==raw
    if expected:
        assert not dst.exists() if original is None else {p:p.read_bytes() for p in dst.iterdir()}==original
    else:assert {p.name for p in dst.iterdir()}==set(FILES)
    stats['inputs_unchanged']+=1
for d,kind in product(DIALECT_CASES,('base','combined')):
    uri,engine,_=d
    originals=source_pair(d,kind)
    baseline=None
    with tempfile.TemporaryDirectory() as tmp:
        work=Path(tmp)/'日本語 フォルダ'
        work.mkdir()
        for seed in [0,3,7]:
            src=work/('元 設定'+str(seed)); src.mkdir()
            dst=work/('移行後 '+str(seed))
            for i,doc in enumerate(originals):
                raw=encode(doc,seed)
                (src/FILES[i]).write_bytes(raw)
                old=json.loads(raw,parse_float=Decimal)
                engine.check_schema(old)
                a=answer(i,16,'1st','full')
                a.update(zip(VERSION_KEYS,V62))
                if not i:
                    a.pop('validation_issues')
                    if kind=='combined':a.pop('shortfalls')
                engine(old).validate(a)
                stats['old_ok']+=1
            call(src,dst,seed,0)
            stats['written_pairs']+=1
            current=[]
            for i,doc in enumerate(originals):
                out=json.loads((dst/FILES[i]).read_text(encoding='utf-8'),parse_float=Decimal)
                current.append(out)
                for k in ('title','description'):assert out[k]==doc[k]
                assert out['examples']==[{'診断':[Decimal('0.12345678901234567890123456789123456789'),True,False,None,'先頭','末尾']}]
                assert out['properties']['horses']['items']['properties']['scores']['description']=='採点済み。未評価は null'
                engine.check_schema(out)
                val=engine(out)
                for n,role,state in product((16,17,18),('1st','2nd'),('full',) if i else ('full','short','stop')):
                    a=answer(i,n,role,state)
                    val.validate(shuffle(a,random.Random(seed)))
                    stats['recovery_ok' if i else 'normal_ok']+=1
                    if n>16:
                        a['horses'][-1]['evidence_rank_evidence_ids']=['e1']
                        assert not val.is_valid(a)
                        stats['ref_error_rejected']+=1
            if baseline is None:baseline=current
            else:
                assert baseline==current,'オブジェクトのキー順により移行結果の値が変化'
                stats['reordered_pair_equal']+=1
        for label in ('overwrite','reapply','mixed','cut','duplicate'):
            if label=='overwrite':call(src,dst,7,2)
            elif label=='reapply':call(dst,work/'再変換',7,2)
            else:
                r=deepcopy(originals[1])
                if label=='mixed':
                    for k,v in zip(VERSION_KEYS,R24):r['properties'][k]['const']=v
                raw=encode(r,0)
                if label=='cut':raw=raw[:-7]
                elif label=='duplicate':raw=b'{"title":"duplicate",'+raw[1:]
                (src/FILES[1]).write_bytes(raw)
                call(src,work/label,7,2)
            stats['blocked_'+label]+=1
        print(uri,kind,'OK',flush=True)
print('TOTAL',dict(stats))
