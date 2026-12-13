<?php
declare(strict_types=1);
// h2_merge.py から呼ぶ。通常・復旧とも受理された合成例で統合後の候補を照合する。
use App\Support\Baganriki\Bands621 as B;
require_once __DIR__.'/h2_raw_cancel.php';
foreach ([17,18] as $past) {
    $same=null;
    foreach ([false,true] as $missing) {
        $one=makeRaw('1st',$past,$missing);
        $two=makeRaw('2nd',$past,$missing);
        if ($same!==null && $same!==[$one[0],$two[0]]) throw new RuntimeException('凍結入力が変化');
        $same=[$one[0],$two[0]];
        B::checkFrozenPair($one[0],$two[0],true);
        $status=[];
        foreach ([$one,$two] as [$f,$a,$r]) {
            foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
                try { B::$method($f,$answer,true); $status[]='受理'; }
                catch (InvalidArgumentException $e) { $status[]=$e->getMessage(); }
            }
        }
        if ($one[1]['selection_ranks']!==$two[1]['selection_ranks']) throw new RuntimeException('両役の順位に相違');
        $result=['selection_enabled'=>true,'allocation_mode'=>'MIXED','buy_recommended'=>false,
            'public_candidates'=>$one[1]['public_candidates'],'band_order'=>$one[1]['selection_ranks'],
            'fill'=>[],'shortfalls'=>[],'actual_quota'=>$one[0]['quota']];
        $merge='未実施';
        if ($status===array_fill(0,4,'受理')) {
            B::checkMerge($one[0]['runners'],range(1,17),$result,'MIXED');
            $merge=implode(',',$result['public_candidates']);
        }
        echo json_encode([$past,$missing,$one,$two,$status,$result,$merge],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),"\n";
    }
}
