"""修正版39。既定値で隠れる強化値・順位・配分と転記前の行検査。"""
from collections import ChainMap, Counter, defaultdict
from collections.abc import ItemsView
from itertools import product
from pathlib import Path
import sys
from types import MappingProxyType as readonly

root = Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else Path(__file__).resolve().parents[1]
sys.path.insert(0, str(root))
import quota_checks as q
import yellow_621 as y

if not __debug__:
    raise SystemExit('最適化を外してください')
counts, errors = Counter(), Counter()
REJECT = '拒否'


def check(name, want, fn, *args):
    counts[name] += 1
    try:
        result = fn(*args)
    except ValueError:
        result = REJECT
    if result != want:
        errors[name] += 1
        if errors[name] == 1:
            print(name, '期待', want, '実際', result)


class Missing(dict):
    def __missing__(self, key):
        return None


class Rows(dict):
    def items(self):
        return iter([*super().items(), (8, None)])


def verdict(full, source, action):
    target = full.copy()
    if action == '直接':
        target = source
    elif action == '更新':
        target.update(source)
    elif action == '行':
        target.update(source.items())
    elif action == '読取専用の行':
        target |= ItemsView(readonly(source))
    elif action == '結合':
        target = target | source
    decision, selected, _ = y.compare(target, [7, 8, 9], [70]*3, 1)
    return decision['decision'], selected


def passthrough(v):
    return v


def band():
    odds = {h:h+1 for h in range(1,10)}
    full = y.project(odds)['groups']['B']
    usual = ('SWAP', [8, 7, 9])
    check('通常のB帯', usual, verdict, full, full, '直接')
    check('⑧の正当な欠測', ('YELLOW_UNAVAILABLE', [7, 8, 9]), verdict,
          full, y.project(odds,[8])['groups']['B'], '直接')
    for outer, inner, action in product((passthrough, readonly), (passthrough, readonly),
                                        ('直接', '更新', '行', '読取専用の行', '結合')):
        rem = {7: full[7], 9: full[9]}
        for label, front, expected in (
            ('未登録馬を欠測とする表', Missing(rem), REJECT),
            ('欠測を自動記入する表', defaultdict(lambda: None, rem), REJECT),
            ('既定値が0の表', Counter(rem), REJECT),
            ('実際の行の重複', Rows(rem), REJECT),
            ('通常の分割', rem, usual),
            ('既定値を使わない重複', Missing(full), usual),
        ):
            source = outer(ChainMap(inner(front), full))
            check(label, expected, verdict, full, source, action)
            check('転記元の馬番保持', tuple(rem) if expected == REJECT or front is rem else tuple(full),
                  tuple, front)
    for wrap in (passthrough, readonly):
        default = defaultdict(lambda:full[8], {7:full[7],9:full[9]})
        check('見掛け上正常な既定値', REJECT, verdict, full, ChainMap(wrap(default),full), '読取専用の行')
        check('自動追記の防止', (7,9), tuple, default)


def quotas():
    for n, seats, want in ((9, (3,2,0), (1,2,3,7,8)), (18, (3,3,1), (1,2,3,7,8,9,13))):
        horses = list(range(1,n+1))
        expected = (want, (0,0,0))
        base = {'A':horses[:6], 'B':horses[6:12], 'D':horses[12:16]}
        for wrap, shape in product((passthrough, readonly), (passthrough, readonly)):
            for mask in range(8):
                chosen = {b:v for i,(b,v) in enumerate(base.items()) if mask & (1 << i)}
                for make in (lambda d: defaultdict(list,d), Counter):
                    front = make(chosen)
                    role = wrap(ChainMap(shape(front), base))
                    check('統合順位を隠す表' if mask!=7 else '統合順位の全行明示',
                          REJECT if mask!=7 else expected, q.merge_example, horses, [role], seats)
                    check('統合元の不変性', chosen, dict, front)
                first = defaultdict(list, chosen)
                rest = {b:v for b,v in base.items() if b not in first}
                role = wrap(ChainMap(rest, shape(first), base))
                check('先頭の辞書で補った順位', expected, q.merge_example, horses, [role], seats)
        goal = sum(seats)
        for wrap in (passthrough, readonly):
            for bad in ([17], [7,7], [7.0,8,9], [8,7,9], [True], [], None):
                role = wrap(ChainMap(base, {'B':bad}))
                check('同じ役の別順位・別帯を隠す重複', REJECT, q.merge_example, horses, [role], seats)
            for bad in (True, 1.0):
                table = wrap(ChainMap({bad:seats}, {1:seats}))
                check('整数と同値の異種モード', REJECT, q.allocate, {goal:table}, n, 1)
            table = wrap(ChainMap({float(goal):q.BASE[goal]}, {goal:q.BASE[goal]}))
            check('整数と同値の異種目標', REJECT, q.allocate, table, n, 1)
        for wrap, by_mode in product((passthrough, readonly), (True, False)):
            key, val = (1, seats) if by_mode else (goal, q.BASE[goal])
            for kind in ('未登録', '隠れ', '明示'):
                table = defaultdict(lambda: val)
                if kind == '明示':
                    table[key] = val
                before = dict(table)
                arg = wrap(table if kind == '未登録' else ChainMap(table,{key:val}))
                arg = {goal:arg} if by_mode else arg
                check('未登録・隠れ配分' if kind!='明示' else '明示した配分',
                      REJECT if kind!='明示' else (goal,seats,0), q.allocate, arg, n, 1)
                check('配分表の不変性', before, dict, table)


if __name__ == '__main__':
    band()
    quotas()
    for label, total in counts.items():
        print(label, '一致', total-errors[label], '/', total)
    print('合計', sum(counts.values()), '不一致', sum(errors.values()))
    if sum(errors.values()):
        raise SystemExit(1)
