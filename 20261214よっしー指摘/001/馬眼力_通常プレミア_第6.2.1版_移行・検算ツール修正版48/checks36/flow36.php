<?php
declare(strict_types=1);
// php checks36/flow36.php 展開先。合成した凍結回答と取消後の統合記録を照合する。
use App\Support\Baganriki\Bands621 as Flow36;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks31/check_reply31.php';
ob_end_clean();
require_once __DIR__.'/../checks35/fixture35.php';

$results36=$errors36=[];
function trialFlow36(string $method, array $args, string $expected=''):void {
    global $results36,$errors36;
    $before=serialize($args);
    $code='';
    try { Flow36::$method(...$args); }
    catch (InvalidArgumentException $e) { $code=$e->getMessage(); }
    if (serialize($args)!==$before) throw new RuntimeException('入力または回答の変更');
    $key=$method.'/'.($expected?:'accept');
    $results36[$key]=1+($results36[$key]??0);
    if ($code!==($expected?'BANDS621_'.$expected:'')) {
        $why=$key.'/'.($code?:'accepted');
        $errors36[$why]=1+($errors36[$why]??0);
    }
}

// S は復旧の必須欄にしない。双方が同じ値を明示した場合と、片方だけ省略した場合を区別。
foreach (['1st','2nd'] as $role36) foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $state36)
foreach (['FIRM','MIXED','VOLATILE'] as $mode36) {
    $records36=[];
    [$f36,$a36,$r36]=packet35($role36,$records36,$state36,$mode36);
    $f36['source_registry']=registry35($records36);
    foreach (range(1,18) as $h36) {
        $common36=['scope'=>'HORSE','horse_nos'=>[$h36],'dependency_role'=>'SIGNAL','unit'=>'rank'];
        $f36['source_registry']['h'.$h36.'_rank']=['field'=>'rank','value'=>2]+$common36;
        $f36['source_registry']['q'.$h36]=['field'=>'win_rank','slot_offset'=>6,'value'=>$h36]+$common36;
    }
    $s36=$state36==='CONFIRMED'?2:null;
    $frozen36=['S'=>$s36]+$f36;
    trialFlow36('checkReply',[$frozen36,$a36,true]);
    trialFlow36('checkReply',[$frozen36,['S'=>$s36]+$a36,true],'REPLY_FIELDS');
    trialFlow36('checkRecovery',[$frozen36,$r36,true]);
    trialFlow36('checkRecovery',[$frozen36,['S'=>$s36]+$r36,true]);
    trialFlow36('checkRecovery',[$f36,['S'=>null]+$r36,true]);
    foreach ([0,false,'2',3,$s36===null?2:null] as $other36) {
        trialFlow36('checkRecovery',[$frozen36,['S'=>$other36]+$r36,true],
            $state36==='PROVISIONAL'?'PROVISIONAL_S':'RECOVERY_S');
    }
}

// 1〜18番人気と馬番をずらす。取消後も元の帯と適格性を保ち、帯内の候補外には加点可能。
foreach (range(0,17) as $shift36) {
    $runners36=$numbers36=[];
    foreach (range(1,18) as $rank36) {
        $n36=$numbers36[$rank36]=1+($shift36+18-$rank36)%18;
        $runners36[]=['horse_no'=>$n36,'win_rank'=>$rank36,'band'=>$rank36<=6?'A':($rank36<=12?'B':($rank36<=16?'D':'REF'))];
    }
    $ids36=static fn(array $ranks):array=>array_map(static fn(int $rank):int=>$numbers36[$rank],$ranks);
    foreach ([18,16,15,14] as $remaining36) {
        $live36=$ids36(range(1,$remaining36));
        $picks36=$ids36($remaining36>=16?[1,2,3,7,8,9,13]:[1,2,3,7,8,13]);
        $order36=['A'=>$ids36([1,2,3,4]),'B'=>$ids36([7,8,9,10]),'D'=>$ids36([13])];
        $row36=['selection_enabled'=>true,'public_candidates'=>$picks36,'band_order'=>$order36,
            'allocation_mode'=>'MIXED','fill'=>[],'shortfalls'=>[]];
        foreach ([null,'MIXED'] as $arg36) {
            foreach ([1,4,7,10,13] as $rank36) {
                $bonus36=['agreement_bonus'=>[$numbers36[$rank36]=>1]];
                trialFlow36('checkMerge',[$runners36,$live36,$bonus36+$row36,$arg36]);
            }
            foreach ([5,11,14] as $rank36) {
                foreach ([0,0.0,1,0.5] as $score36) {
                    $bonus36=['agreement_bonus'=>[$numbers36[$rank36]=>$score36]];
                    trialFlow36('checkMerge',[$runners36,$live36,$bonus36+$row36,$arg36],
                        $score36>0?'MERGED_BONUS_ORDER':'');
                }
            }
            foreach ([17,18] as $rank36) {
                $bonus36=['agreement_bonus'=>[$numbers36[$rank36]=>1]];
                trialFlow36('checkMerge',[$runners36,$live36,$bonus36+$row36,$arg36],'MERGED_REFERENCE');
            }
        }
    }
}
echo '通常・復旧の転記と取消後の一致加点 ',json_encode($results36),' 合計 ',array_sum($results36),
    ' 不一致 ',array_sum($errors36),' ',json_encode($errors36),PHP_EOL;
if ($errors36 || array_sum($results36)!==2916) exit(1);
