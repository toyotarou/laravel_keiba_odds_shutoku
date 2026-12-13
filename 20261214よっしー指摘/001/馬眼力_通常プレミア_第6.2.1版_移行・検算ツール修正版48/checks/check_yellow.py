"""合成入力の数値を別式で検算する。0頭と内部値の差し替えは verify_62.py で検査する。"""
import sys
from pathlib import Path
if not __debug__:
    raise SystemExit("試験には -O を使用できません")
sys.dont_write_bytecode = True
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
import random
from decimal import Decimal as D,localcontext
from fractions import Fraction as F
from yellow_621 import project, compare, TABLE, BETA
rand = random.Random(20261213)
trials = values = swaps = checks = 0
with localcontext() as ctx:
    ctx.prec = 212
    for n in range(1,19):
        for r in range(10):
            field = rand.sample(range(1,19), n)
            nums = sorted((D(rand.randrange(10,5000))/10 for i in field))
            if r in [0,1,2]: nums = [D('4.4')]*n
            if r in [3,4]: nums = [TABLE[i][0] for i in range(1,n+1)]
            if r in [5,6]: nums = sorted([D('1.' + ''.join(str(rand.randrange(10)) for t in range(125))) for i in field])
            odds = dict(zip(sorted(field) if r in [0,1,2] else field,nums))
            out = project(odds)
            trials += 1
            c = {}
            for k,(h,o) in enumerate(odds.items(),1):
                m, p = TABLE[k]
                adjusted = (BETA*(o.ln() - m.ln())).exp()
                c[h] = D(100)/(1+D(p.denominator-p.numerator)*adjusted/D(p.numerator))
                if r in (3,4): c[h] = D(100*p.numerator) / p.denominator
                row = out['groups']['A' if k<=6 else 'B' if k<=12 else 'D' if k<=16 else 'REF'][h]
                assert abs(c[h]-row.c) < D('1e-152')
                values += 1
            for scores in [out['global_ranks'],*out['ranks'].values()]:
                for h,s in scores.items():
                    assert s==1 + sum(int(c[h]<c[j])+int(c[h]<=c[j]) for j in scores)
            for b,pool in out['groups'].items():
                if b=='REF' or len(pool) < 2: continue
                for q in range(1,len(pool)):
                    order = rand.sample(list(pool),len(pool))
                    marks = sorted([rand.randrange(65,73) for h in pool],reverse=True)
                    f = lambda i : F(90*marks[i],86)+F(10, len(pool)-1)*sum(int(c[order[i]]>c[j])+F(1,2)*int(c[order[i]]==c[j]) for j in pool if j!=order[i])
                    swap = f(q)>f(q-1)
                    got = compare(pool,order,marks,q)
                    assert swap == (got[0]['decision']=='SWAP')
                    swaps += int(swap)
                    checks += 1
assert (trials, values, checks) == (180, 1710, 1320)
print(f"合成{trials}レース{values:,}頭の強化値・全体順位・帯内順位と末席比較{checks:,}件が別式と一致　合格")
