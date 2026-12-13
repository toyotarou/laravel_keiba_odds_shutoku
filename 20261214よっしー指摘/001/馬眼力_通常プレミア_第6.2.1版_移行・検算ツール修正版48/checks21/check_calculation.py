"""同梱の全頭評価と末席、取消後の配分を別計算と比較する。
python3 -B check_calculation.py 修正版20の展開先
乱数種を固定した合成入力。実レースの予想成績は集計しない。
"""
import sys
from pathlib import Path
if not __debug__:
    raise SystemExit('最適化なしで実行してください')
sys.path.insert(0, str(Path(sys.argv[1]).resolve()))
from random import Random
from fractions import Fraction as F
from decimal import Decimal as D
from collections import Counter
import quota_checks as q
import yellow_621 as y
rng = Random(20261213)
M = [3.2, 4.6, 6.3, 8.4, 10.9, 14.3, 16.3, 20.2, 24.9, 29.3, 38.0, 55.1, 71.4, 81, 118.75, 146.05, 153.55, 197.2]
P = [31 / 52, 21 / 52, 19 / 52, 15 / 52] + [11 / 51] * 2 + [5 / 26] * 4 + [5 / 52] + [11 / 156] * 3 + [1 / 23] * 4


# p は 0 始まりの固定人気。
def seg(p):
    return 'A' if p < 6 else 'B' if p < 12 else 'D' if p < 16 else 'REF'


def score(i, v):
    return 100 / (1 + (1 / P[i] - 1) * (float(v) / M[i]) ** 1.102903301455)


stats = Counter()
for n in range(1, 19):
    for trial in range(20):
        nums = rng.sample(range(1, 19), n)
        values = {h: D(rng.randint(10, 2000)) / 10 for h in nums}
        if trial == 0:
            values = {h: D(10) for h in nums}
        if trial == 1:
            values = {h: D(str(M[i])) for i, h in enumerate(nums)}
        if trial == 2:
            values = {h: D(str(M[i])) * 2 for i, h in enumerate(nums)}
        ids = sorted(nums, key=lambda h: (values[h], h))
        calc = y.project({h: values[h] for h in ids})
        rc = {h: score(i, values[h]) for i, h in enumerate(ids)}
        groups = {b: [h for i, h in enumerate(ids) if seg(i) == b] for b in ['A', 'B', 'D', 'REF']}
        stats['cases'] += 1
        for group, hs in groups.items():
            for h in hs:
                assert abs(float(calc['groups'][group][h].c) - rc[h]) < 1e-12
                stats['values'] += 1
            if len(hs) <= 1 or group == 'REF':
                continue
            for num in [1, 2, 3, 4, 5]:
                # 同順位は平均順位の2倍で表す。
                pos = {h: 1 + sum((2 * (rc[t] - rc[h] > 1e-12) + (abs(rc[t] - rc[h]) < 1e-12) for t in hs)) for h in hs}
                assert pos == calc['ranks'][group]
                order = hs.copy()
                rng.shuffle(order)
                quota = rng.randrange(1, len(order))
                scores = sorted(rng.sample(range(87), len(order)), reverse=True)
                weights = [F(90 * s, 86) + F(10 * (len(order) - F(pos[h], 2)), len(order) - 1) for h, s in zip(order, scores)]
                should_swap = weights[quota] > weights[quota - 1]
                r, new, _ = y.compare(calc['groups'][group], order, scores, quota)
                assert (r['decision'] == 'SWAP') == should_swap
                if should_swap:
                    order[quota - 1], order[quota] = (order[quota], order[quota - 1])
                assert new == order
                stats[r['decision']] += 1
        for mode in (0, 1, 2):
            for _ in range(2):
                gone = rng.sample(ids, rng.randrange(0, n + 1))
                left = [h for h in ids if h not in gone]
                # 配分文字列は左から A・B・D。各組は本命・混戦・荒れの順。
                base_q = {
                    1: ('100', '100', '100'),
                    2: ('200', '200', '200'),
                    3: ('300', '300', '300'),
                    4: ('310', '220', '211'),
                    5: ('410', '320', '221'),
                    6: ('420', '321', '321'),
                    7: ('520', '331', '331'),
                    0: ('000', '000', '000')
                }
                target = min(len(left), 4) if len(left) < 9 else 5 if len(left) < 14 else 6 if len(left) < 16 else 7
                qs = dict(zip('ABD', map(int, base_q[target][mode])))
                cap = {b: sum((h in left for h in groups[b])) for b in 'ABD'}
                for b, move in [('D', 'BA'), ('B', 'DA'), ('A', 'BD')]:
                    while qs[b] > cap[b]:
                        qs[b] -= 1
                        for targetb in move:
                            if qs[targetb] < cap[targetb]:
                                qs[targetb] += 1
                                break
                # 一度取り消した馬について同じ通知をもう一度混ぜる。
                rem = [1 + ids.index(h) for h in gone] * 2
                rng.shuffle(rem)
                test = q.allocate(q.BASE, n, mode, rem)
                assert test == (target, tuple(qs.values()), target - sum(qs.values())), test
                stats['allocation'] += 1
assert stats['cases'] == 360 and stats['values'] == 3420 and (stats['allocation'] == 2160)
assert stats['SWAP'] + stats['KEEP'] == 3300
print('OK', dict(stats))
