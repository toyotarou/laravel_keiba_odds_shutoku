<?php
// php scoring.php <zip展開先>
declare(strict_types=1);
use App\Support\Baganriki\Bands621 as C;
if($argc!==2)exit(2);
ob_start();
require $argv[1].'/checks/check_mode_copy15.php';
ob_end_clean();
function audit(array $f,array $r,bool $expected,string $label):void{
 global $counts;
 $rec=['horses'=>$r['horses'],'base_ranks'=>$r['band_ranks'],'rank_sources'=>array_fill_keys(['A','B','D'],null)];
 foreach($rec['horses'] as &$h)unset($h['public_candidate'],$h['nonselect_reason']);
 unset($h);
 foreach(['checkReply'=>$r,'checkRecovery'=>$rec] as $method=>$answer){
  $snap=serialize([$f,$answer]);
  $accepted=true;
  try{C::$method($f,$answer);}catch(InvalidArgumentException $e){$accepted=false;}
  if($snap!==serialize([$f,$answer]))throw new Exception("mutated: ".$method.' '.$label);
  if($accepted!==$expected)throw new Exception("unexpected: ".$method.' '.$label.' '.($accepted?'accepted':$e->getMessage()));
  $counts[$label][$method]=($counts[$label][$method]??0)+1;
 }
}
$counts=[];
$max=['H1'=>26,'H2'=>17,'H3'=>12,'H4'=>11,'H5'=>6,'V2'=>10,'V5'=>4];
foreach(['1st','2nd'] as $role)foreach(['CONFIRMED','UNRESOLVED'] as $state)foreach(range(1,18) as $no)foreach($max as $key=>$cap){
 [$f,$r]=modeFixture15($role,$state);
 $b=$r['horses'][$no-1]['band'];
 foreach($r['horses'] as &$row){
  $row['scores']=$max;
  $row['total_score']=$row['observed_sum']=86;
  if($row['horse_no']===$no){
   $row['scores'][$key]=null;
   $row['score_status']='partial';
   $row['total_score']=null;
   $row['observed_sum']=$row['observed_cap']=86-$cap;
  }
  if($b!=='REF'&&$row['band']===$b)$row['rank_basis']='EVIDENCE';
 }
 unset($row);
 if($b!=='REF'&&$r['selection_enabled'])$r['yellow_reviews'][$b]['decision']='EVIDENCE_BASIS';
 audit($f,$r,true,'partial');
 $bad=$r; $bad['horses'][$no-1]['observed_sum']=0;
 audit($f,$bad,false,'lost_partial_sum');
 $bad=$r; $bad['horses'][$no-1]['observed_cap']=0;
 audit($f,$bad,false,'lost_partial_cap');
 $bad=$r; $bad['horses'][$no-1]['scores'][$key]=0;
 audit($f,$bad,false,'zero_as_unknown');
 $bad=$r; $bad['horses'][$no-1]['total_score']=86-$cap;
 audit($f,$bad,false,'fake_total');
 if($b!=='REF'){
  $bad=$r;
  foreach($bad['horses'] as &$row)if($row['band']===$b)$row['rank_basis']='SCORE';
  unset($row);
  audit($f,$bad,false,'wrong_scored_basis');
 }
}
echo json_encode($counts),PHP_EOL;
