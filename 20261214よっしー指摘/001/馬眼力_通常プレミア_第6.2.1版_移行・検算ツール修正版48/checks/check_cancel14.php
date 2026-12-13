<?php
declare(strict_types=1);
// php check_cancel14.php <展開先>
// 合成18頭を固定し、取消後の残数・統合・補充・記録を照合。馬番と固定人気を入れ替える。
use App\Support\Baganriki\Bands621 as Check;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/php/Bands621.php';
$stats=[]; $errors=0;
function runMerge(array $list,array $active,array $packet,string $label):void {
    global $stats,$errors;
    $before=serialize([$list,$active,$packet]);
    try { Check::checkMerge($list,$active,$packet,'MIXED'); $ok=true; }
    catch (InvalidArgumentException $e) { $ok=false; }
    if ($ok !== ($label==='normal') || $before!==serialize([$list,$active,$packet])) {
        if (++$errors<=3) echo 'Mismatch ',json_encode([$label,$active,$packet]),PHP_EOL;
    }
    $stats[$label]=($stats[$label]??0)+1;
}
foreach (range(0,17) as $offset) {
    $runners=$idle=[];
    foreach(range(1,18) as $rank) {
        $h=1+(($offset+7*($rank-1))%18);
        $band=$rank<=6?'A':($rank<=12?'B':($rank<=16?'D':'REF'));
        $idle[$rank]=$h;
        $runners[]=['horse_no'=>$h,'win_rank'=>$rank,'band'=>$band];
    }
    rsort($runners);
    // 指定した固定人気の取消、残る適格数。枠と補充順・欠員は下の表に直接記載。
    foreach ([
       [[],[6,6,4],[3,3,1],[],[]],
       [[16],[6,6,3],[3,3,1],[],[]],
       [[2,7,16],[5,5,3],[3,2,1],[],[]],
       [[1,8,13,15,16],[4,5,1],[3,2,0],[],[]],
       [[1,7,15],[1,4,0],[1,4,0],[['D','B',2],['A','B',3]],[['A',3,2,1]]],
       [[4,11,14],[2,1,3],[2,1,3],[['B','D',1],['A','D',2]],[]],
       [[2,8,13],[3,0,1],[3,0,1],[],[['B',2,0,2]]],
       [[1,8,13,14,15,16],[0,3,0],[0,3,0],[['A','B',2]],[['A',3,1,2]]],
       [[1,2,3,4,5,6],[0,6,4],[0,5,0],[],[]],
       [[7,8,9,10,11,12],[6,0,4],[3,0,2],[],[]],
       [[1,2,3,4,5,6,7,8,9,10,11,12],[0,0,4],[0,0,4],[],[]],
    ] as [$gone,$size,$count,$fills,$holes]) {
        $active=[]; $ord=['A'=>[],'B'=>[],'D'=>[]];
        foreach ($runners as $runner) {
            if (in_array($runner['win_rank'],$gone,true)) continue;
            $active[]=$runner['horse_no'];
            if ($runner['band']!=='REF') $ord[$runner['band']][]=$runner['horse_no'];
        }
        $quota=array_combine(['A','B','D'],$count);
        $packet=['actual_quota'=>$quota,'fill'=>[],'shortfalls'=>[],'public_candidates'=>[]];
        foreach (['A','B','D'] as $i=>$band) {
            $ord[$band]=array_slice($ord[$band],0,$size[$i]);
            array_push($packet['public_candidates'],...array_slice($ord[$band],0,$count[$i]));
        }
        sort($packet['public_candidates']);
        $packet['band_order']=array_reverse($ord,true);
        foreach ($fills as [$rq,$act,$index]) $packet['fill'][]=['horse_no'=>$ord[$act][$index],'actual'=>$act,'requested'=>$rq];
        foreach ($holes as [$b,$rq,$used,$gap]) $packet['shortfalls'][]=['band'=>$b,'requested'=>$rq,'filled'=>$used,'missing'=>$gap];
        runMerge($runners,$active,$packet,'normal');
        if ($gone) {
            $bad=$packet; $bad['public_candidates'][0]=$idle[$gone[0]];
            runMerge($runners,$active,$bad,'cancelled');
        }
        foreach ([17,18] as $ref) {
            $bad=$packet; $bad['public_candidates'][0]=$idle[$ref];
            runMerge($runners,$active,$bad,'reference');
        }
        if ($holes) foreach (['requested','filled','missing'] as $field) {
            $bad=$packet; ++$bad['shortfalls'][0][$field];
            runMerge($runners,$active,$bad,'stale_shortfall');
        }
        if (count($fills)>1) {
            $bad=$packet; $bad['fill']=array_reverse($packet['fill']);
            runMerge($runners,$active,$bad,'fill_order');
        }
        foreach ($quota as $b=>$q) {
            if ($q && count($ord[$b])>$q) {
                $bad=$packet; $j=array_search($ord[$b][$q-1],$bad['public_candidates'],true);
                $bad['public_candidates'][$j]=$ord[$b][$q];
                runMerge($runners,$active,$bad,'skip_top');
            }
        }
    }
}
echo json_encode(compact('stats','errors')),PHP_EOL;
exit($errors?1:0);
