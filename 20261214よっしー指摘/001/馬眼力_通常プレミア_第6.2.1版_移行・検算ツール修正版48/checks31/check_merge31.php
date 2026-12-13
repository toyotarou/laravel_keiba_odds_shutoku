<?php
declare(strict_types=1);
// php checks31/check_merge31.php 展開先
// 公開停止、不採用、全取消、参考だけの残存と、選出可能時の欠員申告漏れを区別する。
use App\Support\Baganriki\Bands621 as B;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/php/Bands621.php';
$runners = [];
$nos = [7,9,4,5,2,8,11,3,17,14,16,12,15,1,18,6,10,13];
foreach ($nos as $i => $h) {
    $band = $i<6 ? 'A' : ($i<12 ? 'B' : ($i<16 ? 'D' : 'REF'));
    $runners[] = ['horse_no'=>$h,'win_rank'=>$i+1,'band'=>$band];
}
$totals = $errors = [];
function probe31(string $case, array $active, array $result, bool $good, ?string $mode=null): void {
    global $runners, $totals, $errors;
    $old = serialize([$runners,$active,$result]);
    $key = $case.($good ? '_ok' : '_reject');
    $totals[$key] = ($totals[$key] ?? 0) + 1;
    try {
        if ($mode === null) B::checkMerge($runners, $active, $result);
        else B::checkMerge($runners, $active, $result, $mode);
        $valid = true;
    } catch (InvalidArgumentException $e) {
        $valid = false;
    }
    if ($old !== serialize([$runners,$active,$result])) throw new RuntimeException('原本の変化');
    if ($valid !== $good) $errors[$key] = ($errors[$key] ?? 0) + 1;
}
$none = ['public_candidates'=>[], 'fill'=>[], 'shortfalls'=>[]];
$emptyOrder = ['A'=>[], 'B'=>[], 'D'=>[]];
$run = ['selection_enabled'=>true];
$off = ['selection_enabled'=>false];
$modes = ['FIRM', 'MIXED', 'VOLATILE'];
foreach (range(0,6) as $a) foreach (range(0,6) as $b) foreach (range(0,4) as $d) foreach (range(0,2) as $ref) {
    $active = array_merge(array_slice($nos,0,$a), array_slice($nos,6,$b),
                          array_slice($nos,12,$d), array_slice($nos,16,$ref));
    $empty = ['band_order'=>$emptyOrder] + $none;
    $noSeat = $a + $b + $d === 0;
    probe31('legacy', $active, $none, true);
    probe31('disabled', $active, $off + $empty, true);
    probe31('empty', $active, $run + $empty, $noSeat);
    probe31('no_order', $active, $run + $none, $noSeat);
    foreach ($modes as $mode) {
        probe31('explicit', $active, $run + $empty, $noSeat, $mode);
        probe31('saved', $active, $run + ['allocation_mode'=>$mode] + $empty, $noSeat);
    }
}
foreach ($modes as $mode) {
    $quota = $mode==='FIRM' ? ['A'=>5,'B'=>2,'D'=>0] : ['A'=>3,'B'=>3,'D'=>1];
    $direct = ['A'=>array_slice($nos,0,6), 'B'=>array_slice($nos,6,6), 'D'=>array_slice($nos,12,4)];
    $all = $gaps = [];
    foreach ($quota as $band=>$q) if ($q) {
        $gaps[]=['band'=>$band,'requested'=>$q,'filled'=>0,'missing'=>$q];
        array_push($all, ...array_slice($direct[$band],0,$q));
    }
    $base = $run + ['allocation_mode'=>$mode];
    foreach ([['shortfalls'=>$gaps,'band_order'=>$emptyOrder],
              ['public_candidates'=>array_reverse($all),'band_order'=>$direct]] as $picked) {
        $result = $base + $picked + $none;
        probe31('valid',$nos,$result,true);
        probe31('valid',$nos,$result,true,$mode);
        foreach (array_merge($modes,[null,[],false,'UNKNOWN','']) as $saved) {
            $other = ['allocation_mode'=>$saved]+$result;
            probe31('mode',$nos,$other,$saved===$mode,$mode);
            // 16頭以上では混戦と荒れの枠数は等しい。第4引数なしではどちらも成立する。
            $ok = in_array($saved,$modes,true) && (($saved==='FIRM')===($mode==='FIRM'));
            probe31('stored',$nos,$other,$ok);
        }
    }
    probe31('off_mode',$nos,$off+['allocation_mode'=>$mode]+$none,true);
}
echo "統合時の選出可否・保存モード・取消・欠員 ",json_encode($totals)," 合計 ",array_sum($totals),
     " 不一致 ",array_sum($errors)," ", json_encode($errors),PHP_EOL;
exit($errors ? 1 : 0);
