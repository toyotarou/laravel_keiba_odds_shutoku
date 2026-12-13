<?php
declare(strict_types=1);
use App\Support\Baganriki\Bands621 as C;
ob_start();
require ($argv[1] ?? '.').'/php/test_bands621.php';
ob_end_clean();
foreach ([['A',['ability','market']], ['A',['ability','ability','market']], 
      ['A',['ability','ability']], ['B',['ability','ability']], ['B',['other']], 
      ['A',['ability','market','gap','win_place','similar_value','ability']]] as [$tier,$familyNames]) {
  $report = [];
  foreach (['1st','2nd'] as $role) {
    foreach ([true,false] as $on) {
      [$f,$r] = fixture($role,$on);
      foreach ([0,7,14,16] as $idx) {
        $test=$r;
        $row=&$test['horses'][$idx];
        $row['tier']=$tier;
        $row['evidence']=[];
        $row['family_review']=[];
        foreach (['ability','market','gap','win_place','similar_value'] as $family)
           $row['family_review'][$family]=['status'=>'NO_SUPPORT','source_refs'=>['x'],'evidence_ids'=>[],'reason'=>'支持なし'];
        foreach ($familyNames as $k=>$family) {
           $id=chr(ord('a')+$k);
           $row['evidence'][] = ['evidence_id'=>$id, 'family'=>$family];
           $row['family_review'][$family]['status']='SUPPORTED';
           $row['family_review'][$family]['reason']='支持あり';
           $row['family_review'][$family]['evidence_ids'][]=$id;
        }
        if ($on && $idx===0 && $role==='2nd' && $tier==='A') $test['yellow_reviews']['A']['decision']='TIER_MISMATCH';
        unset($row);
        $rescue=['horses'=>$test['horses'],'base_ranks'=>$test['band_ranks'],'rank_sources'=>array_fill_keys(['A','B','D'],null)];
        foreach ($rescue['horses'] as &$h) unset($h['public_candidate'],$h['nonselect_reason']);
        unset($h);
        foreach (['reply','recovery'] as $path) {
          $result='accepted';
          try { if ($path==='reply') C::checkReply($f,$test); else C::checkRecovery($f,$rescue); }
          catch (InvalidArgumentException $e) { $result=$e->getMessage(); }
          $report[$result]=($report[$result]??0)+1;
        }
      }
    }
  }
  echo $tier, ' ', join(',',$familyNames),' ', json_encode($report), PHP_EOL;
}
