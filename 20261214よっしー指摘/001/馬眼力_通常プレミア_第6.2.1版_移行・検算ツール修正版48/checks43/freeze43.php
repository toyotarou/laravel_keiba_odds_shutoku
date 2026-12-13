<?php
declare(strict_types=1);
// php checks43/freeze43.php 展開先
// 観測時刻と利用可能時刻を別々に与える。行番号が参照渡しでも検査前後で凍結入力を保持する。
use App\Support\Baganriki\Bands621 as Guard;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/checks38/regression.php';

$checks = $differences = 0;
$causes = [];
function inspect43(string $id, string $method, array $args, string $want): void {
    global $checks, $differences, $causes;
    ++$checks;
    $before = serialize($args);
    $args[] = true;
    try { Guard::$method(...$args); $got = 'OK'; }
    catch (InvalidArgumentException $e) { $got = $e->getMessage(); }
    array_pop($args);
    if (serialize($args) !== $before) $got = '入力が変化';
    if ($got !== $want) {
        ++$differences;
        $key = "$id $method 期待=$want 実際=$got";
        $causes[$key] = ($causes[$key] ?? 0) + 1;
    }
}

$cut = '2026-12-13T15:06:00+09:00';
$same = '2026-12-13T06:06:00.0000Z';
$early = '2026-12-13T06:05:59.999999999Z';
$late = '2026-12-13T06:06:00.000000001Z';
$blocked = 'BANDS621_SOURCE_OBSERVED_AFTER_FREEZE';
foreach (['w7','p7','u7','r7','t7'] as $ref) {
    foreach ([
        ['同時',$same,$cut,'OK'], ['直前',$early,$cut,'OK'],
        ['直後',$late,$cut,$blocked], ['利用時刻だけ欠測',$late,null,$blocked],
        ['利用時刻超過',$early,$late,'BANDS621_SOURCE_AFTER_FREEZE'],
        ['時刻不正','2026-12-13T15:06:61+09:00',$cut,'BANDS621_SOURCE_TIME'],
    ] as [$case,$observed,$available,$expected]) {
        [$first,$ans1,$rec1] = sample37('1st','complete');
        [$second,$ans2,$rec2] = sample37('2nd','complete');
        $index = array_search($ref,array_column($second['source_table']['rows'],0),true);
        $cols = array_flip($second['source_table']['columns']);
        $first['source_dict']['time_dict'] = [$observed];
        $first['source_dict']['entries'][$ref]['o'] = 0;
        $first['source_dict']['entries'][$ref]['a'] = $available;
        $second['source_table']['rows'][$index][$cols['observed_at']] = $observed;
        $second['source_table']['rows'][$index][$cols['available_at']] = $available;
        $reg = [];
        foreach ($second['source_table']['rows'] as $line) {
            $reg[] = array_combine($second['source_table']['columns'],$line);
        }
        foreach ([false,true] as $plain) {
            $both = [];
            foreach ([[$first,$ans1,$rec1],[$second,$ans2,$rec2]] as [$f,$a,$r]) {
                if ($plain) {
                    unset($f['source_dict'],$f['source_table']);
                    $f['source_registry'] = $reg;
                }
                $both[] = $f;
                inspect43($case,'checkYellowInput',[$f],$expected);
                inspect43($case,'checkReply',[$f,$a],$expected);
                inspect43($case,'checkRecovery',[$f,$r],$expected);
            }
            inspect43($case,'checkFrozenPair',$both,$expected);
        }
    }
}
// computed_at は実測を利用できた時刻ではない。欠測値の行も採用時刻の検査から除く。
[$first] = sample37('1st','complete');
$first['source_dict']['entries']['w7']['c'] = $late;
inspect43('計算時刻','checkYellowInput',[$first],'OK');
$first['source_dict']['entries']['w7']['v'] = null;
$first['source_dict']['entries']['w7']['o'] = $late;
inspect43('実測なし','checkYellowInput',[$first],'OK');

// 読み取りの成功時にも、別の行で失敗したときにも、参照先の番号を保存する。
foreach ([true,false] as $valid) foreach (['checkYellowInput','checkFrozenPair','checkReply','checkRecovery'] as $method) {
    [$first] = sample37('1st','complete');
    [$second,$a,$r] = sample37('2nd','complete');
    $idx = array_flip(array_column($second['source_table']['rows'],0));
    $pos = array_search('parents',$second['source_table']['columns'],true);
    $number = $idx['w7'];
    $second['source_table']['rows'][$idx['W7']][$pos][0] = &$number;
    if (!$valid) $second['source_table']['rows'][$idx['W8']][$pos][0] = -1;
    $args = match ($method) {
        'checkYellowInput'=>[$second], 'checkFrozenPair'=>[$first,$second],
        'checkReply'=>[$second,$a], 'checkRecovery'=>[$second,$r]
    };
    inspect43('親の行番号',$method,$args,$valid?'OK':'BANDS621_SOURCE_PARENT');
    unset($number);
}
foreach ($causes as $k=>$v) echo "$k $v 件\n";
echo "凍結時刻と原本保持 $checks 判定 不一致 $differences\n";
exit((int)($checks!==430 || $differences!==0));
