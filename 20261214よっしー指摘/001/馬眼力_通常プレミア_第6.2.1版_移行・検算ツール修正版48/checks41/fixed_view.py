"""python3 -B fixed_view.py 展開先
独自の静的な辞書を使った合成例。読出しのたびに値を書き換えたり、自動追加したりはしない。
"""
from collections import ChainMap
from pathlib import Path
from types import MappingProxyType as readonly
import sys
sys.path.insert(0, str(Path(sys.argv[1]).resolve()))
from yellow_621 import project,compare
from quota_checks import merge_example
class Hidden(dict):
    def __getitem__(self,k):
        if k==8: return None
        if k=='B': return ()
        return super().__getitem__(k)
full = project({h:h+1 for h in range(1,10)})['groups']['B']
ranks = {'A':(1,2,3,4,5,6), 'B':(7,8,9), 'D':()}
def calc(table):
    try:
        decision,order,_=compare(table,[7,8,9],[70,70,70],1)
        return decision['decision'],order
    except ValueError: return '拒否'
def merge(table):
    try: return merge_example(list(range(1,10)),[table],(3,2,0),mode=1)
    except ValueError: return '拒否'
for label,wrapper in [('直結',lambda x:x),('読取専用',readonly)]:
    b=wrapper(ChainMap(Hidden(full),full))
    r=wrapper(ChainMap(Hidden(ranks),ranks))
    assert b[8] is None and dict(b.items())[8] is None
    assert r['B']==() and dict(r.items())['B']==()
    print(label,'⑧の値',b[8],'読める値で比較',calc(dict(b.items())),'実際の比較',calc(b))
    print(label,'順位B',r['B'],'読める値で統合',merge(dict(r.items())),'実際の統合',merge(r))
