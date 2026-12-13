<?php
declare(strict_types=1);
use App\Support\Baganriki\Bands621 as B;
require __DIR__.'/h4_matrix.php';
foreach (['両率あり・採点済','両率あり・引用','両率あり・未引用'] as $case) {
    $one=packet('1st',7,$case);
    $two=packet('2nd',7,$case);
    B::checkFrozenPair($one[0],$two[0],true);
    $status=[];
    foreach ([$one,$two] as [$f,$a,$r]) {
        foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$reply) {
            try { B::$method($f,$reply,true); $status[]='OK'; }
            catch (InvalidArgumentException $e) { $status[]=$e->getMessage(); }
        }
    }
    // 一致加点0、独立根拠数は同一の合成例。両役の全順位はこの条件で等しい。
    if ($one[1]['selection_ranks']!==$two[1]['selection_ranks']) throw new RuntimeException('両役の順位に相違');
    $data=['selection_enabled'=>true,'allocation_mode'=>'MIXED','buy_recommended'=>false,
        'public_candidates'=>$one[1]['public_candidates'],'band_order'=>$one[1]['selection_ranks'],
        'fill'=>[],'shortfalls'=>[],'actual_quota'=>$one[0]['quota']];
    if ($status===['OK','OK','OK','OK']) {
        B::checkMerge($one[0]['runners'],range(1,18),$data,'MIXED');
        $merge='OK';
    } else $merge='未実施';
    echo json_encode([$case,$one,$two,$status,$data,$merge],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),PHP_EOL;
}
