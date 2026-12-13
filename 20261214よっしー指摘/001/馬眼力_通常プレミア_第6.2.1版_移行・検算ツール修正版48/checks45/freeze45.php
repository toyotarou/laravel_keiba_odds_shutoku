<?php
declare(strict_types=1);
// 既知の市場項目に大文字・余白があるときも実測時刻の期限を照合。過去成績は除く。
use App\Support\Baganriki\Bands621 as Freeze45;
if (PHP_SAPI!=='cli' || $argc!==2) exit(2);
require_once $argv[1].'/checks38/regression.php';
$checks=$errors=0;
$reasons=[];
function time45(string $label,string $method,array $args,string $expected):void {
    global $checks,$errors,$reasons;
    ++$checks;
    $args[]=true;
    $before=serialize($args);
    try { Freeze45::$method(...$args); $got='OK'; }
    catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
    if (serialize($args)!==$before) throw new RuntimeException('入力が変化');
    if ($expected!==$got) {
        ++$errors;
        $reasons["$label 期待=$expected 実際=$got"][]=$method;
    }
}
$late='2026-12-13T06:06:00.000000001Z';
$same='2026-12-13T06:06:00Z';
foreach (['win_odds'=>'w7','place_min'=>'p7','place_max'=>'u7','win_rank'=>'r7','place_rank'=>'r7'] as $field=>$id) {
    foreach ([
        [$field,'RAW',$late,true],
        ['　'.$field.' ','RAW',$late,true],
        [strtoupper($field),'RAW',$late,true],
        ["\t".strtoupper($field).'　','RAW',$late,true],
        [strtoupper($field),'RAW',$same,false],
        [strtoupper($field),'DERIVED',$late,false],
        ['past_'.$field,'RAW',$late,false],
    ] as [$name,$kind,$observed,$stop]) {
        [$f,$a,$r]=sample37('1st','complete');
        [$g,$b,$t]=sample37('2nd','complete');
        $extra=['f'=>$name,'o'=>$observed,'a'=>$same,'source_kind'=>$kind]+$f['source_dict']['entries'][$id];
        $f['source_dict']['entries']['extra']=$extra;
        $line=['extra'];
        foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a'] as $k) $line[]=$extra[$k];
        $g['source_table']['rows'][]=$line;
        $reg=[];
        foreach ($g['source_table']['rows'] as $values) $reg[]=array_combine($g['source_table']['columns'],$values);
        foreach ([false,true] as $plain) {
            $pair=[];
            $label="$name $kind $observed";
            $expected=$stop?'BANDS621_SOURCE_OBSERVED_AFTER_FREEZE':'OK';
            foreach ([[$f,$a,$r],[$g,$b,$t]] as [$input,$out,$rec]) {
                if ($plain) {
                    unset($input['source_dict'],$input['source_table']);
                    $input['source_registry']=$reg;
                }
                $pair[]=$input;
                time45($label,'checkYellowInput',[$input],$expected);
                time45($label,'checkReply',[$input,$out],$expected);
                time45($label,'checkRecovery',[$input,$rec],$expected);
            }
            time45($label,'checkFrozenPair',$pair,$expected);
        }
    }
}
foreach ($reasons as $why=>$calls) echo "$why ".count($calls)."件\n";
echo "実測時刻と項目名 判定 $checks 不一致 $errors\n";
exit((int)($checks!==490 || $errors!==0));
