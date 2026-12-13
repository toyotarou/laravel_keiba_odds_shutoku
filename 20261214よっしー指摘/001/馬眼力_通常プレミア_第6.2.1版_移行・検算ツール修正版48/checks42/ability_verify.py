"""python3 -B ability_verify.py 修正版41の展開先 [php]
V2の検算。終了1は期待と異なる判定あり。PHPの回答を合成設定とPythonの統合例で照合する。
"""
import json, os, subprocess, sys
from pathlib import Path
from tempfile import TemporaryDirectory
root=Path(sys.argv[1]).resolve()
sys.path[:0]=[str(root),str(root/'checks35')]
from schema_extra import template, V62, FILES, DIALECT_CASES, write_pair
import yellow_621 as y
import quota_checks as q
if not __debug__: raise SystemExit('最適化を外してください')
php=sys.argv[2] if len(sys.argv)>2 else 'php'
data=subprocess.check_output([php,str(Path(__file__).with_name('ability.php')),str(root)],env=dict(os.environ,ABILITY_JSON='1'))
d=next(item for item in DIALECT_CASES if '2020-12' in item[0])
with TemporaryDirectory() as tmp:
    src,dst=Path(tmp)/'inputs',Path(tmp)/'outputs'
    src.mkdir()
    for i,name in enumerate(FILES):
        (src/name).write_text(json.dumps(template(d,V62,bool(i))),encoding='utf-8')
    write_pair(src,dst,require_full=True,strict=True)
    validators=[d[1](json.loads((dst/name).read_bytes())) for name in FILES]
frozen={}
total=wrong=merges=0
print('第6.2版を模した設定を厳密移行。規格',d[0])
assert len(data.splitlines())==8
for variant,missing,one,two,status,result,merge in map(json.loads,data.splitlines()):
    inputs=[one[0],two[0]]
    assert inputs==frozen.setdefault(variant,inputs)
    for f,a,r in (one,two):
        validators[0].validate(a)
        validators[1].validate(r)
    entries=one[0]['source_dict']['entries']
    if variant in ('3着内率','5着内率'):
        assert entries['f7']['v']==entries['hits7']['v']/entries['runs7']['v']==0.5
    prices={h:entries['w'+str(h)]['v'] for h in range(1,19)}
    assert prices[7]==12 and entries['w7']['s']==6
    project=y.project(prices)
    rank={h:k for g in project['ranks'].values() for h,k in g.items()}
    assert all(rank.get(row['horse_no'])==row['rank_x2'] for row in one[0]['yellow_expected_v2']['rows'])
    print(variant,'⑦V2','欠測・拒否期待' if missing else '0点・受理期待','両役とも形式検証合格、1st通常/復旧・2nd通常/復旧',*status)
    total+=len(status)
    wrong+=sum((s=='受理')==missing for s in status)
    if merge!='未実施':
        if not missing:
            rev,order,_=y.compare(project['groups']['B'],list(range(7,13)),[20]*6,3)
            assert rev['decision']=='SWAP' and order==one[1]['selection_ranks']['B']
        else:
            assert one[1]['selection_ranks']['B']==list(range(7,13))
        picks,short=q.merge_example(list(prices),[one[1]['selection_ranks'],two[1]['selection_ranks']],(3,3,1),mode=1)
        assert list(picks)==result['public_candidates'] and short==(0,0,0)
        print('  B帯',one[1]['yellow_reviews']['B']['decision'],'両役を統合した例',picks,'checkMerge 合格')
        merges+=1
print('形式検証合格',total,'PHPの不一致',wrong,'統合例照合',merges)
sys.exit(int(bool(wrong)))
