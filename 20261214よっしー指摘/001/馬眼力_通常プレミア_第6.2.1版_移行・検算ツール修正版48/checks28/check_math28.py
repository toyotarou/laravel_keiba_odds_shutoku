"""修正版28。凍結済みの順位、配分表、動的な順位表を検査する。python3 -B checks28/check_math28.py 展開先"""
from collections import Counter, UserDict
from dataclasses import replace
from decimal import Decimal
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
import quota_checks as q
import yellow_621 as y

stats = Counter()
errors = Counter()


def reject(name, fn, *args):
    stats[name] += 1
    try:
        fn(*args)
    except ValueError:
        return
    errors[name] += 1


def quotas():
    modes = {4: ('310', '220', '211'), 5: ('410', '320', '221'),
             6: ('420', '321', '321'), 7: ('520', '331', '331')}
    for goal, rows in modes.items():
        n = {4: 8, 5: 13, 6: 15, 7: 18}[goal]
        for mode, text in enumerate(rows):
            expected = tuple(map(int, text))
            for row in product(range(goal + 1), repeat=3):
                if sum(row) != goal:
                    continue
                table = {goal: [list(row) for _ in range(3)]}
                if row != expected:
                    reject('同じ合計で異なる配分の拒否', q.allocate, table, n, mode)
                else:
                    adjusted = (2, 2, 0) if n == 8 and mode == 2 else expected
                    assert q.allocate(table, n, mode) == (goal, adjusted, 0)
                    stats['正しい配分表'] += 1
    firsts = set()
    for n, mode in product(range(19), range(3)):
        goal, row, _ = q.allocate(q.BASE, n, mode)
        firsts.add(row)
        for first in (row, list(row)):
            assert tuple(q.second(first, 5)) == (row[0] - max(0, goal - 5), *row[1:])
            stats['正常な役割枠'] += 1
        for cap in (4, 6, 7):
            reject('2nd上限違いの拒否', q.second, row, cap)
    for row in product(range(9), repeat=3):
        if 1 <= sum(row) <= 8 and row not in firsts:
            reject('成立しない固定時1st枠の拒否', q.second, row, 5)


class MovingList(list):
    """最初の読出しで元データの控えを返したあと、次の台帳に切り替える。"""
    def __init__(self, rows, update):
        super().__init__(rows)
        self.update = update

    def __iter__(self):
        old = tuple(super().__iter__())
        self[:] = self.update
        return iter(old)


class Inconsistent(UserDict):
    def __init__(self, role, rows):
        super().__init__(role)
        self.rows = rows

    def items(self):
        return iter(self.rows)


def merge():
    prices = y.parse_cases((root/'odds_15.json').read_bytes())
    for odds in prices.values():
        ids = list(odds)
        if len(ids) < 17:
            continue
        for m in range(3):
            quota = q.allocate(q.BASE, len(ids), m)[1]
            one = dict(A=ids[:6], B=ids[6:12], D=ids[12:16])
            for label, rows in one.items():
                others = [h for h in ids if h not in rows]
                for wrong in others:
                    for gone in ([], [rows[1], rows[1]]):
                        expected = q.merge_example(ids, [one], quota, gone, mode=m)
                        temp = {**one, label: MovingList(rows, [wrong, *rows[1:]])}
                        try:
                            selected, shortage = q.merge_example(ids, [temp], quota, gone, mode=m)
                        except ValueError:
                            selected, shortage = (), None
                        name = '順位表更新時の統合結果維持'
                        stats[name] += 1
                        errors[name] += (selected, shortage) != expected
                        if wrong in ids[16:]:
                            stats['うち参考馬混入防止'] += 1
                            errors['うち参考馬混入防止'] += wrong in selected
                parts = [(b, hs) for b, hs in one.items() if b != label]
                for items in (parts, [*one.items(), (label, rows)]):
                    reject('順位表の欠落・重複の拒否', q.merge_example, ids, [Inconsistent(one, items)], quota)


def rankings():
    prices = y.parse_cases((root/'odds_15.json').read_bytes())
    for odds in prices.values():
        view = y.project(odds)
        groups = view['groups']
        all_rows = {h: row for pool in groups.values() for h, row in pool.items()}
        for order in (list(odds), list(odds)[::-1]):
            assert y.rank2({h: all_rows[h] for h in order}) == view['global_ranks']
            stats['全頭の強化順位'] += 1
        for h in odds:
            z = {**all_rows, h: None}
            assert y.rank2(z) == dict.fromkeys(odds)
            stats['全体の欠測判定'] += 1
            reject('全体の強化値不一致の拒否', y.rank2, {**all_rows, h: replace(all_rows[h], c=Decimal(0))})
        if groups['REF']:
            for pool in (groups['REF'], dict(groups['REF'])):
                reject('REFだけの順位を拒否', y.rank2, pool)
        for label in y.BANDS:
            pool = groups[label]
            assert y.rank2(pool) == y.rank2(dict(pool)) == view['ranks'][label]
            stats['帯の強化順位'] += 1
            for h in pool:
                missing = y.project(odds, [h])['groups'][label]
                assert y.rank2(missing) == dict.fromkeys(pool)
                stats['帯の欠測判定'] += 1
                short = pool.copy()
                del short[h]
                reject('帯の母数変更の拒否', y.rank2, short)
                if short:
                    reject('帯の母数変更の拒否', y.rank2, dict(short))
                altered = {**pool, h: replace(pool[h], c=Decimal(0))}
                reject('帯の強化値不一致の拒否', y.rank2, altered)
    # 凍結前の単体用の任意の2頭は従来どおり比較可能。
    assert y.rank2({8: y.score(6, 20), 12: y.score(9, 22)}) == {8: 4, 12: 2}


if __name__ == '__main__':
    quotas()
    merge()
    rankings()
    for name, total in stats.items():
        print(name, '一致', total - errors[name], '/', total, '不一致', errors[name])
    if sum(errors.values()):
        raise SystemExit('凍結済みの順位・配分・統合で不一致あり')
