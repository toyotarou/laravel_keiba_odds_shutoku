"""verify_all.py と同じ保存単勝・両役・取消・適格馬不足の照合を再実行。"""
from pathlib import Path
import sys, subprocess
if not __debug__: raise SystemExit('最適化なしで実行')
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root))
import verify_all as m
php=sys.argv[2] if len(sys.argv)>2 else 'php'
assert (m.core.SCHEMA,m.core.VERSION)==m.V621 and ",".join(m.NORMAL_KEYS)==m.core.TOP and len(set(m.NORMAL_KEYS))==23
rows=list(m.cross())
assert len(rows)==150
p=subprocess.run([php,str(root/'php'/'cross.php')],input=('\n'.join(rows)+'\n').encode(),
                 stdout=subprocess.PIPE,check=True)
assert p.stdout.strip()==b'150'
print('15レース×両役×5条件で通常・復旧を照合、150組合格')
m.check_merges(php,m.merge_cases(),4764+2205)
print('固定後の取消・残数の照合、6969通り合格')
m.check_merges(php,m.eligibility_cases(),105840)
print('適格頭数別の補充・欠員と配分を照合、105840通り合格')
