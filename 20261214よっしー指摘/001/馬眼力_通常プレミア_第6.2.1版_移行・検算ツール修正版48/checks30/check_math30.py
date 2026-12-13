"""単体順位の人気順、強化値の直接比較、固定後の欠測の回帰試験。"""
from collections import Counter
from dataclasses import replace
from decimal import Decimal as D
from fractions import Fraction as F
from itertools import combinations
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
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
    except (ArithmeticError, IndexError, KeyError, TypeError, AttributeError):
        check(name, False)
    else:
        check(name, False)


def direct():
    # 帯をまたぐ一部の馬だけでも単勝の低い順、同値は馬番の小さい順と矛盾しない。
    for a, b in combinations(range(1, 19), 2):
        for first, second in ((2, 3), (2, 2)):
            x, z = y.score(a, first), y.score(b, second)
            rows = {b: z, a: x}
            sign = int(x.c < z.c) - int(x.c > z.c)
            check('単体値の正常な抜粋順位', y.rank2(rows) == {a: 3 + sign, b: 3 - sign})
        for rows in ({a: y.score(a, 2), b: y.score(a, 3)},
                     {a: y.score(a, 3), b: y.score(b, 2)},
                     {b: y.score(a, 2), a: y.score(b, 2)}):
            reject('単体値の重複人気・単勝順逆転・同値順逆転を拒否', y.rank2, rows)
            k = next(h for h in range(1, 19) if h not in rows)
            reject('他馬が欠測でも既知馬間の矛盾を拒否', y.rank2, {**rows, k: None})
        if b - a > 1:
            reject('同値の間に入れる馬番の不足を拒否', y.rank2, {1: y.score(a, 2), 2: y.score(b, 2)})
    for rank in range(2, 19):
        reject('同値の間に入れる馬番の不足を拒否', y.rank2, {rank - 1: y.score(rank, 1)})
        check('単体値の正常な抜粋順位', y.rank2({rank: y.score(rank, 1)}) == {rank: 2})
    # 同値群が2組あり、どちらにも同じ馬番③しか割り当てられない。
    reject('同値の間に入れる馬番の不足を拒否', y.rank2,
           {1: y.score(1, 3), 4: y.score(3, 3), 2: y.score(4, 4), 5: y.score(6, 4)})
    rows = {1: y.score(1, 3), 4: y.score(3, 3), 2: y.score(4, 4), 6: y.score(6, 4)}
    check('単体値の正常な抜粋順位', set(y.rank2(rows)) == set(rows))


def scalar(odds, view):
    fixed = {h: v for g in view['groups'].values() for h, v in g.items()}
    for h, value in fixed.items():
        other = next(v for k, v in fixed.items() if h != k)
        for v in (value, y.score(value.win_rank, odds[h])):
            check('強化値2頭の直接比較', y.compare_values(v, other) ==
                  int(v.c > other.c) - int(v.c < other.c))
            for change in (dict(p=F(1, 2)), dict(c=D(0)), dict(ratio=v.ratio/1000),
                           dict(win_rank=True), dict(frozen=tuple(reversed(value.frozen)))):
                bad = replace(v, **change)
                for pair in ((bad, other), (other, bad)):
                    reject('直接比較で元データとの不整合を拒否', y.compare_values, *pair)


def unavailable(odds, view):
    for label in y.BANDS:
        full = view['groups'][label]
        if not full:
            continue
        order = list(full)
        args = (order, [70]*len(order), 1)
        for h in full:
            part = y.project(odds, [h])['groups'][label]
            status = 'NO_BOUNDARY' if len(part) == 1 else 'YELLOW_UNAVAILABLE'
            check('欠測の比較保留と順位未確定', y.compare(part, *args)[0]['decision'] == status
                  and y.rank2(part) == dict.fromkeys(part))
            # 辞書へ変換した場合にも、未変更の既知馬があれば欠測の指定を照合できる。
            copies = [part.copy()]
            if len(part) > 1:
                copies.append(dict(part))
            for pool in copies:
                pool[h] = full[h]
                for fn, params in ((y.compare, args), (y.rank2, ()), (y.check_pool, ())):
                    reject('明示した欠測を別計算で補う操作を拒否', fn, pool, *params)
        lost = y.project(odds, order)['groups'][label].copy()
        lost.update(full)
        for fn, params in ((y.compare, args), (y.rank2, ()), (y.check_pool, ())):
            reject('全頭欠測の帯への別計算混入を拒否', fn, lost, *params)
        # 参考馬だけの欠測は、どの帯の比較も変えない。
        if view['groups']['REF']:
            ref = y.project(odds, list(view['groups']['REF']))['groups'][label]
            check('参考馬だけ欠測した帯の判定維持', y.compare(full, *args) == y.compare(ref, *args))


if __name__ == '__main__':
    direct()
    for odds in y.parse_cases((root/'odds_15.json').read_bytes()).values():
        view = y.project(odds)
        scalar(odds, view)
        unavailable(odds, view)
    for name, total in counts.items():
        print(name, '一致', total - errors[name], '/', total, '不一致', errors[name])
    print('合計', sum(counts.values()), '不一致', sum(errors.values()))
    if sum(errors.values()):
        raise SystemExit('単体順位・強化値の照合・固定後の欠測で不一致あり')
