<?php
declare(strict_types=1);
// php checks41/h4_all_keys.php 修正版41の展開先
// 省略・明示で同じ出典を表す表と辞書を照合。5出典のキーの省略・指定を全32通り検査する。
use App\Support\Baganriki\Bands621 as CheckForms41;
if (PHP_SAPI!=='cli' || $argc!==2) exit(2);
require_once $argv[1].'/checks40/h4_matrix.php';

$refs=['a7','b7','count3','count5','n7'];
$all=$bad=0;
foreach (['展開'=>['sample7','個別','個別の実測率',...$refs],'混在'=>range(0,31)] as $type=>$keys) {
    $n=$ng=0;
    foreach ($keys as $name) foreach ([0,4] as $n3) {
        if ($name==='個別の実測率' && $n3===4) continue; // 分子のない率から逆転を推測しない
        foreach (['両率あり・未引用','両率あり・採点済'] as $case) {
            $packets=[];
            foreach (['1st','2nd'] as $role) {
                [$f,$a,$r]=packet($role,7,$case);
                $s=packet('1st',7,$case)[0]['source_dict']['entries'];
                $s['count3']['v']=$n3;
                $s['a7']['v']=$n3/10;
                if ($name==='個別の実測率') {
                    foreach (['a7','b7'] as $id) {
                        $s[$id]['source_kind']='RAW';
                        $s[$id]['p']=[];
                    }
                }
                foreach ($refs as $k) {
                    if ($type==='混在') {
                        // 下位ビットから3着内率、5着内率、3着内件数、5着内件数、母数の省略を表す。母数と当該分子は直接の親。
                        if ($name & (1 << array_search($k,$refs,true))) unset($s[$k]['d']);
                        else $s[$k]['d']='sample7';
                    } else {
                        // 省略した出典名と、その出典名を文字列で明示した表は同じ意味。
                        $d=str_starts_with($name,'個別')?$k:$name;
                        if ($k===$d && $role==='1st') unset($s[$k]['d']);
                        else $s[$k]['d']=$d;
                    }
                }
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
                $packets[]=$f;
                foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$reply) {
                    $valid=($n3===0)===($case==='両率あり・採点済');
                    $want=$valid?['OK']:($n3===0?['BANDS621_FALSE_MISSING_H4']:
                        ['BANDS621_SCORE_MATERIAL_H4','BANDS621_SCORE_MATERIAL_SIMILAR']);
                    try { CheckForms41::$method($f,$reply,true); $actual='OK'; }
                    catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
                    ++$n;
                    if (!in_array($actual,$want,true)) {
                        ++$ng;
                        echo "$type $name 3着内 $n3 件 $case $role $method 期待=",implode('/',$want)," 実際=$actual\n";
                    }
                }
            }
            CheckForms41::checkFrozenPair($packets[0],$packets[1],true);
        }
    }
    echo "$type $n 判定 不一致 $ng\n";
    $all+=$n;
    $bad+=$ng;
}
echo "H4の出典名と共通キー 合計 $all 不一致 $bad\n";
exit($bad || $all!==632 ? 1 : 0);
