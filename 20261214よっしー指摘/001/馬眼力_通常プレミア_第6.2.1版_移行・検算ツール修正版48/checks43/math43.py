"""python3 -B checks43/math43.py 展開先　登録行と項目一覧の不整合を検査。"""
from collections import ChainMap, Counter, OrderedDict
from pathlib import Path
import sys
from types import MappingProxyType as readonly

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit('python3 -B checks43/math43.py 展開先')
sys.path.insert(0, str(Path(sys.argv[1]).resolve()))
import quota_checks as q
import yellow_621 as y


class Rows(dict):
    def items(self):
        return self.listed.items()


class OrderedRows(OrderedDict):
    def items(self):
        return self.listed.items()


def table(data, listed):
    source = cls(data)
    source.listed = listed
    return wrap(source)


def check(label, expected, fn, *args):
    try:
        actual = fn(*args)
    except ValueError:
        actual = '拒否'
    counts[label] += 1
    if actual != expected:
        mismatches[label] += 1


def update(data):
    target = pool.copy()
    try:
        target.update(data)
    except ValueError:
        assert y.rank2(target) == ranks and not target.missing
        raise
    return y.compare(target, *args)


def merge(data):
    return q.merge_example(list(odds), [data], (4, 1, 0), mode=0)


counts, mismatches = Counter(), Counter()
odds = {h: h+1 for h in range(1, 10)}
base = y.project(odds)
pool = base['groups']['B']
ranks = base['ranks']['B']
args = ([7, 8, 9], [70, 70, 70], 1)
normal = y.compare(pool, *args)
assert normal[0]['decision'] == 'SWAP' and normal[1] == [8, 7, 9]
role = dict(A=list(range(1, 7)), B=[7, 8, 9], D=[])
expected_merge = ((1, 2, 3, 4, 7), (0, 0, 0))

for cls in (Rows, OrderedRows):
    for wrap in (lambda x: x, readonly, ChainMap, lambda x: readonly(ChainMap({}, x))):
        # ⑧の単勝だけが違っても、人気順は変わらない。
        for stale in ('9.5', None):
            check('単勝の矛盾', '拒否', y.project, table({**odds, 8: stale}, odds))
        check('同倍率の別表記', base, y.project, table(odds, {**odds, 8: '9.0'}))
        for key, stale in (('B', [8, 7, 9]), ('B', []), ('A', [True, 2, 3, 4, 5, 6])):
            check('統合順位の矛盾', '拒否', merge, table(role, {**role, key: stale}))
        check('同じ統合順位', expected_merge, merge, table(role, {b: tuple(row) for b, row in role.items()}))
        for source in (
            {**pool, 8: None},
            # ⑧自身の強化値は同一だが、別馬の固定単勝または欠測が異なる。
            {**pool, 8: y.project({**odds, 9: 11})['groups']['B'][8]},
            {**pool, 8: y.project(odds, [9])['groups']['B'][8]},
        ):
            listed = table(source, dict(pool.items()))
            check('順位算出前の停止', '拒否', y.rank2, listed)
            check('末席比較前の停止', '拒否', y.compare, listed, *args)
            check('転記前の停止', '拒否', update, listed)
        valid = table(pool, dict(reversed(list(pool.items()))))
        check('正常な行順違い', ranks, y.rank2, valid)
        check('正常な行順違い', normal, y.compare, valid, *args)
        check('正常な行順違い', normal, update, valid)
        missing = {**pool, 8: None}
        check('明示欠測を維持', y.compare(y.project(odds, [8])['groups']['B'], *args),
              y.compare, table(missing, missing.copy()), *args)

print('登録行と項目一覧', dict(counts), '合計', sum(counts.values()), '不一致', sum(mismatches.values()), dict(mismatches))
if mismatches:
    raise SystemExit(1)
