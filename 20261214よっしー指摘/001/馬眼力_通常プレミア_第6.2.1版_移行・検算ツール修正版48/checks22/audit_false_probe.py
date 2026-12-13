"""python3 -B audit_false_probe.py 展開先
監査ONを判定する場合と監査OFFを判定する場合の同じ監査条件を比較。
"""
from pathlib import Path
from collections import Counter
from itertools import product
from tempfile import TemporaryDirectory
import json,sys
sys.path.insert(0,str(Path(sys.argv[1]).resolve()/'schema'))
from patch_ref import FILES,IDS,V62,R24,VERSION_KEYS,write_pair
from test_migration11 import source,answer
from test_ref import DIALECT_CASES
if not __debug__: raise SystemExit("最適化なしで実行してください")
def old_schema(d,rec,style,mandatory,ids):
    doc=source(d,rec,'base')
    for name,id_ in zip(VERSION_KEYS, ids):doc['properties'][name]['const']=id_
    row=doc['properties']['horses']['items']
    row['properties']['audit']={'type':'boolean'}
    if mandatory:row['required'].append('audit')
    eligible={'properties':{'eligibility':{'const':'ELIGIBLE'}}}
    ordinary={'if':eligible,'then':{'properties':{IDS:{'minItems':1}}}}
    extra={'if':eligible,'then':{'properties':{IDS:{'minItems':2}}}}
    on={'required':['audit'],'properties':{'audit':{'const':True}}}
    off={'properties':{'audit':{'const':False}}}
    if style=='on':
        rule={'if':on, 'then':extra,'else':ordinary}
    elif style=='off':
        rule={'if':off,'then':ordinary,'else':extra}
    elif style=='not_on':
        rule={'if':{'not':on},'then':ordinary,'else':extra}
    row['allOf'].append(rule)
    return doc
def sample(rec,n,role,state,flag,ids=None):
    a=answer(rec,n,role,state)
    if ids is not None:
        a.update(zip(VERSION_KEYS,ids))
        if not rec: a.pop('validation_issues')
    for h in a['horses']:
        if flag is not None:h['audit']=flag
        if flag and h['eligibility']=='ELIGIBLE' and h['band']!='REF':
            if len(h['evidence'])==1:h['evidence'].append({'evidence_id':'f'})
            h[IDS]=['e','f']
    return a
failures=0
for style in ('on','off','not_on'):
    stats=Counter()
    for d,mandatory,ids in product(DIALECT_CASES,(False,True),(V62,R24)):
        uri,engine,defs=d
        with TemporaryDirectory() as tmp:
            src=Path(tmp)
            target=src/'new'
            for rec,name in enumerate(FILES):
                old=old_schema(d,rec,style,mandatory,ids)
                engine.check_schema(old)
                for role,state,flag in product(('1st','2nd'),('full',) if rec else ('full','stop'),(False,True) if mandatory else (None,False,True)):
                    engine(old).validate(sample(rec,16,role,state,flag,ids))
                    stats['old_pass']+=1
                (src/name).write_text(json.dumps(old))
            write_pair(src,target,require_full=True)
            stats['pairs_written']+=1
            for rec,name in enumerate(FILES):
                new=json.loads((target/name).read_bytes())
                engine.check_schema(new)
                for role,state,flag,n in product(('1st','2nd'),('full',) if rec else ('full','stop'),(False,True) if mandatory else (None,False,True),(16,17,18)):
                    a=sample(rec,n,role,state,flag)
                    e=next(engine(new).iter_errors(a),None)
                    ok=(e is None)==(n==16 or flag is not True)
                    key='ok' if ok else 'FAIL'
                    if not ok:
                        key+=f'_{("mandatory" if mandatory else "optional")}_{flag}_{("recovery" if rec else state)}'
                        if not stats[key]:print(style, key, uri, e and (e.json_path,e.validator,e.validator_value,list(e.absolute_schema_path)))
                    stats[key]+=1
    print(style, dict(stats))
    failures+=sum(v for k,v in stats.items() if k.startswith('FAIL'))
print('監査分岐の不一致', failures)
sys.exit(int(bool(failures)))
