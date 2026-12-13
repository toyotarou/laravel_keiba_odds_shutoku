"""python3 -B checks48/yellow48.py 展開先　固定後の欠測を既知行に記録し、表示加工による属性脱落も検出。"""
from collections import Counter
from pathlib import Path
import sys

if len(sys.argv) != 2 or not __debug__:
    raise SystemExit('python3 -B checks48/yellow48.py 展開先')
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
import yellow_621 as y

counts, errors = Counter(), Counter()
REJECT = object()


def check(label, expected, fn, *args):
    try:
        actual = fn(*args)
    except ValueError:
        actual = REJECT
    counts[label] += 1
    if actual != expected:
        errors[label] += 1


def record(source, h, method):
    target = source.copy()
    if method == '代入':
        target[h] = None
    elif method == '後から別馬を転記':
        target.clear()
        target.update({h: None})
        target.update({k: source[k] for k in source if k != h})
    elif method == '共有元の行を含む更新':
        target.update(source)
        target.update({h: None})
    elif method == '結合':
        target = source | {h: None}
    elif method == '複数の欠測':
        target |= {h: None}
        target[next(k for k in source if k != h)] = None
    else:
        raise AssertionError(method)
    return target


def later_missing(prices, label, horses, methods, copies):
    source = y.project(prices)['groups'][label]
    order = list(source)
    args = (order, [70]*len(order), 1)
    control = y.compare(source, *args)
    expected = ({'incumbent': order[0], 'challenger': order[1],
                 'decision': 'YELLOW_UNAVAILABLE'}, order, ())
    for h in horses:
        for method in methods:
            target = record(source, h, method)
            check('欠測は保留', expected, y.compare, target, *args)
            check('元表の順位を保持', control, y.compare, source, *args)
            check('元表に欠測を持ち込まない', True, all,
                  (not source[k].missing for k in source))
            for copy in copies:
                rows = copy(target)
                check('転記先も保留', expected, y.compare, rows, *args)
                # 実際の運用では帯の copy() を使う。ここでは、少なくとも1行の
                # 既知行が残る場合に、その行から他馬の欠測上書きを検出できるか調べる。
                for k in target:
                    if target[k] is None:
                        rows[k] = source[k]
                check('別計算による穴埋めを拒否', REJECT, y.compare, rows, *args)
                check('不正な順位を拒否', REJECT, y.rank2, rows)


odds = {h:h+1 for h in range(1,10)}
base = y.project(odds)['groups']['B']
assert y.compare(base, [7,8,9], [70]*3, 1)[0]['decision'] == 'SWAP'
later_missing(odds, 'B', [8],
              ('代入', '後から別馬を転記', '共有元の行を含む更新', '結合', '複数の欠測'),
              (dict, lambda g: dict(g.items()), lambda g: {**g}, lambda g: g.copy()))

# 欠測の通知が先でも後でも、転記元の正常な順位と、転記先の保留を区別する。
for prices in y.parse_cases((root/'odds_15.json').read_bytes()).values():
    for label, group in y.project(prices)['groups'].items():
        if label in y.BANDS and len(group) >= 2:
            later_missing(prices, label, group, ('共有元の行を含む更新',), (dict,))

# ⑨が不適格でも強化順位の母数は3頭。⑦76点、⑧70点なら末席は⑦。
args = ([7,8], [76,70], 1)
check('固定3頭', ({'incumbent':7, 'challenger':8, 'decision':'KEEP'},
                [7,8], (2736,2692)), y.compare, base, *args)
# 単体値による比較実験では、2頭分の計算例も従来どおり使える。
direct = {h:y.score(h, odds[h]) for h in (7,8)}
check('単体2頭', ({'incumbent':7, 'challenger':8, 'decision':'SWAP'},
                [8,7], (1368,1432)), y.compare, direct, *args)
for key in ('frozen', 'missing'):
    if key == 'frozen':
        damaged = dict(base.items())
        del damaged[9]
    else:
        damaged = dict(y.project(odds, [8])['groups']['B'].items())
    for v in damaged.values():
        if v is not None:
            del vars(v)[key]
    if key == 'missing':
        damaged[8] = base[8]
    check('履歴欄が脱落した比較表', REJECT, y.compare, damaged, *args)
    check('履歴欄が脱落した順位表', REJECT, y.rank2, damaged)
    check('履歴欄が脱落した単独行', REJECT, y.compare_values, damaged[7], base[8])
    # 帯の複製時に空の既定値を復活させてはならない。
    broken = base.copy()
    del vars(broken[7])[key]
    check('複製時の既定値復活を防止', REJECT, broken.copy)
    check('行転記時の既定値復活を防止', REJECT, dict, broken.items())

print('強化値 判定', sum(counts.values()), '不一致', sum(errors.values()))
if errors:
    raise SystemExit(1)
