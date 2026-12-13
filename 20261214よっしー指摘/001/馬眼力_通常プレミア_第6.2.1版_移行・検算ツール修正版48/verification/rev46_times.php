<?php
declare(strict_types=1);
// php verification/rev46_times.php 展開先
// 各時点は、資料なし、観測時刻なし、3種類の時刻、同一時点の2観測のいずれか。
// 順序を決める3値は 0.1 / 0.10001 / 1 秒の合成値。変換後の順序だけを独立に検証する。
// 日時の解析と応答全体の検証は checks46/freeze46.php で行う。
if (PHP_SAPI!=='cli' || $argc!==2) exit(2);
require_once $argv[1].'/php/Bands621.php';
use App\Support\Baganriki\Bands621;
$m = new ReflectionMethod(Bands621::class, "marketPairAvailable");
if (PHP_VERSION_ID < 80100) $m->setAccessible(true);
$slots=[21,18,15,12,9,6];
$choices=[[],[null],[[0,'1']],[[0,'10001']],[[1,'']],[[1,''],[0,'1']]];
$fail=$count=0;
for ($n=0; $n<6**6; $n++) {
    $v=$n;
    $times=[];
    foreach($slots as $slot) {
        $a=$choices[$v%6];
        if ($a) $times[$slot]=$a;
        $v=intdiv($v,6);
    }
    $expected=false;
    foreach ($times as $k=>$first) foreach ($times as $l=>$last) if ($k>$l) {
        foreach ($first as $a) foreach ($last as $b) {
            if ($a===null||$b===null||(float)($a[0].'.'.$a[1])<=(float)($b[0].'.'.$b[1])) $expected=true;
        }
    }
    $actual=$m->invoke(null,array_reverse($times,true));
    if ($expected!==$actual) ++$fail;
    ++$count;
}
echo "6スロットの実測順と全組合せの比較 判定 $count 不一致 $fail\n";
exit((int)($count!==46656 || $fail!==0));
