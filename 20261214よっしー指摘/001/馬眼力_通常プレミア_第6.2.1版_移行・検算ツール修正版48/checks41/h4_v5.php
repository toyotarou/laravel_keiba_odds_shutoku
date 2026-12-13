<?php
declare(strict_types=1);
// php h4_v5.php 展開先
// H4・similar_value は別の有効な10件の資料。V5だけを今回検査する類似成績に置き換える。
// 他に有効な資料があっても、V5の引用自体は有効であることが必要。
use App\Support\Baganriki\Bands621 as B;
if (PHP_SAPI!=='cli' || $argc!==2) exit(2);
require_once $argv[1].'/checks40/h4_matrix.php';
$n=$bad=0;
$cols=['field'=>'f','value'=>'v','slot_offset'=>'s','scope'=>'scope','horse_nos'=>'h',
       'dependency_role'=>'dependency_role','source_kind'=>'source_kind','parents'=>'p',
       'unit'=>'unit','observed_at'=>'o','available_at'=>'a','dependency_key'=>'d'];
echo "出典の形式\t共通キー\t3着内/5着内/母数\tV5の資料\t期待\t1st通常\t1st復旧\t2nd通常\t2nd復旧\t不一致数\n";
foreach (['圧縮','展開'] as $form) foreach (['sample7','n7'] as $dependency) {
    foreach ([0,4] as $three) foreach (['類似成績','複勝両端'] as $v5) {
        $src=packet('1st',7,'両率あり・採点済')[0]['source_dict']['entries'];
        foreach (['a7','b7','n7','count3','count5'] as $ref) $src[$ref]['d']=$dependency;
        $src['count3']['v']=$three;
        $src['a7']['v']=$three/10;
        $src['m7']=['d'=>'other7']+$src['n7'];
        $src['other7rate']=['f'=>'top3_rate','unit'=>'rate','v'=>0]+$src['m7'];
        $registry=[];
        foreach ($src as $id=>$s) {
            $item=['source_ref'=>$id];
            foreach ($cols as $name=>$key) $item[$name]=$s[$key]??null;
            $registry[$id]=$item;
        }
        $packets=[];
        foreach (['1st','2nd'] as $role) {
            [$f,$a,$r]=packet($role,7,'両率あり・採点済');
            if ($form==='展開') {
                unset($f['source_table'],$f['source_dict']);
                $f['source_registry']=$registry;
            } elseif ($role==='1st') $f['source_dict']['entries']=$src;
            else $f['source_table']['rows']=array_values(array_map('array_values',$registry));
            $h=&$a['horses'][6];
            $h['family_review']['similar_value']['source_refs']=$h['score_evidence']['H4']['source_refs']=['other7rate','m7'];
            $h['family_review']['similar_value']['reason']=$h['score_evidence']['H4']['reason']='別の標本10件で3着内率0％';
            if ($v5==='類似成績') $h['score_evidence']['V5']['source_refs']=['a7','b7','n7'];
            $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
            unset($h);
            $packets[]=[$f,$a,$r];
        }
        B::checkFrozenPair($packets[0][0],$packets[1][0],true);
        $want=$three<=2||$v5==='複勝両端'?'受理':'BANDS621_SCORE_MATERIAL_V5';
        $got=[];
        $errors=0;
        foreach ($packets as [$f,$a,$r]) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$reply) {
            try {B::$method($f,$reply,true); $actual='受理';}
            catch (InvalidArgumentException $e) {$actual=$e->getMessage();}
            $errors+=(int)($actual!==$want);
            ++$n;
            $got[]=$actual;
        }
        echo implode("\t",[$form,$dependency,"$three/2/10",$v5,$want,...$got,$errors]),"\n";
        $bad+=$errors;
    }
}
echo "判定数 $n  不一致 $bad  一致 ",$n-$bad,"\n";
exit((int)($bad>0));
