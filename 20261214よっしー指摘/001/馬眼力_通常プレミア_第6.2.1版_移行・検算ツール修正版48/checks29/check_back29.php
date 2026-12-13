<?php
declare(strict_types=1);
// php checks29/check_back29.php 展開先
// 通常仕様1.1、3、4節。合成した両役入力を使い、原本・役割差・行順を保つことも確認する。
use App\Support\Baganriki\Bands621 as Guards29;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks/check_mode_copy15.php';
ob_end_clean();

$counts29 = $failed29 = [];
function trialBack29(string $kind, array $a, array $b, string $reject = ''): void {
    global $counts29, $failed29;
    $before = serialize([$a, $b]);
    $got = '';
    try {
        if ($kind === 'pair') Guards29::checkFrozenPair($a, $b);
        elseif ($kind === 'input') Guards29::checkYellowInput($a);
        else Guards29::checkReply($a, $b);
    } catch (InvalidArgumentException $e) {
        $got = $e->getMessage();
    }
    if (serialize([$a, $b]) !== $before) throw new RuntimeException('検査で入力が変化');
    $key = $kind.($reject === '' ? '_accept' : '_reject');
    $counts29[$key] = ($counts29[$key] ?? 0) + 1;
    if ($got !== ($reject === '' ? '' : 'BANDS621_'.$reject)) {
        $label = $key.' expected='.$reject.' got='.$got;
        $failed29[$label] = 1 + ($failed29[$label] ?? 0);
    }
}

function yellowBack29(array $f): array {
    $f += ['race_id'=>'試験-29','input_freeze_at'=>'2026-12-13T15:04:00+09:00',
           'prompt_text_revision'=>'SCORE7_YELLOW_BANDS621_20261213',
           'snapshot_hash'=>str_repeat($f['ai_role']==='1st' ? 'a' : 'b', 64)];
    $y = ['race_id'=>$f['race_id'],'input_freeze_at'=>$f['input_freeze_at'],
          'basis'=>'PREMIUM_YELLOW_ROUTED_6M_V2','method_by_band'=>array_fill_keys(['A','B','D'],'CAL_3IN_ALL_V6'),
          'valid_counts'=>['A'=>0,'B'=>0,'D'=>0],'rows'=>[]];
    foreach ($f['runners'] as $runner) {
        $b = $runner['band'];
        $y['rows'][] = ['horse_no'=>$runner['horse_no'],'win_rank'=>$runner['win_rank'],
                        'status'=>$b==='REF'?'UNAVAILABLE':'READY',
                        'rank_x2'=>$b==='REF'?null:2*(++$y['valid_counts'][$b])];
    }
    $f['yellow_expected_v2'] = $y;
    return $f;
}

function answerBack29(array $r, string $b, string $d): array {
    $r['yellow_reviews'][$b]['decision'] = $d;
    if ($d !== 'SWAP') return $r;
    $i = $r['yellow_reviews'][$b]['incumbent'];
    $j = $r['yellow_reviews'][$b]['challenger'];
    $q = $r['role_quota'][$b];
    $r['selection_ranks'][$b][$q-1] = $j;
    $r['selection_ranks'][$b][$q] = $i;
    $r['public_candidates'][array_search($i, $r['public_candidates'], true)] = $j;
    $r['horses'][$i-1]['public_candidate'] = false;
    $r['horses'][$i-1]['nonselect_reason'] = ['code'=>'BAND_QUOTA'];
    $r['horses'][$j-1]['public_candidate'] = true;
    $r['horses'][$j-1]['nonselect_reason'] = null;
    return $r;
}

foreach (['1st','2nd'] as $role) foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $state)
foreach (['FIRM','MIXED','VOLATILE'] as $mode) {
    [$old, $r] = modeFixture15($role, $state, $mode);
    $f = yellowBack29($old);
    trialBack29('input', $f, []);
    foreach (['schema_version'=>'旧版','prompt_version'=>'旧版','prompt_text_revision'=>'旧版',
              'snapshot_hash'=>str_repeat('Z',64),'ai_role'=>'3rd','learning_stage'=>'training'] as $name=>$v) {
        trialBack29('input', [$name=>$v]+$f, [], strtoupper($name));
    }
    trialBack29('reply', $f, $r);
    trialBack29('reply', $old, $r); // 時刻と本文版を含まない旧試験
    foreach ([['input_freeze_at'],['prompt_text_revision'],[]] as $drop) {
        $lost = array_diff_key($f, array_flip(array_merge(['yellow_expected_v2'], $drop)));
        $correct = $r;
        foreach ($r['yellow_reviews'] as $b=>$review) {
            if ($review['decision'] === 'KEEP') $correct = answerBack29($correct, $b, 'YELLOW_UNAVAILABLE');
        }
        trialBack29('reply', $lost, $correct);
        foreach ($r['yellow_reviews'] as $b=>$review) {
            if ($review['decision'] !== 'KEEP') continue;
            foreach (['KEEP','SWAP'] as $d) {
                $stale = answerBack29($correct, $b, $d);
                trialBack29('reply', $lost, $stale, 'YELLOW_DECISION_'.$b);
                trialBack29('reply', $old, $stale); // 過去の構造試験の互換性
            }
        }
    }
}

// 1〜18頭、3配分、選出停止・暫定・確定。馬番は人気と逆順、欠番とREFを含む。
function frozenBack29(int $n, string $role, string $mode, string $state): array {
    [$f] = modeFixture15($role, $state, $mode);
    $target = $n<=8 ? min($n,4) : ($n<=13 ? 5 : ($n<=15 ? 6 : 7));
    $f['N'] = $n;
    $f['target_count'] = $target;
    $f['runners'] = [];
    for ($p=1; $p<=$n; ++$p) {
        $f['runners'][] = ['horse_no'=>19-$p,'win_rank'=>$p,'band'=>$p<=6?'A':($p<=12?'B':($p<=16?'D':'REF'))];
    }
    if ($f['selection_enabled']) {
        $rows = ['FIRM'=>[4=>'310',5=>'410',6=>'420',7=>'520'],
                 'MIXED'=>[4=>'220',5=>'320',6=>'321',7=>'331'],
                 'VOLATILE'=>[4=>'211',5=>'221',6=>'321',7=>'331']];
        $weights = $target<4 ? [$target,0,0] : array_map('intval', str_split($rows[$mode][$target]));
        $q = array_combine(['A','B','D'], $weights);
        if ($n<13) { $q['B'] += $q['D']; $q['D'] = 0; }
        $q['B'] = min($q['B'], max(0,$n-6));
        $q['A'] = $target - $q['B'] - $q['D'];
        $f['quota'] = $q;
        if ($role === '2nd') $q['A'] -= max(0,$target-5);
        $f['role_quota'] = $q;
        $f['role_cap'] = array_sum($q);
    }
    return yellowBack29($f);
}
function unavailableBack29(array $input, string $b): array {
    $input['yellow_expected_v2']['valid_counts'][$b] = 0;
    foreach ($input['runners'] as $i=>$runner) {
        if ($runner['band'] !== $b) continue;
        $input['yellow_expected_v2']['rows'][$i]['status'] = 'UNAVAILABLE';
        $input['yellow_expected_v2']['rows'][$i]['rank_x2'] = null;
    }
    return $input;
}

if (method_exists(Guards29::class, 'checkFrozenPair')) {
    foreach (range(1,18) as $n) foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $state)
    foreach (['FIRM','MIXED','VOLATILE'] as $mode) {
        $a = frozenBack29($n,'1st',$mode,$state);
        $b = frozenBack29($n,'2nd',$mode,$state);
        $reordered = $b;
        $reordered['runners'] = array_reverse($b['runners']);
        foreach (['rows','valid_counts','method_by_band'] as $key) {
            $reordered['yellow_expected_v2'][$key] = array_reverse($b['yellow_expected_v2'][$key], $key!=='rows');
        }
        if ($b['quota']) $reordered['quota'] = array_reverse($b['quota'],true);
        trialBack29('pair', $a, $reordered);
        trialBack29('pair', $b, $a, 'PAIR_ROLE');
        foreach (['race_id'=>'試験-30','input_freeze_at'=>'2026-12-13T15:04:05+09:00','mode_policy_id'=>'test30'] as $k=>$v) {
            $bad = $b;
            $bad[$k] = $v;
            if ($k !== 'mode_policy_id') $bad['yellow_expected_v2'][$k] = $v;
            trialBack29('input', $bad, []);
            trialBack29('pair', $a, $bad, 'PAIR_'.strtoupper($k));
        }
        $bad = $b;
        ++$bad['role_cap'];
        trialBack29('pair', $a, $bad, 'ROLE_CAP');
        foreach (['A'=>0,'B'=>6,'D'=>12,'REF'=>16] as $band=>$start) {
            if ($n<=$start) continue;
            if ($band!=='REF') {
                $off = unavailableBack29($b,$band);
                trialBack29('pair', unavailableBack29($a,$band), $off);
                trialBack29('pair', $a, $off, 'PAIR_YELLOW_ROWS');
            }
            if ($n<=$start+1) continue;
            $bad = $b;
            foreach ([$start,$start+1] as $k) {
                $bad['runners'][$k]['horse_no'] = $bad['yellow_expected_v2']['rows'][$k]['horse_no']
                    = $b['runners'][2*$start+1-$k]['horse_no'];
            }
            trialBack29('input', $bad, []);
            trialBack29('pair', $a, $bad, 'PAIR_YELLOW_ROWS');
            if ($band==='REF') continue;
            foreach ([[4,2],[3,3]] as $values) {
                $bad = $b;
                foreach ($values as $i=>$rx) $bad['yellow_expected_v2']['rows'][$start+$i]['rank_x2'] = $rx;
                trialBack29('input', $bad, []);
                trialBack29('pair', $a, $bad, 'PAIR_YELLOW_ROWS');
            }
        }
    }
} elseif (realpath($argv[1]) !== realpath(dirname(__DIR__))) {
    echo '比較元には両役の同時照合がないため、単独検査と回答の再現試験だけを集計。',PHP_EOL;
} else {
    throw new RuntimeException('checkFrozenPair がありません');
}
echo json_encode($counts29),' 計 ',array_sum($counts29),'件、不一致 ',array_sum($failed29),'件',PHP_EOL;
if ($failed29) {
    echo json_encode($failed29,JSON_UNESCAPED_UNICODE),PHP_EOL;
    exit(1);
}
