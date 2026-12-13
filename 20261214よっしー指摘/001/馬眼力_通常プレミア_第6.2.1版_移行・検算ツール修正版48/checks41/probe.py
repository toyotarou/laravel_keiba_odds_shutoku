"""Usage: python3 -B probe.py <extracted_directory>"""
import pathlib, json, sys, subprocess, tempfile, itertools
from pathlib import Path
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root/'checks35'))
from schema_extra import template, R24, V62, FILES,DIALECT_CASES

def pair(d,version,case,ok):
    a,b=(template(d,version,rec) for rec in (False,True))
    row=(a if version == R24 else b)['properties']['horses']['items']['properties']
    if case=='policy':
        # Minimum one key requested by normal. Two keys required together by recovery.
        kw='dependencies' if 'draft-07' in d[0] else 'dependentRequired'
        left={'type':'object','properties':{'id':{'const':1},'version':{'const':1}},
              'additionalProperties':False,'minProperties':1,'maxProperties':(2 if ok else 1)}
        right={'type':'object',kw:{'id':['version'],'version':['id']}}
        a['properties']['mode_policy_id']=left
        b['properties']['mode_policy_id']=right
        b['required'].append('mode_policy_id')
        vals=[{k:1 for k,on in zip(('id','version'),bits) if on} for bits in itertools.product((False,True),repeat=2)]
        assert any(d[1](left).is_valid(value) and d[1](right).is_valid(value) for value in vals)==ok
    elif case=='type':
        row['tier']['const']='B'
        row['evidence']['items']={'type':'object' if ok else 'string'}
    elif case=='gap':
        row['family_review']={'properties':{'gap':{'properties':{'status':{'const':'SUPPORTED'}}}}}
        row['evidence']['items']={'properties':{'source_refs':{'maxItems':2 if ok else 1}}}
    elif case=='citations':
        row['scores']['properties']['H2']={'const':0}
        row['score_evidence']['properties']['H2']={'properties':{'source_refs':{'minItems':2, 'uniqueItems':True,'items':{'enum':['a','b'] if ok else ['a']}}}}
    else:
        raise ValueError(case)
    return a,b

def run(d, version, case, ok):
    with tempfile.TemporaryDirectory() as td:
        src,dst=Path(td)/'src',Path(td)/'dst'
        src.mkdir()
        schemas=pair(d,version,case,ok)
        for s,filename in zip(schemas,FILES):
            d[1].check_schema(s)
            (src/filename).write_text(json.dumps(s),encoding='utf-8')
        result=subprocess.run([sys.executable,'-B',str(root/'schema'/'patch_ref.py'),'--strict',str(src),str(dst)],capture_output=True,text=True)
        files=[f for f in FILES if (dst/f).is_file()]
        passed=(result.returncode==0 and len(files)==2) if ok else (result.returncode==2 and not dst.exists())
        print('24' if version==R24 else '6.2', d[0],case, 'control' if ok else 'invalid', result.returncode,len(files),'OK' if passed else 'MISMATCH', result.stderr.strip(),sep='\t',flush=True)
        return passed
if __name__=='__main__':
    outcomes=[run(*a) for a in itertools.product(DIALECT_CASES,(R24,V62),('policy','type','gap','citations'),(False,True))]
    print('Cases',len(outcomes),'mismatches',outcomes.count(False))
    raise SystemExit(int(not all(outcomes)))
