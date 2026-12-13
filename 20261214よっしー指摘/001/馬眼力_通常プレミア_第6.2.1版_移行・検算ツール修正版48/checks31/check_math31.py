"""凍結帯の結合時の欠測・母数、単体値で飛び番になる固定人気を照合。"""
from collections import Counter
from decimal import Decimal, localcontext
from itertools import permutations
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit('最適化なしで実行してください')
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
import yellow_621 as y

counts, errors = Counter(), Counter()


def test(name, expected, fn, *args):
    try:
        actual = fn(*args)
    except ValueError:
        actual = '拒否'
    counts[name] += 1
    if actual != expected:
        errors[name] += 1


def test_pool(odds):
    view = y.project(odds)
    groups = view['groups']
    missing_view = y.project(odds, list(odds))
    # 帯の結合で作った全頭順位。馬番や帯の挿入順には依存しない。
    for labels in permutations(groups):
        a, b, c, d = (groups[k] for k in labels)
        test('全頭の結合順位', view['global_ranks'], y.rank2, a | b | c | d)
        a, b, c, d = (missing_view['groups'][k] for k in labels)
        test('欠測時の全頭結合', dict.fromkeys(odds), y.rank2, a | b | c | d)
    for label in y.BANDS:
        full = groups[label]
        if not full:
            continue
        order = list(reversed(full))
        args = (order, [70]*len(order), 1)
        review = y.compare(full, *args)
        for intact in (full | {}, {} | full, full | full.copy()):
            test('欠測のない結合', review, y.compare, intact, *args)
            test('欠測のない結合', view['ranks'][label], y.rank2, intact)
        for empty in (group for group in groups.values() if not group):
            for intact in (full | empty, empty | full):
                test('空帯との結合', review, y.compare, intact, *args)
                test('空帯との結合', view['ranks'][label], y.rank2, intact)
        absent = y.project(odds, list(full))['groups'][label]
        for partial in (absent | {}, {} | absent, full | absent):
            test('全頭欠測の結合', y.compare(absent, *args), y.compare, partial, *args)
            test('全頭欠測の結合', dict.fromkeys(full), y.rank2, partial)
        for missing in ([order[0]], order):
            part = y.project(odds, missing)['groups'][label]
            rebound = full.copy()
            rebound |= part
            rebound |= full
            swing = full.copy()
            swing.update(part)
            swing.update(full)
            for restored in (part | full, part | dict(full), {} | part | full,
                             full | part | full, rebound, swing):
                for fn, extra in ((y.compare, args), (y.check_pool, ()), (y.rank2, ())):
                    test('結合による欠測の穴埋め', '拒否', fn, restored, *extra)
        # 計算可能な新しい入力に置き換えても旧帯を上書きしない。
        test('入力の保存', review, y.compare, full, *args)
        cut = full | {}
        del cut[order[0]]
        test('結合後の馬番欠落', '拒否', y.rank2, cut)
        test('結合後の馬番欠落', '拒否', y.check_pool, cut)
        test('異なる固定単勝の結合', '拒否', y.rank2,
             full | y.project({h: int(odds[h]) + i + 2 for i, h in enumerate(odds)})['groups'][label])


def check_price_space():
    # 128桁で表現できる隣り合う単勝。空いた人気はどちらかの同値群だけで補える。
    with localcontext() as ctx:
        ctx.prec = 128
        for low in ('1', '2.9', '9'*128, '999.70', '1e+127'):
            if low == '9'*128:
                left, right = Decimal(low).next_minus(), Decimal(low)
            else:
                left = Decimal(low)
                right = left.next_plus()
            for first, last in permutations(range(1, 19), 2):
                valid = any(h > first or h < last for h in range(1, 19) if h not in (first,last))
                x, z = y.score(1, left), y.score(3, right)
                expected = {first: 2, last: 4} if valid else '拒否'
                test('隣接単勝の人気間隔', expected, y.rank2, {first:x, last:z})
            for r in range(3, 19):
                rows = {18: y.score(1, left), 1: y.score(r, right)}
                test('隣接単勝の補充不能', '拒否', y.rank2, rows)
                # 価格の間にもう一つ十進単勝があれば、同値順に依存せず全頭を配置できる。
                if low != '9'*128:
                    valid = {18: rows[18], 1: y.score(r, right.next_plus())}
                    expected = {18:2, 1:4} if valid[18].c > valid[1].c else {18:4, 1:2}
                    test('中間に表現可能な単勝あり', expected, y.rank2, valid)
    # 馬番③を2つの異なる人気間隔に重複して使うことはできない。
    with localcontext() as ctx:
        ctx.prec = 128
        edge = Decimal(2).next_plus()
        rows = {18:y.score(1,2), 4:y.score(3,edge), 2:y.score(4,4), 5:y.score(6,4),
                1:y.score(7,5)}
        test('重複する補充候補', '拒否', y.rank2, rows)
        # 追加の馬番①を使えるようにすれば両方の間隔を補える。
        del rows[1]
        test('異なる馬番で補充可能', sorted(rows), lambda: sorted(y.rank2(rows)))
    for h in range(1, 19):
        # 最大単勝なら後続には同値・大きな馬番しか置けない。
        row = {h:y.score(1, '9'*128)}
        for other in range(1, 19):
            if h != other:
                pool = {**row,other:None}
                test('最大単勝と他馬欠測', '拒否' if other < h else dict.fromkeys(pool),
                     y.rank2, pool)


if __name__ == '__main__':
    test_pool({1:2,2:3})
    for odds in y.parse_cases((root/'odds_15.json').read_bytes()).values():
        test_pool(odds)
    check_price_space()
    for name, total in counts.items():
        print(name, '一致', total-errors[name], '/', total, '不一致', errors[name])
    print('合計', sum(counts.values()), '不一致', sum(errors.values()))
    if sum(errors.values()):
        raise SystemExit('凍結帯の結合・単体人気で不一致あり')
