<?php
declare(strict_types=1);
// php checks43/sources43.php 展開先
// 同じ入力で、実際に使用した出典だけを照合する。取消前の他馬を使うPAIRはそのまま残す。
use App\Support\Baganriki\Bands621 as Guard;
if (PHP_SAPI!=='cli' || $argc!==2) exit(2);
require_once $argv[1].'/checks38/regression.php';
$checks = $errors = 0;
$bad = $stats = [];
function citation43(string $name, array $rows, callable $change, string $expected): void {
    global $checks,$errors,$bad,$stats;
    $table = [];
    foreach ($rows as $ref=>$item) {
        $line = [$ref];
        foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a'] as $k)
            $line[] = $item[$k] ?? null;
        $table[] = $line;
    }
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r] = sample37($role,'complete');
        if ($role==='1st') $f['source_dict']['entries']=$rows;
        else $f['source_table']['rows']=$table;
        $change($a['horses'][6]);
        $r['horses'][6]=array_diff_key($a['horses'][6],['public_candidate'=>1,'nonselect_reason'=>1]);
        foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
            $before=serialize([$f,$answer]);
            try { Guard::$method($f,$answer,true); $actual='OK'; }
            catch (InvalidArgumentException $ex) { $actual=$ex->getMessage(); }
            if ($before!==serialize([$f,$answer])) throw new RuntimeException('検査前後で入力が変化');
            ++$checks;
            $stats[$expected]=($stats[$expected]??0)+1;
            if ($actual!==$expected) {
                $key="$name 期待=$expected 実際=$actual";
                $bad[$key]=($bad[$key]??0)+1;
                ++$errors;
            }
        }
    }
}
$src=sample37('1st','complete')[0]['source_dict']['entries'];
foreach (['　Adjusted_OPI　','補正OPI','馬眼力指数','estimated_final_win_odds','推定確定複勝',
          'past_win_return_rate','past_place_roi','過去の複勝回収率'] as $field) {
    $s=$src;
    $s['excluded']=['f'=>$field,'v'=>1.5]+$src['w7'];
    $s['mid']=['f'=>'note','source_kind'=>'DERIVED','p'=>['excluded']]+$src['w7'];
    $s['derived']=['f'=>'summary','source_kind'=>'DERIVED','p'=>['mid']]+$src['w7'];
    $error = str_contains(strtolower($field),'opi') ? 'BANDS621_SOURCE_OPI':'BANDS621_SOURCE_EXCLUDED';
    citation43('未引用',$s,static function(array &$row){},'OK');
    foreach (['excluded','derived'] as $id) foreach (['確認','反証','採点'] as $where) {
        citation43("$field $id $where",$s,static function(array &$row) use($id,$where) {
            if ($where==='反証') $row['counterevidence'][]=['source_refs'=>[$id],'reason'=>'検算用の参照'];
            elseif ($where==='確認') $row['family_review']['ability']['source_refs'][]=$id;
            else $row['score_evidence']['V2']['source_refs'][]=$id;
        },$error);
    }
}
foreach (['V2','V5','H5','win_place'] as $item) foreach (['w7','w8','p8','u8'] as $ref) {
    citation43("$item $ref",$src,static function(array &$row) use ($item,$ref) {
        $group=$item==='win_place'?'family_review':'score_evidence';
        $row[$group][$item]['source_refs'][]=$ref;
        $row[$group][$item]['source_refs']=array_values(array_unique($row[$group][$item]['source_refs']));
    },$ref==='w7'?'OK':'BANDS621_SOURCE_SCOPE');
}
foreach ([0,2] as $value) foreach ([[],['unregistered']] as $parents) {
    $s=$src;
    $s['f7']['v']=$value;
    $s['f7']['p']=$parents;
    citation43("着順 $value 親".count($parents),$s,static function(array &$row) use ($value) {
        $row['evidence'][0]['facts'][0]['value']=$value;
    },$value===0?'BANDS621_SCORE_MATERIAL_H1':'OK');
}
foreach (['win_odds','place_min','place_max','win_rank','place_rank'] as $name) {
    $s=$src;
    $s['late']=['f'=>"　{$name}　",'s'=>3]+$src['w7'];
    citation43('3分前 '.$name,$s,static function(array &$row) {
        $row['counterevidence'][]=['source_refs'=>['late'],'reason'=>'3分前の市場資料'];
    },'BANDS621_SOURCE_LATE_MARKET');
}
foreach ($bad as $why=>$n) echo "$why $n 件\n";
echo '引用の用途・対象・計算元 ',json_encode($stats,JSON_UNESCAPED_UNICODE)," 計 $checks 判定 不一致 $errors\n";
exit((int)($errors!==0 || $checks!==324));
