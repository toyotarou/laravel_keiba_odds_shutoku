<?php
declare(strict_types=1);
use App\Support\Baganriki\Bands621 as C;
ob_start();require $argv[1].'/php/test_bands621.php';ob_end_clean();
function probe(string $method, array $f,array $r,bool $valid):void {
    global $stats;
    $before=serialize([$f,$r]);
    try { C::$method($f,$r);$got=true; }
    catch(InvalidArgumentException $e){if(!str_starts_with($e->getMessage(),'BANDS621_'))throw $e;$got=false;}
    if($got!==$valid || $before!==serialize([$f,$r]))throw new Exception($method.' '.($got?'accepted':$e->getMessage()).' '.json_encode($r['yellow_reviews']??$r['base_ranks']));
    $key=$method.($valid?' valid':' invalid');$stats[$key]=1+($stats[$key]??0);
}
$all=['KEEP','SWAP','YELLOW_UNAVAILABLE','SELECTION_DISABLED','NO_BOUNDARY','TIER_MISMATCH','EVIDENCE_BASIS','Unknown',true,null,[]];
foreach(['1st','2nd'] as $role)foreach(['A'=>0,'B'=>6,'D'=>12] as $band=>$offset)foreach(['normal','disabled','partial','tier','tier_partial','equal','ignored_partial'] as $state){
    [$f,$r]=fixture($role,$state!=='disabled');$q=$r['role_quota'][$band]??0;
    $allowed=array_slice($all,0,3);
    if(str_starts_with($state,'tier')){
        $r['horses'][$offset+$q]['tier']='A';$r['horses'][$offset+$q]['evidence'][]=['evidence_id'=>'b'];$allowed=['TIER_MISMATCH'];
    }
    if($state==='partial'||$state==='tier_partial'){
        partial($r['horses'][$offset]);foreach($r['horses'] as &$h)if($h['band']===$band)$h['rank_basis']='EVIDENCE';unset($h);
        if($state==='partial')$allowed=['EVIDENCE_BASIS'];
    }
    if($state==='disabled')$allowed=['SELECTION_DISABLED'];
    if($state==='equal'||$state==='ignored_partial'){
        $n=$state==='equal'?$q:count($r['band_ranks'][$band])-1;
        foreach(array_slice($r['band_ranks'][$band],$n) as $j=>$id){
            $h=&$r['horses'][$offset+$n+$j]; partial($h);
            $h=array_replace($h,['tier'=>'C','eligibility'=>'NO_EVIDENCE','evidence'=>[],'rank_basis'=>'NOT_RANKED','evidence_rank_evidence_ids'=>[],'nonselect_reason'=>['code'=>'NO_EVIDENCE']]);unset($h);
        }
        foreach(['band_ranks','evidence_band_ranks','selection_ranks'] as $k)$r[$k][$band]=array_slice($r[$k][$band],0,$n);
        if($state==='equal'){$allowed=['NO_BOUNDARY'];$r['yellow_reviews'][$band]=['incumbent'=>null,'challenger'=>null];}
    }
    $r['yellow_reviews'][$band]['decision']=$allowed[0];
    foreach($all as $d){
        $s=$r;$s['yellow_reviews'][$band]['decision']=$d;
        if($d==='SWAP'&&$state!=='disabled'&&$state!=='equal'){
            $i=$s['selection_ranks'][$band][$q-1];$j=$s['selection_ranks'][$band][$q];
            array_splice($s['selection_ranks'][$band],$q-1,2,[$j,$i]);
            $s['public_candidates'][array_search($i,$s['public_candidates'],true)]=$j;
            foreach($s['horses'] as &$h)if(in_array($h['horse_no'],[$i,$j],true)){$h['public_candidate']=$h['horse_no']===$j;$h['nonselect_reason']=$h['public_candidate']?null:['code'=>'BAND_QUOTA'];}unset($h);
        }
        probe('checkReply',$f,$s,in_array($d,$allowed,true));
    }
    foreach(['incumbent','challenger','decision'] as $k){
        $s=$r;unset($s['yellow_reviews'][$band][$k]);probe('checkReply',$f,$s,false);
        foreach([true,1.0,'1',[1],[]] as $v){$s['yellow_reviews'][$band][$k]=$v;probe('checkReply',$f,$s,false);}
    }
    foreach([null,0,'KEEP',[],false] as $v){$s=$r;$s['yellow_reviews'][$band]=$v;probe('checkReply',$f,$s,false);}
    $rec=['horses'=>$r['horses'],'base_ranks'=>$r['band_ranks'],'rank_sources'=>array_fill_keys(['A','B','D'],null)];
    foreach($rec['horses'] as &$h)unset($h['public_candidate'],$h['nonselect_reason']);unset($h);
    probe('checkRecovery',$f,$rec,true);
    foreach([null,'omit'] as $v){
        $s=$rec;if($v===null)$s['base_ranks'][$band]=null;else unset($s['base_ranks'][$band]);
        probe('checkRecovery',$f,$s,true);
        foreach(['src',[],false,0] as $bad){$s['rank_sources'][$band]=$bad;probe('checkRecovery',$f,$s,false);}
    }
    foreach([false,'1',[],[13],[7,7]] as $v){$s=$rec;$s['base_ranks'][$band]=$v;probe('checkRecovery',$f,$s,false);}
}
foreach($stats as $k=>$v)echo "$k $v\n";echo 'PASS '.array_sum($stats)."\n";
[$f,$r]=fixture('1st',true);
$r['yellow_reviews']['A']['unexpected']=1; C::checkReply($f,$r);echo "delegated to schema: extra review key accepted\n";
$rec=['horses'=>$r['horses'],'base_ranks'=>$r['band_ranks'],'rank_sources'=>['A'=>false,'B'=>null,'D'=>null]];
C::checkRecovery($f,$rec);echo "delegated to source validation: invalid source on present rank accepted\n";
