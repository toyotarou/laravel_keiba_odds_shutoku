<?php
declare(strict_types=1);
// php checks48/price48.php 展開先
// ⑦の単勝12倍、複勝2〜3倍。価格行に転記された実測とその引用を照合する。
use App\Support\Baganriki\Bands621 as Price48;
if (PHP_SAPI!=='cli'||$argc!==2) exit(2);
require_once $argv[1].'/checks38/regression.php';
$n=$diff=0;
$base=sample37('1st','complete')[0]['source_dict']['entries'];
foreach (['H2'=>['w7','t7'],'H5'=>['p7','w7'],'V2'=>['w7','f7'],'V5'=>['u7','p7'],
          'market'=>['w7','t7'],'win_place'=>['w7','p7']] as $key=>[$own,$other]) {
    foreach (['一致','数値型違い','時点省略','単位違い','価格違い','途中の転記違い',
              '親の重複','重複親の誤転記','途中の時点省略','途中の省略と逆転','時点違い','指標違い','元値を別に引用','異なる指標を経由'] as $case) {
        $s=$base;
        $s['copy']=['source_kind'=>'DERIVED','p'=>[$own]]+$s[$own];
        $s['inner']=$s['copy'];
        $prices=['w7'=>'place_min','p7'=>'place_max','u7'=>'place_min'];
        if ($case==='親の重複'||$case==='重複親の誤転記') {
            $s['copy']['p']=[$own,$own];
            if ($case==='重複親の誤転記') $s['copy']['v']=66;
        }
        if ($case==='途中の時点省略'||$case==='途中の省略と逆転') {
            $s['copy']['p']=['inner'];
            $s['inner']['s']=null;
            if ($case==='途中の省略と逆転') $s['copy']['s']=9;
        }
        if ($case==='数値型違い') $s['copy']['v']=(float)$s[$own]['v'];
        if ($case==='時点省略') $s['copy']['s']=null;
        if ($case==='単位違い') $s['copy']['unit']='秒';
        if ($case==='価格違い'||$case==='元値を別に引用') $s['copy']['v']=66;
        if ($case==='時点違い') $s['copy']['s']=9;
        if ($case==='指標違い') $s['copy']['f']=$prices[$own];
        if ($case==='途中の転記違い'||$case==='異なる指標を経由') {
            $s['copy']['p']=['inner'];
            if ($case==='途中の転記違い') $s['inner']['v']=66;
            else $s['inner']['f']='　'.strtoupper($prices[$own]).' ';
        }
        $refs=[$other,'copy'];
        if ($case==='元値を別に引用') $refs[]=$own;
        $want=match ($key) {
            'market','H2'=>'BANDS621_MARKET_COMPARISON',
            'win_place'=>'BANDS621_SCORE_MATERIAL_H5',
            default=>'BANDS621_SCORE_MATERIAL_'.$key
        };
        if (in_array($case,['一致','時点省略','数値型違い','元値を別に引用','親の重複','途中の時点省略'],true)) $want='OK';
        $rows=[];
        foreach ($s as $ref=>$source) {
            $row=['source_ref'=>$ref];
            foreach (['field'=>'f','value'=>'v','slot_offset'=>'s','scope'=>'scope','horse_nos'=>'h',
                      'dependency_role'=>'dependency_role','source_kind'=>'source_kind','parents'=>'p',
                      'unit'=>'unit','observed_at'=>'o','available_at'=>'a'] as $k=>$short) $row[$k]=$source[$short];
            $rows[]=$row;
        }
        foreach (['1st','2nd'] as $role) {
            [$f,$a,$r]=sample37($role,'complete');
            if ($role==='1st') $f['source_dict']['entries']=$s;
            else $f['source_table']['rows']=array_map('array_values',array_reverse($rows));
            $plain=$f;
            unset($plain['source_dict'],$plain['source_table']);
            $plain['source_registry']=$rows;
            $group=($key==='market'||$key==='win_place')?'family_review':'score_evidence';
            $a['horses'][6][$group][$key]['source_refs']=$refs;
            $r['horses'][6]=array_diff_key($a['horses'][6],['public_candidate'=>1,'nonselect_reason'=>1]);
            foreach ([$f,$plain] as $input) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $call=>$answer) {
                $before=serialize([$input,$answer]);
                try { Price48::$call($input,$answer,true); $actual='OK'; }
                catch (InvalidArgumentException $ex) { $actual=$ex->getMessage(); }
                if ($before!==serialize([$input,$answer])) throw new RuntimeException('原本が変化');
                ++$n;
                if ($actual!==$want) {
                    ++$diff;
                    if (getenv('MARKET48_DETAIL')==='1') fwrite(STDERR,"$case $key $call 期待=$want 実際=$actual\n");
                }
            }
        }
    }
}
echo "価格の転記 判定 $n 不一致 $diff\n";
exit((int)($diff!==0 || $n!==672));
