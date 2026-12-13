"""修正版34の補足検算。保存単勝と架空の出典、および少頭数での全列挙との比較。送信なし。"""
from pathlib import Path
import sys,json,subprocess,hashlib
from itertools import combinations_with_replacement, permutations, product
from random import Random
from functools import lru_cache
from collections import Counter
import argparse

root=Path(__file__).resolve().parents[1]
sys.path.insert(0,str(root))
from verify_all import trial
from verify_62 import REVISION
from yellow_621 import project,parse_cases,summary
from quota_checks import allocate,BASE,second
import patch_ref as p

php_code = r'''
use App\Support\Baganriki\Bands621 as B;
require $argv[1];
$pairCount=$checks=$bad=$rows=0;
while (($line = fgets(STDIN)) !== false) {
    $wire = json_decode($line,true,64,JSON_THROW_ON_ERROR);
    [$f,$s]=[$wire[0][0],$wire[1][0]];
    $fields=[];
    foreach ($f['source_dict']['entries'] as $key=>$entry) $fields[$key]=$entry['f'];
    $f['source_dict']=B::sourceDictForJson($f['source_dict'],$fields);
    $wire[0][0]=$f;
    $wire = json_decode(json_encode($wire,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION),true,64,JSON_THROW_ON_ERROR);
    B::checkFrozenPair($wire[0][0],$wire[1][0]);
    $pairCount++;
    foreach ($wire as [$x,$a,$r]) {
        B::checkYellowInput($x,true);
        B::checkReply($x,$a,true);
        B::checkRecovery($x,$r,true);
        $checks+=3;
    }
    foreach ($s['source_table']['rows'] as $pos=>$row) {
        if ($row[1]!=='win_odds') continue;
        $rows++;
        $changed=$s;
        $changed['source_table']['rows'][$pos][2] += 0.1;
        try { B::checkFrozenPair($f,$changed); throw new RuntimeException('accepted changed odds'); }
        catch (InvalidArgumentException $e) {
            if ($e->getMessage()!=='BANDS621_PAIR_SOURCE_VALUE') throw $e;
            $bad++;
        }
    }
}
echo json_encode([$pairCount,$checks,$rows,$bad]);
'''
def fixture(rid, view, odds, role, state):
    on=state!='UNRESOLVED'
    goal,quota,_=allocate(BASE,len(odds),1)
    own=quota if role=='1st' else second(quota,5)
    f,a,r=trial(rid,view,own if on else None,role,False)
    for obj in (f,a):
        obj.update(zip(p.VERSION_KEYS,p.V621))
        obj.update(mode='MIXED' if state=='CONFIRMED' else 'UNKNOWN',mode_status=state,
                   allocation_mode='MIXED' if on else None,mode_policy_id='架空',learning_stage='COLLECT_ONLY',
                   quota=dict(zip('ABD',quota)) if on else None,target_count=goal,role_cap=sum(own) if on else 0)
    f.update(input_freeze_at='2026-11-08T10:00:00+09:00',prompt_text_revision=REVISION,model_version=None)
    f['yellow_expected_v2']=dict(basis='PREMIUM_YELLOW_ROUTED_6M_V2',race_id=rid,input_freeze_at=f['input_freeze_at'],
      method_by_band=dict.fromkeys('ABD','CAL_3IN_ALL_V6'),valid_counts=view['valid_counts'],rows=view['rows'])
    sources={}
    for i,(h,o) in enumerate(odds.items(),1):
        for field,slot,v,unit in [('finish',None,2,'rank'),('win_rank',6,i,'rank'),('win_odds',6,float(o),'odds')]:
            ref=f'h{h}_{field}'+('_6' if slot else '')
            sources[ref]=dict(f=field,v=v,s=slot,h=[h],scope='HORSE',unit=unit,dependency_role='SIGNAL')
    if role=='1st':
        f['source_dict']=dict(race_id=rid,entries=sources)
    else:
        f['runners'].reverse()
        f['source_table']=dict(race_id=rid,columns=['source_ref','field','value','slot_offset','horse_nos','scope','unit','dependency_role'],
          rows=[[k,*v.values()] for k,v in reversed(list(sources.items()))])
    hashcode=hashlib.sha256(json.dumps(f,sort_keys=True).encode()).hexdigest()
    for obj in (f,a,r):obj['snapshot_hash']=hashcode
    a['public_candidates']=[]
    for b in 'ABD':
        choices=a['band_ranks'][b]
        q=a['role_quota'][b] if on else 0
        boundary=0<q<len(choices)
        a['yellow_reviews'][b]=dict(incumbent=choices[q-1] if boundary else None,challenger=choices[q] if boundary else None,
             decision='SELECTION_DISABLED' if not on else 'EVIDENCE_BASIS' if boundary else 'NO_BOUNDARY')
        a['selection_ranks'][b]=choices.copy()
        a['public_candidates']+=choices[:q]
    for row in a['horses']:
        h=row['horse_no']
        last=view['pop'][h]==len(odds)
        ref=row['band']=='REF'
        chosen=h in a['public_candidates']
        finish=f'h{h}_finish'
        price=f'h{h}_win_odds_6'
        rank=f'h{h}_win_rank_6'
        row.update(rank_basis='NOT_RANKED' if ref else 'EVIDENCE',tier='B',public_candidate=chosen,
          nonselect_reason=None if chosen else dict(code='SELECTION_DISABLED' if not on else 'REFERENCE_ONLY' if ref else 'BAND_QUOTA',reason='検算用'),
          rank_reason='参考区分' if ref else '試験用',explanation='試験用',evidence_rank_reason='参考区分' if ref else '試験用',
          counterevidence=[],family_review={},score_evidence={})
        row['evidence']=[dict(evidence_id='e1',family='ability',dependency_group=finish,source_refs=[finish],
            interpretation='試験用',observation='試験用の着順',facts=[dict(source_ref=finish,value=2)])]
        row['scores']=dict(H1=11,H2=None,H3=0 if last else None,H4=None,H5=None,V2=2,V5=None)
        row.update(summary(row['scores']))
        for key in row['scores']:
            refs={'H1':[finish],'V2':[finish,price],'H3':[rank] if last else []}.get(key,[])
            row['score_evidence'][key]=dict(source_refs=refs,reason='検算用' if refs else '試験資料なし')
        for k in ('ability','market','gap','similar_value','win_place'):
            active=k=='ability'
            no=k=='gap' and last
            row['family_review'][k]=dict(status='SUPPORTED' if active else 'NO_SUPPORT' if no else 'DATA_MISSING',
              source_refs=[finish] if active else [rank] if no else [], evidence_ids=['e1'] if active else [],reason='検算用')
    r['horses']=[{k:row[k] for k in p.ROW_FIELDS} for row in a['horses']]
    return f,a,r
if not __debug__:
    raise SystemExit("最適化を外して実行してください")
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("--php", action="append", help="PHP CLI 実行ファイル。複数指定可")
options = parser.parse_args()

# 馬番と順位の両方を割り当てた候補を独立に作成し、通常用と復旧用の共通部分を調べる。
# 2行では馬番1～3、順位1～2の非空部分集合で作れる、順序を除く全組を検査する。
# 3・4行は再現可能な乱数で条件を作り、各組の割当てを全列挙する。
def subsets(n):
    return [frozenset(i + 1 for i in range(n) if mask & (1 << i))
            for mask in range(1, 2**n)]

@lru_cache(maxsize=2048)
def possible(rows):
    n = len(rows)
    def assignments(index):
        return [seq for seq in permutations(range(1, n+2-index), n)
                if all(val in src[index] for src, val in zip(rows, seq))]
    numbers, ranks = assignments(0), assignments(1)
    return {tuple(sorted(zip(nums, pos))) for nums in numbers for pos in ranks}

rng = Random(62134)
for n in (2, 3, 4):
    choices = tuple(product(subsets(n+1), subsets(n)))
    if n == 2:
        pairs = combinations_with_replacement(combinations_with_replacement(choices, n), 2)
    else:
        pairs = ((tuple(rng.choices(choices, k=n)), tuple(rng.choices(choices, k=n))) for _ in range(3000))
    counts = Counter()
    for left, right in pairs:
        expected = not possible(left).isdisjoint(possible(right))
        assert p.compatible_rows(left, right) == expected, (left, right, expected)
        counts[expected] += 1
    print(n, "行の馬番・順位の割当て", "可能", counts[True], "不可能", counts[False],
          "全列挙との不一致 0", flush=True)

cases=parse_cases((root/'odds_15.json').read_bytes())
lines=[]
for rid,odds in cases.items():
    view=project(odds)
    for state in ('CONFIRMED','PROVISIONAL','UNRESOLVED'):
        lines.append(json.dumps([fixture(rid,view,odds,role,state) for role in ('1st','2nd')]))
for runtime in options.php or ['php']:
    result=subprocess.run([runtime,'-r',php_code,str(root/'php/Bands621.php')],input='\n'.join(lines)+'\n',text=True,capture_output=True)
    assert not result.returncode, (result.stdout[:800],result.stderr[:400])
    a,b,c,d=json.loads(result.stdout)
    assert (a,b,c,d)==(45,270,621,621)
    print(subprocess.check_output([runtime,'-r','echo PHP_VERSION;']).decode(),'保存単勝15R 207頭、時刻・出典・根拠・採点は合成。確定・暫定・停止の入力をJSONで往復、順序を変えた両役',a,'組、片役の送信前・通常・復旧の検査（true指定）',b,'件、2ndだけ0.1倍を加えた変更の拒否',d,'/',c)
