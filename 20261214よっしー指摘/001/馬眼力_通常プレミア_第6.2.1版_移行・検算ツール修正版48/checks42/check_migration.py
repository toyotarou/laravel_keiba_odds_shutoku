"""python3 -B check_migration.py 展開先 [php]   元のファイルは変更しない。"""
from pathlib import Path
from tempfile import TemporaryDirectory
from copy import deepcopy
from itertools import product
from collections import Counter
import json, os, sys, subprocess
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root/'checks35'))
from schema_extra import template, R24, V62, FILES, DIALECT_CASES

def pair(d,version,case,ok):
    normal,recovery=[template(d,version,is_rec) for is_rec in (False,True)]
    row=(normal if version==R24 else recovery)['properties']['horses']['items']['properties']
    row['tier']['const']='B'
    rule={}
    row['evidence']['items']={'properties':rule}
    if case=='facts':
        rule['facts']={'items':{'type':'object' if ok else 'string'}}
    elif case=='market':
        row['family_review']={'properties':{'market':{'properties':{'status':{'const':'SUPPORTED'}}}}}
        row['evidence']['items']['maxProperties']=8 if ok else 7
    elif case=='acceleration':
        row['family_review']={'properties':{'market':{'properties':{'status':{'const':'SUPPORTED'}}}}}
        rule['market_claim']={'properties':{'kind':{'const':'ACCELERATION'}}}
        rule['source_refs']={'maxItems':3 if ok else 2}
    elif case=='interpretation':
        rule['interpretation']={'type':'string' if ok else 'null'}
    else:
        raise ValueError(case)
    return normal,recovery

def changed(row,case):
    if case not in ('market','acceleration'): return
    row['family_review']['ability'].update(status='NO_SUPPORT',evidence_ids=[])
    refs=['x','y','z'] if case=='acceleration' else ['x','y']
    row['family_review']['market'].update(status='SUPPORTED',evidence_ids=['e1'],source_refs=refs)
    row['evidence'][0].update(family='market',source_refs=refs,dependency_group='market',facts=[{'source_ref':x,'value':v} for x,v in zip(refs,[6,5,4])],
        observation='支持加速（12→9→6分）' if case=='acceleration' else '市場比較（支持加速を根拠にしない）',
        market_claim={'kind':'ACCELERATION','metric':'win_odds'} if case=='acceleration' else {'kind':'OTHER','metric':None})

def run(d,version,case,ok):
    with TemporaryDirectory() as td:
        src,dst=Path(td)/'src',Path(td)/'dst'
        src.mkdir()
        for filename,schema in zip(FILES,pair(d,version,case,ok)):
            d[1].check_schema(schema)
            (src/filename).write_text(json.dumps(schema),encoding='utf-8')
        cp=subprocess.run([sys.executable,'-B',str(root/'schema'/'patch_ref.py'),'--strict',str(src),str(dst)],capture_output=True,text=True)
        files=[f for f in FILES if (dst/f).is_file()]
        passed=(cp.returncode==0 and len(files)==2) if ok else (cp.returncode==2 and not dst.exists())
        tests=[]
        if files and '2020-12' in d[0]:
            validators=[d[1](json.loads((dst/f).read_text(encoding='utf-8'))) for f in FILES]
            for normal,recovery in deepcopy(samples):
                for v,reply in zip(validators,(normal,recovery)):
                    for row in reply['horses']: changed(row,case)
                    error=next(v.iter_errors(reply),None)
                    tests.append('valid' if error is None else error.json_path+' '+str(error.validator))
            if ok and set(tests)!={'valid'}:passed=False
        print('24' if version==R24 else '6.2', d[0],case,'control' if ok else 'invalid',cp.returncode,len(files),'OK' if passed else 'MISMATCH',cp.stderr.strip(),*tests,sep='\t',flush=True)
        return passed

if __name__=='__main__':
    raw=subprocess.check_output([sys.argv[2] if len(sys.argv)>2 else 'php',str(root/'checks38/regression.php'),str(root)],env=dict(os.environ,SAMPLE37_JSON='1'))
    samples=[(a,r) for tag,f,a,r in map(json.loads,raw.splitlines()) if tag=='complete']
    assert len(samples)==2
    outcomes=[run(*args) for args in product(reversed(DIALECT_CASES),(R24,V62),('facts','market','acceleration','interpretation'),(False,True))]
    print('Cases',len(outcomes),'mismatches',outcomes.count(False))
    raise SystemExit(int(not all(outcomes)))
