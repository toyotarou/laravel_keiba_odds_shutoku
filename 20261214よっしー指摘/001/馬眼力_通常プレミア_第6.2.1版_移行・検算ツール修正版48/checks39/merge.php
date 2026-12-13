<?php
declare(strict_types=1);
// php checks39/merge.php 展開先
// 統合の旧3引数呼出しで、保存モードの有無と欠員数量の省略を独立照合する。
// 18頭の馬番・人気順を固定し、取消後の4区分の残数と3帯の適格頭数を全列挙。
// 帯内順位は固定人気順と逆。候補の表示順も逆にし、順位・処理順との混同を検出する。
if(PHP_SAPI!=='cli'||$argc!==2)exit(2);
use App\Support\Baganriki\Bands621 as B;
require $argv[1].'/php/Bands621.php';
$patterns=['A','B','D'];
$quotas=[4=>['310','220','211'],5=>['410','320','221'],6=>['420','321','321'],7=>['520','331','331']];
$nums=['A'=>[12,9,14,3,16,1],'B'=>[15,11,2,18,13,4],'D'=>[5,6,8,7],'REF'=>[17,10]];
$runners=[];
foreach ($nums as $key=>$ids) foreach ($ids as $h)
    $runners[]=['horse_no'=>$h,'win_rank'=>count($runners)+1,'band'=>$key];
$c=$nShort=$wrong=$reject=0;$err=[];
foreach(range(0,6) as $a) foreach(range(0,6) as $b) foreach(range(0,4) as $d) foreach(range(0,2) as $z) {
    $cap=['A'=>$a,'B'=>$b,'D'=>$d,'REF'=>$z];
    $active=[];
    foreach($cap as $k=>$size) array_push($active,...array_slice($nums[$k],0,$size));
    $n=count($active);
    $goal=match(true){$n<=3=>$n,$n<=8=>4,$n<=13=>5,$n<=15=>6,default=>7};
    foreach(['FIRM','MIXED','VOLATILE'] as $mode=>$name) {
        $q=array_combine($patterns,$goal<4?[$goal,0,0]:array_map('intval',str_split($quotas[$goal][$mode])));
        foreach (['D'=>'BA','B'=>'DA','A'=>'BD'] as $from=>$dest) {
            if ($q[$from] <= $cap[$from]) continue;
            $x=$q[$from]-$cap[$from];$q[$from]-=$x;
            foreach(str_split($dest) as $to) {
                $available=max(0,$cap[$to]-$q[$to]);
                $m=min($available,$x);$q[$to]+=$m;$x-=$m;
            }
        }
        foreach(range(0,$a) as $ia) foreach(range(0,$b) as $ib) foreach(range(0,$d) as $id) {
            $order=$remain=$holes=$actual=$chosen=$fills=$short=[];
            foreach(['A'=>$ia,'B'=>$ib,'D'=>$id] as $k=>$count) {
                $order[$k]=array_reverse(array_slice($nums[$k],0,$count));
                array_push($chosen,...array_slice($order[$k],0,$q[$k]));
                $actual[$k]=min($count,$q[$k]);
                $remain[$k]=array_slice($order[$k],$q[$k]);
                $holes[$k]=$q[$k]-$actual[$k];
            }
            foreach(['D'=>'B','B'=>'D','A'=>'BD'] as $to=>$choices) {
                foreach(str_split($choices) as $source) {
                    while($holes[$to]>0 && count($remain[$source])) {
                        $chosen[]=$h=array_shift($remain[$source]);
                        $fills[]=['horse_no'=>$h,'actual'=>$source,'requested'=>$to];
                        $actual[$source]++;$holes[$to]--;
                    }
                }
                if($holes[$to]) $short[]=['band'=>$to,'requested'=>$q[$to],'filled'=>$q[$to]-$holes[$to],'missing'=>$holes[$to]];
            }
            $res=['band_order'=>$order,'selection_enabled'=>true,'public_candidates'=>array_reverse($chosen),
                  'actual_quota'=>$actual,'fill'=>$fills,'shortfalls'=>$short,'buy_recommended'=>false];
            $variants=[$res,$res+['allocation_mode'=>$name]];
            if ($short) {
               ++$nShort;
               $keep=$res;
               foreach($short as $i=>$row) $keep['shortfalls'][$i]=['band'=>$row['band']];
               $variants[]=$keep;
            }
            // 1頭でも候補があれば、その馬を適格順位から消した異常記録も確認する。
            if ($chosen) {
                $variant=$res;
                $lost=$chosen[0];
                foreach ($order as $band=>$list)
                    $variant['band_order'][$band]=array_values(array_diff($list,[$lost]));
                try {B::checkMerge($runners,$active,$variant);$wrong++;}
                catch(InvalidArgumentException $ex){$reject++;}
            }
            foreach($variants as $variant){
                ++$c;
                try { B::checkMerge($runners,$active,$variant); }
                catch(Throwable $ex){$code=$ex->getMessage();if(empty($err[$code]))echo json_encode([$mode,$q,$active,$variant,$code]),PHP_EOL;$err[$code]=($err[$code]??0)+1;}
            }
        }
    }
}
echo "統合3引数・正常 {$c}判定（欠員ありの原条件 {$nShort}件） 誤拒否 ",array_sum($err),"件、候補の適格順位漏れを拒否 {$reject}件 誤受理 {$wrong}件",PHP_EOL;
exit((int)($c!==261722 || $nShort!==50042 || $err || $wrong || $reject!==103635));
