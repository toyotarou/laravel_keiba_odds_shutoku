"""修正版35の強化値・配分・消失後の復元。実行例 python3 -B yellow_extra.py 展開先"""
from collections import Counter
from decimal import Decimal as D
from fractions import Fraction as F
from pathlib import Path
from random import Random
import re
import sys
from mpmath import mp

if not __debug__:
    raise SystemExit('最適化を外してください')
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
import yellow_621 as y
import quota_checks as q

mp.dps = 170
spec = next(root.glob('馬眼力*第6.2.1版.txt')).read_text(encoding='utf-8')
coeffs = re.findall(r'^ *(\d+) +(\d+\.\d+) +(\d+)/(\d+) *$', spec, re.M)
assert [int(s[0]) for s in coeffs] == list(range(1,19))
beta = mp.mpf(re.search(r'β\s*＝\s*([\d.]+)', spec)[1])
rng = Random(41029)
counts, errors = Counter(), Counter()
first = {}
max_error = mp.mpf(0)

def check(name, ok, detail=None):
    counts[name] += 1
    if not ok:
        errors[name] += 1
        first.setdefault(name, detail)

def calc(odds, miss):
    global max_error
    v = y.project(odds, miss)
    ids = list(odds)
    vals = {}
    groups = dict(A=ids[:6], B=ids[6:12], D=ids[12:16], REF=ids[16:])
    for h, (_, m, a, b) in zip(ids, coeffs):
        if h in miss:
            continue
        # オッズ比は正確な分数でそろえ、対数オッズから独立計算する。
        r = F(odds[h]) / F(D(m))
        t = mp.log(mp.mpf(int(b)-int(a))/int(a)) + beta * mp.log(mp.mpf(r.numerator)/r.denominator)
        vals[h] = 100/(1+mp.exp(t))
    def ranks(horses):
        if set(horses) & set(miss):
            return dict.fromkeys(horses)
        return {h:2+2*sum(vals[k]>vals[h] for k in horses)+sum(vals[k]==vals[h] and h!=k for k in horses) for h in horses}
    allr = ranks(ids)
    top = sorted(ids, key=allr.get)[:6] if ids and not miss else None
    boundary = None if not top else any(allr[k]==allr[top[-1]] for k in ids if k not in top)
    check('全体順位・上位6頭・境界同値', (v['global_ranks'],v['top'],v['boundary_tie'],v['count']) == (allr,top,boundary,len(vals)))
    for band, horses in groups.items():
        pool = v['groups'][band]
        check('人気別所属', list(pool)==horses)
        for h in horses:
            if h in miss:
                check('欠測維持', pool[h] is None)
            else:
                err = abs(mp.mpf(str(pool[h].c))-vals[h])
                max_error = max(max_error,err)
                check('強化値の別計算',err<mp.mpf('1e-150'))
        if band == 'REF':
            continue
        rr = ranks(horses)
        check('帯内順位・有効数',v['ranks'][band]==y.rank2(pool)==rr and v['valid_counts'][band]==sum(s is not None for s in rr.values()))
        order = rng.sample(horses,len(horses))
        marks = sorted((rng.randrange(60,79) for _ in order),reverse=True)
        for limit in range(1,len(order)):
            got, selected, _ = y.compare(pool,order,marks,limit)
            expected = order.copy()
            if None in rr.values():
                result = 'YELLOW_UNAVAILABLE'
            else:
                def score(i):
                    return F(90*marks[i],86) + 10 * (len(order)-F(rr[order[i]],2))/(len(order)-1)
                if score(limit) > score(limit-1):
                    expected[limit-1:limit+1] = reversed(expected[limit-1:limit+1])
                    result = 'SWAP'
                else:
                    result = 'KEEP'
            check('基礎90％と帯内10％', got['decision']==result and selected==expected)

def quota(n):
    for _ in range(20):
        removed = rng.sample(range(1,n+1),rng.randint(0,n))
        live = [r for r in range(1,n+1) if r not in removed]
        size = len(live)
        cap = [sum(lo<=r<=hi for r in live) for lo,hi in ((1,6),(7,12),(13,16))]
        target = min(size,4)+(size>=9)+(size>=14)+(size>=16)
        for m in range(3):
            table = {4:('310','220','211'),5:('410','320','221'),6:('420','321','321'),7:('520','331','331')}
            expected = list(map(int,table[target][m])) if target>=4 else [target,0,0]
            for src, dest in ((2,[1,0]),(1,[2,0]),(0,[1,2])):
                while expected[src]>cap[src]:
                    expected[src]-=1
                    for i in dest:
                        if expected[i]<cap[i]:
                            expected[i]+=1
                            break
            ans = target,tuple(expected),target-sum(expected)
            check('取消後配分・再通知',q.allocate(q.BASE,n,m,removed*2)==ans,(n,removed,m))

def restore(odds):
    view = y.project(odds)
    g = view['groups']
    for b in ('A','B','D'):
        if not g[b]:
            continue
        for empty in g:
            if g[empty]:
                continue
            cleared = g[b].copy()
            cleared.clear()
            args = (list(g[b]),[70]*len(g[b]),1)
            for method in ('行で直接収集','消失後一括復元','消失後に1頭ずつ復元'):
                pool = g[empty].copy()
                if method!='行で直接収集':
                    pool.update(cleared.items())
                if method=='消失後一括復元':
                    pool.update(g[b])
                else:
                    for h in g[b]:
                        pool[h]=g[b][h]
                assert pool==g[b] and all(pool[h] is g[b][h] for h in pool)
                for func,params in ((y.rank2,()),(y.compare,args),(y.check_pool,())):
                    ref = func(g[b],*params)
                    try:
                        result = func(pool,*params)
                    except ValueError as exc:
                        result = str(exc)
                    desc = (len(odds),b,empty,result)
                    check(method+' '+func.__name__,ref==result,desc)
                    if len(odds)==8 and b=='B' and empty=='D' and func==y.rank2:
                        print('8頭 Bの復元に空のDを使用',method,'基準',ref,'実際',result)

for n in range(19):
    quota(n)
    restore({h:h+1 for h in range(1,n+1)})
    for i in range(8):
        ids = rng.sample(range(1,19),n)
        prices = ([D(row[1]) for row in coeffs[:n]] if i==0 else [D(2)]*n if i==1 else [D(rng.randrange(10,600))/10 for _ in ids])
        odds = dict(sorted(zip(ids,prices),key=lambda x:(x[1],x[0])))
        miss = rng.sample(ids,rng.randrange(n+1)) if i>4 else []
        calc(odds,miss)
print('最大絶対差',mp.nstr(max_error,6))
for item, count in counts.items():
    print(item,'一致',count-errors[item],'/',count,'不一致',errors[item], '例 '+str(first[item]) if item in first else '')
print('合計',sum(counts.values()),'不一致',sum(errors.values()))
if sum(errors.values()):
    raise SystemExit(1)
