<?php
declare(strict_types=1);
// 取消後の候補、補充と停止の独立照合。php flow_merge.php 展開先
use App\Support\Baganriki\Bands621 as CheckM;
if ($argc!==2) exit(2);
require $argv[1].'/php/Bands621.php';
function checkMCase(array $data, bool $valid): void {
    global $stats, $errors;
    $before=serialize($data);
    $err='';
    try {CheckM::checkMerge(...$data);} catch (InvalidArgumentException $e) {$err=$e->getMessage();}
    if ($before!==serialize($data)) throw new RuntimeException('原本が変化');
    $key=($valid?'valid':'invalid').($err===''?'_accept':'_reject');
    $stats[$key]=1+($stats[$key]??0);
    if ($valid!==($err==='')) $errors[$key.'/'.$err]=1+($errors[$key.'/'.$err]??0);
}
$stats=$errors=[];
for ($offset=0;$offset<18;++$offset) {
    // 馬番と順位の組合せを変え、元のランナーを逆に格納。
    $runners=[];
    foreach(range(1,18) as $rank) {
        $no[$rank]=($offset+18-$rank)%18+1;
        $runners[]=['horse_no'=>$no[$rank],'win_rank'=>$rank,'band'=>$rank<=6?'A':($rank<=12?'B':($rank<=16?'D':'REF'))];
    }
    $runners=array_reverse($runners);
    $nums=static fn($ranks)=>array_map(static fn($rank)=>$no[$rank],$ranks);
    $empty=['public_candidates'=>[],'fill'=>[],'shortfalls'=>[]];
    foreach([[],[17],[18,17],[13,12,8,1,17],[10,1,3,17,16,18],[3,12,13,7,17,18,1]] as $live) {
        $active=$nums($live);
        $stop=$empty+['selection_enabled'=>false,'mode_status'=>'UNRESOLVED'];
        checkMCase([$runners,$active,$stop],true);
        checkMCase([$runners,$active,['shortfalls'=>[['band'=>'A']]]+$stop],false);
        if (count($live)<3) {
            foreach(['FIRM','MIXED','VOLATILE'] as $mode) {
                $r=$empty+['selection_enabled'=>true,'band_order'=>['A'=>[],'B'=>[],'D'=>[]]];
                checkMCase([$runners,$active,$r,$mode],true);
                checkMCase([$runners,$active,['public_candidates'=>[$no[17]]]+$r,$mode],false);
            }
        }
    }
    // 取消13頭でA1/B2/D1/REF1が残存。どの配分も実在頭数でA1/B2/D1に収まる。
    $active=$nums([13,12,8,1,17]);
    $order=['A'=>$nums([1]),'B'=>$nums([12,8]),'D'=>$nums([13])];
    foreach(['FIRM','MIXED','VOLATILE'] as $mode) {
        $r=['public_candidates'=>$nums([13,12,8,1]),'band_order'=>$order,'actual_quota'=>['A'=>1,'B'=>2,'D'=>1],
            'selection_enabled'=>true,'mode_status'=>'PROVISIONAL','mode'=>'UNKNOWN','S'=>null,'allocation_mode'=>$mode]+$empty;
        checkMCase([$runners,$active,$r,$mode],true);
        foreach([['public_candidates'=>$nums([13,12,8,17])],['public_candidates'=>$nums([13,12,8,2])],
                 ['actual_quota'=>['A'=>2,'B'=>2,'D'=>0]],['mode_status'=>'UNRESOLVED'],['S'=>1],
                 ['band_order'=>['A'=>$nums([2,1]),'B'=>$order['B'],'D'=>$order['D']]]] as $change) {
            checkMCase([$runners,$active,$change+$r,$mode],false);
        }
    }
    // 取消11頭でA2/B3/D0/REF2。適格はB3だけ。MIXEDの残るA1枠は未充足。
    $active=$nums([10,9,7,1,2,17,18]);
    $fill=[['horse_no'=>$no[9],'requested'=>'A','actual'=>'B']];
    $sf=[['band'=>'A','requested'=>2,'filled'=>1,'missing'=>1]];
    $r=['public_candidates'=>$nums([9,10,7]),'band_order'=>['A'=>[],'B'=>$nums([10,7,9]),'D'=>[]],
        'actual_quota'=>['A'=>0,'B'=>3,'D'=>0],'selection_enabled'=>true,'allocation_mode'=>'MIXED','fill'=>$fill,'shortfalls'=>$sf];
    checkMCase([$runners,$active,$r,'MIXED'],true);
    foreach ([['fill'=>[['horse_no'=>$no[10],'requested'=>'A','actual'=>'B']]],['shortfalls'=>[]],
              ['shortfalls'=>[['band'=>'A','requested'=>2,'filled'=>0,'missing'=>2]]],
              ['band_order'=>['A'=>[$no[2]],'B'=>$nums([10,7,9]),'D'=>[]]],['agreement_bonus'=>[$no[17]=>1]]] as $change) {
        checkMCase([$runners,$active,$change+$r,'MIXED'],false);
    }
}
echo json_encode($stats), ' 不一致 ',array_sum($errors),' ',json_encode($errors),PHP_EOL;
exit($errors?1:0);
