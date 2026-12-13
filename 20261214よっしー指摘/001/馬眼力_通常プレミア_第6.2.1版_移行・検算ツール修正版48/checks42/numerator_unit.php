<?php
declare(strict_types=1);
// 使い方  php numerator_unit.php 修正版41展開先
// 同梱テストの18頭の合成データを利用。⑦の唯一の3着内率 2/10 の分子だけ単位を変更する。
use App\Support\Baganriki\Bands621 as B;
if (PHP_SAPI!=='cli' || $argc!==2) exit(2);
require_once $argv[1].'/checks40/h4_matrix.php';
$ok=$bad=0;
foreach (['count','件','頭','走','kg','秒','順位','percent'] as $variation) {
    $src=packet('1st',7,'両率あり・採点済')[0]['source_dict']['entries'];
    unset($src['count5'],$src['b7']);
    $src['count3']['unit']=$variation;
    $src['count3']['v']=2;
    $src['a7']['v']=0.2;
    foreach ([false,true] as $missing) {
        $answers=[];
        $pair=[];
        foreach (['1st','2nd'] as $role) {
            [$f,$a,$r]=packet($role,7,$missing?'両率あり・未引用':'両率あり・採点済');
            if ($role==='1st') $f['source_dict']['entries']=$src;
            else {
                $f['source_table']['rows']=[];
                foreach ($src as $key=>$s) {
                    $line=[$key];
                    foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a','d'] as $field) $line[]=$s[$field]??null;
                    $f['source_table']['rows'][]=$line;
                }
            }
            $pair[]=$f;
            $h=&$a['horses'][6];
            $h['family_review']['similar_value']['source_refs']=$h['score_evidence']['H4']['source_refs']=$missing?[]:['a7','n7'];
            $h['family_review']['similar_value']['reason']=$h['score_evidence']['H4']['reason']=$missing?'分子の単位が件数ではないため保留':'10件中3着内2件';
            $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
            unset($h);
            foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $m=>$result) {
                try { B::$m($f,$result,true); $got='受理'; }
                catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
                $expected=in_array($variation,['count','件','頭','走'],true)!==$missing;
                if ($expected===($got==='受理')) ++$ok; else ++$bad;
                $answers[]=$got;
            }
        }
        B::checkFrozenPair($pair[0],$pair[1],true);
        echo $variation,' H4=',($missing?'null':'0'),' 期待=',($expected?'受理':'拒否'),' 実際=',json_encode(array_count_values($answers),JSON_UNESCAPED_UNICODE),PHP_EOL;
    }
}
echo "1st・2nd / 通常・復旧で一致=$ok 不一致=$bad\n";
exit($bad?1:0);
