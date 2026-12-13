<?php
declare(strict_types=1);
// php ranges.php 修正版41の展開先。複勝実測を両役に同じ値で登録する。
use App\Support\Baganriki\Bands621 as B;
if(PHP_SAPI!=='cli'||$argc!==2)exit(2);
require_once $argv[1].'/checks38/regression.php';
$n=$diff=0;
foreach(['odds','倍','Odds','ODDS','odds '] as $unit)
foreach([true,false] as $ok)
foreach(['H2','H5'] as $key){
    $src=sample37('1st','complete')[0]['source_dict']['entries'];
    $src['low7']=['f'=>'place_min','v'=>2.0,'unit'=>'odds']+$src['t7'];
    $src['high7']=['f'=>'place_max','v'=>$ok?2.1:1.9,'unit'=>$unit]+$src['t7'];
    $pair=[];$answers=[];
    foreach(['1st','2nd'] as $role){
        [$f,$a,$r]=sample37($role,'complete');
        if($role==='1st')$f['source_dict']['entries']=$src;
        else{
            $f['source_table']['rows']=[];
            foreach($src as $ref=>$s){
                $line=[$ref];
                foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a'] as $field) $line[]=$s[$field]??null;
                $f['source_table']['rows'][]=$line;
            }
        }
        $pair[]=$f;
        $h=&$a['horses'][6];
        $family=$key==='H2'?'market':'win_place';
        $h['family_review'][$family]['source_refs']=$h['score_evidence'][$key]['source_refs']=$key==='H2'?['low7','p7']:['t7','low7'];
        $h['family_review'][$family]['reason']=$h['score_evidence'][$key]['reason']=$key==='H2'?'9分前と6分前の複勝下限は2倍で横ばい':'9分前単勝12倍・複勝下限2倍';
        $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);unset($h);
        foreach(['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$resp){
            try{B::$method($f,$resp,true);$got='受理';}catch(InvalidArgumentException $e){$got=$e->getMessage();}
            ++$n;$diff+=(int)(($got==='受理')!==$ok);$answers[]=$got;
        }
    }
    B::checkFrozenPair($pair[0],$pair[1],true);
    echo "$key 上限の単位=[$unit] 9分前下限2.0 上限=",$src['high7']['v'],' 期待=',($ok?'受理':'拒否'),' 実際=',json_encode(array_count_values($answers),JSON_UNESCAPED_UNICODE),"\n";
}
echo "検査 $n 不一致 $diff\n";exit((int)($diff>0));
