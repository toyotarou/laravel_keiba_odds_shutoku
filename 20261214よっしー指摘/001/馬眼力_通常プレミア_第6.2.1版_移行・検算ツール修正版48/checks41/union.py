"""python3 -B union.py 展開先  (修正版40で動作確認)"""
import sys
from collections import ChainMap, OrderedDict, defaultdict
from types import MappingProxyType
from pathlib import Path
sys.path.insert(0, str(Path(sys.argv[1]).resolve()))
from yellow_621 import project,compare
full = project({h:h+1 for h in range(1,10)})["groups"]["B"]
def show(group):
    try:
        result,order,_ = compare(group, [7,8,9], [70,70,70], 1)
        return (result["decision"],order)
    except ValueError:
        return '拒否'
source = ChainMap({8:None},full)
print('実際に⑧が欠測の表',show(source))
print('履歴を引き継いで欠測を上書きした対照群',show(ChainMap(full, source)))
print('通常dictを左に置いて結合した対照群', show({8:None} | full))
print('帯を左に置いて結合した対照群',show((full|{8:None})|full))
for name,src in [('ChainMap',source),('読取専用ChainMap',MappingProxyType(source)),('OrderedDict',OrderedDict({8:None})), ('defaultdict',defaultdict(None,{8:None}))]:
    print(name, 'を左に置いて欠測を上書き',show(src|full))
print('元表の⑧が欠測のままか',source[8] is None)
