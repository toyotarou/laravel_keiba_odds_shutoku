"""python3 -B verification/rev44_cross.py 展開先 php
保存15レースの馬番と単勝から、両役の末席比較→取消→補充・欠員→PHPの統合検査を照合。
適格性と点数は合成。実際のAI回答や馬券の収支は対象外。
"""
from collections import ChainMap, Counter
from itertools import combinations
from pathlib import Path
import json
import subprocess
import sys

if not __debug__ or len(sys.argv)!=3:
    raise SystemExit(__doc__)
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root))
import yellow_621 as y
import quota_checks as q


class Snapshot(ChainMap):
    def items(self):
        return tuple(reversed(tuple(super().items())))


def build(data, mode, case):
    n=len(data['pop'])
    seats=q.allocate(q.BASE,n,mode)[1]
    roles=[]
    for idx,cap in enumerate((seats,q.second(seats,5))):
        role={}
        for b,k in zip('ABD',cap,strict=True):
            group=data['groups'][b]
            order=sorted(group)
            if case==1:
                order=[h for h in order if (h+idx)%3]
            if case==2:
                order=order[:1] if b!='B' else order
            if case==3:
                order=order[:1] if b=='A' else []
            # 基礎点・V小計を固定。馬番順を使い、両役の適格性は異なる場合がある。
            points=[70]*len(order)
            base=y.compare(group,order,points,k)
            assert base==y.compare(Snapshot({},group),order,points,k)
            role[b]=base[1]
        roles.append(role)
    return roles


def main():
    cases=y.parse_cases((root/'odds_15.json').read_text(encoding='utf-8'))
    stats=Counter()
    assert len(cases)==15 and sum(map(len,cases.values()))==207
    with subprocess.Popen([sys.argv[2],str(root/'php/cross.php'),'--merge'],stdin=subprocess.PIPE,
                          stdout=subprocess.PIPE,text=True) as proc:
        for rid,odds in cases.items():
            # 単勝表そのものは固定人気順が必須。行順だけを反転した一覧は拒否される。
            try:
                y.project(Snapshot({},odds))
            except ValueError as ex:
                assert '馬番列' in str(ex)
                stats['単勝の逆順を検出']+=1
            else:
                raise AssertionError(rid)
            data=y.project(ChainMap({},odds))
            frozen=sorted(odds,key=data['pop'].get)
            by={h:q.band(r) for r,h in enumerate(frozen,1)}
            runners=[dict(horse_no=h,win_rank=data['pop'][h],band=by[h]) for h in sorted(odds)]
            for m,mode in enumerate(('FIRM','MIXED','VOLATILE')):
                for case in range(4):
                    roles=build(data,m,case)
                    for accepted in (roles[:1],roles[1:],roles):
                        tables=[Snapshot({},r) for r in accepted]
                        for size in range(3):
                            for gone in combinations(frozen,size):
                                target,caps,short=q.allocate(q.BASE,len(odds),m,[data['pop'][h] for h in gone])
                                active=[h for h in sorted(odds) if h not in gone]
                                picks,missing=q.merge_example(frozen,tables,caps,gone+gone,mode=m)
                                assert len(picks)+sum(missing)+short==target
                                ranking={}
                                for b in 'ABD':
                                    best={h:min(r[b].index(h) for r in accepted if h in r[b])
                                          for h in active if any(h in r[b] for r in accepted)}
                                    ranking[b]=sorted(best,key=lambda h:(best[h],h))
                                seats=dict(zip('ABD',caps,strict=True))
                                rest={b:ranking[b][seats[b]:] for b in 'ABD'}
                                fill=[]
                                for b in 'DBA':
                                    for _ in range(seats[b]-len(ranking[b])):
                                        donor=next((d for d in 'BD' if d!=b and rest[d]),None)
                                        if donor:
                                            fill.append(dict(requested=b,actual=donor,horse_no=rest[donor].pop(0)))
                                gaps=[dict(band=b,missing=k,requested=seats[b],filled=seats[b]-k)
                                      for b,k in zip('ABD',missing,strict=True) if k]
                                counts={b:sum(by[h]==b for h in picks) for b in 'ABD'}
                                result=dict(selection_enabled=True,allocation_mode=mode,public_candidates=picks,
                                            actual_quota=counts,band_order=ranking,fill=fill,shortfalls=gaps)
                                print(json.dumps([runners,active,result,mode],separators=(',',':')),file=proc.stdin)
                                stats['検査']+=1
                                if fill: stats['補充あり']+=1
                                if gaps: stats['欠員あり']+=1
                                if gone: stats['取消あり']+=1
        proc.stdin.close()
        completed=proc.stdout.read().strip()
        assert proc.wait()==0 and int(completed)==stats['検査']==57708
    print('保存15レース・207頭、単独／両役、通常の結合表で統合→PHP照合',dict(stats),'不一致 0')


if __name__=='__main__':
    main()
