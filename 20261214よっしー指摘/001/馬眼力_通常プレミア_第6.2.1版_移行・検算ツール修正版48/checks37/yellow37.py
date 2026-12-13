"""修正版37。単勝表の重ね合わせと、強化値の上書き前の整合を照合する。"""
from collections import ChainMap, Counter, defaultdict
from dataclasses import replace
from decimal import Decimal
from pathlib import Path
import sys
from types import MappingProxyType as readonly

if not __debug__:
    raise SystemExit('最適化なしで実行してください')
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
import yellow_621 as y

counts, errors = Counter(), Counter()
REJECT = '拒否'


def check(label, expected, fn, *args):
    try:
        result = fn(*args)
    except ValueError:
        result = REJECT
    counts[label] += 1
    errors[label] += result != expected
    return result


def sample():
    odds = {h: h + 1 for h in range(1, 10)}

    def boundary(source):
        group = y.project(source)['groups']['B']
        review, order, points = y.compare(group, [7, 8, 9], [70]*3, 1)
        return review['decision'], order, points

    swap = ('SWAP', [8, 7, 9], (2520, 2692))
    for name, source, expected in (
        ('元の単勝', odds, swap),
        ('同じ単勝の重複', ChainMap({8: '9.00'}, odds), swap),
        ('小数キー8.0で10倍に変更', ChainMap({8.0: 10}, odds), REJECT),
        ('馬番⑧の単勝が2種類', ChainMap({8: 10}, odds), REJECT),
        ('無効な単勝の穴埋め', ChainMap({8: 9}, {**odds, 8: None}), REJECT),
    ):
        print('合成9頭・B帯', name, check('合成9頭の末席判定', expected, boundary, source))


def defaults():
    odds = {1: 2, 2: 3, 3: 4}
    view = y.project(odds)
    band = view['groups']['A']
    for wrap in (lambda x: x, readonly):
        for empty in (defaultdict(lambda: 4), Counter()):
            check('既定値による欠落の隠蔽', REJECT, y.project, ChainMap(wrap(empty), odds))
            check('入力の不変性', {}, dict, empty)
            empty.clear()
            check('既定値による欠落の隠蔽', REJECT, y.rank2, ChainMap(wrap(empty), band))
            check('入力の不変性', {}, dict, empty)
        for other in (defaultdict(None), defaultdict(int, odds), Counter(odds)):
            check('全馬を一意に読める結合', view, y.project, ChainMap(wrap(other), odds))


def prices(odds, view):
    ids = list(odds)
    split = len(ids) // 2
    parts = ChainMap({h: odds[h] for h in ids[split:]}, {h: odds[h] for h in ids[:split]})
    check('正常な分割・同値の単勝', view, y.project, readonly(parts))
    for h, price in odds.items():
        check('正常な分割・同値の単勝', view, y.project, ChainMap({h: str(price)}, odds))
        wrong = [float(h)] + ([True] if h == 1 else [])
        for key in wrong:
            check('真偽値・小数の馬番', REJECT, y.project, ChainMap({key: price}, odds))
        for bad in (False, None, '0.9', price + 1):
            # 手前の正しい値を読めても、下の表にある別単勝や無効値は無視できない。
            hidden = ChainMap({h: price}, {**odds, h: bad})
            check('無効または異なる単勝の混入', REJECT, y.project, readonly(ChainMap({}, hidden)))


def scores(odds, view):
    for label in y.BANDS:
        group = view['groups'][label]
        if not group:
            continue
        args = list(group), [70]*len(group), 1
        direct = {h: y.score(value.win_rank, odds[h]) for h, value in group.items()}
        before = y.compare(group, *args)
        for h, value in group.items():
            same = ChainMap(direct, {h: direct[h]})
            check('単体値の同じ行を保持', before, y.compare, same, *args)
            check('単体値の欠測を保持', dict.fromkeys(group), y.rank2, ChainMap({h: None}, direct))
            for bad in (None, y.score(value.win_rank, odds[h]+1)):
                source = readonly(ChainMap(direct, {h: bad}))
                check('単体値の欠測や別単勝を隠す結合', REJECT, y.compare, source, *args)
                check('単体値の欠測や別単勝を隠す結合', REJECT, y.rank2, source)
            faults = [False, replace(value, c=Decimal(0))]
            if len(group) > 1:
                faults.append(next(v for k, v in group.items() if k != h))
            for fault in faults:
                source = ChainMap(group, {h: fault})
                check('別馬・破損した強化値を隠す結合', REJECT, y.compare, source, *args)
                overlaid = group.copy()
                overlaid.update([(h, fault), (h, value)])
                check('上書き前の強化値と馬番の照合', REJECT, y.rank2, overlaid)
        check('元の帯を維持', before, y.compare, group, *args)


if __name__ == '__main__':
    sample()
    defaults()
    cases = y.parse_cases((root/'odds_15.json').read_bytes())
    assert len(cases) == 15 and sum(map(len, cases.values())) == 207
    for odds in cases.values():
        view = y.project(odds)
        prices(odds, view)
        scores(odds, view)
    for label, n in counts.items():
        print(label, '一致', n-errors[label], '/', n, '不一致', errors[label])
    print('合計', sum(counts.values()), '不一致', sum(errors.values()))
    if sum(errors.values()) or sum(counts.values()) != 3772:
        raise SystemExit(1)
