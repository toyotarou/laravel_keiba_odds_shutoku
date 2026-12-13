<?php
declare(strict_types=1);
// php live_cancel.php 修正版40展開先
// 固定後の取消で14→13。6分前の固定人気と役別枠を維持し、統合時にだけ13頭の枠へ。
use App\Support\Baganriki\Bands621 as V;
if (PHP_SAPI!=='cli'||$argc!==2) exit(2);
require_once $argv[1].'/php/Bands621.php';
$numbers=[8,5,14,11,2,10,1,13,9,3,6,4,12,7]; $runners=[];
foreach ($numbers as $i=>$horse) $runners[]=['horse_no'=>$horse,'win_rank'=>$i+1,'band'=>$i<6?'A':($i<12?'B':'D')];
$active=array_values(array_diff($numbers,[4]));
$orders=['A'=>[8,5,14,11,2,10],'B'=>[1,13,9,3,6],'D'=>[12,7]];
$post=['selection_enabled'=>true,'band_order'=>$orders,'public_candidates'=>[1,8,5,13,14],'actual_quota'=>['A'=>3,'B'=>2,'D'=>0],'fill'=>[],'shortfalls'=>[]];
$errors=$n=0;
foreach(['正常','取消馬が順位に残存','有効馬番の二重登録','取消前の数を維持','12番人気を詰めた','選出停止で候補残存','順序飛ばし','正しい補充','欠員放置','満たせない欠員','補充先の誤り','全馬取消'] as $case) {
    $res=$post; $live=$active; $want=false;
    switch ($case) {
        case '正常': $want=true; break;
        case '取消馬が順位に残存': $res['band_order']['B'][]=4; break;
        case '有効馬番の二重登録': $live[]=7; break;
        case '取消前の数を維持': $res['public_candidates'][]=12; $res['actual_quota']['D']=1; break;
        case '12番人気を詰めた': array_shift($res['band_order']['D']); $res['band_order']['B'][]=12; break;
        case '選出停止で候補残存': $res['selection_enabled']=false; break;
        case '順序飛ばし': $res['public_candidates'][3]=9; break;
        case '正しい補充':
        case '補充先の誤り':
        case '欠員放置':
        case '満たせない欠員':
            $res['band_order']['B']=[1];
            $res['actual_quota']['B']=1;
            if (in_array($case,['欠員放置','満たせない欠員'],true)) {
                array_splice($res['public_candidates'],3,1);
                $res['shortfalls'][]=['band'=>'B','requested'=>2,'filled'=>1,'missing'=>1];
                if($case==='満たせない欠員') { $want=true; $res['band_order']['D']=[]; }
            } else {
                $res['actual_quota']['D']=1;
                $res['public_candidates'][3]=12;
                $res['fill'][]=['horse_no'=>12,'actual'=>'D','requested'=>$case==='正しい補充'?'B':'A'];
                $want=$case==='正しい補充';
            }
            break;
        case '全馬取消':
            $want=true;
            $live=[];
            $res['public_candidates']=[];
            $res['actual_quota']=['A'=>0,'B'=>0,'D'=>0];
            $res['band_order']=['A'=>[],'B'=>[],'D'=>[]];
            break;
    }
    foreach(['明示','記録','旧形式'] as $mode){
        $x=$res;
        if($mode==='記録')$x['allocation_mode']='MIXED';
        $args=[$runners,$live,$x];
        if($mode==='明示')$args[]='MIXED';
        $before=serialize($args);
        try{V::checkMerge(...$args);$got=true;$ans='受理';}
        catch(InvalidArgumentException $e){$got=false;$ans=$e->getMessage();}
        ++$n; $ok=$want===$got && serialize($args)===$before;
        echo ($ok?'OK':'NG')," $case $mode $ans\n";
        if(!$ok)++$errors;
    }
}
echo "取消時の統合 不一致 $errors / $n\n";
exit($errors?1:0);
