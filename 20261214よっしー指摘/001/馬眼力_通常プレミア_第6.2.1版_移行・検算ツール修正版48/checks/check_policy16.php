<?php
declare(strict_types=1);
// php checks/check_policy16.php <展開先>。凍結入力と通常・訂正回答の転記を確認。
use App\Support\Baganriki\Bands621 as Check;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start(); require $argv[1].'/checks/check_mode_copy15.php'; ob_end_clean();
function policyProbe16(array $f,array $r,string $name,string $err=''): void {
    global $tests16,$fail16;
    $before=serialize([$f,$r]);
    $actual='';
    try {Check::checkReply($f,$r);}
    catch (InvalidArgumentException $exc) {$actual = $exc->getMessage();}
    $outcome=$actual===''?'accepted':'rejected';
    $tests16[$name][$outcome]=($tests16[$name][$outcome]??0)+1;
    if ($err!==$actual || $before!==serialize([$f,$r])) ++$fail16;
}
$tests16=[];$fail16=0;
foreach (['1st','2nd'] as $role) foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $status) {
    [$f,$r]=modeFixture15($role,$status);
    policyProbe16($f,$r,'valid');
    foreach (['mode_policy_id'=>'sample-v2','learning_stage'=>'different'] as $key=>$alt) {
        $code='BANDS621_'.strtoupper($key);
        $drop=[$key=>true];
        $left=array_diff_key($f,$drop);$right=array_diff_key($r,$drop);
        policyProbe16($left,$right,'old_excerpt');
        policyProbe16($f,array_replace($r,[$key=>$alt]),$key.'_copy',$code);
        policyProbe16(array_replace($f,[$key=>$alt]),$r,$key.'_frozen',$code);
        policyProbe16($left,$r,$key.'_missing_left',$code);
        policyProbe16($f,$right,$key.'_missing_right',$code);
    }
}
echo json_encode($tests16),PHP_EOL;
echo 'failed=', $fail16,PHP_EOL;
exit($fail16 ? 1 : 0);
