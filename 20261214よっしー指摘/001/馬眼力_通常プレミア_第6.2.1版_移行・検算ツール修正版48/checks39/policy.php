<?php
declare(strict_types=1);
// オブジェクトの並びと、型や配列順の違いを分けて検査する。
use App\Support\Baganriki\Bands621 as Judge;
if ($argc !== 2 || PHP_SAPI !== 'cli') exit(2);
require __DIR__.'/../checks38/regression.php';
$original=['revision'=>3,'options'=>['窓'=>[21,9,6],'enabled'=>true,'memo'=>null]];
$shuffled=['options'=>['memo'=>null,'enabled'=>true,'窓'=>[21,9,6]],'revision'=>3];
$trials=['同順'=>$original,'順序変更'=>$shuffled,'型違い'=>['revision'=>'3']+$shuffled,
         '余分'=>$original+['missing'=>null], '欠落'=>['options'=>$original['options']]];
foreach (['窓'=>[6,9,21],'enabled'=>1,'memo'=>false] as $k=>$v) {
    $alt=$shuffled;
    $alt['options'][$k]=$v;
    $trials[$k]=$alt;
}
$first=sample37('1st','complete');
$second=sample37('2nd','complete');
$first[0]['mode_policy_id']=$second[0]['mode_policy_id']=$original;
$total=$wrong=0;
foreach ($trials as $label=>$id) {
    $accept=($label==='同順'||$label==='順序変更');
    $entries=[['checkFrozenPair',$first[0],$second[0]]];
    foreach ([$first,$second] as [$f,$a,$r]) {
        $entries[]=['checkReply',$f,$a];
        $entries[]=['checkRecovery',$f,$r];
    }
    foreach ($entries as [$method,$left,$right]) {
        $right['mode_policy_id']=$id;
        $before=serialize([$left,$right]);
        $expected=$accept?'':'BANDS621_'.($method==='checkFrozenPair'?'PAIR_':'').'MODE_POLICY_ID';
        $actual='';
        try { Judge::$method($left,$right,true); }
        catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
        if ($before!==serialize([$left,$right])) throw new RuntimeException('検査で入力が変化');
        ++$total;
        if ($actual!==$expected) {
            ++$wrong;
            echo "$label $method 期待=".($expected?:'受理').' 実際='.($actual?:'受理').PHP_EOL;
        }
    }
}
echo "判定方針IDの転記・両役の照合 $total 件、不一致 $wrong 件\n";
exit($wrong || $total!==40 ? 1 : 0);
