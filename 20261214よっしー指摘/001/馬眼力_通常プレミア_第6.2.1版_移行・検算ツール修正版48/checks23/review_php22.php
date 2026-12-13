<?php
declare(strict_types=1);
// php review_php22.php <修正版22の展開先>
// 馬番を固定人気とずらし、各馬の各1項目を欠測させる。合成した抜粋で追加検査の範囲だけを試験。
use App\Support\Baganriki\Bands621 as B;
require $argv[1].'/php/Bands621.php';
$counts = []; $errors = [];
function trial22(string $route,array $f,array $data,string $code='',array $live=[]):void {
    global $counts, $errors;
    $before=serialize([$f,$data,$live]);$actual='';
    try {
        if ($route==='reply') B::checkReply($f,$data);
        elseif ($route==='recovery') B::checkRecovery($f,$data);
        else B::checkMerge($f['runners'],$live,$data,'MIXED');
    } catch(InvalidArgumentException $exc){$actual=$exc->getMessage();}
    $label=$route.($code?'_reject':'_accept');
    $counts[$label]=($counts[$label]??0)+1;
    if ($before!==serialize([$f,$data,$live])||$actual!==($code?'BANDS621_'.$code:''))$errors[]=[$label,$code,$actual];
}
$hlist=[7,9,4,5,2,8,11,3,17,14,16,12,15,1,18,6,10,13];
$all=['A'=>[2,4,5,7,8,9],'B'=>[3,11,12,14,16,17],'D'=>[1,6,15,18]];
$groups=[];$runners=[];
foreach ($hlist as $p=>$h) {
    $b=$p<6?'A':($p<12?'B':($p<16?'D':'REF'));
    $groups[$h]=$b; $runners[]=['horse_no'=>$h,'win_rank'=>$p+1,'band'=>$b];
}
$max=['H1'=>26,'H2'=>17,'H3'=>12,'H4'=>11,'H5'=>6,'V2'=>10,'V5'=>4];
foreach (['1st','2nd'] as $role) foreach([true,false] as $on)
foreach($groups as $missingHorse=>$affected)foreach($max as $missingKey=>$cap){
    $q=$on?['A'=>$role==='1st'?3:1,'B'=>3,'D'=>1]:null;
    $common=['selection_enabled'=>$on,'ai_role'=>$role,'role_quota'=>$q,'role_cap'=>$q?array_sum($q):0,
        'quota'=>$q?['A'=>3,'B'=>3,'D'=>1]:null,'target_count'=>7,'allocation_mode'=>$on?'MIXED':null,
        'mode'=>$on?'MIXED':'UNKNOWN','mode_status'=>$on?'CONFIRMED':'UNRESOLVED',
        'mode_policy_id'=>'sample-v1','learning_stage'=>'COLLECT_ONLY'];
    $f=$common+['N'=>18,'runners'=>array_reverse($runners)];
    $r=$common+['band_ranks'=>$all,'selection_ranks'=>$all,'evidence_band_ranks'=>$all,'shortfalls'=>[],
      'validation_issues'=>[['horse_no'=>$missingHorse]],'horses'=>[],'yellow_reviews'=>[],'public_candidates'=>[]];
    foreach ($all as $b=>$members) {
        $k=$q[$b]??0;
        $r['public_candidates']=array_merge($r['public_candidates'],array_slice($members,0,$k));
        $r['yellow_reviews'][$b]=['incumbent'=>$on?$members[$k-1]:null,'challenger'=>$on?$members[$k]:null,
            'decision'=>!$on?'SELECTION_DISABLED':($affected===$b?'EVIDENCE_BASIS':'YELLOW_UNAVAILABLE')];
    }
    $rec=['base_ranks'=>$all,'rank_sources'=>['A'=>null,'B'=>null,'D'=>null],'horses'=>[]];
    foreach($hlist as $h){
        $b=$groups[$h];$miss=$h===$missingHorse;$ref=$b==='REF';$scores=array_fill_keys(array_keys($max),1);
        if($miss)$scores[$missingKey]=null;
        $horse=['horse_no'=>$h,'band'=>$b,'tier'=>'B','eligibility'=>'ELIGIBLE','evidence'=>[['evidence_id'=>'ev','family'=>'market']],
          'scores'=>$scores,'total_score'=>$miss?null:7,'score_status'=>$miss?'partial':'complete','observed_sum'=>$miss?6:7,
          'observed_cap'=>$miss?86-$cap:86,'rank_basis'=>$ref?'NOT_RANKED':($b===$affected?'EVIDENCE':'SCORE'),
          'evidence_rank_evidence_ids'=>$ref?[]:['ev']];
        $rec['horses'][]=$horse;
        $sel=in_array($h,$r['public_candidates'],true);
        $r['horses'][]=$horse+['public_candidate'=>$sel,'nonselect_reason'=>$sel?null:['code'=>!$on?'SELECTION_DISABLED':($ref?'REFERENCE_ONLY':'BAND_QUOTA')]];
    }
    trial22('reply',$f,$r);trial22('recovery',$f,$rec);
    $badReply=$r; $badRec=$rec; $i=array_search($missingHorse,$hlist,true);
    $badReply['horses'][$i]['observed_sum']=$badRec['horses'][$i]['observed_sum']=0;
    trial22('reply',$f,$badReply,'SCORE_SUMMARY');trial22('recovery',$f,$badRec,'SCORE_SUMMARY');
    $badReply=$r;$badRec=$rec;
    $badReply['horses'][$i]['evidence_rank_evidence_ids']=$badRec['horses'][$i]['evidence_rank_evidence_ids']=$affected==='REF'?['ev']:[];
    $idCode=$affected==='REF'?'NOT_RANKED':'RANK_REQUIRED';
    trial22('reply',$f,$badReply,$idCode);trial22('recovery',$f,$badRec,$idCode);
    if($on&&$affected!=='REF'){
        $badReply=$r;$badReply['yellow_reviews'][$affected]['decision']='SWAP';
        trial22('reply',$f,$badReply,'PARTIAL');
    }
}
// 取消3頭までのすべての組合せ。15頭なら A3/B2/D1、16頭以上なら A3/B3/D1。
foreach(range(0,18) as $x)foreach(range(0,18) as $y)foreach(range(0,18) as $z) {
    if(($x!==0&&$x>=$y)||($y!==0&&$y>=$z))continue;
    $gone=array_values(array_filter([$x,$y,$z]));$live=array_values(array_diff($hlist,$gone));
    $q=['A'=>3,'B'=>count($live)===15?2:3,'D'=>1];
    $m=['band_order'=>[],'public_candidates'=>[],'actual_quota'=>$q,'fill'=>[],'shortfalls'=>[]];
    foreach($all as $b=>$order){
        $list=array_values(array_diff($order,$gone));$m['band_order'][$b]=$list;
        $m['public_candidates']=array_merge($m['public_candidates'],array_slice($list,0,$q[$b]));
    }
    trial22('merge',$f,$m,'',$live);
    foreach(array_merge($gone,array_intersect($live,[10,13])) as $bad){
        $badResult=$m;$badResult['public_candidates'][0]=$bad;
        trial22('merge',$f,$badResult,'MERGED_HORSE',$live);
    }
}
echo json_encode(['cases'=>$counts,'total'=>array_sum($counts),'errors'=>count($errors),'sample'=>array_slice($errors,0,4)],JSON_PRETTY_PRINT),PHP_EOL;
exit($errors?1:0);
