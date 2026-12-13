<?php
declare(strict_types=1);
// php missing_tied_odds.php <修正版37の展開先>
// ①③②④ が固定人気。①と②が同じなら③は同値でなければ間に入れず、同値なら②が③より先。
use App\Support\Baganriki\Bands621 as B;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require $argv[1].'/php/Bands621.php';
function frozenTied(string $role, array $order, array $values): array {
    $when='2026-12-13T15:04:00+09:00';
    $q=['A'=>4,'B'=>0,'D'=>0];
    $id='baganriki-v041-r12-2-w2-score7-yellow-v2-bands621';
    $packet=['ai_role'=>$role, 'race_id'=>'test37','schema_version'=>$id,'prompt_version'=>$id.'-20261213',
        'prompt_text_revision'=>'SCORE7_YELLOW_BANDS621_20261213','snapshot_hash'=>str_repeat($role==='1st'?'a':'b',64),
        'N'=>4,'selection_enabled'=>true,'target_count'=>4,'role_cap'=>4,'role_quota'=>$q,'quota'=>$q,
        'mode'=>'FIRM','mode_status'=>'CONFIRMED','allocation_mode'=>'FIRM','mode_policy_id'=>'example','learning_stage'=>'COLLECT_ONLY',
        'input_freeze_at'=>$when,'runners'=>[]];
    $y=['race_id'=>$packet['race_id'],'input_freeze_at'=>$when,'basis'=>'PREMIUM_YELLOW_ROUTED_6M_V2',
        'method_by_band'=>array_fill_keys(['A','B','D'],'CAL_3IN_ALL_V6'),'valid_counts'=>['A'=>0,'B'=>0,'D'=>0],'rows'=>[]];
    $dict=['race_id'=>$packet['race_id'],'entries'=>[]];
    $tbl=['race_id'=>$packet['race_id'],'columns'=>['source_ref','field','value','horse_nos','slot_offset','scope','dependency_role','available_at'],'rows'=>[]];
    foreach ($order as $i=>$h) {
        $row=['horse_no'=>$h,'win_rank'=>$i+1];
        $packet['runners'][]=$row+['band'=>'A'];
        $y['rows'][]=$row+['status'=>'UNAVAILABLE','rank_x2'=>null];
        $ref='h'.$h.'_win_odds_6';
        $dict['entries'][$ref]=['f'=>'win_odds','v'=>$values[$h],'s'=>6,'h'=>[$h],'scope'=>'HORSE','dependency_role'=>'SIGNAL','a'=>$when];
        $tbl['rows'][]=[$ref,'win_odds',$values[$h],[$h],6,'HORSE','SIGNAL',$when];
    }
    $packet['yellow_expected_v2']=$y;
    if ($role==='1st') $packet['source_dict']=$dict;
    else $packet['source_table']=$tbl;
    return $packet;
}
$failed=0;
foreach ([
    ['同値の間が昇順', [1,2,3,4], [1=>4,2=>null,3=>4,4=>8], true],
    ['異値の間に③を置ける', [1,3,2,4], [1=>4,2=>5,3=>null,4=>8], true],
    ['同値の間が降順・全頭値あり', [1,3,2,4], [1=>4,2=>4,3=>4,4=>8], false],
    ['同値の間が降順・③欠測', [1,3,2,4], [1=>4,2=>4,3=>null,4=>8], false],
    ['１倍の前に③を置けない', [3,1,2,4], [1=>1,2=>4,3=>null,4=>8], false],
] as [$label,$order,$price,$want]) {
    $first=frozenTied('1st',$order,$price);
    $second=frozenTied('2nd',$order,$price);
    foreach (['1st'=>[$first],'2nd'=>[$second],'pair'=>[$first,$second]] as $name=>$args) {
        $method=$name==='pair'?'checkFrozenPair':'checkYellowInput';
        $args[]=true; $result='';
        try { B::$method(...$args); }
        catch (InvalidArgumentException $ex) { $result=$ex->getMessage(); }
        $ok=($result===($want?'':'BANDS621_SOURCE_WIN_ORDER'));
        $failed+=(int)!$ok;
        echo $ok?'OK ':'NG ', $label,' ', $name,' 期待=', $want?'受理':'拒否',' 実際=', $result?:'受理', PHP_EOL;
    }
}
echo '不一致 ', $failed, '/15', PHP_EOL;
exit((int)($failed!==0));
