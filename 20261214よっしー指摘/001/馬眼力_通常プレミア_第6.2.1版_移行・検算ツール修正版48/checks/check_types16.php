<?php
declare(strict_types=1);
use App\Support\Baganriki\Bands621 as Check;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start(); require $argv[1].'/checks/check_mode_copy15.php'; ob_end_clean();
$count=0;
foreach (['1st','2nd'] as $role) foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $status) {
    [$f,$r]=modeFixture15($role,$status);
    foreach (['mode_policy_id','learning_stage'] as $key) foreach([null,true,1,[],123.0] as $value) {
        foreach ([[$f,array_replace($r,[$key=>$value])],[array_replace($f,[$key=>$value]),$r]] as [$left,$right]) {
            try { Check::checkReply($left,$right); throw new RuntimeException('type mismatch not rejected'); }
            catch (InvalidArgumentException $exc) {
                if ($exc->getMessage()!=='BANDS621_'.strtoupper($key)) throw $exc;
                ++$count;
            }
        }
    }
}
echo "type mismatches rejected ".$count,PHP_EOL;
