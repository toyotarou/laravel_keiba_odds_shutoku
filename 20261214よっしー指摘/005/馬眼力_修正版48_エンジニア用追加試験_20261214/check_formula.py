"""python3 -B check_formula.py 展開先。通常第6.2.1の本文・固定表・保存単勝の照合。"""
import sys, re, json
from pathlib import Path
from decimal import Decimal as D, localcontext
from fractions import Fraction as F
from collections import Counter
if len(sys.argv)!=2 or not __debug__:
    raise SystemExit(__doc__)
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root))
import yellow_621 as y
spec=next(root.glob("*6.2.1版.txt")).read_text(encoding="utf-8-sig")
first=(root/"premium_1st_6.2.1.txt").read_text(encoding="utf-8-sig")
second=(root/"premium_2nd_6.2.1.txt").read_text(encoding="utf-8-sig")
shared=spec.split("―― 共通本文開始 ――")[1].split("―― 共通本文終了 ――")[0].strip()
assert first.count(shared)==second.count(shared)==1
assert first.split("【目的】",1)[1].split("【送信形式",1)[0]==second.split("【目的】",1)[1].split("【送信形式",1)[0]
print("1st・2ndの目的から入力形式まで一致。仕様書の第4節と両役の黄色比較本文が一致。")
beta=D(re.search(r'β ＝ ([0-9.]+)',spec)[1])
fixed={int(i):(D(m),int(a),int(b)) for i,m,a,b in re.findall(r'(?m)^ *(\d+) +(\d+\.\d+) +(\d+)/(\d+) *$',spec)}
assert set(fixed)==set(range(1,19)) and beta==D("1.102903301455")
assert all(y.TABLE[r]==(m,F(a,b)) for r,(m,a,b) in fixed.items()) and beta==y.BETA
def band(r):
    return "A" if r<=6 else "B" if r<=12 else "D" if r<=16 else "REF"
def ranks(pool):
    return {h:2+sum(2 if v>x else 1 if v==x and k!=h else 0 for k,v in pool.items()) for h,x in pool.items()}
cases=json.loads((root/"odds_15.json").read_text())
tested=Counter()
with localcontext() as ctx:
    ctx.prec=85
    for case in cases:
        odds={int(h):D(o) for h,o in case["win6_by_horse"].items()}
        horses=sorted(odds,key=lambda h:(odds[h],h))
        assert horses==case["rank_order"]
        actual=y.project({h:odds[h] for h in horses})
        expected={}
        groups={b:{} for b in ("A","B","D","REF")}
        for r,h in enumerate(horses,1):
            m,a,b=fixed[r]
            c=D(100)/(1+D(b-a)/D(a)*(odds[h]/m)**beta)
            expected[h]=groups[band(r)][h]=c
            assert abs(c-actual["groups"][band(r)][h].c)<D("1e-79")
            tested[band(r)]+=1
        assert ranks(expected)==actual["global_ranks"]
        assert sorted(horses,key=lambda h:-expected[h])[:6]==actual["top"]
        for group in "ABD":
            pool=groups[group]
            rr=ranks(pool)
            assert rr==actual["ranks"][group]
            for q in range(1,len(pool)):
                order=sorted(pool)
                marks=[70]*len(order)
                for diff in (0,1,4,10):
                    marks[q:]=[70-diff]*(len(pool)-q)
                    def composite(t):
                        return F(90*marks[t],86)+F(10,len(pool)-1)*(len(pool)-F(rr[order[t]],2))
                    want="SWAP" if composite(q)>composite(q-1) else "KEEP"
                    got,after,_=y.compare(actual["groups"][group],order,marks,q)
                    assert got["decision"]==want
                    assert after[q-1]==order[q if want=="SWAP" else q-1]
                    tested[want]+=1
        tested["R"]+=1
print("固定表18行と係数の一致。保存単勝",tested["R"],"R",sum(tested[x] for x in groups),"頭について、強化値・全体/帯内順位・参考上位が一致。")
print("内訳",dict(tested))
print("KEEPとSWAPは同じTier・仮の基礎点による算式照合。実際の予想・成績とは別。")
