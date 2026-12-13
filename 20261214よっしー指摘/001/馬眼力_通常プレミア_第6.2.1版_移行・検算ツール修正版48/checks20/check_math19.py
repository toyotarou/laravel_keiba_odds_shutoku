"""python3 -B check_math19.py 修正版19の展開先　（mpmath 1.3）"""
from pathlib import Path
from collections import Counter
from fractions import Fraction as F
from itertools import permutations
from mpmath import mp
import json,sys
if not __debug__: raise SystemExit("最適化なしで実行してください")
base=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(base))
from yellow_621 import parse_cases,project,compare
mp.dps=210
M='3.20 4.60 6.30 8.40 10.90 14.30 16.30 20.20 24.90 29.30 38.00 55.10 71.40 81.00 118.75 146.05 153.55 197.20'.split()
P=[(31,52),(21,52),(19,52),(15,52)]+[(11,51)]*2+[(5,26)]*4+[(5,52)]+[(11,156)]*3+[(1,23)]*4
beta=mp.mpf('1.102903301455')
def f(x): return mp.mpf(x.numerator)/x.denominator
def reference(r,o):
    a,b=P[r-1]
    z=mp.log(f(F(a,b-a)))+beta*mp.log(f(F(M[r-1])/F(o)))
    return 100/(1+mp.exp(-z))
def ranks(horses):
    return {h:1+sum(2*(v[t]>v[h])+(v[t]==v[h]) for t in horses) for h in horses}
saved=json.loads((base/'odds_15.json').read_text(),parse_float=str)
scenarios={x['race_id']:{int(h):str(o) for h,o in x['win6_by_horse'].items()} for x in saved}
assert len(scenarios)==15 and sum(map(len,scenarios.values()))==207
for n in range(1,19):
    ids=list(range(18,18-n,-1))
    scenarios['flat'+str(n)]={h:'7.5' for h in ids}
    scenarios['median'+str(n)]=dict(zip(ids,M))
# 6位の同値で参考上位が固定人気順かを調べる
tied=M[:4]+['20.0','20.1']+[str(mp.mpf(m)*mp.mpf('1.4')) for m in M[6:]]
scenarios['tie6']=dict(zip(range(18,0,-1),tied))
# 2・3番人気で約10の−112乗だけ境界の両側へ動かす
edge=mp.mpf('6.3')*mp.power(f(F(19,33)/F(21,31)),1/beta)
for sign in [-1,1]:
    scenarios['close'+str(sign)]={1:'3.2',2:'4.6',3:mp.nstr(edge+sign*mp.mpf('1e-112'),121)}
stats=Counter()
maxdiff=0
for rid,prices in scenarios.items():
    hs=sorted(prices,key=lambda h:(F(prices[h]),h))
    v={h:reference(i,prices[h]) for i,h in enumerate(hs,1)}
    obj=[dict(race_id=rid,win6_by_horse=prices,rank_order=hs)]
    odds=parse_cases(json.dumps(obj))[rid]
    view=project(odds)
    assert view['global_ranks']==ranks(hs)
    best=sorted(hs,key=lambda h:-v[h])
    assert view['top']==best[:6]
    tied=len(hs)>6 and v[best[5]]==v[best[6]]
    assert view['boundary_tie']==tied
    assert view['count']==len(hs)
    stats['cases']+=1
    stats['horses']+=len(hs)
    stats['tie_at_6']+=tied
    if rid=='tie6':assert tied
    if rid.startswith('close'): print(rid,'順位の2倍',view['global_ranks'])
    groups=dict(A=hs[:6],B=hs[6:12],D=hs[12:16],REF=hs[16:])
    for key,group in groups.items():
        pool=view['groups'][key]
        assert list(pool)==group
        for h in group:
            diff=abs(mp.mpf(str(pool[h].c))-v[h])
            maxdiff=max(maxdiff,diff)
            assert diff<mp.mpf('1e-150')
        if key=='REF':
            assert all(row['status']=='UNAVAILABLE' and row['rank_x2'] is None for row in view['rows'][16:])
            stats['reference']+=len(group)
            continue
        n=len(group)
        pos=ranks(group)
        assert view['ranks'][key]==pos
        for i,j in permutations(group,2):
            # 2頭だけ適格な想定、順位点の母数は帯全頭。点差を入替の境目付近で動かす。
            delta=F(86*(pos[i]-pos[j]),18*(n-1))
            for gap in sorted({0,1,9,10,max(0,int(delta)),max(0,int(delta)+1)}):
                a,b=86,86-gap
                def total(h,t): return F(90*t,86)+F(10,n-1)*(n-F(pos[h],2))
                swap=total(j,b)>total(i,a)
                exp='SWAP' if swap else 'KEEP'
                review,updated,_=compare(pool,[i,j],[a,b],1)
                assert review==dict(incumbent=i,challenger=j,decision=exp)
                assert updated==([j,i] if swap else [i,j])
                stats[exp]+=1
    for miss in hs:
        altered=project(odds,[miss])
        assert altered['top'] is None and altered['count']==len(hs)-1
        for key in 'ABD':
            expected=dict.fromkeys(groups[key]) if miss in groups[key] else ranks(groups[key])
            assert altered['ranks'][key]==expected
        stats['missing']+=1
print(dict(stats))
print('Cの絶対誤差の最大値',mp.nstr(maxdiff,6))
print('照合結果は全件一致。保存15レースと合成条件の検算。')
