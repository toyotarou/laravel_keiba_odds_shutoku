"""保存15レースを使い、仮の点差0〜86と欠測の組合せを別式で照合する。"""
import sys
from pathlib import Path
if not __debug__:
    raise SystemExit("試験時に -O は使用できません")
sys.dont_write_bytecode = True
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
from fractions import Fraction as F
from yellow_621 import project,parse_cases,compare
from itertools import permutations,combinations
from collections import Counter
data=parse_cases((root / 'odds_15.json').read_text(encoding='utf-8'))
total_pairs=controls=0
counts=Counter()
for rid,odds in data.items():
    out=project(odds)
    for name,members in [('A',list(odds)[:6]),('B',list(odds)[6:12]),('D',list(odds)[12:16])]:
        grp=out['groups'][name]
        assert list(grp)==members
        n=len(members)
        if n<2: continue
        # 独立に表示前の精度の値から順位を作り、10％比較で考慮する差を分数で照合
        ys={h:F(5*sum((grp[h].c>grp[v].c)+(grp[h].c>=grp[v].c) for v in members if v!=h),n-1) for h in members}
        for i,j in permutations(members,2):
            total_pairs+=1
            for diff in range(87):
                rv,selection,points=compare(grp,[i,j],[86,86-diff],1)
                decision='SWAP' if ys[j]-ys[i]>F(90*diff,86) else 'KEEP'
                assert decision==rv['decision'] and selection==([j,i] if decision=='SWAP' else [i,j])
                counts[decision]+=1
        for k in range(n+1):
            for missing in combinations(members,k):
                stale=grp.copy()
                stale.update(dict.fromkeys(missing))
                for q in range(n+1):
                    rv,selection,points=compare(stale,members,[50]*n,q)
                    expected='NO_BOUNDARY' if q in (0,n) else 'YELLOW_UNAVAILABLE' if missing else 'SWAP' if ys[members[q]]>ys[members[q-1]] else 'KEEP'
                    assert rv['decision']==expected
                    controls+=1
assert total_pairs == 902 and counts == {"KEEP":76284, "SWAP":2190} and controls == 12536
print(f"仮の点差0〜86点の末席比較{sum(counts.values()):,}件（維持{counts['KEEP']:,}、入替{counts['SWAP']:,}）、欠測・枠数{controls:,}条件　合格")
