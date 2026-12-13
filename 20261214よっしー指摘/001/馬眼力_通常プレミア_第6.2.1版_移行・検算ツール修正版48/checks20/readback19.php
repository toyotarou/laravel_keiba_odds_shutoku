<?php
declare(strict_types=1);
// php readback19.php 修正版19の展開先。保存単勝の人気順を使用し、残りは合成する。
use App\Support\Baganriki\Bands621 as Check;
if($argc!==2)exit(2);
ob_start();require $argv[1].'/checks/check_mode_copy15.php';ob_end_clean();
$records=json_decode(file_get_contents($argv[1].'/odds_15.json'), true, 64, JSON_THROW_ON_ERROR);
$orders=array_column(array_filter($records,fn($c)=>count($c['rank_order'])===18),'rank_order','race_id');
if(count($orders)!==2)throw new Exception('保存単勝に18頭の例が2件必要です');
$handle=tmpfile(); if(!$handle)throw new Exception('一時ファイルが作成できません');
$checks=[];$writes=0;
function read19(array $a):array {
    global $handle,$writes;
    $wire=json_encode($a,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);
    if(!rewind($handle)||!ftruncate($handle,0)||fwrite($handle,$wire)!==strlen($wire)||!fflush($handle)||!rewind($handle))throw new Exception('一時ファイル');
    $b=json_decode(stream_get_contents($handle),true,64,JSON_THROW_ON_ERROR);
    if($b!==$a)throw new Exception('読戻しで値・型・順序が変化');
    ++$writes; return $b;
}
function test19(string $method,array $args,?string $why=null):void{
    global $checks;
    $initial=serialize($args);
    foreach(['初回','再読1','再読2'] as $k=>$label){
        if($k)$args=read19($args);
        $err=null;
        try{ Check::$method(...$args); }catch(InvalidArgumentException $e){$err=$e->getMessage();}
        if($err!==$why||$initial!==serialize($args))throw new Exception("$method $label expected=$why actual=$err");
    }
    $key=$why??'valid';
    $checks[$method][$key]=($checks[$method][$key]??0)+1;
}
foreach($orders as $race=>$nos){
    $h=fn(int $r)=>$nos[$r-1];
    foreach(['1st','2nd'] as $role)foreach(['FIRM','MIXED','VOLATILE'] as $allocation)
    foreach(['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $status)
    foreach(['none','A','B','D','REF'] as $partial){
        [$fr,$ans]=modeFixture15($role,$status,$allocation);
        $fr['race_id']=$ans['race_id']=$race;
        foreach($fr['runners'] as &$runner)$runner['horse_no']=$h($runner['horse_no']);unset($runner);
        $ans['public_candidates']=array_map($h,$ans['public_candidates']);
        foreach(['band_ranks','selection_ranks','evidence_band_ranks'] as $table)
            foreach($ans[$table] as &$v)$v=array_map($h,$v);unset($v);
        foreach($ans['yellow_reviews'] as $band=>&$info){
            if($info['decision']==='KEEP' && $partial===$band)$info['decision']='EVIDENCE_BASIS';
            foreach(['incumbent','challenger'] as $key)if($info[$key]!==null)$info[$key]=$h($info[$key]);
        }unset($info);
        foreach($ans['horses'] as $i=>&$horse){
            $horse['horse_no']=$nos[$i];$b=$horse['band'];
            $horse['observed_sum']=$horse['total_score']=$horse['scores']['H1']=26-$i;
            if($b==='REF')$horse['nonselect_reason']['reason']='参考馬の試験';
            if($b!==$partial)continue;
            if($b!=='REF')$horse['rank_basis']='EVIDENCE';
            if(!in_array($i,[0,6,12,16],true))continue;
            $horse['scores']['H4']=null;$horse['observed_cap']=75;
            $horse['score_status']='partial';$horse['total_score']=null;
            $ans['validation_issues'][]=['horse_no'=>$nos[$i],'code'=>'TEST','severity'=>'INFO','field'=>'H4','reason'=>'合成した欠測'];
        }unset($horse);
        $rec=['base_ranks'=>$ans['band_ranks'],'rank_sources'=>array_fill_keys(['A','B','D'],null),'horses'=>$ans['horses']];
        foreach($rec['horses'] as &$row)unset($row['public_candidate'],$row['nonselect_reason']);unset($row);
        foreach(['checkReply'=>$ans,'checkRecovery'=>$rec] as $method=>$data){
            test19($method,[$fr,$data]);
            $bad=$data;$bad['horses'][16]['evidence_rank_evidence_ids']=['e'];
            test19($method,[$fr,$bad],'BANDS621_NOT_RANKED');
            $bad=$data;$bad['horses'][0]['observed_cap']--;
            test19($method,[$fr,$bad],'BANDS621_SCORE_SUMMARY');
            if($partial!=='none'){
                $bad=$data; $index=['A'=>0,'B'=>6,'D'=>12,'REF'=>16][$partial];
                $bad['horses'][$index]['total_score']=0;
                test19($method,[$fr,$bad],'BANDS621_SCORE_SUMMARY');
            }
        }
        $bad=$ans;$bad['ai_role']=$role==='1st'?'2nd':'1st';
        test19('checkReply',[$fr,$bad],'BANDS621_AI_ROLE');
    }
    foreach(['FIRM','MIXED','VOLATILE'] as $mode)foreach([[],[1],[7],[13],[17],[1,2],[7,13],[13,18],[17,18]] as $gone){
        $active=array_values(array_diff($nos,array_map($h,$gone)));
        $band=[];
        foreach(['A'=>[0,6],'B'=>[6,6],'D'=>[12,4]] as $b=>[$start,$len])$band[$b]=array_values(array_intersect(array_slice($nos,$start,$len),$active));
        $quota=$mode==='FIRM'?['A'=>5,'B'=>2,'D'=>0]:['A'=>3,'B'=>3,'D'=>1];
        if(count($band['A'])<$quota['A']){$quota['A']--;$quota['B']++;}
        $picks=[];
        foreach($band as $b=>$list)array_push($picks,...array_slice($list,0,$quota[$b]));
        $joint=['public_candidates'=>$picks,'actual_quota'=>$quota,'fill'=>[],'shortfalls'=>[],'band_order'=>$band];
        test19('checkMerge',[$fr['runners'],$active,$joint,$mode]);
        foreach($gone as $rank){
            $bad=$joint; $bad['public_candidates'][0]=$h($rank);
            test19('checkMerge',[$fr['runners'],$active,$bad,$mode],'BANDS621_MERGED_HORSE');
        }
        foreach([17,18] as $rank)if(!in_array($rank,$gone,true)){
            $bad=$joint;$bad['public_candidates'][0]=$h($rank);
            test19('checkMerge',[$fr['runners'],$active,$bad,$mode],'BANDS621_MERGED_HORSE');
        }
    }
}
fclose($handle);
echo json_encode(['orders'=>array_keys($orders),'cases'=>$checks,'file_roundtrips'=>$writes],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT),PHP_EOL;
