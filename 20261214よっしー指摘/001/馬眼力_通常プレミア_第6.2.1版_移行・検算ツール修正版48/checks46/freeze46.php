<?php
declare(strict_types=1);
// 不一致の場合は、通常・復旧・送信前のどの検査かを表示する。保存入力は変更しない。
use App\Support\Baganriki\Bands621 as Judge46;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/checks38/regression.php';
$checked=$failed=0;
$errors=[];
function check46(string $label,string $method,array $args,string $expected):void {
    global $checked,$failed,$errors;
    $args[]=true;
    $copy=serialize($args);
    try { Judge46::$method(...$args); $actual='OK'; }
    catch(InvalidArgumentException $e) { $actual=$e->getMessage(); }
    if (serialize($args)!==$copy) throw new RuntimeException("原本の変化 $label");
    ++$checked;
    if ($actual!==$expected) {
        ++$failed;
        $errors["$label $method 期待=$expected 実際=$actual"][]=$args[0]['ai_role'];
    }
}
function packet46(string $label,array $sources,string $sample,string $expected,?array $refs=null,
                  ?string $limit=null,bool $before=false): void {
    $registry=[];
    foreach ($sources as $ref=>$s) {
        $line=['source_ref'=>$ref];
        foreach (['field'=>'f','value'=>'v','slot_offset'=>'s','scope'=>'scope','horse_nos'=>'h',
                  'dependency_role'=>'dependency_role','source_kind'=>'source_kind','parents'=>'p',
                  'unit'=>'unit','observed_at'=>'o','available_at'=>'a'] as $col=>$key) $line[$col]=$s[$key];
        $registry[]=$line;
    }
    $pairs=[];
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r]=sample37($role,$sample);
        if ($limit!==null) $f['input_freeze_at']=$f['yellow_expected_v2']['input_freeze_at']=$limit;
        if ($role==='1st') $f['source_dict']['entries']=$sources;
        else $f['source_table']['rows']=array_map('array_values',array_reverse($registry));
        $plain=$f;
        unset($plain['source_dict'],$plain['source_table']);
        $plain['source_registry']=$registry;
        if ($refs!==null) {
            $a['horses'][6]['family_review']['market']['source_refs']=$refs;
            $a['horses'][6]['score_evidence']['H2']['source_refs']=$refs;
            $r['horses'][6]=array_diff_key($a['horses'][6],['public_candidate'=>1,'nonselect_reason'=>1]);
        }
        foreach ([$f,$plain] as $k=>$input) {
            $pairs[$k][]=$input;
            if ($before) check46($label,'checkYellowInput',[$input],$expected);
            check46($label,'checkReply',[$input,$a],$expected);
            check46($label,'checkRecovery',[$input,$r],$expected);
        }
    }
    if ($before) foreach ($pairs as $pair) check46($label,'checkFrozenPair',$pair,$expected);
}
$normal=sample37('1st','complete')[0]['source_dict']['entries'];
$cut='2026-12-13T15:06:00+09:00';
$equal='2026-12-13T06:06:00Z';
$late='2026-12-13T06:06:00.000000001Z';
foreach (["　","\u{00A0}","\u{202F}"] as $index=>$space) {
    foreach ([
        ['上限内',$cut,$space.$equal.$space,$cut,'OK'],
        ['利用超過',$cut,$equal,$late.$space,'BANDS621_SOURCE_AFTER_FREEZE'],
        ['観測超過',$cut,$space.$late,$cut,'BANDS621_SOURCE_OBSERVED_AFTER_FREEZE'],
        ['上限の余白',$space.$cut.$space,$equal,$late,'BANDS621_SOURCE_AFTER_FREEZE'],
        ['日時の区切り',$cut,'2026-12-13'.$space.'06:06:01Z',$cut,'BANDS621_SOURCE_OBSERVED_AFTER_FREEZE'],
        ['不正な日時',$cut,$space.'2026-12-13T06:06:60Z',$cut,'BANDS621_SOURCE_TIME'],
        ['時差前の余白',$cut,$equal,'2026-12-13T15:06:01'.$space.'+0900','BANDS621_SOURCE_AFTER_FREEZE'],
    ] as [$label,$limit,$o,$a,$expected]) {
        $s=$normal;
        $s['w7']['o']=$o;
        $s['w7']['a']=$a;
        packet46("空白$index $label",$s,'complete',$expected,null,$limit,true);
    }
}
$reverse='BANDS621_MARKET_COMPARISON';
// 9分前と6分前の実測が共に期限内。配信元の欠欄・同じ時刻は逆転と断定しない。
foreach ([
    ['順方向','2026-12-13T06:03:00Z',$equal,true],
    ['時差で順方向','2026-12-13T15:03:00+09:00',$equal,true],
    ['同時刻',$cut,$equal,true],
    ['未記録',null,$equal,true],
    ['逆転',$cut,'2026-12-13T06:03:00Z',false],
    ['1ナノ秒逆転',$cut,'2026-12-13T06:05:59.999999999Z',false],
] as [$name,$early,$later,$ok]) {
    $s=$normal;
    $s['t7']['o']=$early; $s['w7']['o']=$later;
    $s['t7']['a']=$s['w7']['a']=$cut;
    $s['pct']=['f'=>'win_odds_change_9_6','unit'=>'ratio','source_kind'=>'DERIVED',
               'p'=>['w7','t7'],'v'=>0]+$s['w7'];
    $s['prior']=['f'=>'win_rank','v'=>7]+$s['t7'];
    $s['r7']['o']=$later;
    foreach (['単勝'=>['w7','t7'],'変化率'=>['pct'],'人気'=>['prior','r7']] as $group=>$refs)
        packet46("$group $name",$s,'complete',$ok?'OK':$reverse,$refs);
    // 値を採用できる2時点がない場合だけH2欠測を維持する。
    unset($s['prior'],$s['pct']);
    packet46("欠測 $name",$s,'H2',$ok?'BANDS621_FALSE_MISSING_H2':'OK');
    $s['valid']=['o'=>'2026-12-13T06:02:00Z']+$s['t7'];
    packet46("他に有効な9分前 $name",$s,'complete','OK',['t7','valid','w7']);
}
foreach ([
    ['時刻順',['15:00','15:03','15:06'],true],
    ['12→9分の逆転',['15:04','15:03','15:06'],false],
    ['9→6分の逆転',['15:00','15:05','15:04'],false],
    ['9分前の時刻だけ欠落',['15:00',null,'15:06'],true],
    ['両端の逆転',['15:04',null,'15:03'],false],
] as [$label,$times,$ok]) {
    $s=sample37('1st','ACCEL_RAW')[0]['source_dict']['entries'];
    foreach (['x7','t7','w7'] as $i=>$ref) {
        $s[$ref]['o']=$times[$i]===null?null:'2026-12-13T'.$times[$i].':00+09:00';
        $s[$ref]['a']=$cut;
    }
    packet46("加速 $label",$s,'ACCEL_RAW',$ok?'OK':'BANDS621_MARKET_TIMES');
}
foreach($errors as $why=>$roles) echo "$why ".count($roles)."件\n";
echo "期限・実測順 判定 $checked 不一致 $failed\n";
exit((int)($checked!==574 || $failed!==0));
