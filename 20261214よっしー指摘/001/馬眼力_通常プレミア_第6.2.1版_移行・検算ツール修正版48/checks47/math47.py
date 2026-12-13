"""辞書の登録行と列挙結果、帯の複製・結合後の表示加工を照合する。"""
from collections import ChainMap, Counter, OrderedDict, UserDict
from copy import copy
from pathlib import Path
from types import MappingProxyType as readonly
import sys

if len(sys.argv) != 2 or not __debug__:
    raise SystemExit('python3 -B checks47/math47.py 展開先')
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
import quota_checks as q
import yellow_621 as y

counts, errors = Counter(), Counter()
REJECT = object()


def check(label, expected, fn, *args):
    try:
        actual = fn(*args)
    except ValueError:
        actual = REJECT
    except AttributeError:
        # 旧版の必須項目欠落時は、通常の入力不正とは異なる例外で中断した。
        actual = 'AttributeError'
    counts[label] += 1
    if actual != expected:
        errors[label] += 1


def filtered(stored, shown):
    # 項目一覧・反復・件数が同じ抽出結果を返す。キー指定では登録行を参照する。
    class View(base):
        def __iter__(self):
            return iter(self.shown)

        def __len__(self):
            return len(self.shown)

        def items(self):
            return self.shown.items()

    data = View(stored)
    data.shown = shown
    return wrap(data)


def merge(table):
    return q.merge_example(list(odds), [table], (4, 1, 0), mode=0)


def transfer(source):
    dst = pool.copy()
    try:
        dst.update(source)
    except ValueError:
        assert y.compare(dst, *options) == normal
        raise
    return y.compare(dst, *options)


odds = {h: h + 1 for h in range(1, 10)}
view = y.project(odds)
pool = view['groups']['B']
options = ([7, 8, 9], [70] * 3, 1)
normal = y.compare(pool, *options)
absent = y.compare(y.project(odds, [8])['groups']['B'], *options)
assert normal[0]['decision'] == 'SWAP' and normal[1] == [8, 7, 9]
assert absent[0]['decision'] == 'YELLOW_UNAVAILABLE' and absent[1] == [7, 8, 9]
role = dict(A=list(range(1, 7)), B=[7, 8, 9], D=[])
selected = ((1, 2, 3, 4, 7), (0, 0, 0))
for base in (dict, OrderedDict, UserDict):
    for wrap in (lambda x: x, readonly, lambda x: readonly(ChainMap({}, x))):
        check('正しい単勝', view, y.project, filtered(odds, odds))
        check('単勝の行を非表示', REJECT, y.project,
              filtered(odds, {h: o for h, o in odds.items() if h != 8}))
        # 8.0 と 8、True と 1 は通常の辞書で同じキーとみなされる。
        for key, alias in ((8, 8.0), (1, True)):
            stored = {alias if h == key else h: o for h, o in odds.items()}
            check('馬番の型を変換', REJECT, y.project, filtered(stored, odds))
        for stored, shown in (({8: None}, {}), ({8.0: None}, {8: None})):
            source = ChainMap(filtered(stored, shown), pool)
            check('欠測馬の順位', REJECT, y.rank2, source)
            check('欠測馬の比較', REJECT, y.compare, source, *options)
            check('欠測馬の転記', REJECT, transfer, source)
        check('正当な欠測', absent, y.compare, ChainMap(filtered({8: None}, {8: None}), pool), *options)
        check('正しい順位', selected, merge, filtered(role, role))
        check('別の順位を非表示', REJECT, merge, ChainMap(filtered({'B': [8, 7, 9]}, {}), role))
        check('余分な参考帯を非表示', REJECT, merge, filtered({**role, 'REF': []}, role))
        check('モードの型を変換', REJECT, q.allocate,
              {5: filtered({True: (3, 2, 0)}, {1: (3, 2, 0)})}, 9, 1)
        check('正常な配分', (5, (3, 2, 0), 0), q.allocate,
              {5: filtered({1: (3, 2, 0)}, {1: (3, 2, 0)})}, 9, 1)

# OrderedDict の正しい並べ替えは、内部への格納順と一致しなくても受け入れる。
ordered = OrderedDict(reversed(list(odds.items())))
for horse in odds:
    ordered.move_to_end(horse)
check('単勝の正当な並べ替え', view, y.project, ordered)

for prices in (odds, {h: h + 1 for h in range(1, 19)}):
    for label in y.BANDS:
        expected = y.project(prices)
        group = expected['groups'][label]
        if not group:
            continue
        horse = list(group)[1]
        args = (list(group), [70] * len(group), 1)
        before = y.compare(group, *args)
        for clone in (copy, lambda t: t.copy(), lambda t: t | {}, lambda t: {} | t,
                      lambda t: t | {horse: t[horse]}, lambda t: t | t):
            for edit_source in (False, True):
                src = y.project(prices)['groups'][label]
                dst = clone(src)
                edited, untouched = (src, dst) if edit_source else (dst, src)
                vars(edited[horse])['c'] = format(edited[horse].c, '.6f')
                check('編集した行は拒否', REJECT, y.compare, edited, *args)
                check('別表の順位を保持', expected['ranks'][label], y.rank2, untouched)
                check('別表の末席を保持', before, y.compare, untouched, *args)
        broken = group.copy()
        del vars(broken[horse])['c']
        check('必須値の欠落', REJECT, y.rank2, broken)

for key in ('win_rank', 'ratio', 'p', 'c'):
    value = y.score(8, 9)
    del vars(value)[key]
    check('単体値の必須項目欠落', REJECT, y.compare_values, value, y.score(7, 8))

print('登録キーと帯の複製 判定', sum(counts.values()), '不一致', sum(errors.values()))
if errors:
    print(dict(errors), file=sys.stderr)
    raise SystemExit(1)
