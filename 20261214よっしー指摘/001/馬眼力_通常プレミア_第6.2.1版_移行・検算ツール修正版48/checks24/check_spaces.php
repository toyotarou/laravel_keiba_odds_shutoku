<?php
// php check_spaces.php 展開先
declare(strict_types=1);
use App\Support\Baganriki\Bands621 as C;
ob_start();
require $argv[1].'/checks/check_mode_copy15.php';
ob_end_clean();
$counts = [];
foreach(['1st','2nd'] as $role)foreach(['CONFIRMED','UNRESOLVED'] as $status)foreach([0,6,12,16,17] as $idx){
  foreach(['normal'=>'e','empty'=>'','ascii'=>' ', 'fullwidth'=>"\u{3000}",'nbsp'=>"\u{a0}",'zero_width'=>"\u{200b}",'form_feed'=>"\f"] as $space=>$value){
    [$f,$r]=modeFixture15($role,$status);
    $r['horses'][$idx]['evidence'][0]['evidence_id']=$value;
    if($idx<16)$r['horses'][$idx]['evidence_rank_evidence_ids']=[$value];
    $s=['horses'=>$r['horses'],'base_ranks'=>$r['band_ranks'],'rank_sources'=>['A'=>null,'B'=>null,'D'=>null]];
    foreach($s['horses'] as &$row)unset($row['public_candidate'],$row['nonselect_reason']);
    unset($row);
    foreach(['reply','recovery'] as $kind){
      try {
        if($kind==='reply')C::checkReply($f,$r); else C::checkRecovery($f,$s);
        $res='accepted';
      }catch(InvalidArgumentException $e){$res=$e->getMessage();}
      $counts[$space][$kind][$res]=($counts[$space][$kind][$res]??0)+1;
    }
  }
}
echo json_encode($counts,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE),PHP_EOL;

// 単体検査で空白・不可視文字だけのIDを拒否することを改善目標とする。
$bad=[];
foreach($counts as $label=>$paths) {
    $expected=$label==='normal'?'accepted':'BANDS621_EVIDENCE_ID';
    foreach($paths as $path=>$summary) {
        if(($summary[$expected]??0)!==20)$bad[]=$label.'/'.$path;
    }
}
echo "追加検査の改善対象 ",json_encode($bad),PHP_EOL;
exit($bad?1:0);
