"""python3 -B verification/rev45_states.py 展開先
5系統の各3状態と、7点・合計を同時に固定した設定を移行する。入力は合成。
外部の原本やAIの回答は使わない。
"""
from collections import Counter
from itertools import product
from pathlib import Path
import sys

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit(__doc__)
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / 'checks35'))
from schema_extra import template, DIALECT_CASES, R24, V62
from patch_ref import patch

names = ('ability', 'market', 'gap', 'win_place', 'similar_value')
limits = dict(H1=26, H2=17, H3=12, H4=11, H5=6, V2=10, V5=4)
d = next(d for d in DIALECT_CASES if '2020-12' in d[0])
stats = Counter()
for n, states in enumerate(product(('DATA_MISSING', 'NO_SUPPORT', 'SUPPORTED'), repeat=5)):
    status = dict(zip(names, states))
    pts = dict.fromkeys(limits)
    for family, k in zip(names, ('H1', 'H2', 'H3', 'H5', 'H4')):
        if status[family] != 'DATA_MISSING':
            pts[k] = int(status[family] == 'SUPPORTED')
    # 本人の能力ありで価格あり、類似成績の代わりに複勝両端ありも含む。
    pts['V2'] = None if pts['H1'] is None or n % 4 == 0 else 0
    pts['V5'] = None if pts['H4'] is None and n % 2 == 0 else 0
    cap = sum(limits[k] for k, v in pts.items() if v is not None)
    total = sum(v for v in pts.values() if v is not None)
    for recovery in (False, True):
        doc = template(d, V62 if recovery else R24, recovery)
        row = doc['properties']['horses']['items']['properties']
        row['family_review'] = {'properties': {f:{'properties':{'status':{'const':s}}} for f,s in status.items()}}
        for k,v in pts.items():
            row['scores']['properties'][k] = {'const':v}
        for k,v in (('observed_cap',cap), ('observed_sum',total), ('score_status','complete' if cap==86 else 'partial'),
                    ('total_score',total if cap==86 else None)):
            row[k].update({'const':v})
        try:
            patch(doc, recovery=recovery, strict=True)
        except ValueError as err:
            print('要確認', states, recovery, pts, err)
            raise
        stats['復旧' if recovery else '通常'] += 1
assert stats == {'通常':243, '復旧':243}
print('各3状態の5系統、7項目の既知点・欠測と要約を同時に固定', dict(stats), '計486設定、作成可否の不一致 0')
