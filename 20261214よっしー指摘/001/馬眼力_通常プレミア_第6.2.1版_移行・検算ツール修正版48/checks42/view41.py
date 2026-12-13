"""python3 -B view41.py 修正版41の展開先
追加検算。固定の欠測を返す外部表を使う。読取時の変更はしない。
"""
from collections import OrderedDict
from pathlib import Path
from types import MappingProxyType
import sys
sys.path.insert(0, str(Path(sys.argv[1]).resolve()))
import yellow_621 as y
import quota_checks as q

class Masked(OrderedDict):
    def __getitem__(self, k):
        return None if k==8 else super().__getitem__(k)

odds={h:h+1 for h in range(1,10)}
pool=y.project(odds)['groups']['B']
source=Masked(pool)
fail=0
for label,data in [('直接',source),('読取専用',MappingProxyType(source)),
                   ('項目',source.items()), ('読取専用の項目',MappingProxyType(source).items())]:
    t=pool.copy()
    try:
        t.update(data)
        res,order,_=y.compare(t,[7,8,9],[70]*3,1)
        selected,_=q.merge_example(list(odds),[dict(A=[1,2,3,4,5,6],B=order,D=[])],(4,1,0),mode=0)
        print(label,'元の参照値',source[8],res['decision'],selected)
        fail+=res['decision']!='YELLOW_UNAVAILABLE'
    except ValueError as exc:
        print(label,'拒否',exc)
print('見逃し',fail,'/ 4')
if fail: raise SystemExit(1)
