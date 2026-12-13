"""python3 -B normal41.py 修正版41の展開先
第6.2.1版仕様 1.2・2.2・2.3・4・5 に沿った別計算。
同一Tier・両役の根拠数同一・一致加点0。単勝は0.1倍単位、馬番・人気順は独立。
"""
from decimal import Decimal as D,localcontext
from fractions import Fraction as F
from pathlib import Path
from random import Random
from collections import Counter
import sys
if not __debug__: raise SystemExit('最適化を外して実行してください')
sys.path.insert(0, str(Path(sys.argv[1]).resolve()))
import yellow_621 as y
import quota_checks as q
r=Random(4162107)
medians=list(map(D,'3.20 4.60 6.30 8.40 10.90 14.30 16.30 20.20 24.90 29.30 38.00 55.10 71.40 81.00 118.75 146.05 153.55 197.20'.split()))
rates=list(map(F,'31/52 21/52 19/52 15/52 11/51 11/51 5/26 5/26 5/26 5/26 5/52 11/156 11/156 11/156 1/23 1/23 1/23 1/23'.split()))
def values(all_h,odds,missing):
    vals={}
    for h,m,p in zip(all_h,medians,rates):
        if h in missing: continue
        with localcontext() as ctx:
            ctx.prec=68
            k=(m/odds[h])**D('1.102903301455')
            prob=D(p.numerator)/D(p.denominator)
            vals[h]=100*prob*k/(1-prob+prob*k)
    return vals
def ranking(horses,vals):
    if any(h not in vals for h in horses): return dict.fromkeys(horses)
    return {h:1+sum((vals[z]>vals[h])+(vals[z]>=vals[h]) for z in horses) for h in horses}
def alloc(groups,mode,gone):
    live=[sum(h not in gone for h in g) for g in groups]
    n=sum(live)
    target=n if n<4 else 4 if n<=8 else 5 if n<=13 else 6 if n<=15 else 7
    table={4:['310','220','211'],5:['410','320','221'],6:['420','321','321'],7:['520','331','331']}
    quota=list(map(int,table[target][mode])) if n>=4 else [n,0,0]
    for i,others in [(2,[1,0]),(1,[2,0]),(0,[1,2])]:
        while quota[i]>live[i]:
            quota[i]-=1
            for j in others:
                if quota[j]<live[j]:
                    quota[j]+=1
                    break
    return target,tuple(quota),target-sum(quota)
def decide(group,order,marks,seats,ranks):
    if not seats or len(order)<=seats:return 'NO_BOUNDARY',order
    if None in ranks.values():return 'YELLOW_UNAVAILABLE',order
    def points(j):
        return F(90*marks[j],86)+10*F(len(group)-F(ranks[order[j]],2),len(group)-1)
    if points(seats)>points(seats-1):
        after=order.copy()
        after[seats-1],after[seats]=after[seats],after[seats-1]
        return 'SWAP',after
    return 'KEEP',order
def merge(roles,gone,quota):
    left=[]
    picks=[]
    for b,j in zip('ABD',quota):
        ranks={}
        for role in roles:
            for i,h in enumerate(role[b]):
                if h not in gone:ranks[h]=min(i,ranks.get(h,99))
        queue=sorted(ranks,key=lambda h:(ranks[h],h))
        picks.append(queue[:j])
        left.append(queue[j:])
    shortage=[]
    for b,donors in [(2,[1]),(1,[2]),(0,[1,2])]:
        s=max(0,quota[b]-len(picks[b]))
        for donor in donors:
            while s and left[donor]:
                picks[donor].append(left[donor].pop(0))
                s-=1
        shortage.insert(0,s)
    return tuple(sum(picks,[])),tuple(shortage)
counts=Counter()
for n in range(19):
    for trial in range(12):
        ids=r.sample(range(1,19),n)
        odds={h:D(r.randrange(10,90 if trial%2 else 1501))/10 for h in ids}
        hs=sorted(ids,key=lambda h:(odds[h],h))
        groups=[hs[:6],hs[6:12],hs[12:16],hs[16:]]
        prices={h:odds[h] for h in hs}
        missing=r.sample(hs, r.randrange(n+1)) if trial%4==0 else []
        vals=values(hs,odds,missing)
        ans=y.project(prices,missing)
        assert ans['global_ranks']==ranking(hs,vals)
        assert ans['count']==len(vals)
        top=sorted(hs,key=lambda h:-vals[h])[:6] if hs and not missing else None
        assert top==ans['top']
        for b,group in zip('ABD',groups):assert ans['ranks'][b]==ranking(group,vals)
        counts['合成入力']+=1
        for mode in range(3):
            target,initial,_=alloc(groups,mode,[])
            second=(initial[0]-max(target-5,0),*initial[1:])
            assert q.second(initial,5)==second
            roles=[]
            for quota in (initial,second):
                role={}
                for b,g,s in zip('ABD',groups,quota):
                    order=r.sample(g,r.randrange(len(g)+1) if trial%3==0 else len(g))
                    marks=sorted([r.randrange(58,73) for _ in order],reverse=True)
                    decision,expected=decide(g,order,marks,s,ranking(g,vals))
                    review,actual,_=y.compare(ans['groups'][b],order,marks,s)
                    assert (review['decision'],actual)==(decision,expected)
                    role[b]=expected
                    counts[decision]+=1
                roles.append(role)
            for gone in ([],r.sample(hs,r.randrange(n+1)),hs):
                removed=[hs.index(h)+1 for h in gone]
                exp=alloc(groups,mode,gone)
                assert q.allocate(q.BASE,n,mode,removed*2)==exp
                counts['配分']+=1
                for adopted in (roles,roles[:1],roles[1:]):
                    assert q.merge_example(hs,adopted,exp[1],gone*2,mode=mode)==merge(adopted,gone,exp[1])
                    counts['統合']+=1
print(dict(counts),'不一致0')
