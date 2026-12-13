<?php
declare(strict_types=1);
// 未補正OPIを⑦の価格資料として使う場合の時点・対象・計算元と、別経路の正常例。
use App\Support\Baganriki\Bands621 as Opi44;
if (PHP_SAPI!=='cli' || $argc!==2) exit(2);
require_once $argv[1].'/checks38/regression.php';
$checked=$errors=0;
$found=[];
foreach (['raw_opi','unadjusted_opi','　Raw_OPI ','未補正OPI','OPI'] as $name) {
    foreach ([
        ['本人6分',6,7,1.1,[],['f7','idx'],true],
        ['本人3分と有効な価格',3,7,1.1,[],['f7','idx','w7'],false],
        ['本人9分',9,7,1.1,[],['f7','idx'],false],
        ['時点不明',null,7,1.1,[],['f7','idx'],false],
        ['能力なし',6,7,1.1,[],['idx'],false],
        ['数値文字列',6,7,'1.1',[],['f7','idx'],false],
        ['別馬のみ',6,8,1.1,[],['f7','idx'],false],
        ['本人の単勝から計算',6,7,1.1,['w7'],['f7','idx'],true],
        ['本人の複勝から計算',6,7,1.1,['p7'],['f7','idx'],true],
        ['別馬単勝から計算',6,7,1.1,['w8'],['f7','idx'],false],
        ['本人9分単勝から計算',6,7,1.1,['t7'],['f7','idx'],false],
        ['間接参照で本人6分',6,7,1.1,['copy'],['f7','idx'],true],
        ['間接参照で別馬',6,7,1.1,['other'],['f7','idx'],false],
        ['OPIなし実測あり',6,7,1.1,[],['f7','w7'],true],
    ] as [$label,$slot,$horse,$v,$parents,$refs,$expected]) {
        $rows=sample37('1st','complete')[0]['source_dict']['entries'];
        $rows['idx']=['f'=>$name,'h'=>[$horse],'v'=>$v,'s'=>$slot,'p'=>$parents,
                      'source_kind'=>$parents?'DERIVED':'RAW']+$rows['w7'];
        foreach (['copy'=>'w7','other'=>'w8'] as $key=>$parent) {
            $rows[$key]=['f'=>'level1','p'=>[$parent],'source_kind'=>'DERIVED']+$rows[$parent];
        }
        $table=[];
        foreach ($rows as $ref=>$row) {
            $line=[$ref];
            foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a'] as $k) $line[]=$row[$k];
            $table[]=$line;
        }
        foreach (['1st','2nd'] as $role) {
            [$f,$a,$r]=sample37($role,'complete');
            if ($role==='1st') $f['source_dict']['entries']=$rows;
            else $f['source_table']['rows']=$table;
            $a['horses'][6]['score_evidence']['V2']['source_refs']=$r['horses'][6]['score_evidence']['V2']['source_refs']=$refs;
            foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$reply) {
                $before=serialize([$f,$reply]);
                try { Opi44::$method($f,$reply,true); $actual='OK'; }
                catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
                if (serialize([$f,$reply])!==$before) throw new RuntimeException('検査で原本が変化');
                ++$checked;
                $want=$expected?'OK':($slot===3?'BANDS621_SOURCE_LATE_MARKET':'BANDS621_SCORE_MATERIAL_V2');
                if ($actual!==$want) {
                    $found["$name $label 期待=$want 実際=$actual"][]="$role/$method";
                    ++$errors;
                }
            }
        }
    }
}
foreach ($found as $k=>$v) echo "$k ".count($v)."件\n";
echo "未補正OPIの時点と計算元 判定 $checked 不一致 $errors\n";
exit((int)($checked!==280 || $errors!==0));
