<?php
declare(strict_types=1);
// python -B freeze_clock.py | php freeze_clock.php <修正版37の展開先>
use App\Support\Baganriki\Bands621 as B;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks31/check_reply31.php';
ob_end_clean();
[$base1]=packetReply31('1st','CONFIRMED','FIRM');
[$base2]=packetReply31('2nd','CONFIRMED','FIRM');
$ran=$miss=$late=$early=0;
while (($line=fgets(STDIN))!==false) {
    [$limit,$source,$accept]=json_decode($line,true,32,JSON_THROW_ON_ERROR);
    $a=$base1;$b=$base2;
    $a['input_freeze_at']=$b['input_freeze_at']=$a['yellow_expected_v2']['input_freeze_at']=$b['yellow_expected_v2']['input_freeze_at']=$limit;
    $a['source_dict']=['race_id'=>'R31','entries'=>['h1_win_odds_6'=>['v'=>2.5,'s'=>6,'scope'=>'HORSE','dependency_role'=>'SIGNAL']],
        'field_auto'=>['win_odds'=>['as'=>[6=>1]]],'time_dict'=>[$limit,$source]];
    $b['source_table']=['race_id'=>'R31','columns'=>['source_ref','field','value','slot_offset','horse_nos','scope','dependency_role','available_at'],
        'rows'=>[['h1_win_odds_6','win_odds',2.5,6,[1],'HORSE','SIGNAL',0]],'time_dict'=>[$source,$limit]];
    foreach ([[$a],[$b],[$a,$b]] as $args) {
        $method=count($args)===1?'checkYellowInput':'checkFrozenPair';
        $args[]=true; $error='';
        try { B::$method(...$args); } catch (InvalidArgumentException $ex) { $error=$ex->getMessage(); }
        $ran++;$accept?$early++:$late++;
        if ($error!==($accept?'':'BANDS621_SOURCE_AFTER_FREEZE')) {
            if ($miss<5) echo $method,' ',trim($line),' ',($error?:'受理'),PHP_EOL;
            $miss++;
        }
    }
}
echo "絶対時刻の比較 合計 $ran 期限内 $early 期限超過 $late 不一致 $miss\n";
exit((int)($miss!==0||$ran!==13440));
