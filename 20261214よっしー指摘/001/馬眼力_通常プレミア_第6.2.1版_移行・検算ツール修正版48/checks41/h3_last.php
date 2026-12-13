<?php
declare(strict_types=1);
// 使い方  php h3_last.php 修正版40展開先
// レース最下位の⑱の固定人気に、引用できる資料だけが残るかを調べる。
use App\Support\Baganriki\Bands621 as B;
if (PHP_SAPI!=='cli' || $argc!==2) exit(2);
require_once $argv[1].'/checks38/regression.php';
$ok=$bad=0;
foreach (['実測人気あり','人気なし','補正OPIのみに依存','3分前のみに依存','実測人気に加え補正OPI依存あり'] as $v) {
    $src=sample37('1st','complete')[0]['source_dict']['entries'];
    $rank=$src['r18'];
    if ($v==='人気なし') unset($src['r18']);
    if (in_array($v,['補正OPIのみに依存','3分前のみに依存','実測人気に加え補正OPI依存あり'],true)) {
        $src['bad18']=($v==='3分前のみに依存'?['s'=>3]:['f'=>'adjusted_opi'])+$src['w18'];
        $src[$v==='実測人気に加え補正OPI依存あり'?'invalid18':'r18']=['source_kind'=>'DERIVED','p'=>['bad18']]+$rank;
    }
    foreach ([false,true] as $missing) {
        if (!$missing && $v==='人気なし') continue;
        $answers=[];
        $pair=[];
        foreach (['1st','2nd'] as $role) {
            [$f,$a,$r]=sample37($role,'complete');
            if ($role==='1st') $f['source_dict']['entries']=$src;
            else {
                $f['source_table']['rows']=[];
                foreach ($src as $key=>$s) {
                    $line=[$key];
                    foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a'] as $field) $line[]=$s[$field]??null;
                    $f['source_table']['rows'][]=$line;
                }
            }
            $pair[]=$f;
            if ($missing) {
                $h=&$a['horses'][17];
                $h['family_review']['gap']=['status'=>'DATA_MISSING','source_refs'=>[],'evidence_ids'=>[],'reason'=>'利用できる固定人気の参照なし'];
                $h['score_evidence']['H3']=['source_refs'=>[],'reason'=>'利用できる固定人気の参照なし'];
                $h['scores']['H3']=null;
                $h['score_status']='partial';
                $h['observed_cap']-=12;
                $h['total_score']=null;
                $a['validation_issues'][]=['horse_no'=>18,'code'=>'GAP_RANK','severity'=>'WARNING','field'=>'H3','reason'=>'有効な6分前の人気出典がない'];
                $r['horses'][17]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
                unset($h);
            }
            foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $m=>$result) {
                try { B::$m($f,$result,true); $got='受理'; }
                catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
                $expected=in_array($v,['実測人気あり','実測人気に加え補正OPI依存あり'],true)!==$missing;
                if ($expected===($got==='受理')) ++$ok; else ++$bad;
                $answers[]=$got;
            }
        }
        B::checkFrozenPair($pair[0],$pair[1],true);
        echo $v,' H3=',($missing?'null':'0'),' 期待=',($expected?'受理':'拒否'),' 実際=',json_encode(array_count_values($answers),JSON_UNESCAPED_UNICODE),PHP_EOL;
    }
}
echo "1st・2nd / 通常・復旧で一致=$ok 不一致=$bad\n";
exit($bad?1:0);
