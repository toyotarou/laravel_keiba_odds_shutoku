<?php
declare(strict_types=1);
use App\Support\Baganriki\Bands621 as C;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(1);
// 既存の合成例とその正否を再利用。従来の試験数は下記の件数に含めない。
$src = $argv[1];
ob_start();
require $src . '/php/test_bands621.php';
ob_end_clean();
$seen = [];
function accepted(string $label, callable $test): void {
    global $seen;
    $test();
    $seen[$label] = ($seen[$label] ?? 0) + 1;
}
function rejected(string $label, callable $test, string $msg): void {
    global $seen;
    try { $test(); }
    catch (InvalidArgumentException $error) {
        if ($error->getMessage() !== 'BANDS621_'.$msg) throw $error;
        $seen[$label] = ($seen[$label] ?? 0) + 1;
        return;
    }
    throw new RuntimeException("unexpected acceptance: ".$label);
}
foreach (['1st','2nd'] as $role) {
    [$freeze,$base] = fixture($role,true);
    $ids = array_column($freeze['runners'], 'horse_no');
    $masks = range(0,7);
    foreach ($masks as $mask) {
        $r = $base;
        foreach (['A','B','D'] as $k=>$band) {
            if (($mask & (1 << $k)) === 0) continue;
            $q = $r['role_quota'][$band];
            $r['yellow_reviews'][$band]['decision'] = 'SWAP';
            $arr = $r['selection_ranks'][$band];
            [$arr[$q-1],$arr[$q]] = [$arr[$q],$arr[$q-1]];
            $r['selection_ranks'][$band] = $arr;
        }
        $r['public_candidates'] = [];
        foreach (['A','B','D'] as $k=>$band) {
            array_push($r['public_candidates'],...array_slice($r['selection_ranks'][$band],0,$r['role_quota'][$band]));
        }
        foreach ($r['horses'] as &$row) {
            $row['public_candidate'] = $pick = in_array($row['horse_no'],$r['public_candidates'],true);
            $row['nonselect_reason'] = $pick ? null : ['code'=>$row['band']==='REF'?'REFERENCE_ONLY':'BAND_QUOTA'];
        }
        unset($row);
        accepted('valid_structural_swap', fn()=>C::checkReply($freeze,$r));
        foreach (['A','B','D'] as $band) {
            $bad = $r;
            $bad['yellow_reviews'][$band]['decision'] = $r['yellow_reviews'][$band]['decision']==='SWAP'?'KEEP':'SWAP';
            rejected('stale_rank', fn()=>C::checkReply($freeze,$bad),'REVIEW_'.$band);
        }
        $bad = $r;
        [$bad['public_candidates'][0],$bad['public_candidates'][1]] = [$bad['public_candidates'][1],$bad['public_candidates'][0]];
        rejected('public_order',fn()=>C::checkReply($freeze,$bad),'PUBLIC');
        foreach($r['horses'] as $ix=>$row) {
            $bad = $r;
            $bad['horses'][$ix]['public_candidate']=!$row['public_candidate'];
            rejected('public_flag',fn()=>C::checkReply($freeze,$bad),'FLAG');
            $bad = $r;
            ++$bad['horses'][$ix]['observed_sum'];
            rejected('score_consistency',fn()=>C::checkReply($freeze,$bad),'SCORE_SUMMARY');
        }
    }
}
[$freeze,$base]=fixture('1st',true);
$ids = array_column($freeze['runners'],'horse_no');
$m = ['public_candidates'=>$base['public_candidates'],'band_order'=>$base['selection_ranks'],'fill'=>[],'shortfalls'=>[],'actual_quota'=>['A'=>3,'B'=>3,'D'=>1]];
accepted("valid_merge", fn()=>C::checkMerge($freeze['runners'],$ids,$m,'MIXED'));
foreach ([10,13,19,0] as $h) {
    foreach (['agreement_bonus','public_proof_hashes'] as $map) {
        $bad = $m;
        $bad[$map] = [$h=>'e'];
        rejected('ref_or_unknown_meta',fn()=>C::checkMerge($freeze['runners'],$ids,$bad,'MIXED'),'MERGED_REFERENCE');
    }
}
foreach ($m['public_candidates'] as $h) {
    $gone=array_values(array_diff($ids,[$h]));
    rejected('cancelled_selection',fn()=>C::checkMerge($freeze['runners'],$gone,$m,'MIXED'),'MERGED_HORSE');
}
if (array_sum($seen) !== 672) throw new RuntimeException('従来試験の件数不一致');
echo 'PHP 両役の3帯のKEEP・SWAP、公開、採点と統合の構造672件　合格',PHP_EOL;
$seen = [];

// 修正版6の追加検査を単体では通過していた3例。呼出側の検査も維持する。
$quota = ['A'=>3,'B'=>3,'D'=>1];
$bad = $base;
$bad['quota'] = $quota + ['REF'=>1];
rejected('ref_quota',fn()=>C::checkReply($freeze + ['quota'=>$quota],$bad),'RACE_QUOTA');
function exchangeFirstPair(array $r): array {
    [$r['band_ranks']['A'][0],$r['band_ranks']['A'][1]] = [$r['band_ranks']['A'][1],$r['band_ranks']['A'][0]];
    $r['selection_ranks']['A']=$r['band_ranks']['A'];
    [$r['public_candidates'][0],$r['public_candidates'][1]]=[$r['public_candidates'][1],$r['public_candidates'][0]];
    return $r;
}
rejected('score',fn()=>C::checkReply($freeze,exchangeFirstPair($base)),'SCORE_ORDER_A');
$bad=$m;
$bad['public_candidates'][2]=5;
rejected('jump',fn()=>C::checkMerge($freeze['runners'],$ids,$bad,'MIXED'),'MERGED_PREFIX_A');
$bad=$base;
$bad['horses'][16]['evidence']=null;
rejected('null_evidence',fn()=>C::checkReply($freeze,$bad),'EVIDENCE');

// 任意の順序の全体枠。2ndの役割別枠を全体枠と比較してはならない。
foreach (['1st','2nd'] as $role) {
    [$f,$r]=fixture($role,true);
    $f1=$f+['quota'=>$quota];
    $r1=$r+['quota'=>array_reverse($quota,true)];
    accepted('full',fn()=>C::checkReply($f1,$r1));
    accepted('input_only',fn()=>C::checkReply($f1,$r));
    accepted('reply_only',fn()=>C::checkReply($f,$r1));
    foreach ([$quota+['REF'=>0],['A'=>3,'B'=>3],null,['A'=>4,'B'=>2,'D'=>1],
              ['A'=>3,'B'=>3,'D'=>-1],['A'=>3,'B'=>3,'D'=>true],
              ['A'=>3,'B'=>3,'D'=>1.0],['A'=>3,'B'=>3,'D'=>'1']] as $wrong) {
        rejected('quota_input',fn()=>C::checkReply($f+['quota'=>$wrong],$r1),'RACE_QUOTA');
        rejected('quota_reply',fn()=>C::checkReply($f1,$r+['quota'=>$wrong]),'RACE_QUOTA');
    }
    [$f,$r]=fixture($role,false);
    accepted('off',fn()=>C::checkReply($f+['quota'=>null],$r+['quota'=>null]));
    rejected('off_input',fn()=>C::checkReply($f+['quota'=>$quota],$r+['quota'=>null]),'RACE_QUOTA');
    rejected('off_reply',fn()=>C::checkReply($f+['quota'=>null],$r+['quota'=>$quota]),'RACE_QUOTA');
}

// 同点時のV小計と馬番順。根拠順位や入替後の順位を得点順に固定しない。
function recoveryFrom(array $r): array {
    $rec=['horses'=>$r['horses'],'base_ranks'=>$r['band_ranks'],'rank_sources'=>['A'=>null,'B'=>null,'D'=>null]];
    foreach ($rec['horses'] as &$horse) unset($horse['public_candidate'],$horse['nonselect_reason']);
    unset($horse);
    return $rec;
}
foreach (['H1','V2','V5'] as $key) {
    $tie=$base;
    ++$tie['horses'][1]['scores'][$key];
    ++$tie['horses'][1]['total_score'];
    ++$tie['horses'][1]['observed_sum'];
    $flipped=exchangeFirstPair($tie);
    [$right,$wrong]= $key === 'H1' ? [$tie,$flipped] : [$flipped,$tie];
    accepted('tie',fn()=>C::checkReply($freeze,$right));
    rejected('tie',fn()=>C::checkReply($freeze,$wrong),'SCORE_ORDER_A');
    accepted('rec_tie',fn()=>C::checkRecovery($freeze,recoveryFrom($right)));
    rejected('rec_tie',fn()=>C::checkRecovery($freeze,recoveryFrom($wrong)),'SCORE_ORDER_A');
}
foreach (['A','B','D'] as $b) {
    $rec=recoveryFrom($base);
    $rec['base_ranks'][$b]=array_reverse($rec['base_ranks'][$b]);
    rejected('rec_reverse',fn()=>C::checkRecovery($freeze,$rec),'SCORE_ORDER_'.$b);
    $rec['base_ranks'][$b]=null;
    accepted('rec_null',fn()=>C::checkRecovery($freeze,$rec));
    unset($rec['base_ranks'][$b]);
    accepted('rec_missing',fn()=>C::checkRecovery($freeze,$rec));
}
$partial=exchangeFirstPair($base);
partial($partial['horses'][5]);
for ($i=0;$i<6;++$i) $partial['horses'][$i]['rank_basis']='EVIDENCE';
$partial['evidence_band_ranks']['A']=$partial['band_ranks']['A'];
$partial['yellow_reviews']['A']['decision']='EVIDENCE_BASIS';
accepted('evidence',fn()=>C::checkReply($freeze,$partial));
accepted('rec_evidence',fn()=>C::checkRecovery($freeze,recoveryFrom($partial)));

// 候補の並びを入れ替えても集合が等しければよい。補充では元の所属ごとに数える。
$reordered=$m;
$reordered['public_candidates']=array_reverse($m['public_candidates']);
accepted('order',fn()=>C::checkMerge($freeze['runners'],$ids,$reordered,'MIXED'));
$fill=$m;
$fill['band_order']['D']=[];
$fill['fill']=[['horse_no'=>14,'actual'=>'B','requested'=>'D']];
$fill['public_candidates'][6]=14;
$fill['actual_quota']=['A'=>3,'B'=>4,'D'=>0];
accepted('fill',fn()=>C::checkMerge($freeze['runners'],$ids,$fill,'MIXED'));
$fill['public_candidates'][6]=16;
$fill['fill'][0]['horse_no']=16;
rejected('fill_skip',fn()=>C::checkMerge($freeze['runners'],$ids,$fill,'MIXED'),'MERGED_PREFIX_B');
$cancel=$m;
$remaining=array_values(array_diff($ids,[15]));
array_shift($cancel['band_order']['D']);
$cancel['public_candidates'][6]=1;
accepted('cancel',fn()=>C::checkMerge($freeze['runners'],$remaining,$cancel,'MIXED'));
$cancel['public_candidates'][6]=18;
rejected('cancel_skip',fn()=>C::checkMerge($freeze['runners'],$remaining,$cancel,'MIXED'),'MERGED_PREFIX_D');

if (array_sum($seen)!==76) throw new RuntimeException('追加試験の件数不一致');
echo 'PHP 全体枠・基礎順位・復旧・統合上位集合・根拠の追加試験',array_sum($seen),'件　合格',PHP_EOL;
