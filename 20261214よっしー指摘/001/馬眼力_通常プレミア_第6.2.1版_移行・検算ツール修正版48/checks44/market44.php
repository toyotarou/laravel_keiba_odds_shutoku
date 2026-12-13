<?php
declare(strict_types=1);
// php checks44/market44.php 展開先
// ⑦は9分前と6分前の単勝がいずれも12倍。単勝の変化を別区間・別券種・過去成績等に転用しない。
use App\Support\Baganriki\Bands621 as Guard;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/checks38/regression.php';

$checked = $failed = 0;
$groups = $diff = [];
function trial44(string $group, string $label, array $sources, callable $edit, string $expected): void {
    global $checked, $failed, $groups, $diff;
    $registry=[];
    $fields=['field'=>'f','value'=>'v','slot_offset'=>'s','scope'=>'scope','horse_nos'=>'h',
             'dependency_role'=>'dependency_role','source_kind'=>'source_kind','parents'=>'p',
             'unit'=>'unit','observed_at'=>'o','available_at'=>'a'];
    foreach ($sources as $ref=>$s) {
        $item=['source_ref'=>$ref];
        foreach ($fields as $key=>$short) $item[$key]=$s[$short];
        $registry[]=$item;
    }
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r]=sample37($role,'complete');
        if ($role==='1st') $f['source_dict']['entries']=$sources;
        else $f['source_table']['rows']=array_map('array_values',array_reverse($registry));
        $expanded=$f;
        unset($expanded['source_dict'],$expanded['source_table']);
        $expanded['source_registry']=$registry;
        $edit($a['horses'][6]);
        $r['horses'][6]=array_diff_key($a['horses'][6],['public_candidate'=>1,'nonselect_reason'=>1]);
        foreach ([$f,$expanded] as $input) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
            ++$checked;
            $groups[$group]=($groups[$group]??0)+1;
            $before=serialize([$input,$answer]);
            try { Guard::$method($input,$answer,true); $actual='OK'; }
            catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
            if (serialize([$input,$answer])!==$before) throw new RuntimeException('検査前後で原本が変化');
            if ($actual!==$expected) {
                ++$failed;
                $key="$group $label 期待=$expected 実際=$actual";
                $diff[$key]=($diff[$key]??0)+1;
            }
        }
    }
}

$base=sample37('1st','complete')[0]['source_dict']['entries'];
$plain=['f'=>'win_odds_change_9_6','v'=>0,'unit'=>'ratio','p'=>['t7','w7'],'source_kind'=>'DERIVED']+$base['w7'];
// 変化率がSIGNALでも、名称が指定する指標・前後2時点と元資料が一致すること。
// 別の正当な比較がある場合と、CONTEXTだけで元値を直接示せない場合も区別。
foreach ([
    ['正規',[],['pct'],true],
    ['単位と親順',['unit'=>' Rate ','p'=>['w7','t7']],['pct','w7'],true],
    ['別区間',['f'=>'win_odds_change_12_6'],['pct','w7'],false],
    ['旧21分',['f'=>'odds_gap_pct_21_6'],['pct','w7'],false],
    ['逆区間',['f'=>'win_odds_change_6_9','s'=>9],['pct'],false],
    ['別指標',['f'=>'place_min_change_9_6'],['pct','w7'],false],
    ['単位',['unit'=>'秒'],['pct','w7'],false],
    ['終点',['s'=>9],['pct'],false],
    ['片側の親',['p'=>['t7']],['pct','w7'],false],
    ['片側欠測',['v'=>null],['pct','w7'],false],
    ['補助のみ',['dependency_role'=>'CONTEXT'],['pct'],false],
    ['補助と本人',['dependency_role'=>'CONTEXT'],['pct','w7'],true],
    ['他の比較',['f'=>'place_min_change_9_6'],['pct','w7','t7'],true],
    ['複勝下限',['f'=>'place_min_change_9_6','p'=>['p7','lo9']],['pct'],true],
    ['複勝上限',['f'=>'place_max_change_9_6','p'=>['hi9','u7']],['pct'],true],
    ['旧21分の元値あり',['f'=>'odds_gap_pct_21_6','p'=>['win21','w7'],'unit'=>'％'],['pct'],true],
] as [$label,$update,$refs,$good]) {
    $s=$base;
    $s['pct']=$update+$plain;
    $s['lo9']=['f'=>'place_min','v'=>2]+$base['t7'];
    $s['hi9']=['f'=>'place_max','v'=>3]+$base['t7'];
    $s['win21']=['s'=>21,'a'=>'2026-12-13T14:51:00+09:00','o'=>'2026-12-13T14:51:00+09:00']+$base['t7'];
    foreach (['family_review'=>'market','score_evidence'=>'H2'] as $where=>$item) {
        trial44('比較',"$label $item",$s,static function(array &$row) use ($where,$item,$refs) {
            $row[$where][$item]['source_refs']=$refs;
        },$good?'OK':'BANDS621_MARKET_COMPARISON');
    }
}
// 時点なし、明記された区間とslotが矛盾、孫経由の引用を含む。未引用には適用しない。
foreach ([
    ['win_odds_change_9_3',null,false],['place_min_change_6_0',6,false],
    ['　PLACE_MAX_CHANGE_9_3　',3,false],['win_odds_change_9_6',3,false],
    ['win_odds_change_9_6',6,true],['odds_gap_pct_21_6',6,true],
] as [$field,$slot,$good]) {
    $s=$base;
    $s['pct']=['f'=>$field,'s'=>$slot,'p'=>[]]+$plain;
    $s['mid']=['f'=>'mid','p'=>['pct']]+$plain;
    $s['summary']=['f'=>'summary','p'=>['mid']]+$plain;
    foreach (['未使用','pct','summary'] as $ref) {
        trial44('時点',"$field $slot $ref",$s,static function(array &$row) use ($ref) {
            if ($ref!=='未使用') $row['counterevidence'][]=['source_refs'=>[$ref],'reason'=>'変化の資料を確認'];
        },$good || $ref==='未使用'?'OK':'BANDS621_SOURCE_LATE_MARKET');
    }
}
// 元値が未登録の変化率だけでは、過去実績や類似成績、単複、価格と能力の対応を判定できない。
foreach (['H1','H4','H5','V2','V5'] as $key) foreach ([[],['outside'],['t7','w7']] as $parents) {
    $s=$base;
    $s['pct']=['p'=>$parents]+$plain;
    trial44('用途',$key.' 親'.count($parents),$s,static function(array &$row) use ($key) {
        $row['score_evidence'][$key]['source_refs']=['pct'];
    },'BANDS621_SCORE_MATERIAL_'.$key);
}
foreach ($diff as $key=>$count) echo "$key $count 件\n";
echo '市場変化率 ',json_encode($groups,JSON_UNESCAPED_UNICODE)," 判定 $checked 不一致 $failed\n";
exit((int)($checked!==520 || $failed!==0));
