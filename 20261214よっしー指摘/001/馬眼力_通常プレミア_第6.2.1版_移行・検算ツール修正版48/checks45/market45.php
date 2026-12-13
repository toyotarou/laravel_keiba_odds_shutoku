<?php
declare(strict_types=1);
// php checks45/market45.php 展開先
// ⑦のH2に使う9分前単勝の引用経路と、⑦→⑧の6分前のW・Pを独立に変更。
use App\Support\Baganriki\Bands621 as Guard;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/checks38/regression.php';

$checks = $failures = 0;
$counts = $errors = [];
function trial45(string $group, string $case, array $sources, callable $edit, string $expected): void {
    global $checks,$failures,$counts,$errors;
    $registry=[];
    $fields=['field'=>'f','value'=>'v','slot_offset'=>'s','scope'=>'scope','horse_nos'=>'h',
             'dependency_role'=>'dependency_role','source_kind'=>'source_kind','parents'=>'p',
             'unit'=>'unit','observed_at'=>'o','available_at'=>'a'];
    foreach ($sources as $ref=>$s) {
        $item=['source_ref'=>$ref];
        foreach ($fields as $key=>$short) $item[$key]=$s[$short];
        $registry[]=$item;
    }
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r]=sample37($role,'complete');
        if ($role==='1st') $f['source_dict']['entries']=$sources;
        else $f['source_table']['rows']=array_map('array_values',array_reverse($registry));
        $expanded=$f;
        unset($expanded['source_dict'],$expanded['source_table']);
        $expanded['source_registry']=$registry;
        $edit($a['horses'][6]);
        $r['horses'][6]=array_diff_key($a['horses'][6],['public_candidate'=>1,'nonselect_reason'=>1]);
        foreach ([$f,$expanded] as $input) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
            ++$checks;
            $counts[$group]=($counts[$group]??0)+1;
            $before=serialize([$input,$answer]);
            try { Guard::$method($input,$answer,true); $actual='OK'; }
            catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
            if (serialize([$input,$answer])!==$before) throw new RuntimeException('原本が変化');
            if ($actual!==$expected) {
                ++$failures;
                $key="$group $case 期待=$expected 実際=$actual";
                $errors[$key]=($errors[$key]??0)+1;
            }
        }
    }
}
$base=sample37('1st','complete')[0]['source_dict']['entries'];

// 欠測の派生行を経由した時点の補完を禁止。別途引用した元値2件は有効。
foreach (['win_odds','snapshot'] as $field) foreach ([
    ['写しの値あり',12,['copy','w7'],true],
    ['写しが欠測',null,['copy','w7'],false],
    ['欠測の先に別の写し',null,['outer','w7'],false],
    ['親を直接引用',null,['copy','w7','t7'],true],
    ['別の有効経路あり',null,['outer','w7','other'],true],
] as [$label,$value,$refs,$ok]) {
    $s=$base;
    $s['copy']=['v'=>$value,'f'=>$field,'source_kind'=>'DERIVED','p'=>['t7']]+$base['t7'];
    $s['outer']=['v'=>12,'p'=>['copy']]+$s['copy'];
    $s['other']=['v'=>12]+$s['copy'];
    foreach (['family_review'=>'market','score_evidence'=>'H2'] as $group=>$item) {
        trial45('市場比較',"$field $label $item",$s,static function(array &$h) use($group,$item,$refs){
            $h[$group][$item]['source_refs']=$refs;
        },$ok?'OK':'BANDS621_MARKET_COMPARISON');
    }
}

// W・Pがどちらも未達とするには両方の資料が必要。片方が未登録でも独立した別の引用は残す。
foreach (['W','P'] as $name) foreach (['正常','計算元なし','別の有効な比あり'] as $label) {
    $s=$base;
    $s['bare']=['p'=>[]]+$s[$name.'7'];
    foreach (['family_review'=>'gap','score_evidence'=>'H3'] as $group=>$item) {
        trial45('断層なし',"$name $label $item",$s,static function(array &$h) use($group,$item,$label,$name){
            if ($label!=='正常') $h[$group][$item]['source_refs'][$name==='W'?0:1]='bare';
            if ($label==='別の有効な比あり') $h[$group][$item]['source_refs'][]=$name.'7';
        },$label==='計算元なし'?'BANDS621_SCORE_MATERIAL_H3':'OK');
    }
}

// ⑦複勝下限2倍・⑧4倍。比較対象の両馬の実測と、上側本人の引用を区別。
foreach ([
    ['正常',6,6,true,'OK'],
    ['親2件の時点あり',null,6,true,'OK'],
    ['時点不明の本人',6,null,true,'BANDS621_GAP_SUPPORT'],
    ['本人は9分前',6,9,true,'BANDS621_GAP_SUPPORT'],
    ['親なしの表示比',6,6,false,'BANDS621_GAP_SUPPORT'],
    ['比の時点・親なし',null,6,false,'BANDS621_GAP_SUPPORT'],
    ['採点だけ親なし',6,6,true,'BANDS621_SCORE_MATERIAL_H3'],
    ['別途本人の6分前あり',6,null,true,'OK'],
] as [$label,$slot,$own,$parents,$expected]) {
    $s=$base;
    $s['p8']['v']=4; $s['u8']['v']=5; $s['P7']['v']=2; $s['P8']['v']=0.5;
    $s['own']=['s'=>$own]+$s['p7'];
    $s['pair']=['s'=>$slot,'p'=>$parents?['p7','p8']:[]]+$s['P7'];
    $s['no_parents']=['p'=>[]]+$s['P7'];
    trial45('断層あり',$label,$s,static function(array &$h) use($label,$s) {
        $refs=['pair','own'];
        if ($label==='別途本人の6分前あり') $refs[]='p7';
        $h['scores']['H3']=3;
        $h['observed_sum']=$h['total_score']=23;
        $h['tier']='A';
        $h['evidence'][]=['evidence_id'=>'gap','family'=>'gap','dependency_group'=>'P7',
            'source_refs'=>$refs,'observation'=>'6分前の複勝比2倍','interpretation'=>'上側を支持',
            'facts'=>array_map(static fn($ref)=>['source_ref'=>$ref,'value'=>$s[$ref]['v']],$refs)];
        $h['family_review']['gap']=['status'=>'SUPPORTED','reason'=>'6分前の複勝比2倍',
            'source_refs'=>$refs,'evidence_ids'=>['gap']];
        $h['score_evidence']['H3']['source_refs']=[$label==='採点だけ親なし'?'no_parents':'P7'];
    },$expected);
}
// 回数は、実測価格・人気・過去着順の単位と区別する。
foreach (['着順'=>'着','単勝'=>'倍','人気'=>'人気','最下位'=>'順位'] as $label=>$proper) {
    foreach ([$proper,'回','　回　','件'] as $unit) {
        $s=$base;
        $bad=match ($label) {
            '着順'=>'SCORE_MATERIAL_H1','最下位'=>'GAP_RANK_REF',default=>'MARKET_COMPARISON'
        };
        if ($label==='着順') $s['f7']['unit']=$unit;
        if ($label==='単勝') $s['t7']['unit']=$unit;
        if ($label==='人気') $s['rank9']=['f'=>'win_rank','v'=>7,'unit'=>$unit]+$s['t7'];
        if ($label==='最下位') $s['r18']['unit']=$unit;
        trial45('件数単位',"$label $unit",$s,static function(array &$h) use($label){
            if ($label==='人気') $h['score_evidence']['H2']['source_refs']=['rank9','r7'];
        },$unit===$proper?'OK':'BANDS621_'.$bad);
    }
}
foreach ($errors as $key=>$count) echo "$key $count 件\n";
echo '市場と断層 ',json_encode($counts,JSON_UNESCAPED_UNICODE)," 判定 $checks 不一致 $failures\n";
exit((int)($checks!==448 || $failures!==0));
