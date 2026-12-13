"""読取専用ビューによる転記元の自動書込みを検査。python3 -B probe_mapping.py 展開先"""
import sys
from collections import ChainMap, defaultdict
from pathlib import Path
from types import MappingProxyType as readonly

sys.path.insert(0, str(Path(sys.argv[1]).resolve()))
import yellow_621 as y

class MissingCache(dict):
    def __missing__(self, key):
        self[key] = None
        return None

def check(source):
    try:
        review, order, _ = y.compare(source, [7,8,9], [70]*3, 1)
        return review['decision'], order
    except ValueError:
        return '拒否'

odds = {h:h+1 for h in range(1,10)}
full = y.project(odds)['groups']['B']
sparse = {7:full[7], 9:full[9]}
print('正常な重ね合わせ',check(ChainMap(readonly(sparse),full)))
print('明示した欠測',check(ChainMap(readonly({8:None}),full)))
errors = 0
for label, front, wrap in [
    ('標準defaultdict＋読取専用', defaultdict(lambda:None, sparse),readonly),
    ('欠測を記録する辞書',MissingCache(sparse),lambda x:x),
    ('同じ辞書＋読取専用',MissingCache(sparse),readonly)
]:
    source=ChainMap(wrap(front), full)
    before=tuple(front)
    first=check(source)
    after=tuple(front)
    second=check(source)
    print(label, '元のキー',before, '初回',first,'初回直後',after,'再試験',second)
    errors += int(first!='拒否' or before!=after or second!='拒否')
print('不一致',errors,'/ 3')
sys.exit(int(bool(errors)))
