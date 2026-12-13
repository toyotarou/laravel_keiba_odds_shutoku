"""保存15レースの強化値・全体順位・帯内順位と、合成得点での末席判定を修正版36と照合。"""
import sys,json,hashlib
from pathlib import Path
from collections import Counter
if not __debug__ or len(sys.argv)!=2:
    raise SystemExit('python3 -B checks37/saved37.py 展開先')
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root))
from yellow_621 import parse_cases,project,compare
from quota_checks import allocate,BASE,second
cases=parse_cases((root/'odds_15.json').read_bytes())
counts=Counter()
table=['race_id\tN\tA\tB\tD\tREF\t馬番別の強化値と全体順位・帯内順位のSHA256\t合成試験の末席比較数\t合成試験の出力SHA256']
def digest(data):
    data=json.dumps(data,sort_keys=True,ensure_ascii=False,separators=(',',':')).encode()
    return hashlib.sha256(data).hexdigest()
for rid,odds in cases.items():
    result=project(odds)
    assert len(odds)==result['count']
    stats={h:(str(v.c),result['global_ranks'][h],result['ranks'].get(b,{}).get(h)) for b,g in result['groups'].items() for h,v in g.items()}
    assert set(stats)==set(odds)
    tests=[]
    for missing in [[],*([h] for h in odds)]:
        now=project(odds,missing)
        for mode in range(3):
            _,q,_=allocate(BASE,len(odds),mode)
            for quota in (q,second(q,5)):
                for k,b in zip(quota,('A','B','D')):
                    pool=now['groups'][b]
                    for order in (sorted(pool), sorted(pool,reverse=True)):
                        for points in ([70]*len(order), [86-i for i in range(len(order))], [None]*len(order)):
                            for ok in (True,False):
                                out=compare(pool,order,points,k,tier_ok=ok)
                                counts[out[0]['decision']]+=1
                                tests.append(out)
    table.append('\t'.join(map(str, (rid,len(odds),*[len(g) for g in result['groups'].values()],
                                    digest(stats),len(tests),digest(tests)))))
reference=(Path(__file__).resolve().parents[1]/'verification'/'rev36_compare.tsv').read_text(encoding='utf-8').splitlines()
if len(table)!=16 or table!=reference or sum(counts.values())!=47952:
    for n, line in enumerate(table):
        if n>=len(reference) or line!=reference[n]:
            print('不一致の行',n+1,line)
    raise SystemExit('修正版36との比較を確認してください')
print('保存単勝',len(cases),'レース',sum(map(len,cases.values())),'頭の強化値・順位が一致')
print('末席判定',sum(counts.values()),'件の判定・順序・比較点が一致',dict(counts))
