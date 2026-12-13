"""python3 -B safe_inputs42.py 展開先
結合前の外部表を順に update し、統合の前に必ず compare する。
"""
import sys
from pathlib import Path
from collections import ChainMap, UserDict, Counter
from types import MappingProxyType
sys.path.insert(0,str(Path(sys.argv[1]).resolve()))
import yellow_621 as y, quota_checks as q
if not __debug__: raise SystemExit('最適化を外してください')
counts=Counter()
for n in range(1,19):
    odds={19-r:r+1 for r in range(1,n+1)}
    groups=y.project(odds)['groups']
    quota=q.allocate(q.BASE,n,0)[1]
    for b,slots in zip(y.BANDS,quota):
        pool=groups[b]
        if not pool: continue
        order=list(pool)
        marks=[70]*len(order)
        def merge_checked(t):
            response,after,_=y.compare(t,order,marks,slots)
            ranks={k:list(groups[k]) for k in y.BANDS}
            ranks[b]=after
            selected,short=q.merge_example(list(odds),[ranks],quota,mode=0)
            return response,after,selected,short
        for h in order:
            absent=merge_checked(y.project(odds,[h])['groups'][b])
            full=merge_checked(pool)
            for make in (dict,UserDict):
                for layers in ((),(pool,)):
                    for right in (MappingProxyType(pool),pool.items().mapping):
                        src=ChainMap(make({h:None}),*layers)
                        normal=pool.copy()
                        normal.update(right)
                        assert merge_checked(normal)==full
                        counts['通常統合']+=1
                        candidate=pool.copy()
                        candidate.update(src)
                        assert merge_checked(candidate)==absent
                        counts['明示欠測の統合']+=1
                        try:
                            candidate.update(right)
                            merge_checked(candidate)
                        except ValueError:
                            counts['再計算値の混入を統合前に停止']+=1
                        else:
                            raise AssertionError((n,b,h,make,layers))
                        assert src[h] is None and merge_checked(pool)==full
print(dict(counts),'合計',sum(counts.values()),'不一致0')
