"""単体値と凍結値の整合、馬番表の一対一対応、取消後の残数検算。"""
from collections import Counter, UserDict
from dataclasses import replace
from decimal import Decimal
from fractions import Fraction
from itertools import combinations, product
from pathlib import Path
import sys
from types import MappingProxyType

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
import quota_checks as q
import yellow_621 as y

counts, errors = Counter(), Counter()


def check(name, ok):
    counts[name] += 1
    if not ok:
        errors[name] += 1


def reject(name, fn, *args):
    try:
        fn(*args)
    except ValueError:
        check(name, True)
    except (ArithmeticError, KeyError, IndexError, TypeError, AttributeError):
        check(name, False)
    else:
        check(name, False)


def standalone():
    # 単体の2頭の組合せは帯をまたいでもよい。C は照合用で順位付けに使用しない。
    cases = y.parse_cases((root/'odds_15.json').read_bytes())
    for odds in cases.values():
        view = y.project(odds)
        direct = {h: y.score(r, o) for r, (h, o) in enumerate(odds.items(), 1)}
        for d in (direct, UserDict(direct), MappingProxyType(direct)):
            check('単体の全頭順位と固定時順位の一致', y.rank2(d) == view['global_ranks'])
        for a, b in combinations(odds, 2):
            i, j = (view['global_ranks'][h] for h in (a, b))
            sign = int(i > j) - int(i < j)
            check('帯を問わない単体の2頭順位', y.rank2({a: direct[a], b: direct[b]}) ==
                  {a: 3 + sign, b: 3 - sign})
        for h, v in direct.items():
            check('単体の欠測で全体順位は保留', y.rank2({**direct, h: None}) == dict.fromkeys(odds))
            # 比率だけの破損で順位が変わる。値が1頭でも、他馬に欠測があっても検査する。
            faults = (dict(c=Decimal('0')), dict(ratio=v.ratio / 1000), dict(ratio=Fraction(0)),
                      dict(p=Fraction(1)), dict(win_rank=0), dict(win_rank=19))
            for change in faults:
                broken = replace(v, **change)
                for rows in ({h: broken}, {**direct, h: broken}, {**dict.fromkeys(odds), h: broken}):
                    reject('単体の強化値・固定人気の不一致を拒否', y.rank2, rows)
    for odds in ('1', '9' * 128, '1.' + '0'*126 + '1', Decimal('1e127')):
        for r in (1, 7, 13, 17, 18):
            check('表現可能な境界単勝', y.rank2({18: y.score(r, odds)}) == {18: 2})
    values = {1: y.score(1, 2), 2: y.score(2, 3)}
    assert y.rank2(values) == {1: 2, 2: 4}
    reject('順位が逆転する比率の不一致を拒否', y.rank2,
           {**values, 1: replace(values[1], ratio=Fraction(1, 1000))})


class Rows(dict):
    """馬番の一覧とは別に行データを取得する表を模す。"""
    def __init__(self, pool, pairs):
        super().__init__(pool)
        self.pairs = pairs

    def items(self):
        return iter(self.pairs)


def mappings():
    for n, b in ((6, 'A'), (12, 'B'), (16, 'D')):
        group = y.project({i: i+1 for i in range(1, n+1)})['groups'][b]
        pairs = list(group.items())
        ids = list(group)
        args = (ids, [70] * len(ids), 1)
        correct = Rows(group, pairs[::-1])
        check('正常な行順変更', y.rank2(correct) == y.rank2(group))
        check('正常な行順変更', y.compare(correct, *args) == y.compare(group, *args))
        for rows in (pairs[:-1], pairs + pairs[:1], [pairs[1], *pairs[1:]],
                     [(float(ids[0]), pairs[0][1]), *pairs[1:]], [*pairs[1:], (18, pairs[0][1])]):
            altered = Rows(group, rows)
            for fn, options in ((y.rank2, ()), (y.check_pool, ()), (y.compare, args)):
                reject('馬番の重複・欠落・型違い・行不一致を拒否', fn, altered, *options)


def capacities():
    groups = (range(1, 7), range(7, 13), range(13, 17), range(17, 19))
    for counts4 in product(*(range(len(g)+1) for g in groups)):
        removed = [r for g, count in zip(groups, counts4) for r in g[count:]]
        for mode in range(3):
            expected = q.allocate(q.BASE, 18, mode, removed)
            check('取消後の4区分残数と配分', q.reference(counts4, mode) ==
                  q.reference(list(counts4), mode) == expected)
    for i, g in enumerate(groups):
        for wrong in (-1, len(g)+1, True, False, 1.0, None):
            caps = [6, 6, 4, 2]
            caps[i] = wrong
            reject('不正な残数・区分数・モードを拒否', q.reference, caps, 1)
    for caps in ((6, 6, 4), (6, 6, 4, 2, 0), bytes((6,6,4,2)), {0: 6, 1: 6, 2: 4, 3: 2}):
        reject('不正な残数・区分数・モードを拒否', q.reference, caps, 1)
    for mode in (-1, 3, False, True, 1.0, None):
        for caps in ((6, 6, 4, 2), (0, 0, 0, 0)):
            reject('不正な残数・区分数・モードを拒否', q.reference, caps, mode)


if __name__ == '__main__':
    standalone()
    mappings()
    capacities()
    for name, total in counts.items():
        print(name, '一致', total - errors[name], '/', total, '不一致', errors[name])
    if sum(errors.values()):
        raise SystemExit('単体順位・馬番表・残数検算に不一致あり')
