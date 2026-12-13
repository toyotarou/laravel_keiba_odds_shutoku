<?php
declare(strict_types=1);
// php h3_gap.php 展開先
use App\Support\Baganriki\Bands621 as V;
if ($argc !== 2) exit(2);
require_once $argv[1].'/checks38/regression.php';
$fail=0;
foreach ([3,0] as $points) foreach (['P7','r7'] as $citation) {
    if ($points===0 && $citation==='P7') continue;
    $pair=[];
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r]=sample37($role,'complete');
        $src=sample37('1st','complete')[0]['source_dict']['entries'];
        // ⑦→⑧が2倍。⑦の断層支持に使った根拠と採点欄の出典を別々に検査。
        $src['p8']['v']=4;
        $src['u8']['v']=5;
        $src['P7']['v']=2;
        $src['P8']['v']=0.5;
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
        $h['scores']['H3']=$points;
        $h['observed_sum']=$h['total_score']=20+$points;
        $h['tier']='A';
        $h['evidence'][]=['evidence_id'=>'gap','family'=>'gap','dependency_group'=>'P7',
            'source_refs'=>['P7','p7'],'observation'=>'6分前の複勝比2倍','interpretation'=>'上側を支持',
            'facts'=>[['source_ref'=>'P7','value'=>2],['source_ref'=>'p7','value'=>2]]];
        $h['family_review']['gap']=['status'=>'SUPPORTED','reason'=>'6分前の複勝比2倍',
            'source_refs'=>['P7','p7'],'evidence_ids'=>['gap']];
        $h['score_evidence']['H3']['source_refs']=[$citation];
        $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
        unset($h);
        foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $m=>$reply) {
            $expected=$citation==='r7'?'拒否':'受理';
            try { V::$m($f,$reply,true); $got='受理'; if($citation==='r7') ++$fail; }
            catch (InvalidArgumentException $e) { $got=$e->getMessage(); if($citation==='P7' && $points>0) ++$fail; }
            echo "$points 点 $citation $role $m 期待=$expected 実際=$got".PHP_EOL;
        }
    }
    V::checkFrozenPair($pair[0],$pair[1],true);
}
echo "順位だけの引用を受理又は正常な加点を拒否 $fail / 12\n";
exit($fail?1:0);
