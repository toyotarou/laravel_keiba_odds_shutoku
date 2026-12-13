"""python3 -B band41.py 修正版41の展開先
9頭立て本命の合成例。⑧の欠測を上書きする結合は拒否、または欠測を維持すること。
"""
import sys
from pathlib import Path
from collections import ChainMap
from types import MappingProxyType
sys.path.insert(0,str(Path(sys.argv[1]).resolve()))
import yellow_621 as y
import quota_checks as q

odds={h:h+1 for h in range(1,10)}
p=y.project(odds)['groups']['B']
source=ChainMap({8:None},p)
mode=0
quota=q.allocate(q.BASE,len(odds),mode)[1]

def check(label,fn):
    try:
        t=fn()
        ranks=y.rank2(t)
        res,order,_=y.compare(t,[7,8,9],[70,70,70],1)
        selected,_=q.merge_example(list(odds),[dict(A=[1,2,3,4,5,6],B=order,D=[])],quota,mode=mode)
        print(label, '帯順位×2', ranks,res['decision'],selected)
        return res['decision']=='YELLOW_UNAVAILABLE' and selected==(1,2,3,4,7)
    except ValueError as exc:
        print(label,'拒否',exc)
        return label!='元の欠測表'

def checked_update():
    t=p.copy()
    t.update(source)
    t.update(MappingProxyType(p))
    return t

tests=[('元の欠測表',lambda:source),
       ('右に帯をそのまま置く',lambda:source|p),
       ('帯を複製して順番にupdate',checked_update),
       ('右に読取専用の帯を置く',lambda:source|MappingProxyType(p)),
       ('右にitemsの読取専用表を置く',lambda:source|p.items().mapping)]
failed=[name for name,f in tests if not check(name,f)]
print('欠測検査で想定と異なる結果',len(failed),'/',len(tests),failed)
if failed: raise SystemExit(1)
