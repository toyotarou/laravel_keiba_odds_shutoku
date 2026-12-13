"""python3 -B verification/rev44_chain.py 展開先
保存単勝を使用。Tier・基礎点・V小計を同じと置き、基礎順は馬番順。
登録値と項目一覧が食い違う結合表の2方向を同じ候補で比較する。"""
from collections import ChainMap, Counter
from pathlib import Path
import sys

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit(__doc__)
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
import yellow_621 as y
import quota_checks as q


class Combined(ChainMap):
    def __init__(self, registered, listed):
        super().__init__({}, registered)
        self.listed = listed

    def items(self):
        return self.listed.items()


def trial(registered, listed, args):
    source = Combined(registered, listed)
    try:
        review, ranking, _ = y.compare(source, *args)
        return review['decision'], ranking
    except ValueError:
        return '停止', []


def main():
    races = y.parse_cases((root/'odds_15.json').read_text(encoding='utf-8'))
    assert len(races)==15 and sum(map(len,races.values()))==207
    results = Counter()
    for race, prices in races.items():
        data = y.project(prices)
        for mode in range(3):
            _, first, missing = q.allocate(q.BASE, len(prices), mode)
            assert not missing
            for role, seats in [('1st', first),('2nd', q.second(first,5))]:
                for band,k in zip('ABD', seats, strict=True):
                    pool = data['groups'][band]
                    order = sorted(pool)
                    if not 0 < k < len(order):
                        continue
                    i,j = order[k-1:k+1]
                    args = (order, [70]*len(order), k)
                    changed = data['ranks'][band][i] > data['ranks'][band][j]
                    normal, picked = trial(pool, pool, args)
                    assert normal == ('SWAP' if changed else 'KEEP') and picked[k-1] == (j if changed else i)
                    results[normal] += 1
                    absent = pool.copy()
                    absent[j] = None
                    assert trial(absent, absent, args) == ('YELLOW_UNAVAILABLE', order)
                    results['正当な欠測で保留'] += 1
                    for where,a,b in [('登録のみ欠測',absent,pool), ('一覧のみ欠測',pool,absent)]:
                        assert (a[j] is None) != (b[j] is None)
                        outcome, _ = trial(a, b, args)
                        results[where + '・' + outcome] += 1
                        assert absent[j] is None and pool[j] is not None
                        if race == '20261108-5-05-2-11' and mode == 1 and band == 'B':
                            print(race,role,'混戦B帯',i,'対',j,'正常',normal,picked[:k],'欠測',order[:k],where,outcome)
    print('保存15レース・3モード・2役',dict(results))
    assert results['SWAP']+results['KEEP']==results['正当な欠測で保留']==212
    if results['登録のみ欠測・停止']!=212 or results['一覧のみ欠測・停止']!=212:
        raise SystemExit(1)


if __name__ == '__main__':
    main()
