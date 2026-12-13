"""python3 -B verification/rev43_boundary.py 展開先
保存単勝で末席を比較。比較のため全頭の基礎点・V小計・Tierは同じと仮定する。
馬番、単勝以外は合成。異常表の拒否が1件でも漏れれば終了値1。
"""
from pathlib import Path
import sys
from collections import Counter
if len(sys.argv) != 2 or not __debug__:
    raise SystemExit(__doc__)
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root))
import yellow_621 as y
import quota_checks as q


class CachedRows(dict):
    def items(self):
        return self.cached.items()


races=y.parse_cases((root/'odds_15.json').read_text(encoding='utf8'))
assert len(races)==15 and sum(map(len,races.values()))==207
stats=Counter()
for rid,prices in races.items():
    data=y.project(prices)
    for mode in range(3):
        n,first,missing=q.allocate(q.BASE,len(prices),mode)
        assert not missing
        for role,allocation in [('1st',first),('2nd',q.second(first,5))]:
            for b,seats in zip('ABD',allocation,strict=True):
                pool=data['groups'][b]
                if not 0<seats<len(pool):
                    continue
                order=sorted(pool)
                *_,i,j=order[:seats+1]
                args=(order,[70]*len(pool),seats)
                expected='SWAP' if data['ranks'][b][i]>data['ranks'][b][j] else 'KEEP'
                normal,selected,_=y.compare(pool,*args)
                assert normal['decision']==expected
                assert selected[seats-1] == (j if expected=='SWAP' else i)
                stats['正常'+expected]+=1
                genuine=pool.copy()
                genuine[j]=None
                empty,base,_=y.compare(genuine,*args)
                assert empty['decision']=='YELLOW_UNAVAILABLE' and base==order
                stats['正当な欠測']+=1
                # この1頭だけ本体の値が欠測。項目一覧には更新前の値が残っている。
                case=CachedRows(genuine)
                case.cached=dict(pool.items())
                assert case[j] is None and dict(case.items())[j] is not None
                try:
                    result,ranking,_=y.compare(case,*args)
                except ValueError:
                    status='停止'
                else:
                    status=result['decision']
                stats['登録と一覧の矛盾'+status]+=1
                if rid=='20261108-5-05-2-11' and b=='B' and mode==1:
                    print(rid,role,'混戦 B帯','基礎順',order,'末席',i,'次点',j,
                          '正常',expected,'候補',selected[:seats],
                          '欠測',empty['decision'],'候補',base[:seats],'矛盾時',status)
                assert case[j] is None and pool[j] is not None
print('保存15レース、3モード、2役、末席と次点のある帯のみ',dict(stats))
assert stats['正常SWAP']+stats['正常KEEP']==stats['正当な欠測']>0
if stats['登録と一覧の矛盾停止'] != stats['正当な欠測']:
    raise SystemExit(1)
