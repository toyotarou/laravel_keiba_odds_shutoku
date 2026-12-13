<?php
declare(strict_types=1);
// php h2_cancel.php 修正版40の展開先
// 9分前は18頭、6分前までに18番の取消を反映して17頭。
// ⑦の人気は、9分前に存在した18頭の元単勝で検算する。
// 付属の合成データと同じく、ハッシュと採点理由は簡略化。配信なし。
use App\Support\Baganriki\Bands621 as V;
if (PHP_SAPI!=='cli'||$argc!==2) exit(2);
require_once $argv[1].'/checks38/regression.php';
function example(string $role, string $case): array {
    [$f,$a,$r]=sample37($role,'complete');
    $src=sample37('1st','complete')[0]['source_dict']['entries'];
    $f['N']=17;
    array_pop($f['runners']); array_pop($f['yellow_expected_v2']['rows']);
    array_pop($a['horses']); array_pop($r['horses']);
    $a['horses'][16]['family_review']['gap']['source_refs']=$a['horses'][16]['score_evidence']['H3']['source_refs']=['r17'];
    $r['horses'][16]=array_diff_key($a['horses'][16],['public_candidate'=>1,'nonselect_reason'=>1]);
    foreach(['W17','P17','f18','w18','p18','u18','r18','a18','n18'] as $key)unset($src[$key]);
    if ($case==='17頭対照') unset($src['t18']);
    elseif (!in_array($case,['18頭同じ順位','18頭実測対照'],true)) $src['t18']['v']=5;
    $parents=[];
    foreach($src as $ref=>$s) if ($s['s']===9 && $s['f']==='win_odds') $parents[$ref]=$s['v'];
    $realRank=1+count(array_filter($parents,fn($v)=>$v<$src['t7']['v']));
    if($case==='元単勝の親が1頭欠落') unset($parents['t18']);
    $claim=1+count(array_filter($parents,fn($v)=>$v<$src['t7']['v']));
    $raw=$case==='18頭実測対照';
    $src['past7']=['f'=>'win_rank','v'=>$claim,'unit'=>'rank','source_kind'=>$raw?'RAW':'DERIVED','p'=>$raw?[]:array_keys($parents)]+$src['t7'];
    $src['r7']['unit']='rank';
    if($role==='1st')$f['source_dict']['entries']=$src;
    else{
        $f['source_table']['rows']=[];
        foreach ($src as $key=>$s) {
            $row=[$key];
            foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a'] as $field) $row[]=$s[$field];
            $f['source_table']['rows'][]=$row;
        }
    }
    $h=&$a['horses'][6];
    $h['family_review']['market']['source_refs']=$h['score_evidence']['H2']['source_refs']=['past7','r7'];
    $h['family_review']['market']['reason']=$h['score_evidence']['H2']['reason']="単勝人気は9分前{$claim}位、6分前7位";
    $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
    unset($h);
    return [$f,$a,$r,$realRank,$claim];
}
$wrong=0;
foreach (['17頭対照','18頭実測対照','18頭同じ順位','18頭順位変化','元単勝の親が1頭欠落'] as $case) {
    $pair=[];
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r,$real,$claim]=example($role,$case);
        $pair[]=$f;
        foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $m=>$reply) {
            try { V::$m($f,$reply,true); $got='受理'; }
            catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
            $expected=$real===$claim?'受理':'BANDS621_MARKET_COMPARISON';
            $wrong+=(int)($got!==$expected);
            echo "$case $role $m 9分前実順位=$real 申告=$claim 期待=$expected 実際=$got".PHP_EOL;
        }
    }
    V::checkFrozenPair($pair[0],$pair[1],true);
}
echo "回答の不一致 $wrong / 20、凍結入力の照合5組はすべて通過".PHP_EOL;
exit($wrong?1:0);
