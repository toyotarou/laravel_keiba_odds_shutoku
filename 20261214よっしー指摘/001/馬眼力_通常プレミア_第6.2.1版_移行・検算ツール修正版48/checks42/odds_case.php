<?php
declare(strict_types=1);
// php odds_case.php 修正版41の展開先
use App\Support\Baganriki\Bands621 as B;
if(PHP_SAPI!=='cli'||$argc!==2)exit(2);
require_once $argv[1].'/checks38/regression.php';
$n=$m=0;
foreach(['odds','倍','Odds','ODDS','odds '] as $unit){
    $same=null;
    foreach([false,true] as $missing){
        $answers=[];$pair=[];$data=[];
        foreach(['1st','2nd'] as $role){
            [$f,$a,$r]=sample37($role,$missing?'H2':'complete');
            if($role==='1st')$f['source_dict']['entries']['t7']['unit']=$unit;
            else{
                foreach($f['source_table']['rows'] as &$line) if($line[0]==='t7')$line[9]=$unit;
                unset($line);
            }
            $pair[]=$f;
            $h=&$a['horses'][6];
            $h['family_review']['market']['source_refs']=$h['score_evidence']['H2']['source_refs']=$missing?['w7']:['t7','w7'];
            $h['family_review']['market']['reason']=$h['score_evidence']['H2']['reason']=$missing?'6分前単勝のみ':'単勝9分前と6分前で横ばい';
            $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);unset($h);
            foreach(['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$resp){
                try{B::$method($f,$resp,true);$got='受理';}catch(InvalidArgumentException $e){$got=$e->getMessage();}
                ++$n;$m+=(int)(($got==='受理')===$missing);$answers[]=$got;
            }
            $data[]=[$f,$a,$r];
        }
        B::checkFrozenPair($pair[0],$pair[1],true);
        if($same!==null && $same!==$pair)throw new RuntimeException('凍結入力の不一致');
        $same=$pair;
        $merge='未実施';$result=[];if($data[0][1]['selection_ranks']!==$data[1][1]['selection_ranks'])throw new RuntimeException('両役の順位に相違');
        if ($answers===array_fill(0,4,'受理')) {
            $result=['selection_enabled'=>true,'allocation_mode'=>'MIXED','buy_recommended'=>false,
                'public_candidates'=>$data[0][1]['public_candidates'],'band_order'=>$a['selection_ranks'],
                'fill'=>[],'shortfalls'=>[],'actual_quota'=>$f['quota']];
            B::checkMerge($f['runners'],range(1,18),$result,'MIXED');
            $merge=implode(',',$result['public_candidates']);
        }
        if(getenv('MKT_JSON')==='1'){
            echo json_encode([$unit,$missing,...$data,$answers,$result,$merge],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),"\n";
            continue;
        }
        echo "9分前単勝単位=[$unit] ⑦H2=",($missing?'欠測':'0点'),' 検査=',json_encode(array_count_values($answers),JSON_UNESCAPED_UNICODE)," 統合=$merge\n";
    }
}
if(getenv('MKT_JSON')==='1')exit(0);
echo "検査 $n 不一致 $m\n";
exit((int)($m>0));
