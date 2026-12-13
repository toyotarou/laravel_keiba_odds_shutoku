"""既定値が一定の結合表を検査。python3 -B probe_static.py 展開先"""
import sys
from collections import ChainMap
from pathlib import Path
from types import MappingProxyType as readonly

sys.path.insert(0, str(Path(sys.argv[1]).resolve()))
import yellow_621 as y
import quota_checks as q

# 未登録なら常に欠測を返す。既存キーにも未登録キーにも書込みはしない。
class MissingChain(ChainMap):
    def __missing__(self, key):
        return () if key == 'B' else None

class MissingDict(dict):
    def __missing__(self, key):
        return () if key == 'B' else None

ids = list(range(1,10))
full = y.project({h:h+1 for h in ids})['groups']['B']
role = dict(A=ids[:6], B=ids[6:], D=[])
def invoke(fn, *args):
    try:
        return fn(*args)
    except ValueError:
        return '拒否'

def compare(src):
    review, order, _ = y.compare(src,[7,8,9],[70]*3,1)
    return review['decision'],order

def apply_update(src):
    dst=full.copy()
    dst.update(src)
    return compare(dst)

normal = ('SWAP',[8,7,9])
usual = ((1,2,3,7,8),(0,0,0))
errors=total=0
for name, shape in [('通常', ChainMap),('辞書の既定値',MissingDict),('結合表の既定値',MissingChain)]:
    for label, wrap in [('直結',lambda x:x),('読取専用',readonly)]:
        source=ChainMap(wrap(shape({7:full[7],9:full[9]})),full)
        ranks=ChainMap(wrap(shape({'A':role['A'],'D':[]})),role)
        expected = (normal, normal, usual) if shape == ChainMap else ('拒否',)*3
        assert (source[8] is None)==(shape!=ChainMap)
        assert (ranks['B']==())==(shape!=ChainMap)
        actual=(invoke(compare,source),invoke(apply_update,source),
                invoke(q.merge_example,ids,[ranks],(3,2,0)))
        print(name, label, '⑧', '欠測' if source[8] is None else '既知',
              'B帯の読出し',ranks['B'],'直接比較／転記／統合',actual)
        total+=len(actual)
        errors+=sum(a!=b for a,b in zip(expected,actual))
print('不一致',errors,'/',total)
sys.exit(int(bool(errors)))
