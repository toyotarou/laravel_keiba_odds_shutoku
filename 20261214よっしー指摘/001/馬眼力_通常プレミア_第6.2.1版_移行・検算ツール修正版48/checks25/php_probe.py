"""python3 -B php_probe.py 展開先 [php]
保存単勝・人気と合成の採点、ID、役割回答を用いて通常・復旧の追加検査を照合。
この試験で根拠の内容や公開実績を判定しない。入力原本の変更、設定生成、外部通信は行わない。
"""
import sys, json, subprocess
from pathlib import Path
from collections import Counter
from itertools import product
from fractions import Fraction as F
from decimal import Decimal as D, localcontext
from copy import deepcopy

if not __debug__:
    raise SystemExit('最適化なしで実行してください')
root=Path(sys.argv[1]).resolve()
php=sys.argv[2] if len(sys.argv)>2 else 'php'
sys.path.insert(0,str(root))
import quota_checks as q, yellow_621 as y
races=y.parse_cases((root/'odds_15.json').read_bytes())
medians=list(map(D,'3.20 4.60 6.30 8.40 10.90 14.30 16.30 20.20 24.90 29.30 38.00 55.10 71.40 81.00 118.75 146.05 153.55 197.20'.split()))
priors=list(map(F,'31/52 21/52 19/52 15/52 11/51 11/51 5/26 5/26 5/26 5/26 5/52 11/156 11/156 11/156 1/23 1/23 1/23 1/23'.split()))
stats=Counter()
decisions=Counter()
def values_for(odds):
    with localcontext() as ctx:
        ctx.prec=90
        results={}
        for index,(h,o) in enumerate(odds.items()):
            p=priors[index]
            ratio=(o/medians[index])**D('1.102903301455')
            results[h]=100/(1+D(p.denominator-p.numerator)/p.numerator*ratio)
        return results
def doubled(vals):
    return {h:1+sum((x>=v)+(x>v) for x in vals.values()) for h,v in vals.items()}
def build(rid,odds,role,on,mode,test,prices):
    goal,quota,_=q.allocate(q.BASE,len(odds),mode)
    own=quota if role=='1st' else q.second(quota,5)
    missing=[list(odds)[6]] if test==3 and len(odds)>6 else []
    yellow=y.project(odds,missing=missing)
    label=['FIRM','MIXED','VOLATILE'][mode]
    common=dict(race_id=rid, ai_role=role, selection_enabled=on, snapshot_hash='0'*64,
                mode=label if on else 'UNKNOWN', mode_status='CONFIRMED' if on else 'UNRESOLVED',
                mode_policy_id='test',learning_stage='COLLECT_ONLY',
                quota=dict(zip('DBA',quota[::-1])) if on else None,target_count=goal,role_cap=sum(own) if on else 0,
                role_quota=dict(zip('BAD',(own[1],own[0],own[2]))) if on else None,allocation_mode=label if on else None)
    runners=[dict(horse_no=h,win_rank=r,band=q.band(r)) for r,h in enumerate(odds,1)]
    f=dict(**common,N=len(odds),runners=runners[::-1])
    a=dict(**common,horses=[],public_candidates=[],shortfalls=[],validation_issues=[],
           band_ranks={},evidence_band_ranks={},selection_ranks={},yellow_reviews={})
    rows={}
    for runner in runners:
        h=runner['horse_no']
        rank=runner['win_rank']
        b=runner['band']
        # 合計点を揃え、V小計と馬番で分ける。別ケースで非適格・部分採点も混ぜる。
        v=0 if test==0 else (h+(role=='2nd')*3)%9
        s=dict(H1=20-v,H2=12,H3=0,H4=8,H5=1,V2=v,V5=3)
        if test==2 and rank in [4,8,12,17]:
            s['H4']=None
        eligible=not (test==2 and rank in [4,6,9,10,11,12,13,14,15,16])
        tier=('A' if (test!=1 or rank%2==0) else 'B') if eligible else 'C'
        ids=['00','0','が','か\u3099','根拠①\u200b'] if tier=='A' else ['0'] if eligible else []
        ev=[dict(evidence_id=id_,family=family) for id_,family in zip(ids,['ability','market','gap','win_place','similar_value'])]
        rows[h]=dict(horse_no=h,band=b,tier=tier,eligibility='ELIGIBLE' if eligible else 'NO_EVIDENCE',
                     scores=s,evidence=ev,rank_basis='NOT_RANKED',evidence_rank_evidence_ids=ids[::-1] if b!='REF' else [],**y.summary(s))
    for b in 'ABD':
        pool=yellow['groups'][b]
        order=sorted([h for h in pool if rows[h]['eligibility']=='ELIGIBLE'],key=lambda h:(-rows[h]['scores']['V2'],h))
        marks=[rows[h]['total_score'] for h in order]
        if None in marks:
            order.reverse()
            marks.reverse()
        for h in order:rows[h]['rank_basis']='EVIDENCE' if None in marks else 'SCORE'
        a['band_ranks'][b]=order
        a['evidence_band_ranks'][b]=order if None in marks else order[::-1]
        k=0 if not on else a['role_quota'][b]
        boundary=0<k<len(order)
        tier_ok=not boundary or rows[order[k-1]]['tier']==rows[order[k]]['tier']
        rev,selected,_=y.compare(pool,order,marks,k if on else None,enabled=on,tier_ok=tier_ok)
        expect=order[:]
        if not on: decision='SELECTION_DISABLED'
        elif not boundary:decision='NO_BOUNDARY'
        elif not tier_ok:decision='TIER_MISMATCH'
        elif None in marks:decision='EVIDENCE_BASIS'
        elif set(missing).intersection(pool):decision='YELLOW_UNAVAILABLE'
        else:
            rx=doubled({h:prices[h] for h in pool})
            left,right=(F(90*marks[i],86)+F(5*(2*len(pool)-rx[order[i]]),len(pool)-1) for i in (k-1,k))
            decision='SWAP' if right>left else 'KEEP'
            if decision=='SWAP':expect[k-1],expect[k]=expect[k],expect[k-1]
        assert selected==expect and rev['decision']==decision
        a['selection_ranks'][b]=selected
        a['yellow_reviews'][b]=rev
        decisions[decision]+=1
        a['public_candidates'].extend(expect[:k])
        if k>len(order):
            a['shortfalls'].append(dict(band=b,requested=k,eligible=len(order),missing=k-len(order),reason='試験'))
    r=dict(horses=deepcopy(list(rows.values())),base_ranks=deepcopy(a['band_ranks']),rank_sources=dict.fromkeys('ABD'))
    for h,row in rows.items():
        row['public_candidate']=h in a['public_candidates']
        code='SELECTION_DISABLED' if not on else 'REFERENCE_ONLY' if row['band']=='REF' else 'BAND_QUOTA' if row['eligibility']=='ELIGIBLE' else 'NO_EVIDENCE'
        row['nonselect_reason']=None if h in a['public_candidates'] else dict(code=code,reason='試験')
    a['horses']=list(rows.values())
    return [f,a,r]
runner=r"""
use App\Support\Baganriki\Bands621 as C;
require $argv[1].'/php/Bands621.php';
$counts=[];
function testPair($f,$a,$r,$label,$required=null) {
    global $counts;
    $orig=serialize([$f,$a,$r]);
    foreach(['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$packet){
        $out=null;
        try {C::$method($f,$packet);} catch(InvalidArgumentException $ex){$out=$ex->getMessage();}
        if($required!==$out || serialize([$f,$a,$r])!==$orig) {
            throw new RuntimeException(json_encode([$f['race_id'],$method,$label,$required,$out]));
        }
    }
    $counts[$label]=($counts[$label]??0)+1;
}
while(($line=fgets(STDIN))!==false){
    [$f,$a,$r]=json_decode($line,true,512,JSON_THROW_ON_ERROR);
    testPair($f,$a,$r,'normal');
    $seen=[];
    foreach($r['horses'] as $i=>$row){
        $b=$row['band'];
        if(!isset($row['evidence'][1])||isset($seen[$b]))continue;
        $seen[$b]=true;
        $key='evidence_rank_evidence_ids';
        $last=count($row['evidence'])-1;
        foreach(["\u{200A}\u{3000}\u{202F}","\u{3099}\u{034F}\u{20DD}","\u{00AD}\u{2069}\u{E007F}\u{FE0F}",$row['evidence'][0]['evidence_id']] as $p=>$id) {
            $bad=$a;$rec=$r;
            $bad['horses'][$i]['evidence'][$last]['evidence_id']=$rec['horses'][$i]['evidence'][$last]['evidence_id']=$id;
            if($b!=='REF') $bad['horses'][$i][$key][0]=$rec['horses'][$i][$key][0]=$id;
            testPair($f,$bad,$rec,$p===3?'duplicate':'blank_only','BANDS621_EVIDENCE_ID');
        }
        $bad=$a;$rec=$r;
        $bad['horses'][$i][$key]= $rec['horses'][$i][$key]=['根拠①'];
        testPair($f,$bad,$rec,$b==='REF'?'ref_rank_id':'normalized_id',$b==='REF'?'BANDS621_NOT_RANKED':'BANDS621_RANK_ID');
        if($b==='REF') continue;
        $bad['horses'][$i][$key]= $rec['horses'][$i][$key]=['0','00','0'];
        testPair($f,$bad,$rec,'repeated_rank_id','BANDS621_RANK_ID');
    }
}
echo json_encode($counts,JSON_THROW_ON_ERROR);
"""
for rid,odds in races.items():
    scores=values_for(odds)
    yellow=y.project(odds)
    assert yellow['global_ranks']==doubled(scores)
    assert yellow['top']==sorted(odds,key=lambda h:-scores[h])[:6]
    stats['races']+=1
    for grp in yellow['groups'].values():
        for h in grp:
            assert abs(grp[h].c-scores[h])<D('1e-86')
            stats['values']+=1
    packets=[build(rid,odds,role,on,mode,t,scores) for role,on,mode,t in product(['1st','2nd'],[True,False],range(3),range(4))]
    proc=subprocess.run([php,'-r',runner,str(root)],input=''.join(json.dumps(p,ensure_ascii=False)+'\n' for p in packets),text=True,capture_output=True)
    if proc.returncode:raise RuntimeError(proc.stderr)
    results=json.loads(proc.stdout)
    assert results['normal']==len(packets)
    stats.update(results)
assert len(decisions)==7 and sum(decisions.values())==stats['normal']*3
print('PHP',subprocess.check_output([php,'-r','echo PHP_VERSION;'],text=True))
print('強化値・順位・参考上位と、PHPの通常・復旧の検査組数',dict(stats))
print('比較判定件数',dict(decisions))
print('正常受理',stats['normal'],'組、異常拒否',sum(stats[k] for k in stats.keys()-{'races','values','normal'}),'組。不一致なし。')
