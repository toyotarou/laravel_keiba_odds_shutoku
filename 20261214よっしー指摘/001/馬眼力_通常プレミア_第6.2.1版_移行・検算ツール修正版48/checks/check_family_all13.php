<?php
declare(strict_types=1);
// 引数は修正版13のZIP展開先。各系統の順列と重複、件数、実行前後の原本を照合。
use App\Support\Baganriki\Bands621 as C;
ob_start();
require $argv[1].'/php/test_bands621.php';
ob_end_clean();
$labels=['ability','market','gap','win_place','similar_value'];
$fixture=[];
foreach (['1st','2nd'] as $role) foreach ([0,1] as $enabled) $fixture[$role][$enabled]=fixture($role,(bool)$enabled);
$stats=['pass'=>0,'reject'=>0,'mismatch'=>0];
$coverage=['roles'=>[], 'enabled'=>[], 'bands'=>[], 'codes'=>[]];
for($n=1;$n<=6;$n++) {
  for($pattern=0;$pattern<5**$n;$pattern++) {
    $i=$pattern; $ev=[]; $names=[];
    foreach(range(0,$n-1) as $pos) {
      $name=$labels[$i%5]; $i=intdiv($i,5);
      $names[]=$name;
      $ev[]=['evidence_id'=>chr(97+$pos),'family'=>$name];
    }
    $distinct=count(array_unique($names));
    foreach (['A','B'] as $tier) {
      $role=($pattern%2)?'1st':'2nd';
      $enabled=intdiv($pattern,2)%2;
      $idx=[3,10,14,16,17][intdiv($pattern,4)%5];
      [$f,$reply]=$fixture[$role][$enabled];
      $band=$reply['horses'][$idx]['band'];
      $reply['horses'][$idx]['tier']=$tier;
      $reply['horses'][$idx]['evidence']=$ev;
      if ($enabled && $tier==='A' && $role==='1st' && $idx===3) $reply['yellow_reviews']['A']['decision']='TIER_MISMATCH';
      $rescue=['horses'=>$reply['horses'],'base_ranks'=>$reply['band_ranks'],'rank_sources'=>array_fill_keys(['A','B','D'],null)];
      foreach($rescue['horses'] as &$item) unset($item['public_candidate'],$item['nonselect_reason']);
      unset($item);
      $shouldAccept=($distinct===$n && $n<=5 && ($tier==='B'||$n>=2));
      foreach(['checkReply'=>$reply,'checkRecovery'=>$rescue] as $method=>$data) {
        $before=serialize([$f,$data]);
        $code='ok';
        try { C::$method($f,$data); }
        catch(InvalidArgumentException $e){ $code=$e->getMessage(); }
        if (($code==='ok')!==$shouldAccept || serialize([$f,$data])!==$before) {
           if (++$stats['mismatch']<=3) echo json_encode([$names,$tier,$role,$enabled,$idx,$shouldAccept,$code]),"\n";
        }
        ++$stats[$code==='ok'?'pass':'reject'];
        foreach (['roles'=>$role,'enabled'=>$enabled,'bands'=>$band,'codes'=>$code] as $group=>$key) {
          $coverage[$group][$key]=($coverage[$group][$key]??0)+1;
        }
      }
    }
  }
}
echo json_encode($stats),"\n",json_encode($coverage),"\n";
if($stats['mismatch'] || $stats['pass']!==1290 || $stats['reject']!==76830) exit(1);
