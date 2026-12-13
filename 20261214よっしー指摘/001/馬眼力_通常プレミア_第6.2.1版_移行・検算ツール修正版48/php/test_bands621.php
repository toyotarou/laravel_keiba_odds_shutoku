<?php
declare(strict_types=1);

use App\Support\Baganriki\Bands621 as Check;
require_once __DIR__ . '/Bands621.php';

// 検査対象の欄だけを抜粋した合成データ。AI送信用の完全なJSONではない。
$count = 0;
function accepts(callable $test): void {
    global $count;
    $test();
    ++$count;
}
function rejects(callable $test, string $why): void {
    global $count;
    try { $test(); }
    catch (InvalidArgumentException $e) {
        if ($e->getMessage() !== 'BANDS621_' . $why) throw $e;
        ++$count;
        return;
    }
    throw new RuntimeException('見逃し ' . $why);
}
function fixture(string $role, bool $on): array {
    $order = [7,9,4,5,2,8,11,3,17,14,16,12,15,1,18,6,10,13];
    $quota = $on ? ['A'=>($role === '1st' ? 3 : 1),'B'=>3,'D'=>1] : null;
    $f = ['N'=>18,'runners'=>[],'selection_enabled'=>$on,'role_quota'=>$quota,'ai_role'=>$role];
    $r = ['selection_enabled'=>$on,'role_quota'=>$quota,'ai_role'=>$role,'horses'=>[],
        'shortfalls'=>[],'public_candidates'=>[],'validation_issues'=>[]];
    $ranks = ['A'=>[], 'B'=>[], 'D'=>[]];
    foreach ($order as $i => $h) {
        $b = $i<6 ? 'A' : ($i<12 ? 'B' : ($i<16 ? 'D' : 'REF'));
        $f['runners'][] = ['horse_no'=>$h,'win_rank'=>$i+1,'band'=>$b];
        if ($b !== 'REF') $ranks[$b][] = $h;
        $isA = ($i === 16);
        $r['horses'][] = [
            'horse_no'=>$h,'band'=>$b,'tier'=>$isA?'A':'B','eligibility'=>'ELIGIBLE',
            'evidence'=>$isA?[['evidence_id'=>'a'],['evidence_id'=>'b']]:[['evidence_id'=>'a']],
            'rank_basis'=>$b === 'REF'?'NOT_RANKED':'SCORE',
            'evidence_rank_evidence_ids'=>$b === 'REF'?[]:['a'],
            'scores'=>['H1'=>20-$i,'H2'=>11,'H3'=>0,'H4'=>6,'H5'=>3,'V2'=>5,'V5'=>2],
            'observed_sum'=>47-$i,'observed_cap'=>86,'total_score'=>47-$i,'score_status'=>'complete',
        ];
    }
    $r['selection_ranks'] = $r['band_ranks'] = $r['evidence_band_ranks'] = $ranks;
    foreach ($ranks as $b => $list) {
        $q = $quota[$b] ?? 0;
        $r['yellow_reviews'][$b] = ['decision'=>$on?'KEEP':'SELECTION_DISABLED',
            'incumbent'=>$on?$list[$q-1]:null,'challenger'=>$on?$list[$q]:null];
        array_push($r['public_candidates'], ...array_slice($list, 0, $q));
    }
    foreach ($r['horses'] as &$h) {
        $h['public_candidate'] = in_array($h['horse_no'], $r['public_candidates'], true);
        $h['nonselect_reason'] = $h['public_candidate'] ? null : ['code'=>!$on?'SELECTION_DISABLED':
            ($h['band']==='REF'?'REFERENCE_ONLY':'BAND_QUOTA')];
    }
    unset($h);
    return [$f, $r];
}
function partial(array &$h): void {
    $h['observed_sum'] -= $h['scores']['H4'];
    $h['observed_cap'] -= 11;
    $h['scores']['H4'] = $h['total_score'] = null;
    $h['score_status'] = 'partial';
}

foreach (['1st','2nd'] as $role) {
    foreach ([true,false] as $on) {
        [$f,$r] = fixture($role, $on);
        $backup = serialize([$f,$r]);
        accepts(fn()=>Check::checkReply($f,$r));
        if (serialize([$f,$r]) !== $backup) throw new RuntimeException('原本が変化');
        $bad = $r;
        $bad['horses'][16]['nonselect_reason']['code'] = $on?'SELECTION_DISABLED':'REFERENCE_ONLY';
        rejects(fn()=>Check::checkReply($f,$bad), 'REASON');
        foreach (['C'=>'NO_EVIDENCE','UNVERIFIED'=>'UNVERIFIED'] as $tier=>$status) {
            $ok = $r;
            $ok['horses'][17]['tier'] = $tier;
            $ok['horses'][17]['eligibility'] = $status;
            $ok['horses'][17]['evidence'] = [];
            accepts(fn()=>Check::checkReply($f,$ok));
        }

        // 凍結前に⑬取消。17頭でも⑱は実在し、⑩はREFとして診断できる。
        array_pop($f['runners']);
        array_pop($r['horses']);
        --$f['N'];
        $issue = ['code'=>'TEST','severity'=>'INFO','field'=>null,'reason'=>'確認用'];
        foreach ([null, 18, 10] as $id) {
            $r['validation_issues'][] = $issue + ['horse_no'=>$id];
        }
        accepts(fn()=>Check::checkReply($f,$r));
        // 正常な診断に続く不正行も検査。欠落と明示nullを区別する。
        foreach ([$issue, null, '不正行'] as $row) {
            $bad = $r;
            $bad['validation_issues'][] = $row;
            rejects(fn()=>Check::checkReply($f,$bad), 'VALIDATION_ISSUE_HORSE');
        }
        foreach ([13, 0, 19, -1, '18', 18.0, true, false, [], [18]] as $id) {
            $bad = $r;
            $bad['validation_issues'][] = $issue + ['horse_no'=>$id];
            rejects(fn()=>Check::checkReply($f,$bad), 'VALIDATION_ISSUE_HORSE');
        }
    }
}
[$f,$r] = fixture('1st',true);
$ok = $r;
$ok['validation_issues'][] = ['code'=>'TEST','severity'=>'INFO','horse_no'=>null,'field'=>null,'reason'=>'確認用'];
accepts(fn()=>Check::checkReply($f,$ok));
$bad = $r;
unset($bad['validation_issues']);
rejects(fn()=>Check::checkReply($f,$bad), 'VALIDATION_ISSUES');
foreach ([null, false, '[]', ['code'=>'TEST']] as $value) {
    $bad['validation_issues'] = $value;
    rejects(fn()=>Check::checkReply($f,$bad), 'VALIDATION_ISSUES');
}
foreach (['band_ranks','evidence_band_ranks','selection_ranks'] as $k) {
    $bad = $r;
    $bad[$k]['D'][] = 10;
    rejects(fn()=>Check::checkReply($f,$bad), 'ORDER_SET');
}
foreach ([
    [16,'evidence_rank_evidence_ids',['a'],'NOT_RANKED'],
    [16,'rank_basis','SCORE','NOT_RANKED'],
    [16,'public_candidate',true,'FLAG'],
    [16,'evidence',[],'SUPPORT'],
    [16,'band','D','HORSE'],
    [8,'evidence_rank_evidence_ids',[],'RANK_REQUIRED'],
    [8,'evidence_rank_evidence_ids',['bogus'],'RANK_ID'],
    [8,'evidence_rank_evidence_ids',['a','a'],'RANK_ID'],
    [8,'total_score',null,'SCORE_SUMMARY'],
] as [$i,$field,$wrong,$why]) {
    $bad = $r;
    $bad['horses'][$i][$field] = $wrong;
    rejects(fn()=>Check::checkReply($f,$bad), $why);
}
$bad = $r;
$bad['shortfalls'][] = ['band'=>'REF'];
rejects(fn()=>Check::checkReply($f,$bad), 'SHORTFALL');
$bad = $r;
$bad['public_candidates'][] = 10;
rejects(fn()=>Check::checkReply($f,$bad), 'PUBLIC');
$bad = $r;
$bad['yellow_reviews']['D']['challenger'] = 10;
rejects(fn()=>Check::checkReply($f,$bad), 'REVIEW_D');
$ok = $r;
partial($ok['horses'][17]);
accepts(fn()=>Check::checkReply($f,$ok));
partial($ok['horses'][11]);
rejects(fn()=>Check::checkReply($f,$ok), 'RANK_BASIS_B');
for ($i=6; $i<=11; ++$i) $ok['horses'][$i]['rank_basis'] = 'EVIDENCE';
rejects(fn()=>Check::checkReply($f,$ok), 'PARTIAL');
$ok['yellow_reviews']['B']['decision'] = 'EVIDENCE_BASIS';
accepts(fn()=>Check::checkReply($f,$ok));
$ok['horses'][8]['tier'] = 'A';
$ok['horses'][8]['evidence'][] = ['evidence_id'=>'b'];
$ok['yellow_reviews']['B']['decision'] = 'TIER_MISMATCH';
accepts(fn()=>Check::checkReply($f,$ok));
$ok = $r;
partial($ok['horses'][11]);
$ok['horses'][11] = array_replace($ok['horses'][11], ['tier'=>'UNVERIFIED','eligibility'=>'UNVERIFIED',
    'rank_basis'=>'NOT_RANKED','evidence'=>[], 'evidence_rank_evidence_ids'=>[], 'nonselect_reason'=>['code'=>'UNVERIFIED']]);
foreach (['band_ranks','evidence_band_ranks','selection_ranks'] as $key) array_pop($ok[$key]['B']);
accepts(fn()=>Check::checkReply($f,$ok));

$recovery = ['horses'=>$r['horses'],'base_ranks'=>$r['band_ranks'],'rank_sources'=>array_fill_keys(['A','B','D'], null)];
foreach ($recovery['horses'] as &$row) unset($row['public_candidate'], $row['nonselect_reason']);
unset($row);
accepts(fn()=>Check::checkRecovery($f,$recovery));
$bad = $recovery;
$bad['base_ranks']['D'][] = 13;
rejects(fn()=>Check::checkRecovery($f,$bad), 'ORDER_SET');
$bad = $recovery;
$bad['horses'][17]['evidence_rank_evidence_ids'] = ['a'];
rejects(fn()=>Check::checkRecovery($f,$bad), 'NOT_RANKED');
$recovery['base_ranks']['D'] = null;
accepts(fn()=>Check::checkRecovery($f,$recovery));
$merged = ['public_candidates'=>$r['public_candidates'],'band_order'=>$r['selection_ranks'],
    'shortfalls'=>[], 'fill'=>[], 'agreement_bonus'=>[7=>0]];
$runners = $f['runners'];
$active = array_column($runners,'horse_no');
accepts(fn()=>Check::checkMerge($runners,$active,$merged));
$ok = $merged;
$ok['actual_quota'] = ['D'=>1,'A'=>3,'B'=>3];
accepts(fn()=>Check::checkMerge($runners,$active,$ok));
foreach ([['A'=>3,'B'=>2,'D'=>2], ['A'=>3,'B'=>3,'D'=>'1'], ['A'=>3,'B'=>3],
          ['A'=>3,'B'=>3,'D'=>1,'REF'=>0]] as $quota) {
    $bad = $merged;
    $bad['actual_quota'] = $quota;
    rejects(fn()=>Check::checkMerge($runners,$active,$bad),'ACTUAL_QUOTA');
}
$empty = ['public_candidates'=>[], 'shortfalls'=>[], 'fill'=>[], 'actual_quota'=>['A'=>0,'B'=>0,'D'=>0]];
accepts(fn()=>Check::checkMerge($runners,[],$empty));
// 9通りの方向を全て検査。補充後も集計には各馬の凍結時の所属を使う。
foreach (['A','B','D'] as $requested) {
    foreach (['A'=>7,'B'=>17,'D'=>15] as $actual=>$h) {
        $example = $ok;
        if (in_array($requested . $actual, ['DB','BD','AB','AD'], true)) {
            // 依頼元は適格馬が1頭不足。AをDから補う例はBにも予備がいない場合。
            $q = ['A'=>3,'B'=>3,'D'=>1];
            $ord = $example['band_order'];
            $ord[$requested] = array_slice($ord[$requested], 0, $q[$requested]-1);
            if ($requested === 'A' && $actual === 'D') $ord['B'] = array_slice($ord['B'], 0, $q['B']);
            $h = $ord[$actual][$q[$actual]];
            $example['band_order'] = $ord;
            $example['fill'][] = ['horse_no'=>$h,'requested'=>$requested,'actual'=>$actual];
            --$q[$requested];
            ++$q[$actual];
            $example['actual_quota'] = $q;
            $example['public_candidates'] = [];
            foreach ($q as $b=>$size) array_push($example['public_candidates'], ...array_slice($ord[$b], 0, $size));
            accepts(fn()=>Check::checkMerge($runners,$active,$example));
            accepts(fn()=>Check::checkMerge($runners,$active,$example,'MIXED'));
            $example['fill'][] = $example['fill'][0];
            rejects(fn()=>Check::checkMerge($runners,$active,$example),'FILL_HORSE');
        } else {
            $example['fill'][] = ['horse_no'=>$h,'requested'=>$requested,'actual'=>$actual];
            rejects(fn()=>Check::checkMerge($runners,$active,$example),'FILL_DIRECTION');
        }
    }
}
foreach (['public_candidates'=>'MERGED_HORSE','fill'=>'FILL_HORSE','agreement_bonus'=>'MERGED_REFERENCE',
          'band_order'=>'MERGED_ORDER'] as $field=>$why) {
    $bad = $merged;
    if ($field==='public_candidates') $bad[$field][] = 10;
    elseif ($field==='fill') $bad[$field][] = ['horse_no'=>13,'requested'=>'D','actual'=>'REF'];
    elseif ($field==='agreement_bonus') $bad[$field][10] = 5;
    else $bad[$field]['D'][] = 13;
    rejects(fn()=>Check::checkMerge($runners,$active,$bad), $why);
}
$live = array_values(array_diff($active,[6]));
array_pop($merged['band_order']['D']);
accepts(fn()=>Check::checkMerge($runners,$live,$merged));
$merged['public_candidates'][] = 10;
rejects(fn()=>Check::checkMerge($runners,$live,$merged),'MERGED_HORSE');
accepts(fn()=>Check::roster([['horse_no'=>18,'win_rank'=>1,'band'=>'A']]));
rejects(fn()=>Check::roster([['horse_no'=>19,'win_rank'=>1,'band'=>'A']]), 'RUNNER');
rejects(fn()=>Check::roster([['horse_no'=>17,'win_rank'=>2,'band'=>'A']]), 'RUNNER');
rejects(fn()=>Check::band(true), 'WIN_RANK');
rejects(fn()=>Check::band('1'), 'WIN_RANK');

// 14頭混戦で馬番④（12番人気）が固定後に取消。13頭の目標は5頭。
$order14 = [2,13,5,7,9,12,1,3,11,8,6,4,10,14];
$r14 = [];
foreach ($order14 as $i=>$no) {
    $r14[] = ['horse_no'=>$no,'win_rank'=>$i+1,'band'=>Check::band($i+1)];
}
$remaining = array_values(array_diff($order14,[4]));
$stale = ['public_candidates'=>[2,13,5,1,3,10], 'fill'=>[], 'shortfalls'=>[],
          'actual_quota'=>['A'=>3,'B'=>2,'D'=>1]];
accepts(fn()=>Check::checkMerge($r14,$order14,$stale,'MIXED'));
rejects(fn()=>Check::checkMerge($r14,$remaining,$stale), 'LIVE_TARGET');
rejects(fn()=>Check::checkMerge($r14,$remaining,$stale,'MIXED'), 'LIVE_TARGET');
$correct = $stale;
array_pop($correct['public_candidates']);
$correct['actual_quota']['D'] = 0;
accepts(fn()=>Check::checkMerge($r14,$remaining,$correct,'MIXED'));
rejects(fn()=>Check::checkMerge($r14,$remaining,$correct,'UNKNOWN'),'ALLOCATION_MODE');
// 同じ5頭でも、異なるモードの枠や未記録の補充は通さない。
rejects(fn()=>Check::checkMerge($r14,$remaining,$correct,'VOLATILE'),'LIVE_QUOTA_A');
$substitute = ['public_candidates'=>[2,13,5,1,10], 'shortfalls'=>[], 'fill'=>[]];
rejects(fn()=>Check::checkMerge($r14,$remaining,$substitute,'MIXED'),'LIVE_QUOTA_B');
$substitute['fill'][] = ['horse_no'=>10,'actual'=>'D','requested'=>'B'];
$substitute['band_order'] = ['A'=>[2,13,5], 'B'=>[1], 'D'=>[10,14]];
accepts(fn()=>Check::checkMerge($r14,$remaining,$substitute,'MIXED'));
$short = ['public_candidates'=>[2,13,5,1], 'shortfalls'=>[], 'fill'=>[]];
rejects(fn()=>Check::checkMerge($r14,$remaining,$short,'MIXED'),'LIVE_QUOTA_B');
$short['shortfalls'][] = ['band'=>'B','requested'=>2,'filled'=>1,'missing'=>1];
$short['band_order'] = ['A'=>[2,13,5], 'B'=>[1], 'D'=>[]];
accepts(fn()=>Check::checkMerge($r14,$remaining,$short,'MIXED'));
$short['shortfalls'][0]['missing'] = 2;
rejects(fn()=>Check::checkMerge($r14,$remaining,$short,'MIXED'),'LIVE_SHORTFALL_B');
$short['shortfalls'][] = ['band'=>'B'];
rejects(fn()=>Check::checkMerge($r14,$remaining,$short,'MIXED'),'DUPLICATE_SHORTFALL');
accepts(fn()=>Check::checkMerge($runners,[10,13],$empty,'MIXED'));
accepts(fn()=>Check::checkMerge($runners,[],$empty,'FIRM'));
// 13頭の荒れで元13番人気だけ取消。目標5頭のまま、Dの直接枠はBへ移る。
$r13 = array_slice($r14,0,13);
$left12 = array_slice($order14,0,12);
$live12 = ['public_candidates'=>[2,13,1,3,11],'shortfalls'=>[],'fill'=>[]];
accepts(fn()=>Check::checkMerge($r13,$left12,$live12,'VOLATILE'));
$live12['fill'][] = ['horse_no'=>11,'actual'=>'B','requested'=>'D'];
rejects(fn()=>Check::checkMerge($r13,$left12,$live12),'LIVE_CAPACITY_D');
rejects(fn()=>Check::checkMerge($r13,$left12,$live12,'VOLATILE'),'LIVE_QUOTA_B');

// 保存例 20261108-3-03-2-11 の固定人気。適格馬と取消は試験用。
// 混戦16頭から⑮取消。候補は変わらず、B帯の枠が3から2、欠員が2から1に減る。
$order16 = [2,8,5,7,14,11,9,4,6,12,1,3,13,10,16,15];
$r16 = [];
foreach ($order16 as $i=>$h) {
    $r16[] = ['horse_no'=>$h,'win_rank'=>$i+1,'band'=>Check::band($i+1)];
}
$left15 = array_slice($order16,0,15);
$old = ['public_candidates'=>[2,8,5,9,13],'fill'=>[],
    'band_order'=>['A'=>[2,8,5], 'B'=>[9], 'D'=>[13]],
    'shortfalls'=>[['band'=>'B','requested'=>3,'filled'=>1]]];
accepts(fn()=>Check::checkMerge($r16,$order16,$old));
accepts(fn()=>Check::checkMerge($r16,$order16,$old,'MIXED'));
rejects(fn()=>Check::checkMerge($r16,$left15,$old),'LIVE_TARGET');
rejects(fn()=>Check::checkMerge($r16,$left15,$old,null),'LIVE_TARGET');
rejects(fn()=>Check::checkMerge($r16,$left15,$old,'MIXED'),'LIVE_SHORTFALL_B');
unset($old['shortfalls'][0]['filled']);
rejects(fn()=>Check::checkMerge($r16,$left15,$old),'LIVE_TARGET');
$old['shortfalls'][0]['missing'] = 2;
rejects(fn()=>Check::checkMerge($r16,$left15,$old),'LIVE_TARGET');

// 数量3欄の全8通りの省略に対応。明記された欄はnullも含めて照合する。
for ($mask=0; $mask<8; ++$mask) {
    $row = ['band'=>'B'];
    if ($mask & 1) $row['requested'] = 2;
    if ($mask & 2) $row['filled'] = 1;
    if ($mask & 4) $row['missing'] = 1;
    $valid = $old;
    $valid['shortfalls'] = [$row];
    accepts(fn()=>Check::checkMerge($r16,$left15,$valid));
    accepts(fn()=>Check::checkMerge($r16,$left15,$valid,'MIXED'));
}
foreach (['requested'=>[null,'2',2.0,true,[],0,1,-1],
          'filled'=>[null,'1',1.0,true,[],0,2,-1],
          'missing'=>[null,'1',1.0,true,[],0,-1]] as $key=>$invalid) {
    foreach ($invalid as $value) {
        $bad = $old;
        $bad['shortfalls'] = [['band'=>'B',$key=>$value]];
        rejects(fn()=>Check::checkMerge($r16,$left15,$bad),'LIVE_SHORTFALL_B');
        rejects(fn()=>Check::checkMerge($r16,$left15,$bad,'MIXED'),'LIVE_SHORTFALL_B');
    }
}
$bad = $old;
$bad['shortfalls'] = [['band'=>'B','requested'=>3,'missing'=>1]];
rejects(fn()=>Check::checkMerge($r16,$left15,$bad),'LIVE_SHORTFALL_B');
rejects(fn()=>Check::checkMerge($r16,$left15,$bad,'MIXED'),'LIVE_SHORTFALL_B');

// 8頭混戦で8番人気取消。目標は4のままでもBの実在頭数を超える旧枠は使えない。
$r8 = array_slice($r16,0,8);
$left7 = array_slice($order16,0,7);
$few = ['public_candidates'=>[2,8],'fill'=>[],'shortfalls'=>[['band'=>'B','requested'=>2,'filled'=>0]]];
rejects(fn()=>Check::checkMerge($r8,$left7,$few),'LIVE_CAPACITY_B');
rejects(fn()=>Check::checkMerge($r8,$left7,$few,'MIXED'),'LIVE_QUOTA_A');
$few['public_candidates'][] = 5;
$few['shortfalls'][0]['requested'] = 1;
$few['band_order'] = ['A'=>[2,8,5], 'B'=>[], 'D'=>[]];
accepts(fn()=>Check::checkMerge($r8,$left7,$few));
accepts(fn()=>Check::checkMerge($r8,$left7,$few,'MIXED'));

// Dの⑩をBへ補充した場合、B所属の選出は1頭でもBの使用枠は2。
$fill = $old;
$fill['public_candidates'][] = 10;
$fill['band_order']['D'][] = 10;
$fill['actual_quota'] = ['A'=>3,'B'=>1,'D'=>2];
$fill['fill'][] = ['horse_no'=>10,'actual'=>'D','requested'=>'B'];
$fill['shortfalls'] = [['band'=>'B','requested'=>3,'filled'=>2]];
accepts(fn()=>Check::checkMerge($r16,$order16,$fill));
accepts(fn()=>Check::checkMerge($r16,$order16,$fill,'MIXED'));
$fill['shortfalls'][0]['filled'] = 1;
rejects(fn()=>Check::checkMerge($r16,$order16,$fill),'LIVE_SHORTFALL_B');
rejects(fn()=>Check::checkMerge($r16,$order16,$fill,'MIXED'),'LIVE_SHORTFALL_B');
echo 'PHP 6.2.1 追加検査　' . $count . "条件合格（合成データ）\n";
