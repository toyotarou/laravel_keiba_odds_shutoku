"""修正版33。固定後に帯ごと消えた場合と、もともと空の帯へ行を集める場合を区別する。"""
from collections import Counter
from copy import deepcopy
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit('最適化なしで実行してください')
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
import yellow_621 as y

counts, errors = Counter(), Counter()


def check(name, expected, fn, *args):
    try:
        actual = fn(*args)
    except ValueError:
        actual = '拒否'
    counts[name] += 1
    errors[name] += actual != expected


def remaining_band(view):
    groups = view['groups']
    for b in y.BANDS:
        kept = groups[b]
        if not kept:
            continue
        args = (list(kept), [70] * len(kept), 1)
        for other in groups.values():
            if not other or other is kept:
                continue
            cleared = other.copy()
            cleared.clear()
            # 同じ馬番が残っても、一方の帯ごと消えれば元来の1帯とは異なる。
            after = kept | other
            rows = kept.copy()
            rows.update(other.items())
            for h in other:
                del after[h]
                rows.pop(h)
            for case, pools in (
                    ('結合前に1帯を削除', (kept | cleared, cleared | kept)),
                    ('結合後に1帯を削除', (after, rows, deepcopy(after)))):
                for pool in pools:
                    check(case + '・順位拒否', '拒否', y.rank2, pool)
                    check(case + '・末席比較拒否', '拒否', y.compare, pool, *args)
                    check(case + '・帯検査拒否', '拒否', y.check_pool, pool)
            # 削除を取り消して同じ凍結値をすべて戻せば、全体順位が元に戻る。
            after.update(other)
            for part in groups.values():
                after |= part
            check('同じ凍結表を復元', view['global_ranks'], y.rank2, after)


def initially_empty(view):
    for empty in view['groups'].values():
        if empty:
            continue
        for b in y.BANDS:
            rows = view['groups'][b]
            if not rows:
                continue
            args = (list(rows), [70] * len(rows), 1)
            expected = y.compare(rows, *args)
            individual = empty.copy()
            for h in reversed(rows):
                individual[h] = rows[h]
            pairs = empty.copy()
            pairs.update(rows.items())
            for pool in (individual, pairs, empty | rows, rows | empty):
                check('空帯へ全馬を集めた順位', view['ranks'][b], y.rank2, pool)
                check('空帯へ全馬を集めた末席比較', expected, y.compare, pool, *args)
                del pool[next(iter(rows))]
                check('空帯へ集めた後の欠落拒否', '拒否', y.rank2, pool)


if __name__ == '__main__':
    saved = y.parse_cases((root / 'odds_15.json').read_bytes())
    for odds in [*saved.values(), *({18-i: i+1 for i in range(n)} for n in range(1, 19))]:
        for missing in ((), list(odds), list(odds)[::2]):
            view = y.project(odds, missing)
            remaining_band(view)
            initially_empty(view)
    for name, count in counts.items():
        print(name, '一致', count - errors[name], '/', count, '不一致', errors[name])
    print('合計', sum(counts.values()), '不一致', sum(errors.values()))
    if sum(errors.values()):
        raise SystemExit('凍結馬の欠落、空帯での行収集の検査に不一致あり')
