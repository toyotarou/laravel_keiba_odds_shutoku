"""修正版38と39で正常入力の結果を比較。各版の展開先を引数にして2回実行し、出力を照合する。"""
import sys
from pathlib import Path
from hashlib import sha256
from itertools import combinations
import json

if len(sys.argv) != 2 or not __debug__:
    raise SystemExit("python3 -B verification/rev39_comparison.py 展開先")
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root))
import yellow_621 as y
import quota_checks as q

races=y.parse_cases((root/'odds_15.json').read_text(encoding='utf-8'))
assert (len(races),sum(map(len,races.values())))==(15,207)
def add(x):
    sha.update(json.dumps(x,sort_keys=True,separators=(',',':')).encode()+b'\n')
total=0
for rid,prices in races.items():
    sha=sha256()
    frozen=list(prices)
    n=len(frozen)
    count=0
    groups=y.project(prices)['groups']
    for mode in range(3):
        first=q.allocate(q.BASE,n,mode)[1]
        second=q.second(first,5)
        for case in range(4):
            # ケース0は全頭適格。それ以外は役別の適格性と採点、部分欠測の有無を変える。
            roles=[]
            for pos, quota in enumerate((first,second)):
                role={}
                for b,k in zip(('A','B','D'),quota,strict=True):
                    valid=[h for h in groups[b] if not case or (h+pos+case)%4]
                    order=sorted(valid, key=lambda h: ((h*(3+pos)+case)%19,h))
                    marks=[73-i*(1+case) for i in range(len(order))]
                    if case==3 and marks:
                        marks[-1]=None
                    decision,rank,points=y.compare(groups[b],order,marks,k)
                    add((mode,case,pos,b,decision,rank,points))
                    role[b]=rank
                roles.append(role)
            for length in (0,1,2):
                for dropped in combinations(range(1,n+1),length):
                    target,allocation,short=q.allocate(q.BASE,n,mode,dropped)
                    removed=[frozen[i-1] for i in dropped]
                    for accepted in (roles[:1],roles[1:],roles):
                        result=q.merge_example(frozen,accepted,allocation,removed,mode=mode)
                        assert len(result[0])+sum(result[1])+short==target
                        assert not (set(result[0]) & set(removed+frozen[16:]))
                        add((dropped,target,allocation,short,result))
                        count+=1
    print(rid,n,count,sha.hexdigest(),flush=True)
    total+=count
print('保存15レース・207頭、統合比較',total,'件')
