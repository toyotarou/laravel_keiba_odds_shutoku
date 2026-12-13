<?php
// php alias_edges.php 修正版42の展開先
// 同じ数値でも別集計は区別する。複数の母数を直接参照する場合の親順を入れ替える。
declare(strict_types=1);
use App\Support\Baganriki\Bands621 as V42;
if (PHP_SAPI!=='cli'||$argc!==2) exit(2);
require $argv[1].'/checks40/h4_matrix.php';
$cases=['3着のみ併記'=>true,'5着のみ併記'=>true,'片方だけキー省略の写し'=>true,'すべてキー省略の写し'=>true,
        '別の集計'=>false,'別の時刻'=>false,'別の対象'=>false,'別の単位'=>false,'別の件数'=>false,
        '独立した別集計'=>true,'分子の写し'=>true,'分子の競合'=>false,'分子に秒'=>false,'分子と母数のキー違い'=>false];
$n=$bad=0;
foreach ($cases as $name=>$usable) foreach ([true,false] as $reverse) foreach ([0,4] as $n3) {
    foreach (['両率あり・未引用','両率あり・採点済'] as $case) {
        $s=packet('1st',7,$case)[0]['source_dict']['entries'];
        $s['count3']['v']=$n3;
        $s['a7']['v']=$n3/10;
        $s['den']=['f'=>'denominator']+$s['n7'];
        foreach (['a7','b7'] as $id) $s[$id]['p'][]='den';
        switch ($name) {
            case '3着のみ併記': array_pop($s['b7']['p']); break;
            case '5着のみ併記': array_pop($s['a7']['p']); break;
            case '片方だけキー省略の写し': case 'すべてキー省略の写し': case '分子と母数のキー違い':
                $s['den']['source_kind']='DERIVED';
                $s['den']['p']=['n7'];
                unset($s['den']['d']);
                if ($name==='すべてキー省略の写し')
                    foreach (['a7','b7','n7','count3','count5'] as $id) unset($s[$id]['d']);
                if ($name==='分子と母数のキー違い') {
                    foreach (['a7','b7'] as $id) unset($s[$id]['d']);
                    foreach (['count3','count5'] as $id) $s[$id]['d']='other';
                }
                break;
            case '別の集計': $s['den']['d']='other'; break;
            case '別の時刻': $s['den']['o']='2026-12-13T15:02:00+09:00'; break;
            case '別の対象': $s['den']['h']=[8]; break;
            case '別の単位': $s['den']['unit']='秒'; break;
            case '別の件数': $s['den']['v']=20; break;
            case '独立した別集計':
                array_pop($s['a7']['p']);
                $s['b7']['p']=['count5','den'];
                $s['count5']['d']=$s['b7']['d']=$s['den']['d']='other'; break;
            case '分子の写し': case '分子の競合':
                $s['dup']=['f'=>'similar_top3_count']+$s['count3'];
                $s['a7']['p'][]='dup';
                if ($name==='分子の競合') ++$s['dup']['v'];
                if ($name==='分子の競合') {
                    $s['dup5']=['f'=>'similar_top5_count','v'=>3]+$s['count5'];
                    $s['b7']['p'][]='dup5';
                }
                break;
            case '分子に秒': $s['count3']['unit']=$s['count5']['unit']='秒'; break;
        }
        if ($reverse) foreach (['a7','b7'] as $id) $s[$id]['p']=array_reverse($s[$id]['p']);
        $known=$usable && ($n3===0 || $name==='独立した別集計');
        $want=($case==='両率あり・採点済')===$known;
        $pair=[];
        foreach (['1st','2nd'] as $role) {
            [$f,$a,$r]=packet($role,7,$case);
            if ($role==='1st') $f['source_dict']['entries']=$s;
            else {
                $f['source_table']['rows']=[];
                foreach ($s as $id=>$row) {
                    $line=[$id];
                    foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a','d'] as $key)
                        $line[]=$row[$key]??null;
                    $f['source_table']['rows'][]=$line;
                }
            }
            $pair[]=$f;
            foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$out) {
                try { V42::$method($f,$out,true); $got='受理'; }
                catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
                $expect=$want?['受理']:($known?['BANDS621_FALSE_MISSING_H4']:['BANDS621_SCORE_MATERIAL_SIMILAR','BANDS621_SCORE_MATERIAL_H4']);
                ++$n;
                if (!in_array($got,$expect,true)) {
                    ++$bad;
                    echo "$name 逆順=",(int)$reverse," 3着内=$n3 $case $role $method 期待=",implode('/',$expect)," 実際=$got\n";
                }
            }
        }
        V42::checkFrozenPair($pair[0],$pair[1],true);
    }
}
echo "母数の併記・分子と親順の対照 計 $n 不一致 $bad\n";
exit((int)($bad>0 || $n!==448));
