"""修正版27。検算入力・凍結時の単勝と馬番・役割枠の回帰試験。"""
from collections import Counter, UserDict
import json
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
import quota_checks as qc
import yellow_621 as y


def reject(fn, *args):
    try:
        fn(*args)
    except ValueError:
        return "拒否"
    except (KeyError, IndexError, AttributeError, TypeError):
        return "想定外例外"
    return "誤受理"


def id_tests():
    invalid = ('\u200b', '\x00', '\u2060', '\ufeff', '\u0301', '\u3099', '\u115f',
               '\u1160', '\u2800', '\u3164', '\uffa0', '\u3000\u200d\n',
               '\ud800', '\udfff', 'R\ud800', '\udfff R')
    valid = ('0', 'R', ' R ', 'R\u200b', '東京１１Ｒ', '馬\U0001f40e')
    counts = Counter()
    for base in (dict(win6_by_horse={'18': '3.20'}, rank_order=[18]),
                 dict(win6_by_horse={}, rank_order=[], status='NO_RUNNERS')):
        for rid in invalid:
            counts[reject(y.parse_cases, json.dumps([dict(base, race_id=rid)]))] += 1
        races = y.parse_cases(json.dumps([dict(base, race_id=rid) for rid in valid]))
        assert tuple(races) == valid
        assert all(list(odds) == base['rank_order'] for odds in races.values())
    print('通常・0頭のレースID　異常', dict(counts), '正常なIDを原文どおり保持', 2*len(valid))
    return counts['拒否'] == len(invalid)*2


class Table(UserDict):
    """同じ馬番が複数行に現れる等、対の列とキーの列が一致しない場合。"""
    def __init__(self, pairs):
        super().__init__({1: 3, 2: 4})
        self.pairs = pairs

    def items(self):
        return iter(self.pairs)


def snapshot_tests():
    counts = Counter()
    tables = [Table(rows) for rows in (
        [(1, 2), (1, 3), (2, 4)], [(1, 3), (1, 4)], [(True, 3), (2, 4)],
        [(1, 3), (3, 4)], [(1, 3)], [(1, 3), (2, 4), (19, 5)])]
    for table in tables + [None, [], '']:
        counts[reject(y.project, table)] += 1
    print('単勝表・馬番列の形式不正', dict(counts))

    def notifications(table, horse):
        # 欠測を読んでいる間に、呼出元の台帳から1頭消えても人気を詰めない。
        table.pop(next(reversed(table)))
        yield horse
        yield horse

    saved = y.parse_cases((root/'odds_15.json').read_bytes())
    checked = same = rejected = 0
    for odds in saved.values():
        assert y.project(UserDict(odds)) == y.project(odds)
        for h in odds:
            table = odds.copy()
            try:
                actual = y.project(table, notifications(table, h))
            except ValueError:
                rejected += 1
            else:
                same += actual == y.project(odds, [h])
            checked += 1
    assert checked == 207
    print('欠測・再通知中も元の固定人気と強化順位の判定を維持', same, '/', checked,
          '誤拒否', rejected, '結果相違', checked - same - rejected)
    return same == checked and counts['拒否'] == len(tables) + 3


def quota_tests():
    invalid = [
        ((3, True, 0), 5), ((3.0, 1, 0), 5), ((3, 1, False), 5),
        ((3, -1, 0), 5), ((0, 6, 0), 5), ({1: 'A', 2: 'B', 3: 'D'}, 5),
        ((3, 1, 0), 5.0), ((3, 1, 0), True), ((3, 1, 0), None),
    ]
    roles = Counter(reject(qc.second, first, limit) for first, limit in invalid)
    rows = [(3, True, 0), (3, 1, False), (3, 1.0, 0), (3.0, 1, 0), (3, 1),
            (3, 1, 0, 1), (3, 1, 0, -1), (2, 1, 0), (3, -1, 2)]
    tables = [{4: [row]} for row in rows] + [{}, {4: []}, {4: None}]
    bases = Counter(reject(qc.allocate, table, 8, 0) for table in tables)
    valid = independent = 0
    for n in range(19):
        for mode in range(3):
            goal, first, shortage = qc.allocate(qc.BASE, n, mode)
            assert shortage == 0
            first_list = list(first)
            for v in (first, first_list):
                second = qc.second(v, 5)
                assert tuple(second) == (min(5, goal) - sum(first[1:]), *first[1:])
                assert all(type(k) is int and k >= 0 for k in second)
                valid += 1
                if isinstance(second, list):
                    second[0] += 1
            independent += tuple(first_list) == first
    print('不正な基本配分', dict(bases), '不正な役割枠', dict(roles),
          '正常な0〜18頭・3モード・2形式', valid, '1stと2ndの独立', independent, '/ 57')
    return roles['拒否'] == len(invalid) and bases['拒否'] == len(tables) and independent == 57


def cancel_tests():
    def notifications(roles, h):
        for role in roles:
            for order in role.values():
                if h in order:
                    order.remove(h)
        yield h
        yield h

    saved = y.parse_cases((root/'odds_15.json').read_bytes())
    frozen = list(saved['20261108-5-05-2-11'])
    roles = [dict(A=[9, 4, 5], B=[14, 17, 16], D=[15, 18]),
             dict(A=[7, 8, 2, 5, 9, 4], B=[14, 17, 16], D=[18, 15])]
    expected = ((7, 4, 8, 14, 17, 16, 15), (0, 0, 0))
    assert qc.merge_example(frozen, roles, (3, 3, 1), [9]) == expected
    result = qc.merge_example(frozen, roles, (3, 3, 1), notifications(roles, 9))
    print('保存例に仮の順位を付けた9番取消後の統合', result[0], '期待値', expected[0])
    checked = same = 0
    for odds in saved.values():
        frozen = list(odds)
        for r, h in enumerate(frozen, 1):
            for mode in range(3):
                one = dict(A=frozen[:6], B=frozen[6:12], D=frozen[12:16])
                roles = [one, {b: order[::-1] for b, order in one.items()}]
                quota = qc.allocate(qc.BASE, len(odds), mode, [r])[1]
                before = qc.merge_example(frozen, roles, quota, [h], mode=mode)
                current = qc.merge_example(frozen, roles, quota, notifications(roles, h), mode=mode)
                same += before == current
                checked += 1
    print('取消通知中に台帳を更新しても統合順・欠員が一致', same, '/', checked)
    return result == expected and same == checked == 621


if __name__ == '__main__':
    if not all([id_tests(), snapshot_tests(), quota_tests(), cancel_tests()]):
        raise SystemExit('検算入力・凍結記録・配分の不一致あり')
