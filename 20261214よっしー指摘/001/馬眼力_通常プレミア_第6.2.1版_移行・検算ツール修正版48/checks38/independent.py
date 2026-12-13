"""保存単勝と合成例で強化値・順位・末席比較・配分を照合。"""
import json, sys, random
from fractions import Fraction
from decimal import Decimal as D, localcontext
from itertools import product
from pathlib import Path
root = Path(sys.argv[1]) if len(sys.argv)>1 else Path(__file__).resolve().parents[1]/'orig'
sys.path.insert(0, str(root))
import yellow_621 as y
from quota_checks import allocate,BASE,second
M = tuple(map(D, "3.20 4.60 6.30 8.40 10.90 14.30 16.30 20.20 24.90 29.30 38.00 55.10 71.40 81.00 118.75 146.05 153.55 197.20".split()))
P = tuple(map(Fraction, "31/52 21/52 19/52 15/52 11/51 11/51 5/26 5/26 5/26 5/26 5/52 11/156 11/156 11/156 1/23 1/23 1/23 1/23".split()))
def ref(i,price):
    with localcontext() as ctx:
        ctx.prec=180
        odds=((price/M[i]).ln()*D("1.102903301455")).exp()
        p=P[i]
        return 100/(1+odds*(p.denominator-p.numerator)/p.numerator)
def check(book):
    global horses, reviews
    result=y.project(book)
    scores={h:ref(i,d) for i,(h,d) in enumerate(book.items())}
    def rk(group):
        return {h:1+sum(int(scores[m]>scores[h])+int(scores[m]>=scores[h]) for m in group)for h in group}
    assert result['global_ranks']==rk(book)
    assert result['top']==sorted(book,key=lambda h:-scores[h])[:6]
    for key,lo,hi in [('A',0,6),('B',6,12),('D',12,16),('REF',16,18)]:
        group=result['groups'][key]
        ids=list(book)[lo:hi]
        assert list(group)==ids
        for h in ids:
            assert abs(scores[h]-group[h].c)<D('1e-150')
            horses+=1
        if key=='REF': continue
        ranks=rk(group)
        assert ranks==result['ranks'][key]
        n=len(group)
        for order in [ids,ids[::-1]]:
            for q in range(1,n):
                marks=[86-j for j in range(n)]
                i,j=order[q-1:q+1]
                audit,new,js=y.compare(group,order,marks,q)
                def points(h):
                    return Fraction(90*marks[order.index(h)],86)+Fraction(10*(n-Fraction(ranks[h],2)),n-1)
                assert (audit['decision']=='SWAP')==(points(j)>points(i))
                assert new[q-1]==(j if points(j)>points(i) else i)
                reviews+=1
def quota_check():
    count=0
    original={
        4: ['310','220','211'], 5:['410','320','221'],
        6:['420','321','321'], 7:['520','331','331']}
    for n in range(19):
        group=[list(range(1,n+1))[lo:hi] for lo,hi in [(0,6),(6,12),(12,16),(16,18)]]
        for counts in product(*(range(len(g)+1) for g in group)):
            removed=[h for keep,g in zip(counts,group) for h in g[keep:]]
            active=sum(counts)
            target=active if active<4 else next(k for m,k in [(8,4),(13,5),(15,6),(18,7)] if active<=m)
            for mode in range(3):
                q=list(map(int,original[target][mode])) if target>=4 else [target,0,0]
                extras=[]
                for source,to in [(2,[1,0]),(1,[2,0]),(0,[1,2])]:
                    while q[source]>counts[source]:
                        q[source]-=1
                        free=next((dest for dest in to if q[dest]<counts[dest]),None)
                        if free is None: extras.append(source)
                        else: q[free]+=1
                assert allocate(BASE,n,mode,removed)==(target,tuple(q),len(extras))
                if not removed:
                    assert second(tuple(q),5)==(q[0]-max(0,target-5),q[1],q[2])
                count+=1
    print('配分・帯別残数',count)
if __name__=='__main__':
    horses=reviews=0
    cases=json.loads((root/'odds_15.json').read_text(),parse_float=D)
    for record in cases:
        odds={int(h):D(v) for h,v in record['win6_by_horse'].items()}
        ids=sorted(odds,key=lambda h:(odds[h],h))
        assert ids==record['rank_order']
        check({k:odds[k] for k in ids})
    print('保存単勝',len(cases),'レース',horses,'頭、末席判定',reviews,'件')
    horses=reviews=0
    rng=random.Random(621)
    for n in range(1,19):
        for _ in range(12):
            ids=rng.sample(range(1,19),n)
            odds={h:D(rng.randint(10,300))/10 for h in ids}
            check({k:odds[k] for k in sorted(ids,key=lambda h:(odds[h],h))})
    print('合成216レース',horses,'頭、末席判定',reviews,'件')
    quota_check()
