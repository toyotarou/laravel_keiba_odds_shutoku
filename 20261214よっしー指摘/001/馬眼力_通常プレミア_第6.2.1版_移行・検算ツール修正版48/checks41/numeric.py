"""python3 -B numeric.py 展開先  （mpmath 1.3.0）"""
from collections import Counter
from decimal import Decimal
from fractions import Fraction
import json
from pathlib import Path
import random
import sys
from mpmath import mp
if not __debug__: raise SystemExit('最適化を外してください')
root = Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root))
import yellow_621 as y

mp.dps=220
M=[Fraction(x) for x in '3.20 4.60 6.30 8.40 10.90 14.30 16.30 20.20 24.90 29.30 38.00 55.10 71.40 81.00 118.75 146.05 153.55 197.20'.split()]
P=[Fraction(x) for x in '31/52 21/52 19/52 15/52 11/51 11/51 5/26 5/26 5/26 5/26 5/52 11/156 11/156 11/156 1/23 1/23 1/23 1/23'.split()]
def ref(pos,price):
    p=P[pos]
    rat=Fraction(price)/M[pos]
    q=mp.mpf(rat.numerator)/rat.denominator
    return 100/(1+(mp.mpf(p.denominator-p.numerator)/p.numerator)*mp.exp(mp.log(q)*mp.mpf('1.102903301455')))
def ranks(group, scores):
    return {h:1+sum(int(scores[j]>scores[h])+int(scores[j]>=scores[h]) for j in group) for h in group}
def check(data):
    odds={h:data[h] for h in sorted(data,key=lambda h:(data[h],h))}
    horses=list(odds)
    counts['レース']+=1
    counts['頭数']+=len(odds)
    scores={h:ref(pos,v) for pos,(h,v) in enumerate(odds.items())}
    a=y.project(odds)
    assert a['global_ranks']==ranks(odds,scores)
    assert a['top']==(sorted(horses,key=scores.get,reverse=True)[:6] if horses else None)
    assert a['count']==len(odds)
    for b,ids in [('A',horses[:6]),('B',horses[6:12]),('D',horses[12:16]),('REF',horses[16:])]:
        pool=a['groups'][b]
        assert list(pool)==ids
        for h in ids:
            assert abs(mp.mpf(str(pool[h].c))/scores[h]-1)<mp.mpf('1e-150')
        if b=='REF': continue
        rank=ranks(ids,scores)
        assert a['ranks'][b]==rank and a['valid_counts'][b]==len(ids)
        for order in [ids, ids[::-1]]:
            marks=[82-i*2 for i in range(len(ids))]
            for q in range(1,len(ids)):
                i,j=order[q-1:q+1]
                def points(h):
                    return Fraction(90*marks[order.index(h)],86)+Fraction(10*(len(ids)-Fraction(rank[h],2)),len(ids)-1)
                swap=points(j)>points(i)
                decision,actual,_=y.compare(pool,order,marks,q)
                expected=order.copy()
                if swap: expected[q-1:q+1]=[j,i]
                assert actual==expected and decision['decision']==('SWAP' if swap else 'KEEP')
                counts['末席比較']+=1
        if len(ids)>1:
            for h in ids:
                partial=y.project(odds,[h,h])
                assert partial['top'] is None and partial['count']==len(odds)-1
                assert partial['ranks'][b]==dict.fromkeys(ids)
                assert y.compare(partial['groups'][b],ids,[70]*len(ids),1)[0]['decision']=='YELLOW_UNAVAILABLE'
                for other in set('ABD')-{b}: assert partial['ranks'][other]==a['ranks'][other]
                counts['欠測']+=1
counts=Counter()
for item in json.loads((root/'odds_15.json').read_text(),parse_float=Decimal):
    check({int(h):Decimal(v) for h,v in item['win6_by_horse'].items()})
print('保存単勝',dict(counts),'不一致0')
counts.clear()
r=random.Random(20261214)
for n in range(19):
    for k in range(8):
        ids=r.sample(range(1,19),n)
        check({h: Decimal(r.randint(10,800))/10 if k>0 else Decimal('1') for h in ids})
check({i+1:Decimal(str(x.numerator*400//x.denominator)) for i,x in enumerate(M)})
check({i+1:Decimal('9'*127+str(i//2)) for i in range(18)})
check({i+1:Decimal('1.'+'0'*126+str(i//2)) for i in range(18)})
print('合成データ',dict(counts),'不一致0')
