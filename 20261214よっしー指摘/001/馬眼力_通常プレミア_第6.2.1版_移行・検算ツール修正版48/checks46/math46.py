"""強化値の表示・転記後も、同じ単勝の再計算と判定が未編集の値を使うかを確認。"""
from collections import Counter
from decimal import Decimal as D
from pathlib import Path
import sys

if len(sys.argv) != 2 or not __debug__:
    raise SystemExit('python3 -B checks46/math46.py 展開先')
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
import yellow_621 as y

counts = Counter()
errors = Counter()
REJECT = object()


def check(label, expected, fn, *args):
    try:
        actual = fn(*args)
    except ValueError:
        actual = REJECT
    counts[label] += 1
    if actual != expected:
        errors[label] += 1


def reset():
    y._score.cache_clear()
    y.compare_values.cache_clear()


def boundary(odds):
    pool = y.project(odds)['groups']['B']
    review, selected, points = y.compare(pool, [7, 8, 9], [70, 70, 70], 1)
    return review['decision'], selected, points


# 書き出し先で表示用Cを整形したり、M/Oを百分率と取り違えて変更したりしたとき、
# 編集した行そのものは照合で拒否し、別の呼出しの計算結果は保つ。
odds = {h:h+1 for h in range(1, 19)}
for r, price in odds.items():
    for field in ('表示文字列', '強化値', '倍率比'):
        reset()
        original = y.project(odds)
        expected = original['groups'][y.band(r)][r]
        exported = y.score(r, price)
        partner = y.score(2, 3) if r == 1 else y.score(1, 2)
        y.compare_values(exported, partner)
        data = vars(exported)
        if field == '表示文字列':
            data['c'] = format(exported.c, '.6f')
        elif field == '強化値':
            data['c'] = D(0)
        else:
            data['ratio'] /= 100
        # score単体の照合では倍率比から単勝を復元する。凍結済みの馬行は元の単勝を使う。
        check('編集済みの単体値を拒否', REJECT, y.compare_values, exported, partner)
        check('編集前の凍結値を維持', original['global_ranks'], y.rank2,
              {h:v for group in original['groups'].values() for h,v in group.items()})
        check('同値の単勝で再計算', expected, y.score, r, str(price)+'.00')
        check('全頭計算を維持', original, y.project, odds)

reset()
nine = {h:h+1 for h in range(1, 10)}
swap = ('SWAP', [8, 7, 9], (2520, 2692))
check('編集前の末席', swap, boundary, nine)
row = vars(y.score(8, 9))
row['ratio'] /= 100
row['c'] = D(0)
check('編集後の末席', swap, boundary, nine)
reset()
for prices in y.parse_cases((root/'odds_15.json').read_bytes()).values():
    expected = y.project(prices)
    for rank, value in enumerate(prices.values(), 1):
        row = vars(y.score(rank, value))
        row['c'] = format(row['c'], '.6f')
    check('保存単勝を表示後に再計算', expected, y.project, prices)
    reset()
print('判定', sum(counts.values()), '不一致', sum(errors.values()), dict(counts), dict(errors))
if errors:
    raise SystemExit(1)
