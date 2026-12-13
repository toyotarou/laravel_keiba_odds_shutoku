<?php
declare(strict_types=1);
// 使い方  php h4_numerator.php 修正版40展開先
// 同梱テストの18頭の合成データを利用。⑦の唯一の3着内率 0/10 の分子を変更する。
use App\Support\Baganriki\Bands621 as B;
if (PHP_SAPI!=='cli' || $argc!==2) exit(2);
require_once $argv[1].'/checks40/h4_matrix.php';
$ok=$bad=0;
foreach (['正常','分子が別馬','分子が別集計','分子だけ時刻違い','母数が別集計','分子が母数超過'] as $variation) {
    $src=packet('1st',7,'両率あり・採点済')[0]['source_dict']['entries'];
    unset($src['count5'],$src['b7']);
    switch ($variation) {
        case '分子が別馬': $src['count3']['h']=[8]; break;
        case '分子が別集計': $src['count3']['d']='other7'; break;
        case '分子だけ時刻違い': $src['count3']['o']='2026-12-13T15:05:00+09:00'; break;
        case '母数が別集計': $src['n7']['d']='other7'; break;
        case '分子が母数超過': $src['count3']['v']=11; break;
    }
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
            $h['family_review']['similar_value']['reason']=$h['score_evidence']['H4']['reason']=$missing?'適用できる集計がない':'10件中3着内0件';
            $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
            unset($h);
            foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $m=>$result) {
                try { B::$m($f,$result,true); $got='受理'; }
                catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
                $expected=($variation==='正常')!==$missing;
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
