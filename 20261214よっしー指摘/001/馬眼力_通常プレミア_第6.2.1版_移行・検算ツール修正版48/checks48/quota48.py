"""python3 -B checks48/quota48.py 展開先
UserDict の参照値・一覧が同じ古い値を返す場合にも登録内容と照合する。
"""
from collections import ChainMap, OrderedDict, UserDict
from pathlib import Path
from types import MappingProxyType
import sys

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit(__doc__)
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
import quota_checks as q
import yellow_621 as y


class ReadCache(UserDict):
    # 標準 items() は、一覧にある馬番を __getitem__ から読み取る。
    def __init__(self, stored, cached):
        self.data = backing(stored)
        self.cached = cached

    def __getitem__(self, key):
        return self.cached[key] if key in self.cached else super().__getitem__(key)


REJECT = object()
n = errors = 0


def check(expected, action, *args):
    global n, errors
    try:
        actual = action(*args)
    except ValueError:
        actual = REJECT
    n += 1
    errors += actual != expected


def merge(role):
    return q.merge_example(list(odds), [role], (4, 1, 0), mode=0)


def transfer(source):
    dst = pool.copy()
    try:
        dst.update(source)
    except ValueError:
        assert y.compare(dst, *boundary) == swap
        raise
    return y.compare(dst, *boundary)


odds = {h: h+1 for h in range(1, 10)}
baseline = y.project(odds)
pool = baseline['groups']['B']
boundary = ([7,8,9], [70]*3, 1)
swap = y.compare(pool, *boundary)
hold = y.compare(y.project(odds, [8])['groups']['B'], *boundary)
assert swap[1] == [8,7,9] and swap[0]['decision'] == 'SWAP'
assert hold[1] == [7,8,9] and hold[0]['decision'] == 'YELLOW_UNAVAILABLE'
role = {'A':[1,2,3,4,5,6], 'B':[7,8,9], 'D':[]}
first = ((1,2,3,4,7), (0,0,0))
quota = (5, (4,1,0), 0)
for backing in (dict, OrderedDict):
    for wrapper in (lambda x:x, MappingProxyType, lambda x:ChainMap({},x),
                    lambda x:MappingProxyType(ChainMap({},MappingProxyType(x)))):
        def table(stored, cached):
            return wrapper(ReadCache(stored, cached))
        check(baseline, y.project, table(odds, {8:'9.00'}))
        check(REJECT, y.project, table(odds, {8:9.1}))
        check(REJECT, y.project, table({**odds,8:None}, {8:9}))
        check(first, merge, table(role, {'B':(7,8,9)}))
        check(REJECT, merge, table(role, {'B':[8,7,9]}))
        check(REJECT, merge, table(role, {'B':[]}))
        check(REJECT, merge, table(role, {'B':[7,9]}))
        for good, bad in (((4,1,0),(3,2,0)), ((4,1,0),(4,True,0))):
            for stored, expected in [(bad,REJECT), (good,quota)]:
                check(expected, q.allocate, table({5:[stored]}, {5:[list(good)]}), 9, 0)
                check(expected, q.allocate, {5:table({0:stored},{0:list(good)})}, 9, 0)
        for real, visible, expected in ((None,pool[8],REJECT), (pool[8],None,REJECT),
                    (pool[8],pool[8],swap), (None,None,hold)):
            source = table({8:real}, {8:visible})
            joined = ChainMap(source, pool)
            ranks = REJECT if expected is REJECT else (
                baseline['ranks']['B'] if expected is swap else {7:None,8:None,9:None})
            check(ranks, y.rank2, joined)
            check(expected, y.compare, joined, *boundary)
            check(expected, transfer, source)
            check(expected, transfer, source.items())
            check(expected, transfer, joined)
            assert y.compare(pool,*boundary) == swap
print('登録行と参照値 判定', n, '不一致', errors)
raise SystemExit(int(n != 280 or bool(errors)))
