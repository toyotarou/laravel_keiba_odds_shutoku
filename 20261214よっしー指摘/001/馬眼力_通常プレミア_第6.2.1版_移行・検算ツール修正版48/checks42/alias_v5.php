<?php
// php alias_v5.php 展開先
// H4と類似成績の確認には別の正常な出典を使い、V5の引用だけを検査する。
declare(strict_types=1);
use App\Support\Baganriki\Bands621 as V;
if (PHP_SAPI!=='cli'||$argc!==2) exit(2);
require $argv[1].'/checks40/h4_matrix.php';
$n=$diff=0;
foreach (['単独','同一母数の別名を追加','同一母数の写しを追加'] as $test) foreach ([0,4] as $k) {
    $base=null;
    foreach (['類似成績','複勝両端'] as $v5) {
        $src=packet('1st',7,'両率あり・採点済')[0]['source_dict']['entries'];
        $src['count3']['v']=$k;
        $src['a7']['v']=$k/10;
        if ($test!=='単独') {
            $src['den7']=['f'=>'denominator']+$src['n7'];
            if ($test==='同一母数の写しを追加') {
                $src['den7']['source_kind']='DERIVED';
                $src['den7']['p']=['n7'];
            }
            $src['a7']['p'][]='den7';
            $src['b7']['p'][]='den7';
        }
        $src['nOther']=['d'=>'other7']+$src['n7'];
        $src['rOther']=['f'=>'top3_rate','unit'=>'rate','v'=>0]+$src['nOther'];
        $packets=[];
        foreach (['1st','2nd'] as $role) {
            [$f,$a,$r]=packet($role,7,'両率あり・採点済');
            if ($role==='1st') $f['source_dict']['entries']=$src;
            else {
                $f['source_table']['rows']=[];
                foreach ($src as $ref=>$s) {
                    $row=[$ref];
                    foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a','d'] as $key)
                        $row[]=$s[$key]??null;
                    $f['source_table']['rows'][]=$row;
                }
            }
            $h=&$a['horses'][6];
            $h['family_review']['similar_value']['source_refs']=$h['score_evidence']['H4']['source_refs']=['rOther','nOther'];
            $h['family_review']['similar_value']['reason']=$h['score_evidence']['H4']['reason']='別集計の3着内率0％、母数10件';
            if ($v5==='類似成績') $h['score_evidence']['V5']['source_refs']=['a7','b7','n7'];
            $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
            unset($h);
            $packets[]=[$f,$a,$r];
        }
        [$first,$second]=$packets;
        V::checkFrozenPair($first[0],$second[0],true);
        $base??=[$first[0],$second[0]];
        if ($base!==[$first[0],$second[0]]) throw new RuntimeException('凍結入力不一致');
        $want=$v5==='複勝両端'||$k===0?'受理':'BANDS621_SCORE_MATERIAL_V5';
        $answers=[];
        foreach ($packets as [$f,$a,$r]) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
            try { V::$method($f,$answer,true); $got='受理'; }
            catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
            $answers[]=$got;
            ++$n;
            if ($got!==$want) ++$diff;
        }
        echo "$test 3着内/5着内/母数=$k/2/10 V5の引用=$v5 期待=$want 実際=",json_encode(array_count_values($answers),JSON_UNESCAPED_UNICODE),PHP_EOL;
    }
}
echo "判定数 $n 不一致 $diff\n";
exit((int)($diff>0));
