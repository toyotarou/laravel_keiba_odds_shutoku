<?php
declare(strict_types=1);
// php checks41/rosters.php 版の展開先　時点別正本の4経路・馬番列の検査。
use App\Support\Baganriki\Bands621 as VerifyRoster;
if (PHP_SAPI!=='cli' || $argc!==2) exit(2);
require_once __DIR__.'/h2_raw_cancel.php';
$total=$fail=0;
function checkRoster(string $case, string $method, array $args, string $want):void {
    global $total,$fail;
    $before=serialize($args);
    try { VerifyRoster::$method(...$args); $got='受理'; }
    catch (InvalidArgumentException $err) { $got=$err->getMessage(); }
    if ($before!==serialize($args)) throw new RuntimeException('時点別の馬番または入力の変更');
    ++$total;
    if ($got!==$want) {
        ++$fail;
        echo "$case $method 期待=$want 実際=$got\n";
    }
}
$live=range(1,17);
$old=range(1,18);
$cases=[
    '正本あり'=>[true,[9=>$old,6=>$live],true,true],
    '順不同'=>[true,[6=>array_reverse($live),9=>array_reverse($old)],true,true],
    '正本なし'=>[true,[],true,true],
    '当時の⑱は単勝欠測'=>[false,[9=>$old],true,true],
    '別時点の⑱'=>[false,[12=>$old,9=>$live],true,false],
    '人気から頭数を補わない'=>[false,[],true,false],
    '直前の取消'=>[false,[21=>$old,12=>$old,9=>$live,6=>$live],true,false],
    '未登録市場'=>[true,[3=>$old],false,false],
    '馬番重複'=>[true,[9=>[...$old,1]],false,false],
    '馬番数値文字'=>[true,[9=>[...$live,'18']],false,false],
    '馬番不正'=>[true,[9=>[...$live,19]],false,false],
    '連想配列'=>[true,[9=>array_combine($old,$old)],false,false],
    '列なし'=>[true,[9=>null],false,false],
    '不整合'=>[true,[9=>$live],false,false],
    '6分前に余分な馬'=>[true,[6=>$old],false,false],
    '6分前の脱落'=>[true,[6=>range(1,16)],false,false],
    '過去の脱落'=>[true,[9=>range(2,18)],false,false],
    '前後の正本が矛盾'=>[true,[9=>$old,12=>$live],false,false],
];
foreach ($cases as $name=>[$quote,$roster,$valid,$rankOk]) {
    foreach ([true,false] as $missing) {
        $pair=[];
        foreach (['1st','2nd'] as $role) {
            [$f,$a,$r]=makeRaw($role,18,$missing);
            if (!$quote) {
                if ($role==='1st') unset($f['source_dict']['entries']['t18']);
                else $f['source_table']['rows']=array_values(array_filter($f['source_table']['rows'],
                    static fn($line)=>$line[0]!=='t18'));
            }
            $pair[]=$f;
            $frozenResult=$valid?'受理':'BANDS621_MARKET_ROSTER';
            checkRoster($name,'checkYellowInput',[$f,true,$roster],$frozenResult);
            $want=$frozenResult;
            if ($valid && $rankOk===$missing) {
                $want=$missing?'BANDS621_FALSE_MISSING_H2':'BANDS621_MARKET_COMPARISON';
            }
            checkRoster($name,'checkReply',[$f,$a,true,$roster],$want);
            checkRoster($name,'checkRecovery',[$f,$r,true,$roster],$want);
        }
        checkRoster($name,'checkFrozenPair',[$pair[0],$pair[1],true,$roster],$frozenResult);
    }
}
echo "時点別の正本 $total 判定、不一致 $fail\n";
exit((int)($fail!==0 || $total!==252));
