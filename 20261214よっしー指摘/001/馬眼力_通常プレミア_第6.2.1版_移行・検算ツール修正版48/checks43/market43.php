<?php
declare(strict_types=1);
// php checks43/market43.php 展開先
// 18頭の合成例。1st辞書・2nd表と展開済み一覧で通常と復旧を別々に検査する。
use App\Support\Baganriki\Bands621 as B;
if (PHP_SAPI !== 'cli' || $argc!==2) exit(2);
require_once $argv[1].'/checks38/regression.php';

function market43(string $name, array $sources, callable $alter, string $expected, string $case='complete'): void {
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
// 9→6分の2時点で単勝12→12。変化率の単位だけを変え、比較自体は据え置く。
foreach(['ratio'=>true,' Ratio '=>true,'　RATIO　'=>true,"\tRaTe\n"=>true,'PERCENT'=>true,' % '=>true,
         '％'=>true,'秒'=>false,'odds'=>false,'着'=>false] as $unit=>$ok){
    $s=$base;
    $s['pct']=['f'=>'win_odds_change_9_6','unit'=>$unit,'v'=>0,'dependency_role'=>'CONTEXT',
               'source_kind'=>'DERIVED','p'=>['t7','w7']]+$s['w7'];
    foreach(['family_review'=>'market','score_evidence'=>'H2'] as $group=>$item){
        market43($item.' '.json_encode($unit,JSON_UNESCAPED_UNICODE),$s,static function(array &$row) use($group,$item){
            $row[$group][$item]=['source_refs'=>['pct','w7'],'reason'=>'単勝9→6分で横ばい']+$row[$group][$item];
        },$ok?'受理':'BANDS621_MARKET_COMPARISON');
    }
}
// 数値、時点、単位がオッズと同じでも、入着件数・変化率は元価格にならない。
foreach(['top3_count','top5_count','similar_top3_count','similar_top5_count','win_odds_change_9_6',
         'place_min_change_12_9','place_max_change_21_6','feed_win_odds'] as $field){
    $ok=$field==='feed_win_odds';
    $s=$base;
    foreach(['t7','w7'] as $id) $s[$id.'aux']=['f'=>$field,'unit'=>'odds']+$s[$id];
    market43("2時点 $field",$s,static function(array &$row){
        $row['score_evidence']['H2']['source_refs']=['t7aux','w7aux'];
    },$ok?'受理':'BANDS621_MARKET_COMPARISON');
    $s=sample37('1st','ACCEL_RAW')[0]['source_dict']['entries'];
    foreach(['x7','t7','w7'] as $id) $s[$id.'aux']=['f'=>$field,'unit'=>'odds']+$s[$id];
    market43("加速 $field",$s,static function(array &$row){
        foreach($row['evidence'][1]['facts'] as &$fact) $fact['source_ref'].='aux';
        unset($fact);
        $row['evidence'][1]['source_refs']=$row['family_review']['market']['source_refs']=['x7aux','t7aux','w7aux'];
    },$ok?'受理':'BANDS621_MARKET_TIMES','ACCEL_RAW');
}
// 18頭の最下位がH3=0を示すとき、値が18でも入着件数やオッズ変化率を人気と読み替えない。
foreach(['top3_count','top5_count','similar_top3_count','similar_top5_count','win_odds_change_9_6',
         'place_min_change_12_9','place_max_change_21_6','feed_win_rank','win_rank'] as $field){
    $s=$base;
    $s['r18']['f']=$field;
    $ok=in_array($field,['feed_win_rank','win_rank'],true);
    market43("最下位 $field",$s,static function(array &$row){},$ok?'受理':'BANDS621_GAP_RANK_REF');
}
// ⑦→⑧の6分前の複勝下限が2倍→4倍。直接の親が片側の元値だけ、または別指標だけでは比を確認できない。
foreach([['p7','p8'],['p8','p7'],['p7'],['p8'],['r7'],['w7'],['p9'],['p7','w8']] as $parents){
    $s=$base;
    $s['p8']['v']=4; $s['u8']['v']=5; $s['P7']['v']=2; $s['P8']['v']=0.5;
    $s['P7']['p']=$parents;
    $valid=in_array('p7',$parents,true) && in_array('p8',$parents,true);
    market43('断層 '.implode(',',$parents),$s,static function(array &$row){
        $row['scores']['H3']=3;
        $row['observed_sum']=$row['total_score']=23;
        $row['tier']='A';
        $row['evidence'][]=['evidence_id'=>'gap','family'=>'gap','dependency_group'=>'P7',
            'source_refs'=>['P7','p7'],'observation'=>'6分前の複勝比2倍','interpretation'=>'上側を支持',
            'facts'=>[['source_ref'=>'P7','value'=>2],['source_ref'=>'p7','value'=>2]]];
        $row['family_review']['gap']=['status'=>'SUPPORTED','reason'=>'6分前の複勝比2倍',
            'source_refs'=>['P7','p7'],'evidence_ids'=>['gap']];
        $row['score_evidence']['H3']['source_refs']=['P7'];
    },$valid?'受理':'BANDS621_GAP_SUPPORT');
}
foreach($errors as $text=>$cases) echo $text,' ',count($cases),"件\n";
echo "市場の比較・加速・断層 $checked 判定、不一致 ",array_sum(array_map('count',$errors)),"\n";
exit((int)($errors!==[] || $checked!==424));
