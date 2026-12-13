"""修正版32。4帯の結合順と更新方法、固定単勝・欠測・馬番の上書きを検査する。"""
from collections import Counter
from copy import deepcopy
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
    errors[name] += actual != expected


def all_bands():
    for n in range(19):
        odds = {18-i: i+2 for i in range(n)}
        for missing in ((), [18], list(odds)) if n >= 2 else ((), [18]) if n else ((),):
            view = y.project(odds, missing)
            groups = view['groups']
            for order in permutations(groups):
                for op in ('|', '|=', 'update'):
                    merged = groups[order[0]].copy()
                    for label in order[1:]:
                        if op == '|':
                            merged = merged | groups[label]
                        elif op == '|=':
                            merged |= groups[label]
                        else:
                            merged.update(groups[label])
                    test('0〜18頭・全結合順 ' + op, view['global_ranks'], y.rank2, merged)
                    if 1 <= n <= 6:
                        args = (list(odds), [70]*n, 1)
                        expected = y.compare(groups['A'], *args)
                        test('1〜6頭・空帯を含む末席比較 ' + op, expected, y.compare, merged, *args)
            # 結合元を変更しない。0頭でもREFだけを帯の比較に使うことはできない。
            for label in y.BANDS:
                test('結合元を保持', view['ranks'][label], y.rank2, groups[label])
            test('REFだけの順位を拒否', '拒否', y.rank2, groups['REF'])


def updates(odds):
    view = y.project(odds)
    different = y.project({h: i + 1001 for i, h in enumerate(odds)})
    for label in y.BANDS:
        full = view['groups'][label]
        if not full:
            continue
        ordered = list(reversed(full))
        args = (ordered, [70]*len(ordered), 1)
        changed = different['groups'][label]
        for h in full:
            part = y.project(odds, [h])['groups'][label]
            by_row = full.copy()
            by_row[h] = part[h]
            via_items = full.copy()
            via_items.update(part.items())
            via_default = full.copy()
            del via_default[h]
            via_default.setdefault(h)
            for pool in (by_row, via_items, via_default, deepcopy(part), full | dict(part)):
                test('欠測のままなら有効', y.compare(part, *args), y.compare, pool, *args)
                test('欠測した帯の順位は未確定', dict.fromkeys(full), y.rank2, pool)
                pool.update(full)
                test('欠測の上書きを拒否', '拒否', y.compare, pool, *args)
                test('欠測の上書きを拒否', '拒否', y.rank2, pool)
            duplicate = full.copy()
            duplicate.update([(h, None), (h, full[h])])
            for pool in (duplicate, dict(part) | full):
                test('連続更新による欠測の消失を拒否', '拒否', y.check_pool, pool)
            for wrong in ([float(h), True] if h == 1 else [float(h)]):
                alias = full.copy()
                alias[wrong] = full[h]
                rows = full.copy()
                rows.update([(wrong, full[h])])
                for pool in (alias, rows, full | {wrong: full[h]}):
                    test('馬番と同値の真偽値・小数キーを拒否', '拒否', y.compare, pool, *args)
            temp = full.copy()
            temp[h] = changed[h]
            temp[h] = full[h]
            for pool in (temp, dict(changed) | full, full | dict(changed) | full):
                test('異なる凍結単勝の上書きを拒否', '拒否', y.rank2, pool)
            restored = full.copy()
            original = restored.pop(h)
            restored[h] = original
            test('同じ値を戻す操作は有効', y.compare(full, *args), y.compare, restored, *args)
        for other in y.BANDS:
            if other == label or not view['groups'][other]:
                continue
            cleared = full.copy()
            cleared.clear()
            test('削除した帯を空帯と誤認しない', '拒否', y.rank2, cleared | view['groups'][other])


if __name__ == '__main__':
    all_bands()
    updates({1: 2, 2: 3})
    for odds in y.parse_cases((root/'odds_15.json').read_bytes()).values():
        updates(odds)
    for name, total in counts.items():
        print(name, '一致', total-errors[name], '/', total, '不一致', errors[name])
    print('合計', sum(counts.values()), '不一致', sum(errors.values()))
    if sum(errors.values()):
        raise SystemExit('凍結帯の結合順・上書き時の照合で不一致あり')
