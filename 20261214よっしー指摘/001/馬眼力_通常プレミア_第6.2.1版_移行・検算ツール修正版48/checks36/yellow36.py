"""修正版36。読取専用の帯・重ねた辞書と、固定馬番を残した取消後の配分を照合。"""
from collections import ChainMap, Counter
from itertools import product
from pathlib import Path
import sys
from types import MappingProxyType as readonly

if not __debug__:
    raise SystemExit('最適化なしで実行してください')
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
import quota_checks as q
import yellow_621 as y

counts, errors = Counter(), Counter()
REJECT = object()


def check(name, expected, fn, *args):
    try:
        actual = fn(*args)
    except ValueError:
        actual = REJECT
    counts[name] += 1
    errors[name] += actual != expected


def updated(base, source):
    result = base.copy()
    result.update(source)
    return result


def verify(prices):
    view = y.project(prices)
    groups = view['groups']
    other = y.project({h: 2000+r for r, h in enumerate(prices)}, list(prices))['groups']
    for b in y.BANDS:
        full = groups[b]
        args = list(full), [70]*len(full), min(1, len(full))
        for obj in (readonly(full), full.items().mapping, ChainMap(full), readonly(ChainMap(full))):
            check('正常な読取専用の帯と単一の表', view['ranks'][b], y.rank2, obj)
            check('正常な読取専用の帯と単一の表', None, y.check_pool, obj)
            check('正常な読取専用の帯と単一の表', y.compare(full, *args), y.compare, obj, *args)
        if not full:
            continue
        h = next(iter(full))
        absent = y.project(prices, [h])['groups'][b]
        check('通常の辞書に残っている欠測行の上書き', REJECT, y.rank2,
              ChainMap(dict(full), dict(absent)))
        check('通常の辞書に残っている欠測行の上書き', REJECT, y.compare,
              readonly(ChainMap(dict(full), dict(absent))), *args)
        check('通常の辞書に残っている欠測行を維持', dict.fromkeys(full), y.rank2,
              ChainMap(dict(absent), dict(full)))
        controls = (ChainMap(absent, full), readonly(ChainMap(absent, full)),
                    updated(full, ChainMap(absent, full).items()))
        for obj in controls:
            check('欠測を維持した場合の順位', dict.fromkeys(full), y.rank2, obj)
            check('欠測を維持した場合の判定', y.compare(absent, *args), y.compare, obj, *args)
        for name, hidden in (('欠測を隠す上書き', absent), ('別単勝の全欠測', other[b])):
            layer = ChainMap(full, hidden)
            check(name, REJECT, y.rank2, layer)
            for src in (layer, layer.items(), readonly(layer), readonly(layer).items(),
                        ChainMap({}, readonly(layer))):
                written = updated(full, src)
                check(name, REJECT, y.compare, written, *args)
                check(name, REJECT, y.check_pool, written)
            alias = full.copy()
            alias.update(ChainMap(alias, hidden))
            check(name, REJECT, y.rank2, alias)
            check('結合前の行と優先順を維持', full[h], alias.get, h)
        for label in groups:
            if label == b:
                continue
            erased = groups[label].copy()
            erased.clear()
            layered = ChainMap(full, erased)
            if groups[label]:
                check('1帯の全件削除', REJECT, y.rank2, layered)
                check('1帯の全件削除', REJECT, y.compare, full | layered, *args)
                check('1帯の全件削除', REJECT, y.compare, updated(full, layered.items()), *args)
            else:
                check('当初から空の帯', view['ranks'][b], y.rank2, layered)
                check('当初から空の帯', y.compare(full, *args), y.compare, full | layered, *args)
    for labels in ('ABD', 'DBA'):
        obj = ChainMap(*(groups[b] for b in labels), groups['REF'])
        check('帯の結合による全頭順位', view['global_ranks'], y.rank2, obj)
    for mode in range(3):
        ids = list(prices)
        for count in (0, 1, 2, len(ids)):
            removed = ids[:count]
            live = ids[count:]
            caps = tuple(sum(h in g for h in live) for g in groups.values())
            target, quota, short = q.reference(caps, mode)
            check('取消再通知・目標・枠・不足', (target, quota, short), q.allocate,
                  q.BASE, len(ids), mode, list(range(1, len(removed)+1))*2)
            order = {b: list(groups[b]) for b in y.BANDS}
            wanted = tuple(h for b, seats in zip(y.BANDS, quota)
                           for h in [h for h in order[b] if h in live][:seats])
            check('全適格馬のうち参考馬と取消馬を除いて統合', (wanted, (0, 0, 0)),
                  q.merge_example, ids, [order], quota, removed*2)


if __name__ == '__main__':
    # 7番人気から9番人気は8、9、10倍。仮の素点は全馬70、同Tier、1枠。
    odds = {h: h+1 for h in range(1, 10)}
    full = y.project(odds)['groups']['B']
    partial = y.project(odds, [8])['groups']['B']
    args = ([7, 8, 9], [70]*3, 1)
    for label, pool in [('全馬の値あり', full), ('⑧が欠測', partial),
                        ('⑧の欠測を別計算で上書き', updated(full, ChainMap(full, partial)))]:
        try:
            review, order, _ = y.compare(pool, *args)
            result = (review['decision'], order)
        except ValueError:
            result = '拒否'
        print('9頭の合成例 B帯', label, result)
        expected = {'全馬の値あり': ('SWAP', [8, 7, 9]), '⑧が欠測': ('YELLOW_UNAVAILABLE', [7, 8, 9]),
                    '⑧の欠測を別計算で上書き': '拒否'}[label]
        check('9頭の合成例', expected, lambda: result)
    for n in range(19):
        verify({18-i: i+1 for i in range(n)})
    for prices in y.parse_cases((root/'odds_15.json').read_bytes()).values():
        verify(prices)
    for flags in product((False, True), repeat=7):
        marks = {k: limit if flag else None for (k, limit), flag in zip(y.CAPS.items(), flags)}
        subtotal = sum(v or 0 for v in marks.values())
        want = dict(score_status='complete' if all(flags) else 'partial',
                    total_score=86 if all(flags) else None, observed_sum=subtotal, observed_cap=subtotal)
        check('7項目の欠測全パターン', want, y.summary, marks)
    for name, count in counts.items():
        print(name, '一致', count-errors[name], '/', count, '不一致', errors[name])
    print('合計', sum(counts.values()), '不一致', sum(errors.values()))
    if sum(errors.values()):
        raise SystemExit(1)
