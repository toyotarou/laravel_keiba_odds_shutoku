<?php
// 実行例　php alias.php 修正版41の展開先
declare(strict_types=1);
use App\Support\Baganriki\Bands621 as T;
if (PHP_SAPI!=='cli'||$argc!==2) exit(2);
require $argv[1].'/checks40/h4_matrix.php';
$n=$diff=0;
foreach (['単独','同一母数の別名を追加','同一母数の写しを追加'] as $test) foreach ([0,4] as $k) {
    $base=null;
    foreach (['両率あり・採点済','両率あり・引用','両率あり・未引用'] as $case) {
        $src=packet('1st',7,$case)[0]['source_dict']['entries'];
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
        $packets=[];
        foreach (['1st','2nd'] as $role) {
            [$f,$a,$r]=packet($role,7,$case);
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
            $reason=$case==='両率あり・採点済'?"10件中3着内{$k}件・5着内2件":($k>2?'件数が逆転している':'母数を確認できず');
            $a['horses'][6]['family_review']['similar_value']['reason']=$a['horses'][6]['score_evidence']['H4']['reason']=$reason;
            $r['horses'][6]=array_diff_key($a['horses'][6],['public_candidate'=>1,'nonselect_reason'=>1]);
            $packets[]=[$f,$a,$r];
        }
        [$first,$second]=$packets;
        T::checkFrozenPair($first[0],$second[0],true);
        $base??=[$first[0],$second[0]];
        if ($base!==[$first[0],$second[0]]) throw new RuntimeException('凍結入力不一致');
        $want=($case==='両率あり・採点済')===($k===0);
        $answers=[];
        foreach ($packets as [$f,$a,$r]) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
            try { T::$method($f,$answer,true); $got='受理'; }
            catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
            $answers[]=$got;
            ++$n;
            if (($got==='受理')!==$want) ++$diff;
        }
        $result=['selection_enabled'=>true,'allocation_mode'=>'MIXED','buy_recommended'=>false,
              'public_candidates'=>$first[1]['public_candidates'],'band_order'=>$first[1]['selection_ranks'],
              'fill'=>[],'shortfalls'=>[],'actual_quota'=>$first[0]['quota']];
        if ($first[1]['selection_ranks']!==$second[1]['selection_ranks']) throw new RuntimeException('順位不一致');
        $merge='未実施';
        if ($answers===array_fill(0,4,'受理')) {
            T::checkMerge($first[0]['runners'],range(1,18),$result,'MIXED');
            $merge=implode(',',$result['public_candidates']);
        }
        if (getenv('ALIAS_JSON')==='1')
            echo json_encode([$test,$k,$case,$first,$second,$answers,$result,$merge],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),"\n";
        else
            echo "$test 3着内/5着内/母数=$k/2/10 $case 期待=",($want?'受理':'拒否'),' 実際=',json_encode(array_count_values($answers),JSON_UNESCAPED_UNICODE)," 統合例=$merge\n";
    }
}
if (getenv('ALIAS_JSON')!=='1') echo "判定数 $n 不一致 $diff\n";
exit((int)($diff>0));
