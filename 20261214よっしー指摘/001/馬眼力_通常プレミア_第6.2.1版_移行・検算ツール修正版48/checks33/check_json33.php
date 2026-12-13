<?php
declare(strict_types=1);
// 送信・保存時に入力の小数を整数化しない。文字列、0、false、整数も区別して検査する。
use App\Support\Baganriki\Bands621 as Wire33;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks32/check_sources32.php';
ob_end_clean();
$pass33=$reject33=0;
foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $state33) {
    foreach (['1st','2nd'] as $role33) {
        foreach ([[2.0,2],[2,2.0],[2.1,'2.1'],['2',2],[0,false],[false,0]] as [$raw33,$wrong33]) {
            $case33=packetReply31($role33,$state33,'MIXED');
            $entries33=$records;
            $entries33['h1_rank']['v']=$raw33;
            $case33=wire32($case33,$entries33);
            foreach ([1,2] as $index33) $case33[$index33]['horses'][0]['evidence'][0]['facts'][0]['value']=$raw33;
            $json33=json_encode($case33,JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR);
            [$input33,$reply33,$recovery33]=json_decode($json33,true,64,JSON_THROW_ON_ERROR);
            Wire33::checkYellowInput($input33);
            foreach (['checkReply'=>$reply33,'checkRecovery'=>$recovery33] as $method33=>$value33) {
                Wire33::$method33($input33,$value33);
                ++$pass33;
                $value33['horses'][0]['evidence'][0]['facts'][0]['value']=$wrong33;
                try { Wire33::$method33($input33,$value33); throw new RuntimeException('引用の型違いを受理'); }
                catch (InvalidArgumentException $exc) {
                    if ($exc->getMessage()!=='BANDS621_FACT_VALUE') throw $exc;
                    ++$reject33;
                }
            }
        }
    }
}
if ($pass33!==72 || $reject33!==72) throw new RuntimeException('照合件数が不一致');
echo '圧縮出典のJSON読戻し 正常 ',$pass33,'件、型違い拒否 ',$reject33,'件',PHP_EOL;
