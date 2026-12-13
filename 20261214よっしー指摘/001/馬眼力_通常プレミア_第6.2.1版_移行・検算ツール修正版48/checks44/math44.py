"""python3 -B checks44/math44.py 展開先　結合表独自の項目一覧の照合。"""
from collections import ChainMap, Counter, defaultdict
from collections.abc import ItemsView
from pathlib import Path
import sys
from types import MappingProxyType as readonly

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit('python3 -B checks44/math44.py 展開先')
sys.path.insert(0, str(Path(sys.argv[1]).resolve()))
import quota_checks as q
import yellow_621 as y


class Listed(ChainMap):
    """結合済みの一覧を別途保存している表。参照や列挙では更新しない。"""
    def items(self):
        return self.listed


class Partial(ChainMap):
    """登録済みの一部しか列挙しない表。"""
    def __iter__(self):
        return (k for k in super().__iter__() if k not in (8, 'B'))


def source(rows, listed):
    table = Listed({}, rows)
    table.listed = list(listed)
    return wrap(table)


def check(group, expected, fn, *args):
    try:
        actual = fn(*args)
    except ValueError:
        actual = '拒否'
    counts[group] += 1
    if actual != expected:
        errors[group] += 1


def merge(table):
    return q.merge_example(list(odds), [table], (4, 1, 0), mode=0)


def transfer(table):
    dst = pool.copy()
    try:
        dst.update(table)
    except ValueError:
        assert y.compare(dst, *options) == normal and not dst.missing
        raise
    return y.compare(dst, *options)


counts, errors = Counter(), Counter()
odds = {h: h + 1 for h in range(1, 10)}
base = y.project(odds)
pool = base['groups']['B']
ranks = base['ranks']['B']
options = ([7, 8, 9], [70] * 3, 1)
normal = y.compare(pool, *options)
absent = y.compare(y.project(odds, [8])['groups']['B'], *options)
assert normal[0]['decision'] == 'SWAP' and normal[1] == [8, 7, 9]
assert absent[0]['decision'] == 'YELLOW_UNAVAILABLE' and absent[1] == [7, 8, 9]
role = dict(A=[1, 2, 3, 4, 5, 6], B=[7, 8, 9], D=[])
chosen = ((1, 2, 3, 4, 7), (0, 0, 0))

for wrap in (lambda x: x, readonly, lambda x: ChainMap({}, x), lambda x: readonly(ChainMap({}, readonly(x)))):
    check('列挙時の欠落', '拒否', y.rank2, wrap(Partial(pool)))
    check('列挙時の欠落', '拒否', transfer, wrap(Partial(pool)))
    check('列挙時の欠落', '拒否', merge, wrap(Partial(role)))
    check('列挙時の欠落', '拒否', y.project, wrap(Partial(odds)))
    valid = source(pool, reversed(list(pool.items())))
    check('行の順序違い', ranks, y.rank2, valid)
    check('行の順序違い', normal, y.compare, valid, *options)
    check('行の順序違い', normal, transfer, valid)
    missing = {**pool, 8: None}
    check('明示欠測', absent, y.compare, source(missing, missing.items()), *options)
    check('明示欠測', absent, transfer, source(missing, missing.items()))
    for listed in (
        list(missing.items()),
        [(7, pool[7]), (9, pool[9])],
        [*pool.items(), (8, pool[8])],
        [(7, pool[7]), (8.0, pool[8]), (9, pool[9])],
        # ⑧の計算値だけでは、別馬に関する固定情報の違いを検出できない。
        {**pool, 8: y.project(odds, [9])['groups']['B'][8]}.items(),
        {**pool, 8: y.project({**odds, 9: 11})['groups']['B'][8]}.items(),
    ):
        table = source(pool, listed)
        check('強化順位', '拒否', y.rank2, table)
        check('末席比較', '拒否', y.compare, table, *options)
        check('転記前の停止', '拒否', transfer, table)
        check('転記前の停止', '拒否', transfer, ItemsView(table))
    check('同じ順位', chosen, merge, source(role, [(b, tuple(row)) for b, row in role.items()]))
    for listed in (
        {**role, 'B': []}.items(),
        {**role, 'B': [8, 7, 9]}.items(),
        [('A', role['A']), ('B', role['B'])],
        [*role.items(), ('B', role['B'])],
    ):
        check('統合順位', '拒否', merge, source(role, listed))
    check('同じ単勝', base, y.project, source(odds, {**odds, 8: '9.0'}.items()))
    for stale in ('9.5', None):
        check('単勝', '拒否', y.project, source(odds, {**odds, 8: stale}.items()))
    # 先頭を正しく優先した一覧なら、⑧の正式な欠測を消さない。
    overlay = Listed({8: None}, pool)
    overlay.listed = list(missing.items())
    check('上書きした欠測', absent, transfer, wrap(overlay))
    overlay.listed = list(pool.items())
    check('上書き前の一覧', '拒否', transfer, wrap(overlay))
    default = defaultdict(lambda: None, {7: pool[7]})
    guarded = Listed(default, pool)
    guarded.listed = list(pool.items())
    check('自動追記を予防', '拒否', transfer, wrap(guarded))
    assert tuple(default) == (7,)

print('結合表の登録値と項目一覧', dict(counts), '判定', sum(counts.values()), '不一致', sum(errors.values()), dict(errors))
if errors:
    raise SystemExit(1)
