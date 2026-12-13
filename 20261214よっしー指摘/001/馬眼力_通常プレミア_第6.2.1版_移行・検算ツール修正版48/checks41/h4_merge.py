"""python3 -B h4_merge.py 展開先 [PHP実行ファイル]
共通キー n7 のケースを、合成した第6.2版の移行後スキーマと別実装の統合例でも検査する。
"""
import json, os, subprocess, sys
from pathlib import Path
from tempfile import TemporaryDirectory
root=Path(sys.argv[1]).resolve()
sys.path[:0]=[str(root),str(root/'checks35')]
from schema_extra import template, V62, FILES, DIALECT_CASES, write_pair
import yellow_621 as y
import quota_checks as q
if not __debug__:
    raise SystemExit('最適化を外してください')
php=sys.argv[2] if len(sys.argv)>2 else 'php'
data=subprocess.check_output([php,str(Path(__file__).with_name('h4_keys.php')),str(root)],env=dict(os.environ,H4_JSON='1'))
d=next(item for item in DIALECT_CASES if '2020-12' in item[0])
with TemporaryDirectory() as tmp:
    src,dst=Path(tmp)/'inputs',Path(tmp)/'outputs'
    src.mkdir()
    for i,name in enumerate(FILES):
        (src/name).write_text(json.dumps(template(d,V62,bool(i))),encoding='utf-8')
    write_pair(src,dst,require_full=True,strict=True)
    validators=[d[1](json.loads((dst/name).read_bytes())) for name in FILES]
frozen=None
n=0
print('第6.2版を模した設定を厳密移行。規格',d[0])
assert len(data.splitlines())==3
for case,one,two,status,result,merge in map(json.loads,data.splitlines()):
    inputs=[one[0],two[0]]
    if frozen is None: frozen=inputs
    assert inputs==frozen
    for f,a,r in (one,two):
        validators[0].validate(a)
        validators[1].validate(r)
    prices={h:h+5 for h in range(1,19)}
    rank={h:k for g in y.project(prices)['ranks'].values() for h,k in g.items()}
    assert all(rank.get(row['horse_no'])==row['rank_x2'] for row in one[0]['yellow_expected_v2']['rows'])
    print(case,'通常・復旧の形式検証は両役とも合格、1st通常/復旧・2nd通常/復旧',*status)
    if case.endswith('採点済'):
        assert status==['受理']*4
    if merge!='未実施':
        picks,short=q.merge_example(list(prices),[one[1]['selection_ranks'],two[1]['selection_ranks']],(3,3,1),mode=1)
        assert list(picks)==result['public_candidates'] and short==(0,0,0)
        print('  ⑦H4',one[1]['horses'][6]['scores']['H4'],'B帯',one[1]['yellow_reviews']['B']['decision'],
              '両役を統合した例',picks,'checkMerge 合格')
        if not case.endswith('採点済'): n+=1
print('H4の誤欠測が両役とも通過し、統合例でも候補を受理した条件数',n)
sys.exit(int(bool(n)))
