"""保存15レースの両役を合成。取消後の候補決定を、各枠を1つずつ埋める別実装と照合。"""
import sys
import itertools
import random
from collections import Counter
from pathlib import Path
from fractions import Fraction
from decimal import Decimal as D, localcontext

if not __debug__:
    raise SystemExit("Python -O は使わずに実行してください")
sys.dont_write_bytecode=True
root = Path(sys.argv[1]).resolve()
sys.path[:0]=[str(root)]
import yellow_621 as y
import quota_checks as q
data=y.parse_cases((root/'odds_15.json').read_text(encoding='utf-8'))
rng=random.Random(62106)
b='ABD'
# 仕様書1.2から各モードの目標順に直接転記
splits=[['310','410','420','520'],['220','320','321','331'],['211','221','321','331']]
def assigned(m,groups,left):
    n=len(left)
    k=n if n<4 else 4+int(n>=9)+int(n>=14)+int(n>=16)
    nums=[n,0,0] if n<4 else list(map(int,splits[m][k-4]))
    want=dict(zip(b,nums))
    have={x:len(set(groups[x]) & left) for x in b}
    for dest,swap in zip('DBA',['BA','DA','BD']):
        while want[dest]>have[dest]:
            want[dest]-=1
            for x in swap:
                if have[x]>want[x]:
                    want[x]+=1
                    break
    return k, want, k-sum(want.values())
def reference(groups,left,ranks,quota):
    # 凍結後の取消は、両役の元の順位を求めてから除外する。
    orders={}
    for x in b:
        places={h:min(t[x].index(h)+1 for t in ranks if h in t[x])
                for h in groups[x] if h in left and any(h in t[x] for t in ranks)}
        orders[x]=sorted(places,key=lambda h:(places[h],h))
    picks={x:[] for x in b}
    gaps=quota.copy()
    for x in b:
        for _ in range(quota[x]):
            if not orders[x]: break
            picks[x].append(orders[x].pop(0))
            gaps[x]-=1
    for x,donors in [('D','B'),('B','D'),('A','BD')]:
        while gaps[x]:
            src=next((d for d in donors if orders[d]),None)
            if not src: break
            picks[src].append(orders[src].pop(0))
            gaps[x]-=1
    return tuple(h for x in b for h in picks[x]),tuple(gaps[x] for x in b)
stats=Counter()
for rid,odds in data.items():
    f=list(odds)
    groups={'A':f[:6],'B':f[6:12],'D':f[12:16]}
    actual=y.project(odds)
    # 変形式で全体順位と、各帯における平均順位をそれぞれ算出
    with localcontext() as ctx:
        ctx.prec=195
        c={}
        for i,h in enumerate(f,1):
            median,p=y.TABLE[i]
            c[h]=100/(1+D(p.denominator-p.numerator)/D(p.numerator)*(y.BETA*(odds[h].ln()-median.ln())).exp())
        def rank(h,field):
            return 1+sum(int(c[j]>c[h])+int(c[j]>=c[h]) for j in field)
        for h in f:
            assert rank(h,f)==actual['global_ranks'][h]
            stats['horses']+=1
    for mode in range(3):
        goal,first,missing=assigned(mode,groups,set(f))
        assert missing==0
        second={**first,'A':first['A']-max(0,goal-5)}
        for scenario in range(6):
            roles=[]
            for quota in (first,second):
                role={}
                for x,g in groups.items():
                    pool=actual['groups'][x]
                    seq=rng.sample(g,len(g))
                    if scenario>=2:
                        seq=seq[:rng.randint(0,len(seq))]
                    marks=sorted(rng.sample(range(56,79),len(seq)),reverse=True)
                    a=quota[x]
                    order=seq.copy()
                    rv,output,_=y.compare(pool,seq,marks,a)
                    if 0<a<len(seq):
                        def pts(t):
                            return Fraction(90*marks[t],86)+Fraction(5*(2*len(g)-rank(seq[t],g)),len(g)-1)
                        swap=pts(a)>pts(a-1)
                        if swap: order[a-1:a+1]=order[a-1:a+1][::-1]
                        assert rv['decision']==('SWAP' if swap else 'KEEP')
                    else: assert rv['decision']=='NO_BOUNDARY'
                    stats[rv['decision']]+=1
                    assert order==output
                    role[x]=order
                roles.append(role)
            for n in (0,1,2):
                for gone in itertools.combinations(f,n):
                    left=set(f)-set(gone)
                    target,want,physical=assigned(mode,groups,left)
                    quota=tuple(want.values())
                    assert q.allocate(q.BASE,len(f),mode,[f.index(h)+1 for h in gone])==(target,quota,physical)
                    predicted=q.merge_example(f,roles,quota,gone+gone,mode=mode)
                    assert predicted==reference(groups,left,roles,want), (rid,mode,roles,gone)
                    assert not set(predicted[0]).intersection(gone+tuple(f[16:]))
                    stats['merge_'+str(n)]+=1
                    stats['shortfall']+=int(any(predicted[1]))
print('保存入力数',len(data),'頭数',stats['horses'])
print('合成した両役の帯別判定', {s:stats[s] for s in ('KEEP','SWAP','NO_BOUNDARY')})
print('統合 取消なし・1頭・2頭', [stats['merge_'+str(j)] for j in range(3)],'計',sum(stats['merge_'+str(j)] for j in range(3)))
print('うち欠員あり',stats['shortfall'])
print('候補と順序、取消、参考馬の除外、欠員数が全例一致。独立根拠数同一、一致加点ゼロの仮定。')
