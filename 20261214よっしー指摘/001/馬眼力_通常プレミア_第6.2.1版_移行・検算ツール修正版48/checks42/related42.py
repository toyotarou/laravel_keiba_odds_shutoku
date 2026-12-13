"""python3 -B related42.py 展開先"""
from pathlib import Path
from itertools import product
from collections import Counter
import sys
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root/'checks35'))
from schema_extra import template, R24, V62, DIALECT_CASES
from patch_ref import patch

def cases(d):
    for m in ('win_odds','place_min','place_max'):
        for size in (2,3):
            yield 'metric '+m,'market',{'facts':{'maxItems':size},'market_claim':{'properties':{'metric':{'const':m}}}},{},size==3
    for size in (7,8):
        for f in ('market','ability'):
            yield 'count',f,{}, {'minProperties':size,'maxProperties':size},size==(8 if f=='market' else 7)
    for f in ('market','ability'):
        yield 'claim forbidden',f,{'market_claim':False},{},f!='market'
        yield 'claim required',f,{}, {'required':['market_claim']},f=='market'
    for kind in ('ACCELERATION','OTHER'):
        yield 'other','market',{'market_claim':{'properties':{'kind':{'const':kind}}},'source_refs':{'maxItems':1}}, {},kind=='OTHER'
        yield 'obs','market',{'market_claim':{'properties':{'kind':{'const':kind}}},'observation':{'const':'支持加速（12→9→6分）'}}, {},kind!='OTHER'
    for fact_type in ('integer','boolean','null','array'):
        yield 'value '+fact_type,'ability',{'facts':{'items':{'properties':{'value':{'type':fact_type}}}}}, {},fact_type in ('integer','boolean')
    for key in ('interpretation','evidence_id','dependency_group','observation'):
        for dtype in ('null',['string','null']):
            yield 'text '+key,'ability',{key:{'type':dtype}}, {},dtype!='null'
    for status in ('market','ability',None):
        yield 'facts forbidden',status,{'facts':{'items':False}},{},status is None
    for f in ('gap','ability'):
        k='prefixItems' if '2020' in d[0] else 'items'
        yield 'facts second item',f,{'facts':{k:[True,False]}},{},f!='gap'

stats=Counter()
for d,v in product(DIALECT_CASES,(R24,V62)):
    for name,f,fields,limits,ok in cases(d):
        rec=v==V62
        doc=template(d,v,rec)
        row=doc['properties']['horses']['items']['properties']
        if f is not None:
            row['family_review']={'properties':{f:{'properties':{'status':{'const':'SUPPORTED'}}}}}
        row['evidence']['items']={'properties':fields,**limits}
        try:
            patch(doc,recovery=rec,strict=True)
            actual=True
        except ValueError as exc:
            if 'evidence' not in str(exc):raise
            actual=False
        stats['許可' if ok else '停止']+=1
        if actual!=ok:
            print(d[0],rec,name,f,fields,limits,ok,actual)
            stats['不一致']+=1
print(dict(stats))
raise SystemExit(int(bool(stats['不一致'])))
