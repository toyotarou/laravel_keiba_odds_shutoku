<?php
declare(strict_types=1);
// 追加の出典の利用可能時刻と凍結上限を別表記にして、送信前・両役・通常・復旧を検査。
use App\Support\Baganriki\Bands621 as Source39;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks31/check_reply31.php';
ob_end_clean();
require_once $argv[1].'/checks35/fixture35.php';

function packet39source(string $role, bool $raw, string $limit, ?string $when, bool $missing): array {
    $rows=[];
    [$f,$a,$r]=packet35($role,$rows);
    foreach (range(1,18) as $h) {
        $meta=['h'=>[$h],'scope'=>'HORSE','dependency_role'=>'SIGNAL'];
        $rows['q'.$h]=['v'=>$h,'f'=>'win_rank','s'=>6]+$meta;
        $rows['h'.$h.'_rank']=['v'=>2,'f'=>'rank']+$meta;
    }
    $f['input_freeze_at']=$f['yellow_expected_v2']['input_freeze_at']=$limit;
    $rows['source39']=['f'=>'info','v'=>$missing?null:0,'s'=>6,'scope'=>'RACE','dependency_role'=>'CONTEXT'];
    $registry=registry35($rows);
    $registry['source39']['available_at']=$when;
    if ($raw) {
        $f['source_registry']=$registry;
    } elseif ($role==='1st') {
        $f['source_dict']=['race_id'=>$f['race_id'],'entries'=>$rows,'time_dict'=>[$when],
            'field_auto'=>['info'=>['as'=>[6=>$when===null?null:0]]]];
    } else {
        $cols=['source_ref','field','value','slot_offset','horse_nos','scope','dependency_role','parents','available_at'];
        $t=['race_id'=>$f['race_id'],'columns'=>$cols,'rows'=>[],'time_dict'=>[$limit,$when]];
        if ($when!==null) $registry['source39']['available_at']=1;
        foreach (array_reverse($registry,true) as $id=>$row) {
            $row+=['source_ref'=>$id,'horse_nos'=>[],'parents'=>[]];
            $t['rows'][]=array_map(static fn($k)=>$row[$k]??null,$cols);
        }
        $f['source_table']=$t;
    }
    return [$f,$a,$r];
}

function probe39source(string $name,string $method,array $args,string $expected):void {
    global $count39src,$miss39src;
    $args[]=true;
    $original=serialize($args);
    $actual='';
    try {Source39::$method(...$args);}
    catch (InvalidArgumentException $e) {$actual=$e->getMessage();}
    if ($original!==serialize($args)) throw new RuntimeException('原本が変化');
    $key=$expected ?: '正常';
    $count39src[$key]=1+($count39src[$key]??0);
    if ($actual!==($expected===''?'':'BANDS621_'.$expected)) {
        $label=$name.' '.($actual?:'受理');
        $miss39src[$label]=1+($miss39src[$label]??0);
    }
}

$count39src=$miss39src=[];
$limit39src='2026-12-13T15:04:00+09:00';
$late39src='SOURCE_AFTER_FREEZE';
$bad39src='SOURCE_TIME';
$cases39src=[
    ['通常同時',$limit39src,'2026-12-13T06:04:00.000Z',''],
    ['通常超過',$limit39src,'2026-12-13T06:04:00.001Z',$late39src],
    ['コンマ直前',$limit39src,'2026-12-13T06:03:59,999999999Z',''],
    ['コンマ直後',$limit39src,'2026-12-13T06:04:00,000000001Z',$late39src],
    ['時差のみ',$limit39src,'2026-12-13T15:04:01+09',$late39src],
    ['時差負',$limit39src,'2026-12-12T23:04:00-07',''],
    ['時差の前に空白',$limit39src,'2026-12-13 15:04:01 +0900',$late39src],
    ['前後の空白',$limit39src,"\t2026-12-13T06:04:01Z\r\n",$late39src],
    ['基本形式',$limit39src,'20261213T060401Z',$late39src],
    ['上限の形式','20261213T150400,000001+09','2026-12-13T06:04:00.0000011Z',$late39src],
    ['上限の小数同時','20261213T150400,000001+09','2026-12-13T06:04:00.0000010Z',''],
    ['日付変化','2026-12-13T23:59:59+09:00','2026-12-13T24:00:00+09:00',$late39src],
    ['日付変化同時','2026-12-14T00:00:00+09:00','2026-12-13T24:00:00.000+09:00',''],
    ['無効な時',$limit39src,'2026-12-13T25:00:00Z',$bad39src],
    ['無効な分',$limit39src,'2026-12-13T06:61:00Z',$bad39src],
    ['無効な秒',$limit39src,'2026-12-13T06:04:99Z',$bad39src],
    ['無効な日終',$limit39src,'2026-12-13T24:00:00.01Z',$bad39src],
    ['無効な時差',$limit39src,'2026-12-13T15:04:00+0960',$bad39src],
    ['無効な日付',$limit39src,'2026-02-29T06:04:00Z',$bad39src],
    ['上限の無効な分','2026-12-13T15:60:00+09:00','2026-12-13T16:04:10+09:00',$bad39src],
    ['欠測値',$limit39src,'2026-12-13T06:04:00,001Z','',true],
    ['時刻なし',$limit39src,null,''],
    ['旧時刻',$limit39src,'15:04:01',''],
    ['時差なし',$limit39src,'2026-12-13T15:04:01',''],
];
foreach ($cases39src as $case39src) {
    [$name39src,$cut39src,$time39src,$expect39src]=$case39src;
    foreach ([false,true] as $raw39src) {
        $pair39src=[];
        foreach (['1st','2nd'] as $role39src) {
            [$f39src,$a39src,$r39src]=packet39source($role39src,$raw39src,$cut39src,$time39src,$case39src[4]??false);
            $pair39src[]=$f39src;
            probe39source($name39src,'checkYellowInput',[$f39src],$expect39src);
            probe39source($name39src,'checkReply',[$f39src,$a39src],$expect39src);
            probe39source($name39src,'checkRecovery',[$f39src,$r39src],$expect39src);
        }
        probe39source($name39src,'checkFrozenPair',$pair39src,$expect39src);
    }
}
echo '凍結上限と利用可能時刻 ',json_encode($count39src,JSON_UNESCAPED_UNICODE),' 合計 ',array_sum($count39src),
    ' 不一致 ',array_sum($miss39src),' ',json_encode($miss39src,JSON_UNESCAPED_UNICODE),PHP_EOL;
exit($miss39src || array_sum($count39src)!==336 ? 1 : 0);
