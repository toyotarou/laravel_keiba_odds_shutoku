<?php
declare(strict_types=1);
// php missing_ties_grid.php <修正版37の展開先>
// 4頭×人気順24通り、馬ごとに単勝候補1倍・2倍・3倍の部分集合。空集合は値不明。
// 未知の価格を各区間に最大3頭挟めるよう1.00〜4.00を0.25刻みで総当たりする。
// 欠測時の採用値は推測しない。既知の価格だけで人気順が成立不能な入力を識別する。
use App\Support\Baganriki\Bands621 as B;
if (PHP_SAPI!=='cli' || $argc!==2) exit(2);
require $argv[1].'/php/Bands621.php';
$oracle=[];
foreach(range(4,16) as $x) foreach(range(4,16) as $y)
foreach(range(4,16) as $z) foreach(range(4,16) as $t) {
    $prices=[1=>$x,2=>$y,3=>$z,4=>$t];
    asort($prices,SORT_NUMERIC); // 価格同値なら最初の馬番昇順を維持
    $order=implode('',array_keys($prices));
    $masks=[0];
    foreach($prices as $p) {
        $choices=match ($p){4=>[0,1,3,5,7],8=>[0,2,3,6,7],12=>[0,4,5,6,7],default=>[0]};
        $out=[];
        foreach($masks as $prefix) foreach ($choices as $mask) $out[]=($prefix<<3)|$mask;
        $masks=$out;
    }
    foreach($masks as $m) $oracle[$order][$m]=true;
}
$run=new ReflectionMethod(B::class,'checkFrozenMarket');
if(PHP_VERSION_ID<80100) $run->setAccessible(true);
$all=array_fill(0,5,0);$wrong=$over=$pass=$all;
if(count($oracle)!==24) throw new RuntimeException('人気順が不足');
foreach($oracle as $order=>$accepted) {
    $horses=array_map('intval',str_split((string)$order));
    $rank=array_combine($horses,range(1,4));
    for($mask=0;$mask<4096;$mask++){
        $n=0;$src=[];
        foreach ($horses as $i=>$h) {
            $k=($mask>>(9-3*$i))&7;
            $base=['scope'=>'HORSE','h'=>[$h],'s'=>6,'f'=>'win_odds','dependency_role'=>'SIGNAL'];
            if(!$k) {
                $n++;
                $src[]=['v'=>null]+$base;
            }
            foreach([1=>1,2=>2,4=>3] as $bit=>$price) if($k&$bit) $src[]=['v'=>$price]+$base;
        }
        $ok=true;
        try { $run->invoke(null,$src,$rank); }
        catch (InvalidArgumentException $e) { if($e->getMessage()!=='BANDS621_SOURCE_WIN_ORDER') throw $e; $ok=false; }
        $possible=isset($accepted[$mask]);
        $all[$n]++;
        $pass[$n]+=(int)$possible;
        $wrong[$n]+=(int)($ok&&!$possible);
        $over[$n]+=(int)(!$ok&&$possible);
    }
}
echo "欠測頭数\t判定数\t成立可能\t成立不能\t誤受理\t誤拒否\n";
foreach($all as $n=>$total) echo implode("\t",[$n,$total,$pass[$n],$total-$pass[$n],$wrong[$n],$over[$n]]),PHP_EOL;
echo '通算 ',array_sum($all),' 判定、誤受理 ',array_sum($wrong),'、誤拒否 ',array_sum($over),PHP_EOL;
exit((int)(array_sum($wrong)+array_sum($over)>0));
