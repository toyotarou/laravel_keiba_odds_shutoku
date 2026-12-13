<?php
declare(strict_types=1);
// php checks38/market_extra.php .  固定人気の欠測区間と単勝の同値判定。
use App\Support\Baganriki\Bands621 as B;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require $argv[1].'/php/Bands621.php';

$check = new ReflectionMethod(B::class, 'checkFrozenMarket');
if (PHP_VERSION_ID < 80100) $check->setAccessible(true);
$cases = [
    // 各行は人気順の馬番と、馬番をキーとする観測単勝の候補。未収録も明示nullも欠測。
    ['未収録の間で馬番降順', [1,4,2,5], [1=>[4.1],5=>[4.1]], false],
    ['1倍より前は昇順', [2,4,5,9], [5=>[1.0],9=>[1]], true],
    ['1倍より前の途中で降順', [4,2,5,9], [2=>[null],5=>[1.0],9=>[1]], false],
    ['1倍の次候補と同値を使える', [4,2,5,9], [5=>[1,1.01],9=>[1.01]], true],
    ['区間内降順で次候補を強制すると後続が逆転', [1,9,4,5,6], [1=>[2.1],5=>[2.2,2.1],6=>[2.15]], false],
    ['区間内降順の後も最小候補なら成立', [1,9,4,5,6], [1=>[2.1],5=>[2.2,2.1,2.12],6=>[2.15]], true],
    ['異なる区間で下限を更新', [1,3,2,5,4,6], [1=>[2.1],2=>[2.3],6=>[2.3]], false],
    ['降順区間を抜けた後は同値可能', [1,3,2,4,5,6], [1=>[2.1],2=>[2.3],6=>[2.3]], true],
    ['小数の同値に許容誤差を設けない', [1,4,2,3], [1=>[1.2],3=>[1.20000000000001]], true],
    ['整数と浮動小数の同値', [1,4,2,3], [1=>[10],3=>[10.0]], false],
    ['18頭の両端が同値', range(1,18), [1=>[2.1],18=>[2.1]], true],
    ['18頭のうち参考馬で降順', array_merge(range(1,16),[18,17]), [1=>[2.1],17=>[2.1]], false],
    ['末尾が全て欠測', range(18,1), [18=>[10]], true],
    ['全頭が欠測', range(18,1), [], true],
];
if (PHP_INT_SIZE >= 8) {
    $cases[] = ['2の53乗超の整数と直前の浮動小数', [1,4,2,3], [1=>[9007199254740992.0],3=>[9007199254740993]], true];
    $cases[] = ['2の53乗超の整数と直前の浮動小数の逆転', [1,2,3,4], [1=>[9007199254740993],4=>[9007199254740992.0]], false];
}
$count = 0;
foreach ($cases as [$label,$order,$prices,$expected]) {
    $ranks = array_combine($order, range(1, count($order)));
    $sources = [];
    foreach ($prices as $h=>$values) foreach ($values as $v) {
        $sources[] = ['h'=>[$h], 'scope'=>'HORSE', 'dependency_role'=>'SIGNAL',
            's'=>6, 'f'=>'win_odds', 'v'=>$v, 'source_kind'=>'RAW'];
    }
    foreach ([false,true] as $reverse) {
        $actual = true;
        try {
            $check->invoke(null, $reverse ? array_reverse($sources) : $sources,
                $reverse ? array_reverse($ranks, true) : $ranks);
        } catch (InvalidArgumentException $e) {
            if ($e->getMessage() !== 'BANDS621_SOURCE_WIN_ORDER') throw $e;
            $actual = false;
        }
        if ($actual !== $expected) throw new RuntimeException('固定人気の判定不一致 '.$label);
        ++$count;
    }
}
echo "固定人気の欠測・小数・複数候補・入力順を照合 $count 件一致\n";
