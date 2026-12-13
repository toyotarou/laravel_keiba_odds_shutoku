<?php
declare(strict_types=1);
// 6分前の固定人気・未補正OPI・複勝両端・派生人気の照合。合成凍結入力を使用。
// php checks48/market48.php .
use App\Support\Baganriki\Bands621 as Market48;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/checks38/regression.php';
$n=$diff=0;
function attempt48(string $label, string $call, array $args, string $want): void {
    global $n,$diff;
    $args[]=true;
    $before=serialize($args);
    try { Market48::$call(...$args); $got='OK'; }
    catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
    if (serialize($args)!==$before) throw new RuntimeException('原本が変化 '.$label);
    ++$n;
    if ($got!==$want) {
        ++$diff;
        if (getenv('MARKET48_DETAIL')==='1') fwrite(STDERR,"$label $call 期待=$want 実際=$got\n");
    }
}
function packet48(string $label, array $src, string $want, array $refs=[],
                  string $sample='complete', bool $pre=false): void {
    $rows=$pairs=[];
    foreach ($src as $ref=>$s) {
        $row=['source_ref'=>$ref];
        foreach (['field'=>'f','value'=>'v','slot_offset'=>'s','scope'=>'scope','horse_nos'=>'h',
                  'dependency_role'=>'dependency_role','source_kind'=>'source_kind','parents'=>'p',
                  'unit'=>'unit','observed_at'=>'o','available_at'=>'a'] as $col=>$key) $row[$col]=$s[$key]??null;
        $rows[]=$row;
    }
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r]=sample37($role,$sample);
        if ($role==='1st') $f['source_dict']['entries']=$src;
        else $f['source_table']['rows']=array_map('array_values',array_reverse($rows));
        $plain=$f;
        unset($plain['source_dict'],$plain['source_table']);
        $plain['source_registry']=$rows;
        foreach ($refs as $key=>$names) {
            $group=in_array($key,['market','win_place'],true)?'family_review':'score_evidence';
            $a['horses'][6][$group][$key]['source_refs']=$names;
        }
        $r['horses'][6]=array_diff_key($a['horses'][6],['public_candidate'=>1,'nonselect_reason'=>1]);
        foreach ([$f,$plain] as $i=>$input) {
            $pairs[$i][]=$input;
            if ($pre) attempt48($label,'checkYellowInput',[$input],$want);
            attempt48($label,'checkReply',[$input,$a],$want);
            attempt48($label,'checkRecovery',[$input,$r],$want);
        }
    }
    if ($pre) foreach ($pairs as $pair) attempt48($label,'checkFrozenPair',$pair,$want);
}
$base=sample37('1st','complete')[0]['source_dict']['entries'];
// ⑦の固定人気は7位、⑥は11倍、⑦は12倍、⑧は13倍。別表記で矛盾を隠せない。
foreach ([' WIN_Rank　','Win_Rank'] as $type) foreach ([7,8] as $rank) {
    $s=$base;
    $s['alt']=['f'=>$type,'v'=>$rank]+$s['r7'];
    packet48($type.$rank,$s,$rank===7?'OK':'BANDS621_SOURCE_RANK',[],'complete',true);
}
foreach ([' WIN_ODDS　','Win_odds'] as $type) foreach (['正常','矛盾','標準名も矛盾','標準名が正常'] as $case) {
    $s=$base;
    $s['w7']['f']=$type;
    if ($case==='矛盾'||$case==='標準名が正常') $s['w7']['v']=20;
    if ($case==='標準名も矛盾'||$case==='標準名が正常') {
        $s['alt']=$s['w7'];
        $s['w7']=$base['w7'];
        if ($case==='標準名も矛盾') $s['w7']['v']=20;
    }
    $want=match($case) {
        '正常'=>'OK','標準名が正常'=>'OK',default=>'BANDS621_SOURCE_WIN_ORDER'
    };
    // 正常側は本人の標準価格まで点検するため、別表記のみを自動採用しない送信前検査を使う。
    if ($case==='正常') {
        foreach (['1st','2nd'] as $role) {
            [$f]=sample37($role,'complete');
            if ($role==='1st') $f['source_dict']['entries']=$s;
            else {
                foreach ($f['source_table']['rows'] as &$row) if ($row[0]==='w7') $row[1]=$type;
                unset($row);
            }
            attempt48($type.$case,'checkYellowInput',[$f],$want);
        }
    } else packet48($type.$case,$s,$want,[],'complete',true);
}
// OPIの元価格が唯一の計算元なら、本人の6分前価格にたどり着く必要がある。
foreach (['w'=>' WIN_ODDS　','p'=>'Place_Min','u'=>'　PLACE_MAX '] as $prefix=>$field) {
    $own=$prefix.'7';
    foreach (['本人','別馬','9分','欠測','不正単位','別馬の奥','過去平均','正しい写し','別価格の写し','別馬の写し',
              '別時点の写し','別指標の写し','欠測の写し','他の有効経路','別途引用'] as $case) {
        $s=$base;
        $s['q']=['f'=>$field]+$s[$own];
        if ($case==='別馬'||$case==='別馬の奥') $s['q']['h']=[8];
        if ($case==='9分') $s['q']['s']=9;
        if ($case==='欠測') $s['q']['v']=null;
        if ($case==='不正単位') $s['q']['unit']='秒';
        if ($case==='過去平均') $s['q']['f']='past_mean_win_odds';
        if (str_ends_with($case,'写し')||$case==='他の有効経路'||$case==='別途引用') {
            $s['q']=['p'=>[$own],'source_kind'=>'DERIVED']+$s['q'];
            if ($case==='別価格の写し'||$case==='他の有効経路'||$case==='別途引用') ++$s['q']['v'];
            if ($case==='別馬の写し') $s['q']['h']=[8];
            if ($case==='別時点の写し') $s['q']['s']=9;
            if ($case==='別指標の写し') $s['q']['f']=$prefix==='w'?'place_min':'win_odds';
            if ($case==='欠測の写し') $s['q']['v']=null;
        }
        $s['mid']=['f'=>'opaque','p'=>['q'],'source_kind'=>'DERIVED']+$s[$own];
        $parents=match ($case) {
            '別馬の奥'=>['mid'],'他の有効経路'=>['q',$own],default=>['q']
        };
        $s['idx']=['f'=>'raw_opi','v'=>1.1,'p'=>$parents,'source_kind'=>'DERIVED']+$s['w7'];
        $ok=in_array($case,['本人','過去平均','正しい写し','他の有効経路','別途引用'],true);
        packet48($field.$case,$s,$ok?'OK':'BANDS621_SCORE_MATERIAL_V2',
            ['V2'=>$case==='別途引用'?['f7','idx',$own]:['f7','idx']]);
    }
    foreach (['win_place'=>['w7','p7'],'H5'=>['w7','p7'],'V2'=>['f7','w7'],'V5'=>['p7','u7']] as $key=>$refs) {
        foreach ([7,8] as $h) {
            $s=$base;
            $s['alt']=['f'=>$field]+$s[$prefix.$h];
            packet48($field.$key.$h,$s,$h===7?'OK':'BANDS621_SOURCE_SCOPE',[$key=>[...$refs,'alt']]);
        }
    }
}
// 複勝下限2倍を上回らない上限。逆転と同値を区別し、別の有効な組は使える。
foreach (['下限','上限'] as $edge) foreach ([1,2,3] as $high) {
    $s=$base;
    $s['low']=['f'=>$edge==='下限'?'place_min':' Place_Min ','v'=>2,'unit'=>'倍']+$s['t7'];
    $s['high']=['f'=>$edge==='上限'?'place_max':'　PLACE_MAX ','v'=>$high,'unit'=>'odds']+$s['t7'];
    $ref=$edge==='下限'?'low':'high';
    $pair=[$ref,$edge==='下限'?'p7':'u7'];
    packet48('比較'.$edge.$high,$s,$high<2?'BANDS621_MARKET_COMPARISON':'OK',['H2'=>$pair]);
    packet48('単複'.$edge.$high,$s,$high<2?'BANDS621_SCORE_MATERIAL_H5':'OK',['H5'=>['t7',$ref]]);
    packet48('他の時点'.$edge.$high,$s,'OK',['H5'=>['t7',$ref,'w7','p7']]);
}
foreach ([' Place_Max ','PLACE_MAX'] as $field) foreach ([1,2,3] as $high) {
    $s=$base;
    $s['u7']=['f'=>$field,'v'=>$high]+$s['u7'];
    packet48('断層'.$field.$high,$s,$high<2?'BANDS621_SCORE_MATERIAL_H3':'OK',['V5'=>['n7','a7']]);
}
// 種別未記録の9分前人気を、期限内に生成された人気行に転記した例。
// 6分前に観測記録がなくても、元の人気が期限を超えた場合は未引用の組による欠測拒否をしない。
foreach (['win_rank','place_rank'] as $name) foreach (['正常','期限超過','他の時点'] as $case) {
    $s=$base;
    unset($s['t7']);
    $s['r7']['o']=null;
    $s['rank6']=['f'=>$name]+$s['r7'];
    $s['rank9']=['s'=>9,'source_kind'=>null,'o'=>$case==='正常'?'2026-12-13T06:03:00Z':'2026-12-13T06:06:00.000000001Z']+$s['rank6'];
    $s['copy']=['source_kind'=>'DERIVED','p'=>['rank9'],'o'=>null]+$s['rank9'];
    if ($case==='他の時点') $s['rank12']=['s'=>12,'o'=>'2026-12-13T06:00:00Z']+$s['rank6'];
    packet48('人気欠測'.$name.$case,$s,$case==='期限超過'?'OK':'BANDS621_FALSE_MISSING_H2',
        ['H2'=>['w7'],'market'=>['w7']],'H2');
}
echo "市場資料 判定 $n 不一致 $diff\n";
exit((int)($diff!==0));
