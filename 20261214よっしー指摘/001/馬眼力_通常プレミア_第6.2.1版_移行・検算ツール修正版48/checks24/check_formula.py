"""独立検算。python3 -B check_formula.py 展開先
単勝は同梱値。各帯の任意の2頭を同一Tier・適格2頭・1枠として基礎点差を変える。
運用成績や実際の比較件数ではない。"""
from collections import Counter
from decimal import Decimal
from fractions import Fraction as F
from itertools import permutations
from pathlib import Path
import sys
import json
import mpmath as mp

if not __debug__: raise SystemExit("最適化なしで実行してください")
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root))
import yellow_621 as y

mp.mp.dps=110
beta=mp.mpf('1.102903301455')
med='3.20 4.60 6.30 8.40 10.90 14.30 16.30 20.20 24.90 29.30 38.00 55.10 71.40 81.00 118.75 146.05 153.55 197.20'.split()
rates='31/52 21/52 19/52 15/52 11/51 11/51 5/26 5/26 5/26 5/26 5/52 11/156 11/156 11/156 1/23 1/23 1/23 1/23'.split()
def score(i,odds):
    # 高精度の対数オッズから計算し、実装とは異なる形で照合。
    a,b=map(int,rates[i].split('/'))
    logit=mp.log(mp.mpf(a)/(b-a))+beta*(mp.log(mp.mpf(med[i]))-mp.log(mp.mpf(str(odds))))
    return 100/(1+mp.exp(-logit))

def ranks(scores,keys):
    return {h:1+2*sum(scores[k]>scores[h] for k in keys)+sum(scores[k]==scores[h] for k in keys)
            for h in keys}

t=Counter()
worst=mp.mpf('0')
for race in json.loads((root/'odds_15.json').read_bytes(),parse_float=Decimal):
    odds={int(k):Decimal(v) for k,v in race['win6_by_horse'].items()}
    order=sorted(odds,key=lambda h:(odds[h],h))
    assert order==race['rank_order']
    p=y.project({h:odds[h] for h in order})
    C={h:score(i,odds[h]) for i,h in enumerate(order)}
    assert ranks(C,order)==p['global_ranks']
    assert p['top']==sorted(order,key=lambda h:-C[h])[:6]
    assert p['count']==len(order)
    t['races']+=1
    t['horses']+=len(order)
    for label,keys in zip(('A','B','D','REF'),(order[:6],order[6:12],order[12:16],order[16:])):
        group=p['groups'][label]
        assert set(keys)==set(group)
        t[label]+=len(keys)
        for h in keys:
            worst=max(worst,abs(C[h]-mp.mpf(str(group[h].c))))
        if label=='REF':
            for h in keys:
                row=next(x for x in p['rows'] if x['horse_no']==h)
                assert row['rank_x2'] is None and row['status']=='UNAVAILABLE'
            continue
        R=ranks(C,keys)
        assert p['ranks'][label]==R
        n=len(keys)
        def weighted(h,points):
            return F(90*points,86)+F(10, n-1)*(n-F(R[h],2))
        for a,b in permutations(keys,2):
            for gap in (0,1,2,3,4,5,6,7,8,9,10,11,86):
                swap=weighted(a,86)<weighted(b,86-gap)
                dec,selected,_=y.compare(group,[a,b],[86,86-gap],1)
                assert dec==dict(incumbent=a,challenger=b,decision='SWAP' if swap else 'KEEP')
                assert selected==([b,a] if swap else [a,b])
                t[dec['decision']]+=1
print("保存単勝の再計算と合成末席比較",dict(t))
print("強化値の最大絶対差（110桁計算との比較）",mp.nstr(worst,5))
assert worst<mp.mpf('1e-100')
print("全頭順位・帯内順位・上位6頭・比較結果すべて一致")
