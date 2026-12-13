<?php
declare(strict_types=1);
// 18頭から残るA/B/D/REF各頭数とA/B/D適格頭数を全列挙。馬番は人気順と逆にする。
use App\Support\Baganriki\Bands621 as B;
if ($argc!==2 || PHP_SAPI!=='cli') exit(2);
require $argv[1].'/php/Bands621.php';
$bands=['A','B','D'];
$plan=[4=>['310','220','211'],5=>['410','320','221'],6=>['420','321','321'],7=>['520','331','331']];
$members=['A'=>[18,17,16,15,14,13],'B'=>[12,11,10,9,8,7],'D'=>[6,5,4,3],'REF'=>[2,1]];
$runners=[];
foreach ($members as $key=>$nums) foreach ($nums as $i)
    $runners[]=['horse_no'=>$i,'win_rank'=>19-$i,'band'=>$key];
$ok=$fail=$wrong=$guard=$caseCount=0;
$observed=[];
foreach(range(0,6) as $a) foreach(range(0,6) as $b) foreach(range(0,4) as $d) foreach(range(0,2) as $z) {
    $cap=['A'=>$a,'B'=>$b,'D'=>$d,'REF'=>$z];
    $active=[];
    foreach($cap as $k=>$size) array_push($active,...array_slice($members[$k],0,$size));
    $n=count($active);
    $goal=match(true){$n<=3=>$n,$n<=8=>4,$n<=13=>5,$n<=15=>6,default=>7};
    foreach(['FIRM','MIXED','VOLATILE'] as $mode=>$name) {
        $q=array_combine($bands,$goal<4?[$goal,0,0]:array_map('intval',str_split($plan[$goal][$mode])));
        foreach (['D'=>'BA','B'=>'DA','A'=>'BD'] as $from=>$dest) {
            while ($q[$from]>$cap[$from]) {
                $q[$from]--;
                foreach(str_split($dest) as $other) if ($q[$other]<$cap[$other]) { $q[$other]++;break; }
            }
        }
        foreach(range(0,$a) as $ia) foreach(range(0,$b) as $ib) foreach(range(0,$d) as $id) {
            ++$caseCount;
            $order=$remain=$holes=$actual=$chosen=$fills=$short=[];
            foreach(['A'=>$ia,'B'=>$ib,'D'=>$id] as $k=>$count) {
                $order[$k]=array_reverse(array_slice($members[$k],0,$count));
                array_push($chosen,...array_slice($order[$k],0,$q[$k]));
                $actual[$k]=min($count,$q[$k]);
                $remain[$k]=array_slice($order[$k],$q[$k]);
                $holes[$k]=$q[$k]-$actual[$k];
            }
            foreach(['D'=>'B','B'=>'D','A'=>'BD'] as $to=>$choices) {
                while($holes[$to]>0) {
                    $stock=array_filter(str_split($choices),fn($key)=>!empty($remain[$key]));
                    if (!$stock) break;
                    $src=reset($stock);
                    $chosen[]=$h=array_shift($remain[$src]);
                    $fills[]=['horse_no'=>$h,'actual'=>$src,'requested'=>$to];
                    $actual[$src]++;
                    $holes[$to]--;
                }
                if($holes[$to]) $short[]=['band'=>$to,'requested'=>$q[$to],'filled'=>$q[$to]-$holes[$to],'missing'=>$holes[$to]];
            }
            $res=['band_order'=>$order,'selection_enabled'=>true,'public_candidates'=>array_reverse($chosen),
                  'actual_quota'=>$actual,'fill'=>$fills,'shortfalls'=>$short,'buy_recommended'=>false];
            try { B::checkMerge($runners,$active,$res,$name); $ok++; }
            catch(InvalidArgumentException $ex){ $fail++; $observed[$ex->getMessage()]=1+($observed[$ex->getMessage()]??0); }
            // 取消か参考区分、または既選出馬の重複を1頭追加したものは常に拒否。
            $bad=$res;
            $bad['public_candidates'][]=($chosen && ($caseCount%2))?$chosen[0]:1;
            try { B::checkMerge($runners,$active,$bad,$name); $wrong++; }
            catch(InvalidArgumentException $ex){$guard++;}
        }
    }
}
echo "取消後の配分・補充・欠員　正常受理 {$ok}　正常拒否 {$fail}　異常拒否 {$guard}　異常受理 {$wrong}\n";
if($observed) echo json_encode($observed), PHP_EOL;
exit((int)($caseCount!==105840||$fail||$wrong));
