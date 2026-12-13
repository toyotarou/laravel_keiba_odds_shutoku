<?php
declare(strict_types=1);
// 各馬1～3通りの単勝から選べる全組合せを使い、同値は馬番昇順で検算。
use App\Support\Baganriki\Bands621 as B;
if (PHP_SAPI!=='cli' || $argc!==2) exit(2);
require $argv[1].'/php/Bands621.php';
function permutations(array $xs): Generator {
    if (!$xs) yield [];
    foreach ($xs as $x) {
        $remaining=array_diff($xs,[$x]);
        foreach (permutations($remaining) as $tail) yield array_merge([$x],$tail);
    }
}
$check = new ReflectionMethod(B::class, 'checkFrozenMarket');
if (PHP_VERSION_ID < 80100) $check->setAccessible(true);
$n=$pass=$reject=0;
foreach(permutations([3,9,18,1]) as $horses) {
    $rank=array_combine($horses,range(1,4));
    $possible=[];
    foreach([0,1,2] as $a)foreach([0,1,2] as $b)foreach([0,1,2] as $c)foreach([0,1,2] as $d) {
        $odds=array_combine($horses,[$a,$b,$c,$d]);
        ksort($odds,SORT_NUMERIC);
        asort($odds,SORT_NUMERIC);
        if (array_keys($odds)===$horses) $possible[]=[1<<$a,1<<$b,1<<$c,1<<$d];
    }
    foreach(range(1,7) as $a)foreach(range(1,7) as $b)foreach(range(1,7) as $c)foreach(range(1,7) as $d) {
        $accept=false;
        foreach ($possible as [$w,$x,$y,$z]) if (($a&$w)&&($b&$x)&&($c&$y)&&($d&$z)) {$accept=true;break;}
        $sources=[];
        foreach ([$a,$b,$c,$d] as $i=>$set)
            foreach([1=>2,2=>2.1,4=>10] as $bit=>$value) if ($bit&$set)
                $sources[]=['scope'=>'HORSE','h'=>[$horses[$i]],'s'=>6,'f'=>'win_odds','v'=>$value,'dependency_role'=>'SIGNAL'];
        $got=true;
        try { $check->invoke(null,$sources,$rank); }
        catch(InvalidArgumentException $e) {if ($e->getMessage()!=='BANDS621_SOURCE_WIN_ORDER') throw $e;$got=false;}
        if ($got!==$accept) throw new RuntimeException('判定不一致');
        $n++;
        $got?$pass++:$reject++;
    }
}
if ($n!==57624 || $pass!==12672 || $reject!==44952) exit(1);
echo "4頭の人気24通り×3価格から各馬1〜3値を選ぶ7の4乗= $n 組。総当たりとの比較 一致 受理 $pass 拒否 $reject\n";
