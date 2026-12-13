"""python3 -B verification/rev47_saved.py 展開先
保存された固定人気の全馬を1頭ずつ欠測させる。点数・Tier・欠測は検査用の仮定。
登録と一覧の矛盾を見逃す、または正しい欠測で別の帯まで変わると終了値1。
"""
from collections import ChainMap, Counter
from pathlib import Path
import sys

if len(sys.argv)!=2 or not __debug__:
    raise SystemExit(__doc__)
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root))
import yellow_621 as y
import quota_checks as q


class Filtered(dict):
    """登録してある1頭だけが一覧と表示件数から消えた状態を再現する。"""
    def __init__(self, source, horse):
        super().__init__(source)
        self.shown={k:v for k,v in source.items() if k!=horse}
    def __len__(self):
        return len(self.shown)
    def __iter__(self):
        return iter(self.shown)
    def items(self):
        return self.shown.items()


races=y.parse_cases((root/'odds_15.json').read_text(encoding='utf-8'))
assert len(races)==15 and sum(map(len,races.values()))==207
stats=Counter()
for race,prices in races.items():
    healthy=y.project(prices)
    for h in prices:
        subset=Filtered(prices,h)
        assert h in subset and h not in list(subset)
        try:
            y.project(subset)
        except ValueError:
            stats['単勝の不一致を検出']+=1
        else:
            stats['単勝の見逃し']+=1
        data=y.project(prices,[h])
        assert data['count']==len(prices)-1 and data['top'] is None
        assert data['pop']==healthy['pop'] and all(k is None for k in data['global_ranks'].values())
        stats['正しい欠測']+=1
        for key in 'ABD':
            pool=healthy['groups'][key]
            if h not in pool:
                assert data['ranks'][key]==healthy['ranks'][key]
                stats['他帯の順位保持']+=1
                continue
            assert data['ranks'][key]==dict.fromkeys(pool)
            order=sorted(pool)
            overlay=ChainMap(Filtered({h:None},h),pool)
            assert overlay[h] is None
            for mode in range(3):
                first=q.allocate(q.BASE,len(prices),mode)[1]
                for seats in (first,q.second(first,5)):
                    count=seats['ABD'.index(key)]
                    if not 0<count<len(order):
                        continue
                    args=(order,[70]*len(order),count)
                    result,kept,_=y.compare(data['groups'][key],*args)
                    assert result['decision']=='YELLOW_UNAVAILABLE' and kept==order
                    stats['正当な保留']+=1
                    try:
                        _,selected,_=y.compare(overlay,*args)
                    except ValueError:
                        stats['欠測の不一致を検出']+=1
                    else:
                        stats['欠測の見逃し']+=1
                        if kept[:count]!=selected[:count]:
                            stats['保留時と候補が異なる']+=1
print('保存15レース・207頭。各1頭の欠測を仮定、両役3モード、対象帯は全馬同点・同Tier。')
print(dict(stats))
assert stats['正しい欠測']==stats['単勝の不一致を検出']+stats['単勝の見逃し']==207
assert stats['正当な保留']==stats['欠測の不一致を検出']+stats['欠測の見逃し']>0
raise SystemExit(int(bool(stats['欠測の見逃し'] or stats['単勝の見逃し'])))
