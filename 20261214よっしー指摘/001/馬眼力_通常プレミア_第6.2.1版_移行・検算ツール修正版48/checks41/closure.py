"""python3 -B closure.py 展開先。方針IDの必須・任意キー依存の照合と4キー以下の総当たり。"""
from collections import Counter
from itertools import combinations, permutations
from pathlib import Path
import sys
if not __debug__ or len(sys.argv)!=2:
    raise SystemExit('python3 -B closure.py 展開先')
sys.path.insert(0,str(Path(sys.argv[1]).resolve()/'schema'))
from patch_ref import policy_key_count

def subsets(xs):
    for n in range(len(xs)+1):
        for pair in combinations(xs, n):
            yield set(pair)

c=Counter()
for n in range(1,5):
    pool=set(range(n))
    all_sets=list(subsets(range(n)))
    for edges in subsets(list(permutations(range(n),2))):
        possible=[s for s in all_sets if all(a not in s or b in s for a,b in edges)]
        deps=[(a,{b}) for a,b in edges]
        for req in all_sets:
            sizes={len(s) for s in possible if req<=s}
            for low in range(len(req),n+1):
                for high in range(low,n+1):
                    desired=any(low<=size<=high for size in sizes)
                    actual=policy_key_count(pool,req,deps,low,high)
                    if actual!=desired:raise AssertionError((n,edges,req,low,high,actual,desired))
                    c['許可' if actual else '停止']+=1
print(sum(c.values()),dict(c),'不一致0')
