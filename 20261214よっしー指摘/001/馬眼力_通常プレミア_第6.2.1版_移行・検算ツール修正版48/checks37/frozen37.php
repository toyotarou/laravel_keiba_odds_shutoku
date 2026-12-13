<?php
declare(strict_types=1);
// 送信・通常・復旧の同じ経路に、凍結後に利用可能な時刻や複数単勝の矛盾を入れる。
use App\Support\Baganriki\Bands621 as Frozen37;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks31/check_reply31.php';
ob_end_clean();
require_once $argv[1].'/checks35/fixture35.php';

$count37=$miss37=[];
function probeFrozen37(string $label,string $method,array $args,string $expected=''): void {
    global $count37,$miss37;
    $args[]=true;
    $original=serialize($args);
    $actual='';
    try { Frozen37::$method(...$args); }
    catch (InvalidArgumentException $ex) { $actual=$ex->getMessage(); }
    if ($original!==serialize($args)) throw new RuntimeException('検査で入力が変化');
    $key=$expected?:'正常';
    $count37[$key]=($count37[$key]??0)+1;
    if ($actual!==($expected===''?'':'BANDS621_'.$expected)) {
        $k=$label.' '.$method.' '.($actual?:'受理');
        $miss37[$k]=1+($miss37[$k]??0);
    }
}

function encodeFrozen37(array $packet,array $records,bool $raw,array $times):array {
    if ($raw) $packet[0]['source_registry']=registry35($records);
    elseif ($packet[0]['ai_role']==='1st')
        $packet[0]['source_dict']=['race_id'=>'R31','entries'=>$records,'time_dict'=>$times];
    else {
        $cols=['source_ref','field','value','slot_offset','horse_nos','scope','dependency_role',
               'parents','observed_at','available_at','computed_at','dependency_key'];
        $table=['race_id'=>'R31','columns'=>$cols,'rows'=>[],'time_dict'=>$times];
        foreach (array_reverse(registry35($records),true) as $id=>$row) {
            $row+=['source_ref'=>$id,'parents'=>[]];
            $table['rows'][]=array_map(fn($k)=>$row[$k]??null,$cols);
        }
        $packet[0]['source_table']=$table;
    }
    return $packet;
}
$early37='2026-12-12T23:03:59.999999999-07:00';
$equal37='2026-12-13T06:04:00.0000000Z';
$late37='2026-12-12T23:04:00.000000001-07:00';
$times37=[$early37,$equal37,$late37];
foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $status37) {
    foreach (['1st','2nd'] as $role37) {
        $src37=[];
        $base37=packet35($role37,$src37,$status37);
        foreach (range(1,18) as $h37) {
            $meta37=['h'=>[$h37],'scope'=>'HORSE','dependency_role'=>'SIGNAL','p'=>[],'ah'=>[]];
            $src37['q'.$h37]=['v'=>$h37,'f'=>'win_rank','s'=>6]+$meta37;
            $src37['h'.$h37.'_rank']=['v'=>2,'f'=>'rank']+$meta37;
        }
        foreach ([false,true] as $raw37) {
            $wire37=!$raw37 && $role37==='1st';
            $a37=$wire37?'a':'available_at';
            $d37=$wire37?'d':'dependency_key';
            $c37=$wire37?'c':'computed_at';
            $o37=$wire37?'o':'observed_at';
            foreach ([
                ['前日と時差',[$a37=>$early37],''],
                ['上限と同時',[$a37=>$equal37],''],
                ['小数秒超過',[$a37=>$late37],'SOURCE_AFTER_FREEZE'],
                ['小数秒同値',[$a37=>'2026-12-13T06:04:00.1234000Z'],''],
                ['小数秒直前',[$a37=>'2026-12-13T06:04:00.123399999Z'],''],
                ['小数秒直後',[$a37=>'2026-12-13T06:04:00.123400001Z'],'SOURCE_AFTER_FREEZE'],
                ['明示null',[$a37=>null,$o37=>$early37],''],
                ['計算時刻を分離',[$a37=>$early37,$c37=>$late37],''],
                ['上限後',[$a37=>'2026-12-13T15:04:01+0900'],'SOURCE_AFTER_FREEZE'],
                ['時刻索引',[$a37=>$raw37?$late37:2],'SOURCE_AFTER_FREEZE'],
                ['依存キー通常',[$d37=>$raw37?'ws':2],''],
                ['依存キー整数',[$d37=>1],$raw37?'SOURCE_DEPENDENCY':''],
                ['複数単勝で逆転',['v'=>14],'SOURCE_WIN_ORDER'],
                ['複数単勝で中間なし',['v'=>10],'SOURCE_WIN_ORDER'],
                ['複数単勝で中間あり',['v'=>12],''],
                ['複数単勝で同値',['v'=>11],''],
            ] as [$label37,$change37,$why37]) {
                $r37=$src37;
                $r37['ws7']=$change37+$r37['ws7'];
                if (str_starts_with($label37,'複数')) $r37['extra']=['v'=>15]+$r37['ws7'];
                $p37=encodeFrozen37($base37,$r37,$raw37,$times37);
                if (in_array($label37,['小数秒同値','小数秒直前','小数秒直後'],true))
                    $p37[0]['input_freeze_at']=$p37[0]['yellow_expected_v2']['input_freeze_at']='2026-12-13T15:04:00.1234+09:00';
                [$f37,$ans37,$rec37]=$p37;
                probeFrozen37($label37,'checkYellowInput',[$f37],$why37);
                probeFrozen37($label37,'checkReply',[$f37,$ans37],$why37);
                probeFrozen37($label37,'checkRecovery',[$f37,$rec37],$why37);
                if ($role37==='1st') $left37[(int)$raw37][$label37]=$f37;
                else probeFrozen37($label37,'checkFrozenPair',[$left37[(int)$raw37][$label37],$f37],$why37);
            }
            if (!$wire37) continue;
            foreach ([[['as'=>[6=>2]],[],'SOURCE_AFTER_FREEZE'],[['os'=>[6=>2]],[],'SOURCE_AFTER_FREEZE'],
                      [['o'=>2],[],'SOURCE_AFTER_FREEZE'],[['as'=>[6=>2]],['a'=>null],''],
                      [['os'=>[6=>2]],['a'=>1],''],[['os'=>[6=>2],'as'=>[6=>0]],[],'']] as [$auto37,$override37,$why37]) {
                $f37=encodeFrozen37($base37,$src37,false,$times37)[0];
                $f37['source_dict']['field_auto']['win_odds']=$auto37;
                // field_auto は同じ項目すべてに作用する。既定値を試す1行以外は明示値を付ける。
                foreach ($src37 as $id37=>$v37) if ($v37['f']==='win_odds')
                    $f37['source_dict']['entries'][$id37]+=($id37==='ws7'?$override37:['a'=>0]);
                probeFrozen37('辞書既定値','checkYellowInput',[$f37],$why37);
            }
        }
    }
}
echo '情報上限・依存キー・複数単勝 ',json_encode($count37,JSON_UNESCAPED_UNICODE),
     ' 合計 ',array_sum($count37),' 不一致 ',array_sum($miss37),' ',json_encode($miss37,JSON_UNESCAPED_UNICODE),PHP_EOL;
exit($miss37?1:0);
