<?php
declare(strict_types=1);
// php partial19.php 展開先
use App\Support\Baganriki\Bands621 as Check;
if($argc!==2)exit(2);
ob_start(); require $argv[1].'/checks/check_mode_copy15.php'; ob_end_clean();
$counts=[];
function assess19(array $f,array $r,string $label,bool $ok):void{
 global $counts;
 $rec=['horses'=>$r['horses'],'base_ranks'=>$r['band_ranks'],'rank_sources'=>array_fill_keys(['A','B','D'],null)];
 foreach($rec['horses'] as &$t)unset($t['public_candidate'],$t['nonselect_reason']); unset($t);
 foreach(['checkReply'=>$r,'checkRecovery'=>$rec] as $fn=>$data){
  $result=true;$original=serialize([$f,$data]);
  try{Check::$fn($f,$data);}catch(InvalidArgumentException $e){$result=false;}
  if($result!==$ok || $original!==serialize([$f,$data]))throw new Exception("$label $fn ".($result?'unexpected pass':$e->getMessage()));
  $counts[$label][$fn]=($counts[$label][$fn]??0)+1;
 }
}
$cap19=['H1'=>26,'H2'=>17,'H3'=>12,'H4'=>11,'H5'=>6,'V2'=>10,'V5'=>4];
foreach(['1st','2nd'] as $role)foreach(['CONFIRMED','UNRESOLVED'] as $state)foreach(['A'=>6,'B'=>12,'D'=>16,'REF'=>18] as $band=>$id)foreach(range(0,127) as $mask){
 [$f,$r]=modeFixture15($role,$state);
 foreach($r['horses'] as &$t){
  $t['scores']=$cap19;$t['total_score']=$t['observed_sum']=86;
  if($mask&&$band!=='REF'&&$t['band']===$band)$t['rank_basis']='EVIDENCE';
  if($t['horse_no']!==$id)continue;
  $known=$sum=$i=0;
  foreach($cap19 as $k=>$cap){
   if($mask & (1<<$i)) $t['scores'][$k]=null;
   else{$known+=$cap;$sum+=($t['scores'][$k]=($i%2===0?0:$cap));}
   ++$i;
  }
  $t['score_status']=$mask?'partial':'complete';$t['total_score']=$mask?null:$sum;$t['observed_sum']=$sum;$t['observed_cap']=$known;
 }unset($t);
 if($mask&&$band!=='REF'&&$r['selection_enabled'])$r['yellow_reviews'][$band]['decision']='EVIDENCE_BASIS';
 assess19($f,$r,'eligible_or_ref',true);
 $bad=$r;$bad['horses'][$id-1]['observed_cap']+=1;assess19($f,$bad,'bad_cap',false);
 $bad=$r;$bad['horses'][$id-1]['observed_sum']+=1;assess19($f,$bad,'bad_sum',false);
 if($band==='REF')continue;
 foreach(['C'=>'NO_EVIDENCE','UNVERIFIED'=>'UNVERIFIED'] as $tier=>$elig){
  $n=$r;
  foreach(['band_ranks','evidence_band_ranks','selection_ranks'] as $key)array_pop($n[$key][$band]);
  foreach($n['horses'] as &$h)if($h['band']===$band)$h['rank_basis']='SCORE';unset($h);
  if($n['selection_enabled'])$n['yellow_reviews'][$band]['decision']='KEEP';
  $n['horses'][$id-1]=array_replace($n['horses'][$id-1],['tier'=>$tier,'eligibility'=>$elig,'evidence'=>[],'evidence_rank_evidence_ids'=>[],'rank_basis'=>'NOT_RANKED','nonselect_reason'=>['code'=>$n['selection_enabled']?$elig:'SELECTION_DISABLED']]);
  assess19($f,$n,'excluded_'.$tier,true);
  $n['horses'][$id-2]['rank_basis']='EVIDENCE';assess19($f,$n,'false_downgrade',false);
 }
}
echo json_encode($counts),PHP_EOL;
