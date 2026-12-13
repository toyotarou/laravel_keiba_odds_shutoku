"""python3 -B alias_verify.py 修正版41の展開先 PHP実行ファイル
同一の類似成績母数を別名でも登録したときの検査。終了値1は仕様と異なる判定を検出。
"""
import json
import os
import subprocess
import sys
from pathlib import Path
from tempfile import TemporaryDirectory

root = Path(sys.argv[1]).resolve()
sys.path[:0] = [str(root),str(root/'checks35')]
from schema_extra import template, V62, FILES, DIALECT_CASES, write_pair
import yellow_621 as y
import quota_checks as q
if not __debug__:
    raise SystemExit('最適化を外してください')
php = sys.argv[2] if len(sys.argv)>2 else 'php'
proc = subprocess.run([php,str(Path(__file__).with_name('alias.php')),str(root)],
                      env=dict(os.environ,ALIAS_JSON='1'),stdout=subprocess.PIPE)
assert proc.returncode in (0,1)
dialect = next(d for d in DIALECT_CASES if '2020-12' in d[0])
with TemporaryDirectory() as tmp:
    src,dst = Path(tmp)/'inputs', Path(tmp)/'outputs'
    src.mkdir()
    for i,name in enumerate(FILES):
        (src/name).write_text(json.dumps(template(dialect,V62,bool(i))),encoding='utf-8')
    write_pair(src,dst,require_full=True,strict=True)
    validators = [dialect[1](json.loads((dst/name).read_bytes())) for name in FILES]
print('第6.2版相当の合成設定を厳密に移行して検査',dialect[0])
assert len(proc.stdout.splitlines()) == 18
trials = wrong = merges = 0
for test,k,case,one,two,answers,result,merge in map(json.loads,proc.stdout.splitlines()):
    for f,a,r in (one,two):
        validators[0].validate(a)
        validators[1].validate(r)
    prices = {h:h+5 for h in range(1,19)}
    ranks = {h:k for g in y.project(prices)['ranks'].values() for h,k in g.items()}
    assert all(ranks.get(row['horse_no'])==row['rank_x2'] for row in one[0]['yellow_expected_v2']['rows'])
    expect = (k==0) == case.endswith('採点済')
    diff = sum((a=='受理')!=expect for a in answers)
    wrong += diff
    trials += len(answers)
    print(test,f'{k}/2/10',case,'期待',('受理' if expect else '拒否'),'実際',*answers,'不一致',diff)
    if merge!='未実施':
        picks,short = q.merge_example(list(prices),[one[1]['selection_ranks'],two[1]['selection_ranks']],(3,3,1),mode=1)
        assert list(picks)==result['public_candidates'] and short==(0,0,0)
        print('  ⑦H4',one[1]['horses'][6]['scores']['H4'],'B帯',one[1]['yellow_reviews']['B']['decision'],
              '両役を統合した例',picks,'checkMerge 合格')
        merges += 1
print('通常・復旧の形式検証を通過',trials,'PHP判定の不一致',wrong,'統合例を照合',merges)
assert proc.returncode==int(bool(wrong))
sys.exit(int(bool(wrong)))
