"""python3 -B check_market22.py 展開先
保存単勝の欠損を取消扱いしないことと、固定済みの強化値だけが欠けた場合の影響範囲を確認。
"""
from pathlib import Path
from copy import deepcopy
from collections import Counter
from itertools import combinations
import json
import sys
if not __debug__: raise SystemExit('最適化なしで実行してください')
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root))
from yellow_621 import parse_cases, project
raw=(root/'odds_15.json').read_bytes()
data=parse_cases(raw)
count=Counter()
for row in json.loads(raw):
    order=row['rank_order']
    odds=data[row['race_id']]
    assert order==list(odds)
    initial=project(odds)
    for h in order:
        for kind in ('omitted','null','blank','below_one'):
            bad=deepcopy(row)
            if kind=='omitted':
                del bad['win6_by_horse'][str(h)]
            else:
                bad['win6_by_horse'][str(h)]={'null':None,'blank':'','below_one':'0.9'}[kind]
            try:parse_cases(json.dumps([bad]))
            except ValueError:count['rejected_'+kind]+=1
            else:raise AssertionError((row["race_id"],h,kind))
    groups={'A':order[:6],'B':order[6:12],'D':order[12:16]}
    for pair in combinations(order,2):
        obj=project(odds,missing=iter([*pair,*pair]))
        assert obj['count']==len(order)-2 and obj['pop']==initial['pop']
        assert obj['top'] is None and obj['global_ranks']==dict.fromkeys(order)
        assert obj['reason']=='INCOMPLETE'
        for b,hs in groups.items():
            if set(hs).intersection(pair):
                assert obj['ranks'][b]==dict.fromkeys(hs) and obj['valid_counts'][b]==0
            else:
                assert obj['ranks'][b]==initial['ranks'][b] and obj['valid_counts'][b]==len(hs)
        count['two_missing_values']+=1
        if set(pair)<=set(order[16:]):count['ref_only']+=1
print("保存単勝",len(data),"レース",sum(map(len,data.values())),"頭")
print(dict(count))
assert all(count['rejected_'+kind]==207 for kind in ('omitted','null','blank','below_one'))
assert count['two_missing_values']==1381 and count['ref_only']==2
print("全件一致。未取得の単勝と計算後の強化値欠測は別に検査。")
