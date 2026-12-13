"""python3 -B weighted19.py 展開先。強化値の順位が確定した後の90%と10%を分数で再計算。"""
from collections import Counter
from fractions import Fraction as F
from itertools import permutations
from pathlib import Path
import sys
if not __debug__:raise SystemExit('最適化なしで実行してください')
sys.path.insert(0,str(Path(sys.argv[1]).resolve()))
import yellow_621 as y
counts=Counter()
for style in ('median','regular'):
    for label,start,limit in [('A',1,6),('B',7,6),('D',13,4)]:
        for n in range(2,limit+1):
            odds={19-r:(y.TABLE[r][0] if style=='median' else r*r+1) for r in range(1,start+n)}
            subset=y.project(odds)['groups'][label]
            assert len(subset)==n
            # ここでは意図的に同値を含め、内部の順位表は使わずに点数比較する。
            yellow={}
            for h, v in subset.items():
                above=sum(x.c>v.c for x in subset.values())
                same=sum(x.c==v.c for x in subset.values())
                rank=above+F(1+same,2)
                yellow[h]=10*(n-rank)/(n-1)
            for i,j in permutations(subset,2):
                for gap in range(87):
                    scores=[86,86-gap]
                    points=[F(90*s,86)+yellow[h] for s,h in zip(scores,(i,j))]
                    swap=points[1]>points[0]
                    decision='SWAP' if swap else 'KEEP'
                    result,order,_=y.compare(subset,[i,j],scores,1)
                    assert result==dict(incumbent=i,challenger=j,decision=decision) and order==([j,i] if swap else [i,j])
                    counts['tie_keep' if points[0]==points[1] else decision]+=1
print('OK',sum(counts.values()),dict(counts))
