"""保存した6分前単勝と合成した回答で、能力資料と価格の対応を検算する。
実際のAI採点・確定候補・配当は使わない。検査で不一致があれば終了値1。
"""
import sys, subprocess, os, json
from pathlib import Path
from tempfile import TemporaryDirectory
if not __debug__: raise SystemExit('最適化を外してください')
root=Path(sys.argv[1]).resolve()
php=sys.argv[2] if len(sys.argv)>2 else 'php'
here=Path(__file__).resolve().parent
sys.path[:0]=[str(root),str(root/'checks35')]
import yellow_621 as y
import quota_checks as q
from schema_extra import template, V62, FILES, DIALECT_CASES, write_pair
dialect=next(d for d in DIALECT_CASES if '2020-12' in d[0])
with TemporaryDirectory() as tmp:
    src,dst=Path(tmp)/'inputs',Path(tmp)/'outputs'
    src.mkdir()
    for i,name in enumerate(FILES):
        (src/name).write_text(json.dumps(template(dialect,V62,bool(i))),encoding='utf-8')
    write_pair(src,dst,require_full=True,strict=True)
    validators=[dialect[1](json.loads((dst/name).read_bytes())) for name in FILES]

races=y.parse_cases((root/'odds_15.json').read_text(encoding='utf8'))
# 18頭で固定単勝が隣接する全ペアの比が2未満のものを選び、ほかの断層処理を固定する。
[(race,prices)]=[(rid,p) for rid,p in races.items() if len(p)==18 and
                 all(p[b]<p[a]*2 for a,b in zip(p,list(p)[1:]))]
project=y.project(prices)
by_rank=dict(enumerate(prices,1))
print('保存単勝',race,'18頭、7番人気',by_rank[7],'番、単勝',prices[by_rank[7]],'倍')
print('6分前単勝と馬番以外の資料・採点は合成。混戦、両役の独立根拠数同一、一致加点0。')
raw=subprocess.check_output([php,str(here/'ability.php'),str(root)],env=dict(os.environ,ABILITY_JSON='1'))
seen={};total=wrong=0
for label,missing,one,two,*_ in map(json.loads,raw.splitlines()):
    if label not in ('実測率','3着内率'): continue
    packets=[one,two]
    src=one[0]['source_dict']['entries']
    for ref,line in src.items():
        line['h']=[by_rank[r] for r in line['h']]
        if line['f']=='win_odds': line['v']=float(prices[line['h'][0]])
        if line['f']=='W':
            top,below=line['h']
            line['v']=float(prices[below]/prices[top])
    cols=['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a','formula_id','formula_version']
    two[0]['source_table']['rows']=[[ref]+[line.get(k) for k in cols] for ref,line in src.items()]
    for f,a,r in packets:
        f['yellow_expected_v2']['rows']=project['rows']
        f['runners']=[dict(horse_no=h,win_rank=i,band=q.band(i)) for i,h in by_rank.items()]
        a['public_candidates']=[]
        for band,seats in a['role_quota'].items():
            group=project['groups'][band]
            order=sorted(group)
            marks=[None if h==by_rank[7] and missing else 20 for h in order]
            review,selection,points=y.compare(group,order,marks,seats)
            a['band_ranks'][band]=a['evidence_band_ranks'][band]=r['base_ranks'][band]=order
            a['selection_ranks'][band]=selection
            a['yellow_reviews'][band]=review
            a['public_candidates']+=selection[:seats]
            if band=='B':
                assert order[2:4]==[12,14]
                assert points==(() if missing else (1800,2660))
        for i,row in enumerate(a['horses'],1):
            h=by_rank[i]
            row['horse_no']=h
            row['public_candidate']=h in a['public_candidates']
            code='REFERENCE_ONLY' if row['band']=='REF' else 'BAND_QUOTA'
            row['nonselect_reason']=None if row['public_candidate'] else dict(code=code,reason='参考区分' if code=='REFERENCE_ONLY' else '枠外')
            if i==7 and not missing:
                row['score_evidence']['V2']['reason']='過去実績と単勝13.2倍から加点なし'
            r['horses'][i-1]={k:v for k,v in row.items() if k not in ('public_candidate','nonselect_reason')}
        validators[0].validate(a)
        validators[1].validate(r)
    frozen=[one[0],two[0]]
    assert frozen==seen.setdefault(label,frozen)
    roles=[a['selection_ranks'] for f,a,r in packets]
    selected,short=q.merge_example(list(prices),roles,(3,3,1),mode=1)
    assert short==(0,0,0)
    assert selected==(2,4,5,3,11,12 if missing else 14,1)
    best={b:sorted(roles[0][b],key=lambda h:(min(role[b].index(h) for role in roles),h)) for b in 'ABD'}
    result=dict(selection_enabled=True,allocation_mode='MIXED',buy_recommended=False,
                public_candidates=selected,band_order=best,fill=[],shortfalls=[],actual_quota=one[0]['quota'])
    out=subprocess.check_output([php,str(here/'saved_case.php'),str(root)],input=json.dumps([packets,result]).encode())
    answers,merged=json.loads(out)
    total+=len(answers)
    wrong+=sum((s=='受理')==missing for s in answers)
    print(label,'⑪V2', '欠測・拒否期待' if missing else '0点・受理期待','形式検証合格','1st通常/復旧、2nd通常/復旧',*answers,
          'B帯',one[1]['yellow_reviews']['B']['decision'],'統合例',selected if merged else '未実施')
assert total==16
print('判定',total,'不一致',wrong)
sys.exit(int(wrong>0))
