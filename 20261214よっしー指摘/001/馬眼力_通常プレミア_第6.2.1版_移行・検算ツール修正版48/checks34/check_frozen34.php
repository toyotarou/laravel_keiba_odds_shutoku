<?php
declare(strict_types=1);
// 1stと2ndで同じ出典を異なる形式・時刻索引・親の記法で送信する。
use App\Support\Baganriki\Bands621 as Frozen34;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks31/check_reply31.php';
ob_end_clean();

$count34 = $miss34 = [];
function checkPair34(array $first, array $second, string $why=''): void {
    global $count34, $miss34;
    $before=serialize([$first,$second]);
    $got='';
    try { Frozen34::checkFrozenPair($first,$second); }
    catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
    if ($before!==serialize([$first,$second])) throw new RuntimeException('凍結入力が変化');
    $key=$why ?: '正常';
    $count34[$key]=($count34[$key]??0)+1;
    if ($got!==($why===''?'':'BANDS621_PAIR_SOURCE_'.$why)) {
        $label=$key.' / '.($got ?: '受理');
        $miss34[$label]=($miss34[$label]??0)+1;
    }
}

foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $state34) {
    foreach (['FIRM','MIXED','VOLATILE'] as $mode34) {
        [$f34]=packetReply31('1st',$state34,$mode34);
        [$s34]=packetReply31('2nd',$state34,$mode34);
        $times34=['2026-12-13T15:03:00+09:00','2026-12-13T15:03:01+09:00'];
        $meta34=['scope'=>'HORSE','unit'=>'odds','dependency_role'=>'SIGNAL','source_kind'=>'RAW'];
        $dict34=['race_id'=>'R31','time_dict'=>$times34,'field_defaults'=>['win_odds'=>$meta34],
            'field_auto'=>['win_odds'=>['os'=>[6=>0],'as'=>[6=>1],'d'=>'h{h}_win']],
            'entries'=>['h18_win_odds_6'=>['v'=>2.0,'s'=>6],
                        'h1_win_odds_6'=>['v'=>1.5,'s'=>6,'o'=>null,'a'=>null,'d'=>6],
                        '0'=>['v'=>false,'f'=>'flag'],
                        '00'=>['v'=>null,'f'=>'flag'],
                        '派生'=>['v'=>'0.1','p'=>['h1_win_odds_6','h18_win_odds_6'],'h'=>[1,18],
                              's'=>6,'scope'=>'PAIR','c'=>1,'d'=>6,'formula_id'=>'式','formula_version'=>'2']]];
        $f34['source_dict']=Frozen34::sourceDictForJson($dict34,['h1_win_odds_6'=>'win_odds',
            'h18_win_odds_6'=>'win_odds','0'=>'flag','00'=>'flag','派生'=>'派生']);
        $cols34=['source_ref','value','field','horse_nos','slot_offset','observed_at','available_at',
                 'computed_at','dependency_key','parents','scope','unit','dependency_role','source_kind',
                 'formula_id','formula_version','applicable_horse_nos'];
        $s34['source_table']=['race_id'=>'R31','time_dict'=>array_reverse($times34),'columns'=>$cols34,
            'rows'=>[
                ['派生','0.1','派生',[18,1],6,null,null,0,'派生',[4,'h1_win_odds_6'],'PAIR',null,null,null,'式','2',[]],
                ['0',false,'flag',[],null,null,null,null,null,[],null,null,null,null,null,null,[]],
                ['00',null,'flag',[],null,null,null,null,null,[],null,null,null,null,null,null,[]],
                ['h1_win_odds_6',1.5,'win_odds',[1],6,null,null,null,'h1_win',[],'HORSE','odds','SIGNAL','RAW',null,null,[]],
                ['h18_win_odds_6',2.0,'win_odds',[18],6,1,$times34[1],null,'h18_win',[],'HORSE','odds','SIGNAL','RAW',null,null,[]]
            ]];
        // 片方にしか圧縮資料がないときは従来どおり正本で照合する。
        checkPair34($f34,$s34);
        checkPair34(array_diff_key($f34,['source_dict'=>1]),$s34);
        checkPair34($f34,array_diff_key($s34,['source_table'=>1]));
        $json34=json_encode([$f34,$s34], JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
        checkPair34(...json_decode($json34,true,64,JSON_THROW_ON_ERROR));
        $bad34=$s34;
        $bad34['source_table']['rows'][1][0]='000';
        checkPair34($f34,$bad34,'SET');
        array_splice($bad34['source_table']['rows'],1,1);
        $bad34['source_table']['rows'][0][9][0]=3;
        checkPair34($f34,$bad34,'SET');
        foreach ([[4,1,3.1,'VALUE'],[4,1,2,'VALUE'],[4,1,'2.0','VALUE'],[1,1,0,'VALUE'],
                  [2,1,false,'VALUE'],[0,1,0.1,'VALUE'],[3,2,'place_min','FIELD'],[4,3,[1],'HORSES'],
                  [3,4,9,'SLOT'],[4,5,0,'TIME'],[4,6,null,'TIME'],[0,7,1,'TIME'],[3,5,0,'TIME'],
                  [3,8,'馬','DEPENDENCY'],[0,9,[1,4],'PARENTS'],[4,10,'RACE','META'],
                  [4,11,'rank','META'],[4,12,'CONTEXT','META'],[4,13,'DERIVED','META'],
                  [0,14,'他','META'],[0,15,'3','META'],[4,16,[18],'HORSES']] as [$i34,$j34,$v34,$error34]) {
            $bad34=$s34;
            $bad34['source_table']['rows'][$i34][$j34]=$v34;
            // 相手の出典を見るまでは各入力単独で有効。
            Frozen34::checkYellowInput($bad34);
            checkPair34($f34,$bad34,$error34);
        }
    }
}
echo '両役の圧縮出典 ',json_encode($count34,JSON_UNESCAPED_UNICODE),' 合計 ',array_sum($count34),
    ' 不一致 ',array_sum($miss34),' ',json_encode($miss34,JSON_UNESCAPED_UNICODE),PHP_EOL;
if ($miss34 || array_sum($count34)!==252) exit(1);
