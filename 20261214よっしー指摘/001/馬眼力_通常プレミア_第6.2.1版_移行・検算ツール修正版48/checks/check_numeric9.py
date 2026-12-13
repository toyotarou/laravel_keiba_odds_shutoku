"""単勝の下限と固定人気。帯だけでの比較を、上位の馬を加えた全頭入力と照合する。"""
import json
import sys
from decimal import Decimal as D
from itertools import permutations
from pathlib import Path

if not __debug__:
    raise SystemExit("試験時に -O は使用できません")
sys.dont_write_bytecode = True
root = Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else Path(__file__).resolve().parents[1]
sys.path.insert(0, str(root))
import yellow_621 as y


def run():
    accepted = rejected = near = 0
    tiny = '1.' + '0' * 126 + '1'
    for label, first in [('A', 1), ('B', 7), ('D', 13)]:
        for h, j in permutations(range(1, 19), 2):
            # 上位馬には、帯の2頭を除く最小の馬番と最低単勝を割り当てる。
            # これでも人気が違えば、他の馬番やより高い単勝では成立しない。
            before = [k for k in range(1, 19) if k not in (h, j)][:first-1]
            for price, second in [('1.0', '1.0'), ('1.00', '2.0'), (tiny, '2.0')]:
                if price == second and h > j:
                    continue  # 帯内だけの同値逆転は従来の検査対象
                full = {**dict.fromkeys(before, '1.0'), h: price, j: second}
                order = sorted(full, key=lambda k: (D(full[k]), k))
                direct = {j: y.score(first + 1, second), h: y.score(first, price)}
                args = ([h, j], [69, 66], 1)
                if order != before + [h, j]:
                    assert label in ('B', 'D') and D(price) == 1
                    try:
                        y.compare(direct, *args)
                    except ValueError:
                        rejected += 1
                    else:
                        raise AssertionError(f'成立しない固定人気を受理 {label} {full}')
                    continue
                case = dict(race_id='R', win6_by_horse=full, rank_order=order)
                odds = y.parse_cases(json.dumps([case]))['R']
                pool = y.project(odds)['groups'][label]
                assert y.compare(direct, *args) == y.compare(pool, *args)
                accepted += 1
                near += int(price == tiny)
    assert (accepted, rejected, near) == (1746, 549, 918)
    print(f'単勝1倍で成立しない固定人気{rejected}件を拒否。正常{accepted}件'
          f'（うち1倍をわずかに上回る{near}件）で直接比較と全頭入力が一致　合格')


if __name__ == '__main__':
    run()
