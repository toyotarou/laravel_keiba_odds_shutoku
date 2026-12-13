<?php
declare(strict_types=1);
use App\Support\Baganriki\Bands621 as Test;
require ($argv[1]??dirname(__DIR__)).'/php/Bands621.php';
$nos = [7,9,4,5,2,8,11,3,17,14,16,12,15,1,18,6,10,13];
$runners=[]; $groups=[];
foreach($nos as $idx=>$h) {
    $b=$idx<6?'A':($idx<12?'B':($idx<16?'D':'REF'));
    $runners[]=['horse_no'=>$h,'band'=>$b,'win_rank'=>$idx+1];
    $groups[$b][]=$h;
}
$rules=[
    4=>['310','220','211'],
    5=>['410','320','221'],
    6=>['420','321','321'],
    7=>['520','331','331'],
];
function pairCases(int $size): Generator{
    for($n=0;$n<=$size;++$n)for($e=0;$e<=$n;++$e)yield [$n,$e];
}
$count=0;$checks=0;$errors=0;$fillCases=0;$missingCases=0;$refShortage=0;
foreach (pairCases(6) as [$a,$ea])foreach (pairCases(6) as [$b,$eb])foreach (pairCases(4) as [$d,$ed])foreach (range(0,2) as $ref){
    $cap=['A'=>$a,'B'=>$b,'D'=>$d,'REF'=>$ref];
    $elig=['A'=>$ea,'B'=>$eb,'D'=>$ed];
    $active=[];$order=[];
    foreach($cap as $name=>$limit){
        $one=array_slice($groups[$name],0,$limit);
        $active=array_merge($one,$active);
        if($name!=='REF') $order[$name]=array_slice(array_reverse($one),0,$elig[$name]);
    }
    $n=count($active);
    $k=($n<=8)?min(4,$n):($n<=13 ? 5 : ($n<=15?6:7));
    foreach(['FIRM','MIXED','VOLATILE'] as $index=>$mode){
        $q=array_combine(['A','B','D'],array_map('intval',str_split($k<4?$k.'00':$rules[$k][$index])));
        foreach(['D'=>'BA','B'=>'DA','A'=>'BD'] as $b0=>$try)while($q[$b0]>$cap[$b0]){
            $q[$b0]--;
            foreach(str_split($try) as $b1)if($q[$b1]<$cap[$b1]){$q[$b1]++;break;}
        }
        if(array_sum($q)!==min($k,$a+$b+$d))throw new Exception('impossible capacity');
        $rest=$order;$selected=[];$fill=[];$gaps=[];
        foreach($q as $s=>$want){
            $p=array_splice($rest[$s],0,$want);
            $selected=array_merge($selected,$p);
            $gaps[$s]=$want-count($p);
        }
        $shortfalls=[];
        foreach(['D'=>'B','B'=>'D','A'=>'BD'] as $s=>$supplys){
            foreach(str_split($supplys) as $t)foreach(array_splice($rest[$t],0,$gaps[$s]) as $num){
                $selected[]=$num;$fill[]=['horse_no'=>$num,'actual'=>$t,'requested'=>$s];$gaps[$s]--;
            }
            if($gaps[$s]) $shortfalls[]=['band'=>$s,'requested'=>$q[$s],'filled'=>$q[$s]-$gaps[$s],'missing'=>$gaps[$s]];
        }
        $res=['public_candidates'=>array_reverse($selected),'fill'=>$fill,'shortfalls'=>$shortfalls,'band_order'=>$order];
        $count++;
        if($fill)$fillCases++;
        if($shortfalls)$missingCases++;
        if(array_sum($q)<$k)$refShortage++;
        foreach([$mode,null] as $arg){
            $checks++;
            $res['shortfalls']=$arg===null?array_map(fn($row)=>['band'=>$row['band']],$shortfalls):$shortfalls;
            try{Test::checkMerge($runners,$active,$res,$arg);}
            catch(Throwable $e){if(++$errors<5)echo json_encode([$mode,$arg,$cap,$elig,$res,$e->getMessage()]),PHP_EOL;}
        }
    }
}
echo json_encode(compact('count','checks','errors','fillCases','missingCases','refShortage')),PHP_EOL;
exit($errors ? 1 : 0);
