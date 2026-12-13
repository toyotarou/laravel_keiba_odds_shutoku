"""python3 -B overlay42.py 展開先
1〜18頭の各帯で、読取専用との結合、複製への転記、明示欠測と通常行を照合する。
"""
import sys
from pathlib import Path
from collections import ChainMap, Counter, OrderedDict, defaultdict
from types import MappingProxyType as readonly
sys.path.insert(0, str(Path(sys.argv[1]).resolve()))
import yellow_621 as y

if not __debug__:
    raise SystemExit('最適化なしで実行してください')
counts=Counter()

def judge(box):
    return y.rank2(box), y.compare(box,order,[70]*len(order),1)

def reject(key, fn, *args):
    try:
        fn(*args)
    except ValueError:
        counts[key]+=1
        return
    raise AssertionError((key,n,label,horse))

def defaults(row):
    return defaultdict(None,row)

class Mask(OrderedDict):
    def __getitem__(self, k):
        return None if k==horse else super().__getitem__(k)

for n in range(1,19):
    odds={19-r:r+1 for r in range(1,n+1)}
    projected=y.project(odds)
    for label in y.BANDS:
        pool=projected['groups'][label]
        if not pool: continue
        order=list(pool)
        normal=judge(pool)
        assert judge(ChainMap(dict(pool.items()),pool))==normal
        counts['明示した行の結合']+=1
        for horse in pool:
            absent=judge(y.project(odds,[horse])['groups'][label])
            for shape in (dict, OrderedDict, defaults):
                src=ChainMap(shape({horse:None}),pool)
                assert judge(src)==absent
                counts['欠測の維持']+=1
                for view in (readonly(pool),pool.items().mapping):
                    merged=src|view
                    reject('順位算出前に拒否',y.rank2,merged)
                    reject('比較前に拒否',y.compare,merged,order,[70]*len(order),1)
                    out=pool.copy()
                    reject('転記前に拒否',out.update,merged)
                    assert judge(out)==normal and src[horse] is None
                    counts['元表と転記先の保持']+=1
            masked=Mask(pool)
            for view in (masked,readonly(masked)):
                t=pool.copy()
                reject('項目に戻した表の矛盾を拒否',t.update,view.items())
                assert judge(t)==normal and view[horse] is None
                counts['順序付きの表の保持']+=1
print(dict(counts),'合計',sum(counts.values()),'不一致0')
