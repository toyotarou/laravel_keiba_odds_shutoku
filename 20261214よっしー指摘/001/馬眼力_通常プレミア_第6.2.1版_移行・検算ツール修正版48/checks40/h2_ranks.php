<?php
declare(strict_types=1);
// php h2_ranks.php 展開先
use App\Support\Baganriki\Bands621 as V;
if ($argc !== 2) exit(2);
require_once $argv[1].'/checks38/regression.php';
$fail=0;
foreach (['RAW/RAW','RAW/DERIVED','DERIVED/RAW','DERIVED/DERIVED'] as $case) {
    $pair=[];
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r]=sample37($role,'complete');
        $src=sample37('1st','complete')[0]['source_dict']['entries'];
        // 各時点で全馬単勝6,7,...,23。⑦の単勝は各12倍で、順位は各7位。
        $src['rank9_7']=['f'=>'win_rank','v'=>7,'unit'=>'rank']+$src['t7'];
        $src['r7']['unit']='rank';
        foreach (explode('/',$case) as $i=>$kind) {
            if ($kind!=='DERIVED') continue;
            $key=$i?'r7':'rank9_7';
            $src[$key]['source_kind']='DERIVED';
            foreach(range(1,18) as $h) $src[$key]['p'][]=($i?'w':'t').$h;
        }
        if ($role==='1st') $f['source_dict']['entries']=$src;
        else {
            $f['source_table']['rows']=[];
            foreach ($src as $key=>$s) {
                $row=[$key];
                foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a'] as $field) $row[]=$s[$field];
                $f['source_table']['rows'][]=$row;
            }
        }
        $pair[]=$f;
        $h=&$a['horses'][6];
        $h['family_review']['market']['source_refs']=$h['score_evidence']['H2']['source_refs']=['rank9_7','r7'];
        $h['family_review']['market']['reason']=$h['score_evidence']['H2']['reason']='9分前と6分前の単勝人気はともに7位で変化なし';
        $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
        unset($h);
        foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $m=>$reply) {
            try { V::$m($f,$reply,true); $got='受理'; }
            catch (InvalidArgumentException $e) { $got=$e->getMessage(); ++$fail; }
            echo "$case $role $m 期待=受理 実際=$got".PHP_EOL;
        }
    }
    V::checkFrozenPair($pair[0],$pair[1],true);
}
echo "不一致 $fail / 16\n";
exit($fail?1:0);
