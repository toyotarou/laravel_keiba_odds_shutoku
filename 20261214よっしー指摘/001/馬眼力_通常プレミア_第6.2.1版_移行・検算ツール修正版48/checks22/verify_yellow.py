"""将来の修正後も再実行可能。python3 -B verify_yellow.py 展開先"""
from pathlib import Path
import sys, itertools, json
from collections import Counter
from fractions import Fraction as F
from decimal import Decimal
import mpmath as mp
if not __debug__: raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve()))
import yellow_621 as y
mp.mp.dps=170
m='3.20 4.60 6.30 8.40 10.90 14.30 16.30 20.20 24.90 29.30 38.00 55.10 71.40 81.00 118.75 146.05 153.55 197.20'.split()
p=[(31,52),(21,52),(19,52),(15,52)]+[(11,51)]*2+[(5,26)]*4+[(5,52)]+[(11,156)]*3+[(1,23)]*4
def calc(pos,o):
    a,b=p[pos]
    return 100/(1+mp.mpf(b-a)/a*mp.power(mp.mpf(str(o))/mp.mpf(m[pos]),mp.mpf('1.102903301455')))
def rank(vals):
    return {h:1+sum((v>=w)+(v>w) for v in vals.values()) for h,w in vals.items()}
def check(odds):
    ids=list(odds)
    bnds={'A':ids[:6],'B':ids[6:12],'D':ids[12:16],'REF':ids[16:]}
    vals={h:calc(pos,odds[h]) for pos,h in enumerate(ids)}
    rx=rank(vals)
    ctx=y.project(odds)
    assert ctx['global_ranks']==rx
    assert ctx['top']==sorted(ids,key=lambda h:rx[h])[:6]
    counts['races']+=1
    for b,hs in bnds.items():
        for h in hs:
            assert abs(mp.mpf(str(ctx['groups'][b][h].c))-vals[h])<mp.mpf('1e-149')
            counts['horses']+=1
        if b=='REF':continue
        n=len(hs); sub=rank({h:vals[h] for h in hs})
        assert sub==ctx['ranks'][b]
        for z in range(1<<n):
            miss=[h for k,h in enumerate(hs) if z>>k&1]
            data=y.project(odds,miss)
            assert data['count']==len(ids)-len(miss)
            assert data['ranks'][b]==(dict.fromkeys(hs) if miss else sub)
            assert all(data['ranks'][t]==ctx['ranks'][t] for t in 'ABD' if t!=b)
            assert (data['top'] is None)==bool(miss)
            counts['band_missing_patterns']+=1
        # 末席・次点、欠測、Tier、部分採点、枠、停止状態を複合
        if not n:continue
        for order,missing in itertools.product([hs,hs[::-1]], [[],[hs[-1]]]):
            pool=y.project(odds,missing)['groups'][b]
            for q,tier,partial in itertools.product([None,*range(n+1)],[True,False],[-1,*range(n)]):
                scores=[(69-i if i!=partial else None) for i in range(n)]
                pick=order.copy()
                if q is None:reason='SELECTION_DISABLED'
                elif q==0 or q>=n:reason='NO_BOUNDARY'
                elif not tier:reason='TIER_MISMATCH'
                elif partial>=0:reason='EVIDENCE_BASIS'
                elif missing:reason='YELLOW_UNAVAILABLE'
                else:
                    def w(i): return F(90*scores[i],86)+10*(n-F(sub[order[i]],2))/(n-1)
                    if w(q)>w(q-1):
                        reason='SWAP'; pick[q-1],pick[q]=pick[q],pick[q-1]
                    else: reason='KEEP'
                review,actual,points=y.compare(pool,order,scores,q,tier_ok=tier,enabled=q is not None)
                assert review['decision']==reason and actual==pick and bool(points)==(reason in ('KEEP','SWAP'))
                counts['comparisons']+=1
                count_decision[reason]+=1
counts=Counter()
count_decision=Counter()
for r,odds in y.parse_cases((Path(sys.argv[1])/'odds_15.json').read_text()).items(): check(odds)
for n in range(1,19):
    data={i:Decimal('11.8') for i in range(19-n,19)}
    check(data)
print(counts)
print(count_decision)
