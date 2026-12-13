<?php
declare(strict_types=1);
// php check_disable14.php <展開先>
// 18頭の合成回答で、停止時の順位、欠測、根拠ID、公開欄を照合する。
use App\Support\Baganriki\Bands621 as Check;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start(); require $argv[1].'/php/test_bands621.php'; ob_end_clean();
function probe(array $f, array $r, string $tag): void {
    global $n, $errors;
    $old=serialize([$f,$r]);
    $pass=true;
    try { Check::checkReply($f,$r); }
    catch (InvalidArgumentException $e) {$pass=false;}
    if (($tag==='normal')!==$pass || $old!==serialize([$f,$r])) ++$errors;
    $n[$tag]=($n[$tag]??0)+1;
}
$n=[];$errors=0;
foreach (['1st','2nd'] as $role) foreach ([null,'FIRM','MIXED','VOLATILE'] as $allocation)
foreach ([false,true] as $partial) {
    [$f,$r]=fixture($role,false);
    $extra=['mode'=>'UNKNOWN','mode_status'=>'UNRESOLVED','quota'=>null,'role_cap'=>0,'target_count'=>7,'allocation_mode'=>$allocation];
    $f+=$extra; $r+=$extra;
    if ($partial) {
        foreach ([2,9,12,17] as $ix) partial($r['horses'][$ix]);
        foreach ($r['horses'] as &$h) if ($h['band']!=='REF') $h['rank_basis']='EVIDENCE';
        unset($h);
    }
    probe($f,$r,'normal');
    foreach ($r['horses'] as $idx=>$h) {
        $bad=$r; $bad['horses'][$idx]['public_candidate']=true;
        probe($f,$bad,'public_flag');
        $bad=$r; $bad['horses'][$idx]['nonselect_reason']['code']=$h['band']==='REF'?'REFERENCE_ONLY':'BAND_QUOTA';
        probe($f,$bad,'wrong_reason');
        $bad=$r; $bad['horses'][$idx]['evidence_rank_evidence_ids']=$h['band']==='REF'?['a']:[];
        probe($f,$bad,'wrong_rank_id');
        $bad=$r; $bad['public_candidates'][]=$h['horse_no'];
        probe($f,$bad,'public_candidates');
        $bad=$r; $bad['horses'][$idx]['evidence'][0]['family']='other';
        probe($f,$bad,'wrong_family');
    }
    foreach (['A','B','D'] as $band) {
        foreach (['band_ranks','selection_ranks','evidence_band_ranks'] as $list) {
            $bad=$r; array_pop($bad[$list][$band]);
            probe($f,$bad,'missing_rank');
        }
        foreach (['KEEP','SWAP','NO_BOUNDARY','TIER_MISMATCH','YELLOW_UNAVAILABLE','EVIDENCE_BASIS'] as $decision) {
            $bad=$r; $bad['yellow_reviews'][$band]['decision']=$decision;
            probe($f,$bad,'wrong_review');
        }
        $bad=$r; $bad['shortfalls'][]=['band'=>$band,'eligible'=>0,'requested'=>1,'missing'=>1];
        probe($f,$bad,'shortfall');
    }
}
echo json_encode(compact('n','errors')),PHP_EOL;
exit($errors?1:0);
