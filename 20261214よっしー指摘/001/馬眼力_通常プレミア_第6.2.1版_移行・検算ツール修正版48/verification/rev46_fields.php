<?php
declare(strict_types=1);
// php verification/rev46_fields.php 展開先
// 18頭の合成例。1st辞書・2nd表と展開済み一覧で通常と復旧を別々に検査する。
use App\Support\Baganriki\Bands621 as B;
if (PHP_SAPI !== 'cli' || $argc!==2) exit(2);
require_once $argv[1].'/checks38/regression.php';

function fields46(string $name, array $sources, callable $alter, string $expected, string $case='complete'): void {
    global $checked,$errors;
    $columns=['field'=>'f','value'=>'v','slot_offset'=>'s','scope'=>'scope','horse_nos'=>'h',
              'dependency_role'=>'dependency_role','source_kind'=>'source_kind','parents'=>'p',
              'unit'=>'unit','observed_at'=>'o','available_at'=>'a'];
    $registry=[];
    foreach($sources as $id=>$source){
        $item=['source_ref'=>$id];
        foreach($columns as $key=>$short) $item[$key]=$source[$short]??null;
        $registry[]=$item;
    }
    $pair=[];
    foreach(['1st','2nd'] as $role){
        [$f,$a,$r]=sample37($role,$case);
        if($role==='1st') $f['source_dict']['entries']=$sources;
        else $f['source_table']['rows']=array_map('array_values',array_reverse($registry));
        $raw=$f;
        unset($raw['source_dict'],$raw['source_table']);
        $raw['source_registry']=$registry;
        $alter($a['horses'][6]);
        $r['horses'][6]=array_diff_key($a['horses'][6],['public_candidate'=>1,'nonselect_reason'=>1]);
        foreach(['圧縮'=>$f,'一覧'=>$raw] as $format=>$input){
            $pair[$format][]=$input;
            foreach(['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer){
                $before=serialize([$input,$answer]);
                try{ B::$method($input,$answer,true); $got='受理'; }
                catch(InvalidArgumentException $e){$got=$e->getMessage();}
                if(serialize([$input,$answer])!==$before) throw new RuntimeException("入力が変化 $name");
                ++$checked;
                if($got!==$expected) $errors["$name 期待=$expected 実際=$got"][]="$role/$format/$method";
            }
        }
    }
    foreach($pair as [$first,$second]) B::checkFrozenPair($first,$second,true);
}

$checked=0; $errors=[];
$base=sample37('1st','complete')[0]['source_dict']['entries'];
// 数値、時点、単位がオッズと同じでも、入着件数・変化率は元価格にならない。
foreach([' TOP3_COUNT　','PAST_FINISH','　similar_top3_count','Last_3F',' SAMPLE_SIZE ',
         'place_min_change_12_9','place_max_change_21_6','feed_win_odds',' Win_Rank ',' PLACE_RANK　',' P　',' W　'] as $field){
    $ok=$field==='feed_win_odds';
    $s=$base;
    foreach(['t7','w7'] as $id) $s[$id.'aux']=['f'=>$field,'unit'=>'odds']+$s[$id];
    fields46("2時点 $field",$s,static function(array &$row){
        $row['score_evidence']['H2']['source_refs']=['t7aux','w7aux'];
    },$ok?'受理':'BANDS621_MARKET_COMPARISON');
    $s=sample37('1st','ACCEL_RAW')[0]['source_dict']['entries'];
    foreach(['x7','t7','w7'] as $id) $s[$id.'aux']=['f'=>$field,'unit'=>'odds']+$s[$id];
    fields46("加速 $field",$s,static function(array &$row){
        foreach($row['evidence'][1]['facts'] as &$fact) $fact['source_ref'].='aux';
        unset($fact);
        $row['evidence'][1]['source_refs']=$row['family_review']['market']['source_refs']=['x7aux','t7aux','w7aux'];
    },$ok?'受理':'BANDS621_MARKET_TIMES','ACCEL_RAW');
}
// 18頭の最下位がH3=0を示すとき、値が18でも入着件数やオッズ変化率を人気と読み替えない。
foreach([' TOP3_COUNT　','PAST_FINISH','　similar_top3_count','Last_3F',' SAMPLE_SIZE ',
         'place_min_change_12_9','place_max_change_21_6','feed_win_rank','win_rank',' WIN_ODDS　',' PLACE_MIN ','　Place_Max ',' PLACE_RANK　',' P　',' W　'] as $field){
    $s=$base;
    $s['r18']['f']=$field;
    $ok=in_array($field,['feed_win_rank','win_rank'],true);
    fields46("最下位 $field",$s,static function(array &$row){},$ok?'受理':'BANDS621_GAP_RANK_REF');
}
foreach($errors as $text=>$cases) echo $text,' ',count($cases),"件\n";

$bad=array_sum(array_map('count',$errors));
echo "項目名と市場資料 判定 $checked 不一致 $bad\n";
exit((int)($checked!==312 || $bad!==0));
