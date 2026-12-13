<?php
declare(strict_types=1);
// 展開先の直下で php checks40/rank_copy.php .
// 親が同じ馬・指標・時点・順位の実測値である写しだけを認める。
// 同一馬の単勝人気と複勝人気を別々に試す。外部通信は行わない。
use App\Support\Baganriki\Bands621 as Check;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require $argv[1].'/checks38/regression.php';
$diff=$n=$accepted=$rejected=0;
foreach (['win_rank','place_rank'] as $field) foreach (['direct','copy','wrong','slot','other','different','absent'] as $case) {
    $s=sample37('1st','complete')[0]['source_dict']['entries'];
    $s['past7']=['f'=>$field,'v'=>7,'unit'=>'rank']+$s['t7'];
    $s['now7']=['f'=>$field,'v'=>7,'unit'=>'rank']+$s['w7'];
    $s['alias7']=['source_kind'=>'DERIVED','p'=>['past7']]+$s['past7'];
    if ($case==='wrong') $s['alias7']['v']=6;
    if ($case==='slot') $s['alias7']['s']=12;
    if ($case==='other') $s['past7']['h']=[8];
    if ($case==='different') $s['past7']['f']=$field==='win_rank'?'place_rank':'win_rank';
    if ($case==='absent') $s['alias7']['p']=[];
    $anon=$case==='direct'?'past7':'alias7';
    $expected=in_array($case,['direct','copy'],true)?'OK':'BANDS621_MARKET_COMPARISON';
    $pair=[];
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r]=sample37($role,'complete');
        if ($role==='1st') $f['source_dict']['entries']=$s;
        else {
            $f['source_table']['rows']=[];
            foreach ($s as $ref=>$row) {
                $line=[$ref];
                foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a'] as $key)
                    $line[]=$row[$key];
                $f['source_table']['rows'][]=$line;
            }
        }
        $pair[]=$f;
        $h=&$a['horses'][6];
        $h['family_review']['market']['source_refs']=$h['score_evidence']['H2']['source_refs']=[$anon,'now7'];
        $h['family_review']['market']['reason']=$h['score_evidence']['H2']['reason']='9分前・6分前とも7位';
        $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
        unset($h);
        foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$reply) {
            $actual='OK';
            $before=serialize([$f,$reply]);
            try {Check::$method($f,$reply,true);}
            catch (InvalidArgumentException $e){$actual=$e->getMessage();}
            if (serialize([$f,$reply])!==$before) throw new RuntimeException('検査で原本が変更されました');
            ++$n;
            if ($actual==='OK') ++$accepted;
            else ++$rejected;
            if ($expected!==$actual) {
                echo "$role $method $field $case 期待=$expected 実際=$actual",PHP_EOL;
                ++$diff;
            }
        }
    }
    Check::checkFrozenPair($pair[0],$pair[1],true);
}
echo "H2の実測人気と写し 計 $n 受理 $accepted 拒否 $rejected 不一致 $diff",PHP_EOL;
exit((int)($n!==56 || $diff!==0 || $accepted!==16 || $rejected!==40));
