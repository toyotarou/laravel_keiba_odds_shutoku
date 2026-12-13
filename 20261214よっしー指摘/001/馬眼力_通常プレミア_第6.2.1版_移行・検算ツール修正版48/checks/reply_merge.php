<?php
declare(strict_types=1);
use App\Support\Baganriki\Bands621 as C;
ob_start();require $argv[1].'/php/test_bands621.php';ob_end_clean();
function runCase(string $tag,bool $ok,array $args):void {
    global $counts;
    $args=json_decode(json_encode($args,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION),true,512,JSON_THROW_ON_ERROR);
    $before=serialize($args);
    try { count($args)===2 ? C::checkReply(...$args) : C::checkMerge(...$args); $got=true; }
    catch (InvalidArgumentException $ex) {if(!str_starts_with($ex->getMessage(),'BANDS621_'))throw $ex; $got=false;}
    if($ok!==$got || $before!==serialize($args))throw new Exception($tag.' '.($got?'accepted':$ex->getMessage()).json_encode($args));
    $group=count($args)===2?'reply '.($args[0]['selection_enabled']?'enabled':'disabled'):'merge args='.count($args);
    $key=$group.($ok?' valid':' invalid');$counts[$key]=($counts[$key]??0)+1;
}
foreach(['1st','2nd'] as $role)foreach([true,false] as $on)foreach(range(0,17) as $i){
    [$f,$r]=fixture($role,$on);
    $meta=['allocation_mode'=>$on?'MIXED':([null,'FIRM','MIXED','VOLATILE'][$i%4]),'target_count'=>$on?7:[null,0,7][$i%3],'role_cap'=>$on?($role==='1st'?7:5):0,'quota'=>$on?['D'=>1,'B'=>3,'A'=>3]:null];
    $f+=$meta;$r+=$meta;if($on)$r['quota']=array_reverse($f['quota'],true);
    $band=$r['horses'][$i]['band']; partial($r['horses'][$i]);
    if($band!=='REF'){
        foreach($r['horses'] as &$row)if($row['band']===$band)$row['rank_basis']='EVIDENCE';unset($row);
        if($on)$r['yellow_reviews'][$band]['decision']='EVIDENCE_BASIS';
    }
    $f['runners']=array_reverse($f['runners']);$r['horses']=array_reverse($r['horses']);
    runCase('partial',true,[$f,$r]);
    foreach(['public_candidates'=>$on?array_reverse($r['public_candidates']):[7],'role_cap'=>0.0,'ai_role'=>$role==='1st'?'2nd':'1st','selection_enabled'=>!$on,'shortfalls'=>[['band'=>'A']]] as $key=>$v){
        $bad=$r;$bad[$key]=$v;runCase($key,false,[$f,$bad]);}
    $bad=$r;$bad['horses'][$i]['public_candidate']=!$bad['horses'][$i]['public_candidate'];runCase('flag',false,[$f,$bad]);
    $bad=$r;$bad['yellow_reviews']['A']['decision']=$on?'SELECTION_DISABLED':'KEEP';runCase('decision',false,[$f,$bad]);
    $bad=$r;$bad['selection_ranks']['B']=array_reverse($bad['selection_ranks']['B']);runCase('order',false,[$f,$bad]);
}
[$f]=fixture('1st',true); $nos=array_column($f['runners'],'horse_no');
foreach([18,17,16] as $n)foreach(range(0,5) as $offset)foreach(range(3,6) as $nb){
    $active=array_reverse(array_values(array_diff($nos,array_slice([10,15],0,18-$n))));
    $a=array_slice($nos,$offset===5?0:$offset,2);$all=array_slice($nos,6,6);
    $b=array_slice(array_merge($all,$all),$offset,$nb);
    $r=['band_order'=>['B'=>$b,'D'=>[],'A'=>$a],'public_candidates'=>array_reverse(array_merge($a,array_slice($b,0,5))),'fill'=>[],'shortfalls'=>[],'actual_quota'=>['B'=>min(5,$nb),'D'=>0,'A'=>2]];
    foreach([3=>'D',4=>'A'] as $i=>$dest){
        if(isset($b[$i]))$r['fill'][]=['horse_no'=>$b[$i],'actual'=>'B','requested'=>$dest];
        else $r['shortfalls'][]=['band'=>$dest,'requested'=>$dest==='D'?1:3,'filled'=>$dest==='D'?0:2,'missing'=>1];
    }
    foreach([[],['MIXED']] as $mode){
        $test=fn($name,$ok,$data)=>runCase($name,$ok,[$f['runners'],$active,$data,...$mode]);
        $test('distribution',true,$r);
        $bad=$r;unset($bad['band_order']);$test('missing order',false,$bad);
        $bad=$r;$bad['actual_quota']['B']++;$test('count',false,$bad);
        foreach([13,15,$a[0]] as $wrong){$bad=$r;$bad['public_candidates'][0]=$wrong;$test('REF, inactive, duplicate',false,$bad);}
        if($nb===6){$bad=$r;[$bad['band_order']['B'][4],$bad['band_order']['B'][5]]=[$b[5],$b[4]];$test('skip',false,$bad);}
        if($nb>=5){$bad=$r;$bad['fill']=array_reverse($bad['fill']);$test('fill order',false,$bad);}
        if($nb<5){$bad=$r;$bad['shortfalls'][0]['missing']=1.0;$test('gap type',false,$bad);}
    }
}
foreach($counts as $label=>$num)echo "$label $num\n";echo 'PASS '.array_sum($counts)." cases, unchanged inputs\n";
