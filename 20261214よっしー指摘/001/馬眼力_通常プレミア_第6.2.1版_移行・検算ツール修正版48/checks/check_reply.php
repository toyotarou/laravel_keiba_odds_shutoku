<?php
declare(strict_types = 1);
use App\Support\Baganriki\Bands621 as Check;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(1);
require $argv[1].'/php/Bands621.php';
$checks=0; $neg=0;
function checkFamily(int $n, int $mode, int $role, int $pattern, int $partial):void{
    global $checks,$neg;
    $all=[18,4,8,1,3,10,2,13,15,16,9,11,6,7,5,17,12,14];
    $bands=['A','B','D'];
    $live=array_slice($all,0,$n);
    $q=null;
    if($mode>=0){
        if($n<=6)$q=[min(4,$n),0,0];
        elseif($n==7)$q=[3,1,0];
        elseif($n==8)$q=($mode==0)?[3,1,0]:[2,2,0];
        elseif($n<=12)$q=[[4,1,0],[3,2,0],[2,3,0]][$mode];
        elseif($n==13)$q=[[4,1,0],[3,2,0],[2,2,1]][$mode];
        elseif($n<=15)$q=($mode==0)?[4,2,0]:[3,2,1];
        else $q=($mode==0)?[5,2,0]:[3,3,1];
        if($role===2 && $n>13)$q[0]=5-$q[1]-$q[2];
        $q=array_combine($bands,$q);
    }
    $common=['role_quota'=>$q,'selection_enabled'=>$mode>=0,'ai_role'=>$role===1?'1st':'2nd'];
    $f=$common+['N'=>$n,'runners'=>[]];
    $r=$common+['horses'=>[], 'shortfalls'=>[],'public_candidates'=>[],'validation_issues'=>[]];
    $r['validation_issues'][]=['horse_no'=>null];
    $ranks=array_fill_keys($bands,[]);
    $basis=array_fill_keys($bands,'SCORE');
    foreach($live as $i=>$h){
        $b=$i<6?'A':($i<12?'B':($i<16?'D':'REF'));
        $eligible=[true,false,($i%2===0),($i%2===1),$b==='REF',$b==='B',$b==='D'][$pattern];
        $part=[false,true,$eligible&&($i%2===1),!$eligible][$partial];
        $f['runners'][]=['horse_no'=>$h,'band'=>$b,'win_rank'=>$i+1];
        $r['validation_issues'][]=['horse_no'=>$h];
        $rankable=$b!=='REF'&&$eligible;
        if($rankable){
            $ranks[$b][]=$h;
            if($part)$basis[$b]='EVIDENCE';
        }
        $score=['H1'=>25-$i,'H2'=>7,'H3'=>0,'H4'=>$part?null:2,'H5'=>1,'V2'=>4,'V5'=>2];
        $r['horses'][$h]=['horse_no'=>$h,'band'=>$b,'eligibility'=>$eligible?'ELIGIBLE':($i%2?'NO_EVIDENCE':'UNVERIFIED'),
            'tier'=>$eligible?'B':($i%2?'C':'UNVERIFIED'),'evidence'=>$eligible?[['evidence_id'=>'b']]:[],
            'evidence_rank_evidence_ids'=>$rankable?['b']:[], 'rank_basis'=>'NOT_RANKED',
            'scores'=>$score,'score_status'=>$part?'partial':'complete','observed_sum'=>array_sum($score),
            'observed_cap'=>$part?75:86,'total_score'=>$part?null:array_sum($score)];
    }
    $r['selection_ranks']=$r['band_ranks']=$r['evidence_band_ranks']=$ranks;
    foreach($ranks as $b=>$numbers){
        foreach($numbers as $h)$r['horses'][$h]['rank_basis']=$basis[$b];
        $k=$q[$b]??0;
        $bound=$k>0&&count($numbers)>$k;
        $r['yellow_reviews'][$b]=['decision'=>$mode===-1?'SELECTION_DISABLED':(!$bound?'NO_BOUNDARY':($basis[$b]==='EVIDENCE'?'EVIDENCE_BASIS':'YELLOW_UNAVAILABLE')),'incumbent'=>$bound?$numbers[$k-1]:null,'challenger'=>$bound?$numbers[$k]:null];
        $r['public_candidates']=array_merge($r['public_candidates'],array_slice($numbers,0,$k));
        if(count($numbers)<$k) $r['shortfalls'][]=['band'=>$b,'eligible'=>count($numbers),'requested'=>$k,'missing'=>$k-count($numbers)];
    }
    foreach($r['horses'] as $h=>&$horse){
        $horse['public_candidate']=$yes=in_array($h,$r['public_candidates'],true);
        $horse['nonselect_reason']=$yes?null:['code'=>$mode===-1?'SELECTION_DISABLED':($horse['band']==='REF'?'REFERENCE_ONLY':($horse['eligibility']==='ELIGIBLE'?'BAND_QUOTA':$horse['eligibility']))];
    }
    unset($horse);
    $r['horses']=array_reverse(array_values($r['horses']));
    $rec=['horses'=>$r['horses'],'base_ranks'=>$ranks,'rank_sources'=>array_fill_keys($bands,null)];
    foreach($rec['horses'] as &$horse)unset($horse['public_candidate'],$horse['nonselect_reason']);
    unset($horse);
    Check::checkReply($f,$r);
    Check::checkRecovery($f,$rec);
    ++$checks;
    if($n<18){
        $r['validation_issues'][]=['horse_no'=>$all[$n]];
        try{
            Check::checkReply($f,$r);
            throw new RuntimeException("missed invalid number");
        }catch(InvalidArgumentException $e){
            if($e->getMessage()!=='BANDS621_VALIDATION_ISSUE_HORSE')throw $e;
            ++$neg;
        }
    }
}
for($n=1;$n<=18;++$n)
for($mode=-1;$mode<=2;++$mode)
for($role=1;$role<=2;++$role)
for($pattern=0;$pattern<7;++$pattern)
for($partial=0;$partial<4;++$partial)
checkFamily($n,$mode,$role,$pattern,$partial);
if ($checks !== 4032 || $neg !== 3808) throw new RuntimeException("診断試験の件数不一致");
echo "PHP合成例4,032組の通常・復旧を受理。存在しない診断馬番3,808件を拒否　合格", PHP_EOL;
