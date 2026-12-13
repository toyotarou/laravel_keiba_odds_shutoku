<?php
declare(strict_types=1);
// php checks30/check_reply30.php 展開先
// 仕様1.2・3・4・5節。実配信や投票なし。単独と両役の凍結、通常・復旧・統合を照合。
use App\Support\Baganriki\Bands621 as Guard30;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks/check_mode_copy15.php';
ob_end_clean();

$count30 = $errors30 = [];
function testReply30(string $method, array $args, string $why = ''): void {
    global $count30, $errors30;
    $before = serialize($args);
    $code = '';
    try { Guard30::$method(...$args); }
    catch (InvalidArgumentException $error) { $code = $error->getMessage(); }
    if (serialize($args) !== $before) throw new RuntimeException('照合元の変更');
    $key = $method.($why === '' ? '_ok' : '_reject');
    $count30[$key] = ($count30[$key] ?? 0) + 1;
    if ($code !== ($why === '' ? '' : 'BANDS621_'.$why)) {
        $msg = $key.' expected='.$why.' got='.($code ?: 'accepted');
        $errors30[$msg] = ($errors30[$msg] ?? 0) + 1;
    }
}

function recordsReply30(string $role, string $state, string $mode): array {
    [$f,$a] = modeFixture15($role, $state, $mode);
    $schema = 'baganriki-v041-r12-2-w2-score7-yellow-v2-bands621';
    $ids = ['race_id'=>'R30','schema_version'=>$schema,'prompt_version'=>$schema.'-20261213',
            'snapshot_hash'=>str_repeat($role==='1st'?'a':'b',64)];
    $a += $ids;
    $f += $ids + ['input_freeze_at'=>'2026-12-13T15:04:00+09:00',
                  'prompt_text_revision'=>'SCORE7_YELLOW_BANDS621_20261213'];
    $y = ['basis'=>'PREMIUM_YELLOW_ROUTED_6M_V2', 'race_id'=>'R30','input_freeze_at'=>$f['input_freeze_at'],
          'valid_counts'=>['A'=>6,'B'=>6,'D'=>4], 'method_by_band'=>array_fill_keys(['A','B','D'],'CAL_3IN_ALL_V6')];
    foreach ($f['runners'] as $h) {
        $p = $h['win_rank'];
        $y['rows'][] = ['horse_no'=>$h['horse_no'],'win_rank'=>$p,'status'=>$p>16?'UNAVAILABLE':'READY',
                        'rank_x2'=>$p>16 ? null : 2*(1+($p-1)%6)];
    }
    $f['yellow_expected_v2'] = $y;
    $r = $ids + ['ai_role'=>$role, 'base_ranks'=>$a['band_ranks'],'rank_sources'=>array_fill_keys(['A','B','D'],null)];
    foreach ($a['horses'] as $row) $r['horses'][] = array_diff_key($row,['public_candidate'=>1,'nonselect_reason'=>1]);
    return [$f,$a,$r];
}

foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $state) foreach (['FIRM','MIXED','VOLATILE'] as $mode) {
    [$first] = recordsReply30('1st',$state,$mode);
    [$second] = recordsReply30('2nd',$state,$mode);
    testReply30('checkFrozenPair', [$first,$second]);
    $x = array_diff_key($first,['prompt_text_revision'=>1]);
    $z = array_diff_key($second,['prompt_text_revision'=>1]);
    foreach ([[$x,$second],[$first,$z],[$x,$z]] as $pair)
        testReply30('checkFrozenPair',$pair,'PAIR_PROMPT_TEXT_REVISION');
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r] = recordsReply30($role,$state,$mode);
        $on = $f['selection_enabled'];
        testReply30('checkReply',[$f,$a]);
        testReply30('checkYellowInput',[$f]);
        testReply30('checkRecovery',[$f,$r]);
        $reordered = $f;
        if ($on) foreach (['quota','role_quota'] as $key) $reordered[$key] = array_reverse($f[$key],true);
        testReply30('checkYellowInput',[$reordered]);
        testReply30('checkRecovery',[$reordered,$r+['role_quota'=>$f['role_quota'],'quota'=>$f['quota']]]);
        $minimal = array_intersect_key($f, array_flip(['N','runners','race_id','input_freeze_at','yellow_expected_v2']));
        testReply30('checkYellowInput',[$minimal]);
        $reduced = $r;
        $reduced['base_ranks']['A'] = null;
        unset($reduced['base_ranks']['D']);
        testReply30('checkRecovery',[$f,$reduced]);
        foreach (['target_count'=>[6,'TARGET_COUNT'], 'role_cap'=>[$f['role_cap']+1,'ROLE_CAP'],
                  'allocation_mode'=>['UNKNOWN','ALLOCATION_MODE'],'mode'=>["\u{3000}",'MODE'],
                  'mode_status'=>[false,'MODE_STATUS'], 'quota'=>[['A'=>1,'B'=>0,'D'=>0],'RACE_QUOTA'],
                  'role_quota'=>[['A'=>0,'B'=>0,'D'=>0],$on?'ROLE_CAP':'DISABLED_QUOTA']] as $k=>[$bad,$why]) {
            $wrong = [$k=>$bad]+$f;
            testReply30('checkYellowInput',[$wrong],$why);
            testReply30('checkRecovery',[$wrong,$r],$why);
        }
        foreach (['target_count','role_cap','allocation_mode','quota','mode','mode_status','mode_policy_id','learning_stage'] as $k) {
            $lost = array_diff_key($f,[$k=>true]);
            $err = $k==='quota'?'RACE_QUOTA':strtoupper($k);
            testReply30('checkReply',[$lost,array_diff_key($a,[$k=>true])],$err);
            testReply30('checkRecovery',[$lost,$r],$err);
            testReply30('checkYellowInput',[$lost],$err);
        }
        foreach (['mode'=>'別のモード','mode_policy_id'=>'別の識別子','selection_enabled'=>!$on,
                  'target_count'=>5,'role_cap'=>-1] as $k=>$bad) {
            testReply30('checkRecovery',[$f,[$k=>$bad]+$r],$k==='selection_enabled'?'ENABLED':strtoupper($k));
        }
        $x = $f;
        $x['input_freeze_at'] = "\u{200b}";
        $noYellow = $a;
        foreach ($noYellow['yellow_reviews'] as $b=>$review)
            if ($review['decision']==='KEEP') $noYellow['yellow_reviews'][$b]['decision']='YELLOW_UNAVAILABLE';
        testReply30('checkReply',[$x,$noYellow],'INPUT_FREEZE_AT');
        testReply30('checkRecovery',[$x,$r],'INPUT_FREEZE_AT');
        foreach (['input_freeze_at','collection_audit','signals','S','buy_recommended','race_metrics',
                  'expected_reviews','yellow_expected_v2','model_version'] as $k) {
            testReply30('checkReply',[$f,$a+[$k=>true]],'REPLY_FIELDS');
        }
        foreach (['A','B','D'] as $b) {
            $x = $a;
            $x['yellow_reviews'][$b]['expected'] = 1;
            testReply30('checkReply',[$f,$x],'REVIEW_'.$b);
        }
        foreach ([0,6,12,16,17] as $idx) foreach (['public_candidate'=>false,'nonselect_reason'=>null] as $k=>$v) {
            $x = $r;
            $x['horses'][$idx][$k] = $v;
            testReply30('checkRecovery',[$f,$x],'RECOVERY_PUBLIC');
        }
        testReply30('checkRecovery',[$f,$r+['public_candidates'=>[]]],'RECOVERY_PUBLIC');
    }
    // 固定後に参考馬1頭とD帯の1頭を取り消しても、16頭以上なら目標は7頭。
    if ($state!=='CONFIRMED') continue;
    $live = array_column($first['runners'],'horse_no');
    foreach ([[],[17],[16,18]] as $remove) {
        $active = array_values(array_diff($live,$remove));
        $ranks = ['A'=>range(1,6),'B'=>range(7,12),'D'=>array_values(array_diff(range(13,16),$remove))];
        $result = ['fill'=>[],'shortfalls'=>[],'band_order'=>$ranks,'public_candidates'=>[]];
        foreach ($first['quota'] as $b=>$q) array_push($result['public_candidates'], ...array_slice($ranks[$b],0,$q));
        $args = [$first['runners'],$active];
        $empty = ['public_candidates'=>[],'shortfalls'=>[],'fill'=>[],'selection_enabled'=>false];
        testReply30('checkMerge',[...$args,$empty]);
        foreach ([null,$mode] as $chosenMode) {
            testReply30('checkMerge',[...$args,['selection_enabled'=>true]+$result,$chosenMode]);
            testReply30('checkMerge',[...$args,['selection_enabled'=>false]+$result,$chosenMode],'LIVE_DISABLED');
            testReply30('checkMerge',[...$args,['selection_enabled'=>0]+$result,$chosenMode],'LIVE_ENABLED');
        }
    }
}
echo '検査結果 ', json_encode($count30), ' 合計 ', array_sum($count30), '件、不一致 ',array_sum($errors30),'件', PHP_EOL;
if ($errors30) { echo json_encode($errors30,JSON_UNESCAPED_UNICODE), PHP_EOL; exit(1); }
