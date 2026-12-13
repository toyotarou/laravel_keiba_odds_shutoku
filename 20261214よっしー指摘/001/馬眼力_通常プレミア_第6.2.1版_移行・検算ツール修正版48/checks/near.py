"""独立照合。python3 -B near.py <展開先> で実行。mpmath 1.3 以上。"""
import sys, json, random
from mpmath import mp
from fractions import Fraction
from itertools import combinations
from collections import Counter
from pathlib import Path
if not __debug__: raise SystemExit('-O は外してください')
sys.path.insert(0,str(Path(sys.argv[1]).resolve()))
import yellow_621 as y
import quota_checks as q
mp.dps=300
rng=random.Random(621013)
M='3.20 4.60 6.30 8.40 10.90 14.30 16.30 20.20 24.90 29.30 38.00 55.10 71.40 81.00 118.75 146.05 153.55 197.20'.split()
P=['31/52','21/52','19/52','15/52']+['11/51']*2+['5/26']*4+['5/52']+['11/156']*3+['1/23']*4
B=mp.mpf('1.102903301455')
W=[mp.mpf(m)*(mp.mpf(r)/(1-mp.mpf(r)))**(1/B) for m,r in zip(M,P)]
CT=Counter()
for i,j in combinations(range(18),2):
    if W[j]<=W[i]: continue
    # 128桁の十進単勝で順位が逆転する境界を両側から検査する。
    price=mp.mpf('2.31')*W[j]/W[i]
    d=127-int(mp.floor(mp.log10(price)))
    k=int(mp.floor(price*10**d))
    for off in [-1,1]:
        h=str(k+off)
        v=h[:-d]+'.'+h[-d:]
        a,b=y.score(i+1,'2.31'),y.score(j+1,v)
        assert y.compare_values(a,b)==off and y.compare_values(b,a)==-off
        for t,odds,x in [(i,'2.31',a),(j,v,b)]:
            c=100/(1+(mp.mpf(odds)/W[t])**B)
            assert abs(mp.mpf(str(x.c))/c-1)<mp.mpf('1e-155')
        CT['near_same' if P[i]==P[j] else 'near_different']+=1
for n in range(1,19):
    for scale in [1,10**123]:
        ids=rng.sample(range(1,19),n)
        prices={h:str(int(Fraction(m)*100)*scale) for h,m in zip(ids,M)}
        data=dict(race_id='R',win6_by_horse=dict(reversed(tuple(prices.items()))),rank_order=ids)
        frozen=y.parse_cases(json.dumps([data]))['R']
        assert list(frozen)==ids
        orig=y.project(frozen)
        for i,h in enumerate(ids):
            ties=[j+1 for j in range(n) if P[i]==P[j]]
            assert orig['global_ranks'][h]==min(ties)+max(ties)
        assert orig['top']==ids[:6] and not orig['boundary_tie']
        CT['tied_races']+=1
        for miss in [[]]+[[h,h] for h in ids]+[ids]:
            res=y.project(frozen,missing=iter(miss))
            if miss:
                assert res['top'] is None and res['count']==n-len(set(miss))
            for key,subset in zip('ABD',(ids[:6],ids[6:12],ids[12:16])):
                pool=res['groups'][key]
                lost=bool(set(miss)&set(subset))
                assert res['valid_counts'][key]==(0 if lost else len(subset))
                if len(subset)<2:continue
                # 一部の適格馬のみで比較しても母数・順位は元の帯のまま。
                prior=rng.sample(subset,rng.randint(2,len(subset)))
                for boundary in range(1,len(prior)):
                    for gap in [0,1,3,5,9,10]:
                        marks=[86]*boundary+[86-gap]*(len(prior)-boundary)
                        result,selected,pts=y.compare(pool,prior,marks,boundary)
                        expected=prior[:]
                        if lost:
                            want='YELLOW_UNAVAILABLE'
                        else:
                            def points(i):
                                h=prior[i]
                                ties=[t+1 for t,k in enumerate(subset) if P[ids.index(h)]==P[ids.index(k)]]
                                r=Fraction(sum(ties),len(ties))
                                return Fraction(90*marks[i],86)+10*(len(pool)-r)/(len(pool)-1)
                            want='SWAP' if points(boundary)>points(boundary-1) else 'KEEP'
                            if want=='SWAP':expected[boundary-1:boundary+1]=expected[boundary-1:boundary+1][::-1]
                        assert result['decision']==want and selected==expected
                        CT[want]+=1
        for _ in range(40):
            gone=set(rng.sample(ids,rng.randint(0,n)))
            rem=[i+1 for i,h in enumerate(ids) if h in gone]
            roles=[{b:rng.sample(g,len(g)) for b,g in zip('ABD',(ids[:6],ids[6:12],ids[12:16]))} for _ in range(2)]
            for mode in range(3):
                target,quot,short=q.allocate(q.BASE,n,mode,iter(rem*2))
                got,deficit=q.merge_example(ids,roles,quot,iter(list(gone)*2),mode=mode)
                want=[]
                for b,c in zip('ABD',quot):
                    tied=sorted(set(roles[0][b])-gone,key=lambda h:(min(x[b].index(h) for x in roles),h))
                    want.extend(tied[:c])
                assert list(got)==want and not any(deficit) and len(want)==target-short
                assert not set(got)&(gone|set(ids[16:]))
                CT['merged']+=1
for n in range(8,19):
    ids=[18,17,16,15,1,2]+list(range(14,2,-1))
    ids=ids[:n]
    prices=dict(zip(ids,M[:n]))
    prices[1]=prices[2]='15'
    data=dict(race_id='R',win6_by_horse=dict(reversed(tuple(prices.items()))),rank_order=ids)
    out=y.project(y.parse_cases(json.dumps([data]))['R'])
    assert out['top']==[18,17,16,15,2,14] and out['boundary_tie']
    ties=min(n,10)-6
    assert all(out['global_ranks'][h]==11+ties for h in ids[6:10])
    CT['six_boundary_ties']+=1
    wrong=ids[:]
    wrong[4],wrong[5]=wrong[5],wrong[4]
    for a in (dict(data,rank_order=wrong),dict(data,rank_order=ids[:-1]+[True])):
        try:y.parse_cases(json.dumps([a]))
        except ValueError:CT['invalid_order_rejected']+=1
        else:raise AssertionError(a)
print(dict(CT))
