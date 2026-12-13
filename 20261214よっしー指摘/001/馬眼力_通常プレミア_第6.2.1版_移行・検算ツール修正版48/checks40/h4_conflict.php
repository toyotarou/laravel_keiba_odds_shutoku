<?php
declare(strict_types=1);
// php checks40/h4_conflict.php 展開先
// 同じ母数を直接の親に持つ3着内・5着内の実測件数を照合する。率から逆算しない。
use App\Support\Baganriki\Bands621 as VerifyCounts40;
if (PHP_SAPI!=='cli' || $argc!==2) exit(2);
require_once __DIR__.'/h4_matrix.php';

function countPacket40(string $role,string $case,string $label,int $three,int $five):array {
    [$f,$a,$r]=packet($role,7,$case);
    $s=packet('1st',7,$case)[0]['source_dict']['entries'];
    $s['count3']['v']=$three;
    $s['count5']['v']=$five;
    $s['a7']['v']=$three/10;
    $s['b7']['v']=$five/10;
    $refs=['a7','b7','n7'];
    if ($label==='母数別' || $label==='集計別') {
        // 別母数では、件数の大小に順序制約はない。母数が同じ数でも別標本なら別に扱う。
        $s['nOther']=['v'=>$label==='母数別'?8:10,'d'=>$label==='集計別'?'other7':'sample7']+$s['n7'];
        $s['b7']['d']=$s['count5']['d']=$s['nOther']['d'];
        $s['b7']['p']=['count5','nOther'];
        $s['b7']['v']=$five/$s['nOther']['v'];
        $refs[]='nOther';
    } elseif ($label==='逆転と有効な別集計') {
        // 元の2組は矛盾、別の3着内率1/5は有効。そちらで採点できる。
        $s['nOther']=['v'=>5,'d'=>'other7']+$s['n7'];
        $s['cOther']=['v'=>1,'d'=>'other7']+$s['count3'];
        $s['rOther']=['v'=>0.2,'d'=>'other7','p'=>['cOther','nOther']]+$s['a7'];
        $refs=['rOther','nOther'];
    }
    if ($case==='両率あり・未引用') $refs=[];
    $reason=match ($case) {
        '両率あり・採点済'=>'集計資料を照合',
        default=>$label==='同一母数の逆転'?'分母10で3着内4件が5着内2件を超えるため保留':'集計不明',
    };
    $h=&$a['horses'][6];
    $h['family_review']['similar_value']['source_refs']=$h['score_evidence']['H4']['source_refs']=$refs;
    $h['family_review']['similar_value']['reason']=$h['score_evidence']['H4']['reason']=$reason;
    $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
    unset($h);
    if ($role==='1st') $f['source_dict']['entries']=$s;
    else {
        $f['source_table']['rows']=[];
        foreach ($s as $key=>$source) {
            $row=[$key];
            foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a','d'] as $field)
                $row[]=$source[$field]??null;
            $f['source_table']['rows'][]=$row;
        }
    }
    return [$f,$a,$r];
}

$countCases40=['両方0'=>[0,0],'3着内0件'=>[0,2],'正常な大小'=>[1,2],'同数'=>[2,2],
    '同一母数の逆転'=>[4,2],'母数別'=>[4,2],'集計別'=>[4,2],'逆転と有効な別集計'=>[4,2]];
$n40=$bad40=0;
foreach (['両率あり・未引用','両率あり・引用','両率あり・採点済'] as $case40) {
    foreach ($countCases40 as $label40=>[$three40,$five40]) {
        $one40=countPacket40('1st',$case40,$label40,$three40,$five40);
        $two40=countPacket40('2nd',$case40,$label40,$three40,$five40);
        VerifyCounts40::checkFrozenPair($one40[0],$two40[0],true);
        $missing40=$case40!=='両率あり・採点済';
        $conflict40=$label40==='同一母数の逆転';
        foreach ([$one40,$two40] as [$in40,$a40,$r40]) foreach (['checkReply'=>$a40,'checkRecovery'=>$r40] as $method40=>$reply40) {
            $before40=serialize([$in40,$reply40]);
            try { VerifyCounts40::$method40($in40,$reply40,true); $actual40='受理'; }
            catch (InvalidArgumentException $e) { $actual40=$e->getMessage(); }
            if (serialize([$in40,$reply40])!==$before40) throw new RuntimeException('入力または回答が変化しました');
            ++$n40;
            $expected40=$missing40===$conflict40?['受理']:($missing40?['BANDS621_FALSE_MISSING_H4']:
                ['BANDS621_SCORE_MATERIAL_SIMILAR','BANDS621_SCORE_MATERIAL_H4']);
            if (!in_array($actual40,$expected40,true)) {
                ++$bad40;
                echo "$case40 $label40 ",$in40['ai_role']," $method40 期待=",implode(' または ',$expected40)," 実際=$actual40\n";
            }
        }
    }
}
echo "3着内と5着内の実測件数 計 $n40 不一致 $bad40\n";
exit($bad40 || $n40!==96 ? 1 : 0);
