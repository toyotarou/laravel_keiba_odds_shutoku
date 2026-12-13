"""python3 -B verification/rev48_roundtrip.py 展開先 php
保存単勝と合成回答で、設定検証・両役の凍結照合・通常／復旧・統合を通す。
同じ入力の誤記行を直接使ったときだけ、統合前に引用の訂正を求める。
"""
from copy import deepcopy
import json
import os
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

if len(sys.argv) != 3 or not __debug__:
    raise SystemExit(__doc__)
root, php = Path(sys.argv[1]).resolve(), sys.argv[2]
sys.path[:0] = [str(root), str(root/'checks35')]
import quota_checks as q
import yellow_621 as y
from schema_extra import template, V62, FILES, DIALECT_CASES

dialect = next(d for d in DIALECT_CASES if '2020-12' in d[0])
with TemporaryDirectory(prefix='馬眼力 48 ') as folder:
    src, dst = Path(folder)/'変換前', Path(folder)/'確認用'
    src.mkdir()
    for i, name in enumerate(FILES):
        (src/name).write_text(json.dumps(template(dialect, V62, bool(i))), encoding='utf-8')
    original = [(src/name).read_bytes() for name in FILES]
    cmd = [sys.executable, '-B', root/'schema/patch_ref.py', '--strict', src, dst]
    subprocess.run(cmd, check=True, capture_output=True)
    converted = [(dst/name).read_bytes() for name in FILES]
    assert subprocess.run(cmd, capture_output=True).returncode == 2
    assert subprocess.run(cmd[:-2]+[dst, Path(folder)/'再変換'], capture_output=True).returncode == 2
    assert not (Path(folder)/'再変換').exists()
    assert original == [(src/name).read_bytes() for name in FILES]
    assert converted == [(dst/name).read_bytes() for name in FILES]
    validators = [dialect[1](json.loads(data)) for data in converted]

# 6分前の単勝と馬番のみ保存例。個別の事実・点数・観測時刻・ハッシュはすべて試験用。
race = '20261108-5-05-2-11'
odds = y.parse_cases((root/'odds_15.json').read_bytes())[race]
data = y.project(odds)
num = dict(enumerate(odds, 1))
assert len(odds) == 18 and num[7] == 11 and str(odds[11]) == '13.2'
raw = subprocess.check_output([php, root/'checks42/ability.php', root], env=dict(os.environ, ABILITY_JSON='1'))
[(one, two)] = [(a,b) for kind,missing,a,b,*_ in map(json.loads, raw.splitlines())
                if kind == '着順' and not missing]
sources = one[0]['source_dict']['entries']
for item in sources.values():
    item['h'] = [num[i] for i in item['h']]
    if item['f'] == 'win_odds':
        item['v'] = float(odds[item['h'][0]])
    if item['f'] == 'W':
        a,b = item['h']
        item['v'] = float(odds[b]/odds[a])

for label, value in [('consistent',13.2), ('inconsistent',66)]:
    sources[label] = dict(sources['w7'], v=value, source_kind='DERIVED', p=['w7'])
keys = ['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a','formula_id','formula_version']
two[0]['source_table']['rows'] = [[ref]+[item.get(k) for k in keys] for ref,item in sources.items()]
for f,a,r in [one,two]:
    f['yellow_expected_v2']['rows'] = data['rows']
    f['runners'] = [dict(horse_no=h, win_rank=i, band=q.band(i)) for i,h in num.items()]
    a['public_candidates'] = []
    for band, count in a['role_quota'].items():
        group = data['groups'][band]
        order = sorted(group)
        review, selected, points = y.compare(group, order, [20]*len(order), count)
        a['band_ranks'][band] = a['evidence_band_ranks'][band] = r['base_ranks'][band] = order
        a['selection_ranks'][band] = selected
        a['yellow_reviews'][band] = review
        a['public_candidates'] += selected[:count]
    for i,row in enumerate(a['horses'],1):
        row['horse_no'] = num[i]
        row['public_candidate'] = num[i] in a['public_candidates']
        code = 'REFERENCE_ONLY' if row['band']=='REF' else 'BAND_QUOTA'
        row['nonselect_reason'] = None if row['public_candidate'] else dict(code=code,reason='参考馬' if code=='REFERENCE_ONLY' else '枠外')
        r['horses'][i-1] = {k:v for k,v in row.items() if k not in ('public_candidate','nonselect_reason')}

roles = [packet[1]['selection_ranks'] for packet in (one,two)]
picks, gaps = q.merge_example(list(odds),roles,(3,3,1),mode=1)
assert picks == (2,4,5,3,11,14,1) and gaps == (0,0,0)
best = {b:sorted(roles[0][b],key=lambda h:(min(order[b].index(h) for order in roles),h)) for b in 'ABD'}
result = dict(selection_enabled=True, allocation_mode='MIXED', buy_recommended=False,
              public_candidates=picks, band_order=best, fill=[], shortfalls=[], actual_quota=one[0]['quota'])
print(race,'保存単勝のみ、仮の点数・出典。通常と復旧を厳密移行、上書き・再変換停止と原本保持を確認。')
errors = 0
for source, expected in [('consistent',True), ('inconsistent',False), ('w7',True)]:
    packets = deepcopy([one,two])
    for f,a,r in packets:
        for validator,reply in zip(validators, (a,r)):
            detail = reply['horses'][6]['score_evidence']['V2']
            detail['source_refs'] = ['f7',source]
            detail['reason'] = '過去実績と単勝の確認'
            validator.validate(reply)
    assert [p[0] for p in packets] == [one[0],two[0]]
    out = subprocess.check_output([php, root/'checks42/saved_case.php', root],
                                  input=json.dumps([packets,result]).encode())
    answers, merged = json.loads(out)
    wanted = '受理' if expected else 'BANDS621_SCORE_MATERIAL_V2'
    assert len(answers)==4 and merged == all(answer=='受理' for answer in answers)
    errors += sum(answer != wanted for answer in answers)
    print({'consistent':'正しい転記','inconsistent':'13.2倍を66倍に誤転記','w7':'同じ入力で元値を引用'}[source],
          '形式検証4件合格',*answers,'統合確認' if merged else '統合前に停止')
print('通常・復旧の判定 12 不一致',errors)
raise SystemExit(int(bool(errors)))
