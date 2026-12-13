<?php
declare(strict_types=1);
// php checks/check_mode_copy15.php <展開先>
// 合成した18頭の抜粋で、凍結した正式判定と回答の転記を確認。実アプリ側の別検査は含まない。
// 期待に合えば終了値0。不整合が通る、または正常な対照例を拒否すれば1。
use App\Support\Baganriki\Bands621 as Check;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/php/Bands621.php';
function modeFixture15(string $role, string $status, string $allocation = "MIXED"): array {
    $on = $status !== 'UNRESOLVED';
    $q = !$on ? null : ($allocation==='FIRM' ? ['A'=>5,'B'=>2,'D'=>0] : ['A'=>3,'B'=>3,'D'=>1]);
    $own = $q;
    if ($on && $role==='2nd') $own['A']-=2;
    $shared = [
        'ai_role'=>$role,'selection_enabled'=>$on,'target_count'=>7,
        'role_cap'=>$on ? array_sum($own) : 0, 'quota'=>$q, 'role_quota'=>$own,
        'mode'=>$status==='CONFIRMED'?$allocation:'UNKNOWN',
        'mode_status'=>$status,'allocation_mode'=>$on?$allocation:null,
        'mode_policy_id'=>'sample-v1','learning_stage'=>'COLLECT_ONLY',
    ];
    $f = $shared + ['N'=>18,'runners'=>[]];
    $ranks = ['A'=>range(1,6),'B'=>range(7,12),'D'=>range(13,16)];
    $r = $shared + ['horses'=>[], 'public_candidates'=>[], 'validation_issues'=>[], 'shortfalls'=>[],
           'band_ranks'=>$ranks,'selection_ranks'=>$ranks,'evidence_band_ranks'=>$ranks,'yellow_reviews'=>[]];
    foreach ($ranks as $band=>$list) {
        if ($on) array_push($r['public_candidates'], ...array_slice($list, 0, $own[$band]));
        $boundary = $on && $own[$band] > 0;
        $r['yellow_reviews'][$band]=[
            'decision'=>!$on?'SELECTION_DISABLED':($boundary?'KEEP':'NO_BOUNDARY'),
            'incumbent'=>$boundary?$list[$own[$band]-1]:null,
            'challenger'=>$boundary?$list[$own[$band]]:null,
        ];
    }
    foreach (range(1,18) as $h) {
        $b = $h<=6?'A':($h<=12?'B':($h<=16?'D':'REF'));
        $f['runners'][]=['horse_no'=>$h,'win_rank'=>$h,'band'=>$b];
        $selected = in_array($h,$r['public_candidates'],true);
        $r['horses'][]=[
            'horse_no'=>$h,'band'=>$b,'tier'=>'B','eligibility'=>'ELIGIBLE',
            'scores'=>['H1'=>20,'H2'=>0,'H3'=>0,'H4'=>0,'H5'=>0,'V2'=>0,'V5'=>0],
            'score_status'=>'complete','observed_sum'=>20,'total_score'=>20,'observed_cap'=>86,
            'evidence'=>[['evidence_id'=>'e','family'=>'ability']],
            'rank_basis'=>$b==='REF'?'NOT_RANKED':'SCORE',
            'evidence_rank_evidence_ids'=>$b==='REF'?[]:['e'],
            'public_candidate'=>$selected,
            'nonselect_reason'=>$selected?null:['code'=>!$on?'SELECTION_DISABLED':($b==='REF'?'REFERENCE_ONLY':'BAND_QUOTA')],
        ];
    }
    return [$f,$r];
}
function probe15(array $frozen, array $answer, string $label, ?string $error = null): void {
    global $totals;
    $before = serialize([$frozen, $answer]);
    $actual = null;
    try { Check::checkReply($frozen, $answer); }
    catch (InvalidArgumentException $ex) { $actual = $ex->getMessage(); }
    if ($actual !== $error || serialize([$frozen, $answer]) !== $before) {
        throw new RuntimeException("$label 期待した判定または原本と不一致 ".($actual ?? '受理'));
    }
    $totals[$label] = ($totals[$label] ?? 0) + 1;
}

$totals = [];
foreach (['1st','2nd'] as $role) foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $status) {
    [$f,$r] = modeFixture15($role,$status);
    $on = $f['selection_enabled'];
    probe15($f,$r,'正常');
    foreach (['FIRM','VOLATILE'] as $allocation) {
        [$left,$right] = modeFixture15($role,$status,$allocation);
        if (!$on) $left['allocation_mode'] = $right['allocation_mode'] = $allocation;
        probe15($left,$right,'別配分');
    }
    // 旧抜粋との互換性。実回答ではスキーマが両項目の存在を別途確認する。
    foreach ([['mode'],['mode_status'],['mode','mode_status']] as $keys) {
        $drop = array_flip($keys);
        probe15(array_diff_key($f,$drop),array_diff_key($r,$drop),'両側で省略');
    }
    probe15($f,array_replace($r,['allocation_mode'=>$on?'VOLATILE':'MIXED']),'配分転記違い','BANDS621_ALLOCATION_MODE');
    probe15($f,array_replace($r,['selection_enabled'=>!$on]),'選出可否違い','BANDS621_ENABLED');
    foreach (['mode'=>$r['mode']==='MIXED'?'FIRM':'MIXED',
              'mode_status'=>$status==='UNRESOLVED'?'CONFIRMED':'UNRESOLVED'] as $key=>$v) {
        $code = 'BANDS621_'.strtoupper($key);
        $change = [$key=>$v];
        probe15($f,array_replace($r,$change),'回答転記違い',$code);
        probe15(array_replace($f,$change),$r,'凍結側のみ変更',$code);
        probe15(array_diff_key($f,$change),$r,'凍結側で欠落',$code);
        probe15($f,array_diff_key($r,$change),'回答で欠落',$code);
        foreach ([null,false,true,0,1,1.0,[],[$r[$key]],''," \t　"] as $bad) {
            $left = array_replace($f,[$key=>$bad]);
            $right = array_replace($r,[$key=>$bad]);
            probe15($left,$r,'凍結側の型違い等',$code);
            probe15($f,$right,'回答の型違い等',$code);
            probe15($left,$right,'両側の型違い等',$code);
        }
    }
}
$valid = $totals['正常'] + $totals['別配分'] + $totals['両側で省略'];
$bad = array_sum($totals) - $valid;
if ($valid !== 36 || $bad !== 420 || $totals['回答転記違い'] !== 12) {
    throw new RuntimeException('正式判定の試験件数不一致 '.json_encode($totals,JSON_UNESCAPED_UNICODE));
}
echo "正式判定・判定状態　両役で正常{$valid}件を受理、異常{$bad}件を拒否（うち修正版14で見逃した回答の転記違い12件）。原本保持も確認　合格", PHP_EOL;
