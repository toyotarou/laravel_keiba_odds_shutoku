<?php
declare(strict_types=1);
// 使い方  php h2_size.php 修正版40展開先
// 17頭立てで凍結時点の複勝人気と9分前の同人気だけを⑦のH2資料とする。
use App\Support\Baganriki\Bands621 as B;
if (PHP_SAPI!=='cli' || $argc!==2) exit(2);
require_once $argv[1].'/checks38/regression.php';
$ok=$bad=0;
foreach (['直接','写し'] as $copy) foreach ([17,18,19] as $position) {
    $src=sample37('1st','complete')[0]['source_dict']['entries'];
    foreach ($src as $id=>$s) if (in_array(18,$s['h'],true)) unset($src[$id]);
    $src['old7']=['f'=>'place_rank','unit'=>'rank','v'=>17]+$src['t7'];
    unset($src['t7']);
    $src['now7']=['f'=>'place_rank','unit'=>'rank','v'=>$position]+$src['w7'];
    if ($copy==='写し') $src['copy7']=['source_kind'=>'DERIVED','p'=>['now7']]+$src['now7'];
    $refs=['old7',$copy==='直接'?'now7':'copy7'];
    foreach ([false,true] as $missing) {
        $answers=[];
        $pair=[];
        foreach (['1st','2nd'] as $role) {
            [$f,$a,$r]=sample37($role,$missing?'H2_GENUINE':'complete');
            $f['N']=17;
            $f['race_id']=$a['race_id']=$r['race_id']=$f['yellow_expected_v2']['race_id']='SYNTHETIC-17';
            array_pop($f['runners']);
            array_pop($f['yellow_expected_v2']['rows']);
            array_pop($a['horses']);
            array_pop($r['horses']);
            if ($role==='1st') {
                $f['source_dict']['race_id']=$f['race_id'];
                $f['source_dict']['entries']=$src;
            } else {
                $f['source_table']['race_id']=$f['race_id'];
                $f['source_table']['rows']=[];
                foreach ($src as $key=>$s) {
                    $line=[$key];
                    foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a'] as $field) $line[]=$s[$field]??null;
                    $f['source_table']['rows'][]=$line;
                }
            }
            $pair[]=$f;
            $a['horses'][16]['family_review']['gap']['source_refs']=$a['horses'][16]['score_evidence']['H3']['source_refs']=['r17'];
            $r['horses'][16]=array_diff_key($a['horses'][16],['public_candidate'=>1,'nonselect_reason'=>1]);
            $h=&$a['horses'][6];
            $h['family_review']['market']['source_refs']=$h['score_evidence']['H2']['source_refs']=$missing?[]:$refs;
            $h['family_review']['market']['reason']=$h['score_evidence']['H2']['reason']=$missing?'有効な2時点がない':"複勝人気は9分前17位から6分前{$position}位";
            $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
            unset($h);
            foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $m=>$result) {
                try { B::$m($f,$result,true); $got='受理'; }
                catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
                $expected=($position<=17)!==$missing;
                if ($expected===($got==='受理')) ++$ok; else ++$bad;
                $answers[]=$got;
            }
        }
        B::checkFrozenPair($pair[0],$pair[1],true);
        echo "$copy N=17 6分前{$position}位 H2=",($missing?'null':'0'),' 期待=',($expected?'受理':'拒否'),' 実際=',json_encode(array_count_values($answers),JSON_UNESCAPED_UNICODE),PHP_EOL;
    }
}
echo "1st・2nd / 通常・復旧で一致=$ok 不一致=$bad\n";
exit($bad?1:0);
