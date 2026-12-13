<?php
declare(strict_types=1);
// php checks32/check_flow32.php 展開先
// 凍結時の版・判定、送信用ハッシュ、復旧の公開欄、取消後の統合記録を再現する。
use App\Support\Baganriki\Bands621 as Flow32;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks31/check_reply31.php';
ob_end_clean(); // 準備で実行した既存試験は集計に含めない。
$counts32 = $errors32 = [];
function checkFlow32(string $method, array $args, string $reject=''): void {
    global $counts32, $errors32;
    $expected=$reject==='' ? '' : 'BANDS621_'.$reject;
    $actual='';
    $before=serialize($args);
    try { Flow32::$method(...$args); }
    catch (InvalidArgumentException $ex) { $actual=$ex->getMessage(); }
    if (serialize($args)!==$before) throw new RuntimeException('検査で入力が変化');
    $group=$method.($expected==='' ? '_accept' : '_reject');
    $counts32[$group]=1+($counts32[$group]??0);
    if ($expected!==$actual) {
        $label=$group.'/'.($expected?:'accept').'/'.($actual?:'accept');
        $errors32[$label]=1+($errors32[$label]??0);
    }
}
foreach (['FIRM','MIXED','VOLATILE'] as $mode32) {
    foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $state32) {
        [$first32]=packetReply31('1st',$state32,$mode32);
        [$second32]=packetReply31('2nd',$state32,$mode32);
        checkFlow32('checkFrozenPair',[$first32,$second32]);
        foreach (['1st','2nd'] as $role32) {
            [$f32,$a32,$r32]=packetReply31($role32,$state32,$mode32);
            checkFlow32('checkYellowInput',[$f32]);
            checkFlow32('checkReply',[$f32,$a32]);
            checkFlow32('checkRecovery',[$f32,$r32]);
            $omit32=array_diff_key($f32,['schema_version'=>true,'prompt_version'=>true]);
            $pair32=$role32==='1st' ? [$omit32,$second32] : [$first32,$omit32];
            checkFlow32('checkFrozenPair',$pair32,'PAIR_SCHEMA_VERSION');
            foreach (['schema_version','prompt_version','prompt_text_revision','snapshot_hash'] as $key32) {
                $bad32=array_diff_key($f32,[$key32=>true]);
                $err32=strtoupper($key32);
                checkFlow32('checkYellowInput',[$bad32],$err32);
                if ($key32==='prompt_text_revision') continue;
                $pair32=$role32==='1st' ? [$bad32,$second32] : [$first32,$bad32];
                checkFlow32('checkFrozenPair',$pair32,$key32==='snapshot_hash'?$err32:'PAIR_'.$err32);
                if ($key32!=='snapshot_hash') {
                    checkFlow32('checkReply',[$bad32,$a32],$err32);
                    checkFlow32('checkRecovery',[$bad32,$r32],$err32);
                }
            }
            foreach (['mode_status'=>['UNRESOLVED ',"PROVISIONAL\u{200b}",'confirmed','別判定'],
                      'mode'=>['UNKNOWN ',"\u{3000}MIXED",'firm','別モード']] as $key32=>$values32) {
                foreach ($values32 as $value32) {
                    $change32=[$key32=>$value32];
                    $bad32=$change32+$f32;
                    $err32=strtoupper($key32);
                    checkFlow32('checkYellowInput',[$bad32],$err32);
                    checkFlow32('checkReply',[$bad32,$change32+$a32],$err32);
                    checkFlow32('checkRecovery',[$bad32,$r32],$err32);
                    if ($role32==='1st') {
                        checkFlow32('checkFrozenPair',[$change32+$first32,$change32+$second32],$err32);
                    }
                }
            }
            foreach (['public_candidate'=>false,'nonselect_reason'=>null] as $key32=>$value32) {
                checkFlow32('checkRecovery',[$f32,$r32+[$key32=>$value32]],'RECOVERY_PUBLIC');
            }
            foreach ([0,6,12,16,17] as $index32) {
                $bad32=$r32;
                $bad32['horses'][$index32]['public_candidates']=[];
                checkFlow32('checkRecovery',[$f32,$bad32],'RECOVERY_PUBLIC');
            }
        }
    }

    // 馬番と人気が等しい18頭。取消で頭数目標とDの実在頭数が変わる例を含む。
    [$f32,$a32]=packetReply31('1st','CONFIRMED',$mode32);
    foreach ([18,16,15,14,13,12,9,8] as $n32) {
        $live32=range(1,$n32);
        $order32=[];
        foreach ($a32['band_ranks'] as $band32=>$numbers32)
            $order32[$band32]=array_values(array_intersect($numbers32,$live32));
        $target32=$n32<=8?4:($n32<=13?5:($n32<=15?6:7));
        $layout32=['FIRM'=>[4=>'310',5=>'410',6=>'420',7=>'520'],
                   'MIXED'=>[4=>'220',5=>'320',6=>'321',7=>'331'],
                   'VOLATILE'=>[4=>'211',5=>'221',6=>'321',7=>'331']];
        [$qa32,$qb32,$qd32]=array_map('intval',str_split($layout32[$mode32][$target32]));
        if ($n32<=12) { $qb32+=$qd32; $qd32=0; }
        $picked32=array_merge(array_slice($order32['A'],0,$qa32),array_slice($order32['B'],0,$qb32),
                              array_slice($order32['D'],0,$qd32));
        $base32=['allocation_mode'=>$mode32,'buy_recommended'=>false,'public_candidates'=>$picked32,
                 'fill'=>[],'shortfalls'=>[],'band_order'=>$order32];
        $off32=['mode_status'=>'UNRESOLVED','selection_enabled'=>false,'public_candidates'=>[]]+$base32;
        $on32=['mode_status'=>'CONFIRMED','mode'=>$mode32,'selection_enabled'=>true]+$base32;
        $temp32=['mode_status'=>'PROVISIONAL','mode'=>'UNKNOWN','S'=>null]+$on32;
        $args32=[$f32['runners'],$live32];
        checkFlow32('checkMerge',[...$args32,$off32]);
        foreach ([null,$mode32] as $given32) {
            foreach ([$on32,$temp32,$base32] as $ok32) {
                checkFlow32('checkMerge',[...$args32,$ok32,$given32]);
                foreach ([true,0,'false',null] as $x32)
                    checkFlow32('checkMerge',[...$args32,['buy_recommended'=>$x32]+$ok32,$given32],'BUY_RECOMMENDED');
                checkFlow32('checkMerge',[...$args32,['mode_status'=>'UNRESOLVED']+$ok32,$given32],'LIVE_DISABLED');
            }
            checkFlow32('checkMerge',[...$args32,['S'=>0]+$temp32,$given32],'PROVISIONAL_S');
            checkFlow32('checkMerge',[...$args32,['mode'=>$mode32]+$temp32,$given32],'MODE');
            checkFlow32('checkMerge',[...$args32,['mode_status'=>'UNRESOLVED ']+$on32,$given32],'MODE_STATUS');
            foreach (['FIRM ',[],null] as $badMode32)
                checkFlow32('checkMerge',[...$args32,['mode'=>$badMode32]+$on32,$given32],'MODE');
        }
    }
}
echo '凍結・回答・復旧・取消後の統合 ',json_encode($counts32),' 合計 ',array_sum($counts32),
     '件、不一致 ',array_sum($errors32),'件',PHP_EOL;
if ($errors32) { echo json_encode($errors32),PHP_EOL; exit(1); }
