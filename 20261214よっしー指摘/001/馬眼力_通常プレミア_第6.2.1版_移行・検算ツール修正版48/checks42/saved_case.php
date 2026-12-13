<?php
declare(strict_types=1);
// saved_case.py が組み立てた入力・回答を確認。実サーバーの処理は含まない。
use App\Support\Baganriki\Bands621 as Check;
if (PHP_SAPI !== 'cli' || $argc!==2) exit(2);
require_once $argv[1].'/php/Bands621.php';
[$packets,$merged]=json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
Check::checkFrozenPair($packets[0][0],$packets[1][0],true);
$status=[];
foreach ($packets as [$f,$a,$r]) {
    Check::checkYellowInput($f,true);
    foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$reply) {
        try { Check::$method($f,$reply,true); $status[]='受理'; }
        catch (InvalidArgumentException $e) { $status[]=$e->getMessage(); }
    }
}
$ok=$status===array_fill(0,4,'受理');
if ($ok) Check::checkMerge($packets[0][0]['runners'],range(1,18),$merged,'MIXED');
echo json_encode([$status,$ok],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),PHP_EOL;
