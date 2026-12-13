"""Independent checks for stored and synthetic races. Python 3.10+, mpmath 1.3."""
from fractions import Fraction as F
from collections import Counter
from pathlib import Path
import sys, random, json
from mpmath import mp
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root))
from yellow_621 import compare, project, parse_cases
if not __debug__: raise SystemExit('Run without -O')
mp.dps=100
# Independent constants, transcribed from section 2.2, indexed by popularity (not horse number).
M='3.20 4.60 6.30 8.40 10.90 14.30 16.30 20.20 24.90 29.30 38.00 55.10 71.40 81.00 118.75 146.05 153.55 197.20'.split()
P=[(31,52),(21,52),(19,52),(15,52)]+[(11,51)]*2+[(5,26)]*4+[(5,52)]+[(11,156)]*3+[(1,23)]*4
def score(i,o):
    a,b=P[i]
    return 100/(1+mp.mpf(b-a)/a*mp.power(mp.mpf(o)/mp.mpf(M[i]),mp.mpf('1.102903301455')))
def ranks(group,values):
    return {h:1+sum(2*(values[j]>values[h])+(values[j]==values[h]) for j in group) for h in group}
def test(rows):
    total = Counter()
    for obj in rows:
        raw=json.dumps([obj])
        odds=obj['win6_by_horse']
        order=sorted(map(int,odds),key=lambda h:(F(odds[str(h)]),h))
        assert order==obj['rank_order']
        calc=project(parse_cases(raw)[obj['race_id']])
        values={h:score(i,odds[str(h)]) for i,h in enumerate(order)}
        assert calc['count']==len(order)
        for h in order:
            band=next(g for g in calc['groups'].values() if h in g)
            assert abs(mp.mpf(str(band[h].c))-values[h])<mp.mpf('1e-88')
        assert calc['global_ranks']==ranks(order,values)
        assert calc['top']==sorted(order,key=lambda h:-values[h])[:6]
        total.update(races=1,horses=len(order))
        for key,group in zip(('A','B','D','REF'),(order[:6],order[6:12],order[12:16],order[16:])):
            pool=calc['groups'][key]
            assert list(pool)==group
            if key=='REF':
                total['ref']+=len(pool)
                continue
            pos=ranks(group,values)
            assert calc['ranks'][key]==pos
            # Synthetic same-tier scores and reversed popularity as baseline order.
            n=len(group)
            prior=list(reversed(group))
            for q in range(1,n):
                for gap in (0,1,4,9,10):
                    scores=[70]*q+[70-gap]*(n-q)
                    def pts(i):
                        return F(90*scores[i],86) + 10*(n-F(pos[prior[i]],2))/(n-1)
                    rev,seq,_=compare(pool,prior,scores,q)
                    move=pts(q)>pts(q-1)
                    want=prior.copy()
                    if move:want[q-1:q+1]=[prior[q],prior[q-1]]
                    assert seq==want and rev['decision']==('SWAP' if move else 'KEEP')
                    total[rev['decision']]+=1
                miss=project(parse_cases(raw)[obj['race_id']],missing=[group[-1]])
                assert miss['top'] is None and miss['count']==len(order)-1
                assert compare(miss['groups'][key],prior,[60]*n,q)[0]['decision']=='YELLOW_UNAVAILABLE'
                assert all(calc['ranks'][b]==miss['ranks'][b] for b in ('A','B','D') if b!=key)
                total['missing']+=1
    print(dict(total))
stored=json.loads((root/'odds_15.json').read_text(encoding='utf-8'))
test(stored)
rng=random.Random(62111)
synthetic=[]
for n in range(1,19):
    for repeat in range(10):
        price={str(h):str(rng.randint(10,3000)/10) for h in rng.sample(range(1,19),n)}
        if n>=2 and repeat%2==0:
            p=list(price)
            price[p[-1]]=price[p[0]]
        synthetic.append(dict(race_id=f'synthetic-{n}-{repeat}',win6_by_horse=price,
                              rank_order=sorted(map(int,price),key=lambda h:(F(price[str(h)]),h))))
test(synthetic)
print('PASS')
