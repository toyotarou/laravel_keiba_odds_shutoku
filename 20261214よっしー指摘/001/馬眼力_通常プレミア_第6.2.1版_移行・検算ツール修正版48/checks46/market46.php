<?php
declare(strict_types=1);
// php checks46/market46.php 展開先
// 断層の元価格から実測までの経路と、Tier Aでの同一出典の重複を検査する。
use App\Support\Baganriki\Bands621 as Market46;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/checks38/regression.php';

$checked=$failed=0;
$groups=$errors=[];
function probe46(string $group, string $label, array $sources, array $horse, string $expected): void {
    global $checked,$failed,$groups,$errors;
    $fields=['field'=>'f','value'=>'v','slot_offset'=>'s','scope'=>'scope','horse_nos'=>'h',
             'dependency_role'=>'dependency_role','source_kind'=>'source_kind','parents'=>'p',
             'unit'=>'unit','observed_at'=>'o','available_at'=>'a'];
    $registry=[];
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
        $a['horses'][6]=$horse;
        $r['horses'][6]=array_diff_key($horse,['public_candidate'=>1,'nonselect_reason'=>1]);
        foreach ([$f,$expanded] as $input) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$reply) {
            ++$checked;
            $groups[$group]=($groups[$group]??0)+1;
            $before=serialize([$input,$reply]);
            try { Market46::$method($input,$reply,true); $actual='OK'; }
            catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
            if ($before!==serialize([$input,$reply])) throw new RuntimeException('入力・回答が変化');
            if ($actual!==$expected) {
                ++$failed;
                $key="$group $label 期待=$expected 実際=$actual";
                $errors[$key]=($errors[$key]??0)+1;
            }
        }
    }
}
function support46(array $src, array $support, string $tier='A'): array {
    $h=sample37('1st','complete')[1]['horses'][6];
    $h['tier']=$tier;
    $h['scores']['H1']=0;
    $h['scores']['V2']=10; $h['scores']['V5']=4;
    $h['evidence']=$h['evidence_rank_evidence_ids']=[];
    $h['family_review']['ability']=['status'=>'NO_SUPPORT','source_refs'=>['f7'],'evidence_ids'=>[],'reason'=>'支持なし'];
    foreach ($support as $family=>$refs) {
        [$item,$point,$text]=match ($family) {
            'ability'=>['H1',6,'過去走の成績'],
            'market'=>['H2',10,'9→6分で単勝短縮'],
            'win_place'=>['H5',4,'単勝に比べ複勝が低い'],
            'gap'=>['H3',6,'6分前の複勝比2倍'],
        };
        $h['scores'][$item]=$point;
        $h['score_evidence'][$item]['source_refs']=$refs;
        $h['evidence_rank_evidence_ids'][]=$family;
        $h['family_review'][$family]=['status'=>'SUPPORTED','source_refs'=>$refs,'evidence_ids'=>[$family],'reason'=>$text];
        $e=['evidence_id'=>$family,'family'=>$family,'dependency_group'=>'根拠'.$family,
            'source_refs'=>$refs,'observation'=>$text,'interpretation'=>$text];
        if ($family==='market') {
            $e['market_claim']=['kind'=>'OTHER','metric'=>null];
            $e['observation']='市場比較（支持加速を根拠にしない）';
        }
        foreach ($refs as $ref) $e['facts'][]=['source_ref'=>$ref,'value'=>$src[$ref]['v']];
        $h['evidence'][]=$e;
    }
    $h['total_score']=$h['observed_sum']=array_sum($h['scores']);
    return $h;
}
[$f0,$a0]=sample37('1st','complete');
$base=$f0['source_dict']['entries'];
$gap=$base;
$gap['p8']['v']=4; $gap['u8']['v']=5; $gap['P7']['v']=2; $gap['P8']['v']=0.5;

// W・Pの計算には価格2件が必要。欠測や異なる値を挟む経路では元値を確認できない。
foreach (['W'=>'w','P'=>'p'] as $metric=>$prefix) foreach (['7','8'] as $side) {
    $origin=$prefix.$side;
    foreach (['写し','欠測','相違','別経路','別の比','追加の比'] as $case) {
        $s=$base;
        $s['inner']=['source_kind'=>'DERIVED','p'=>[$origin]]+$s[$origin];
        $s['outer']=['p'=>['inner']]+$s['inner'];
        if ($case==='相違') ++$s['inner']['v'];
        if ($case==='欠測'||$case==='別経路') $s['inner']['v']=null;
        if ($case==='別経路') $s['outer']['p'][]=$origin;
        $other=$metric==='P'?'W7':'P7';
        $s[$metric.'7']['p'][$side==='7'?0:1]=$case==='別の比'?$other:'outer';
        if ($case==='追加の比') $s[$metric.'7']['p'][]=$other;
        $error=in_array($case,['欠測','相違','別の比'],true)?'BANDS621_SCORE_MATERIAL_H3':'OK';
        probe46('断層なし',$metric.$side.$case,$s,$a0['horses'][6],$error);
    }
}
foreach (['本人','上側の親','下側の親','別の比'] as $path) foreach ([true,false] as $good) {
    $s=$gap;
    $origin=$path==='下側の親'?'p8':'p7';
    $s['inner']=['source_kind'=>'DERIVED','p'=>[$origin]]+$s[$origin];
    $s['outer']=['p'=>['inner']]+$s['inner'];
    if (!$good) $s['inner']['v']=null;
    if ($path==='上側の親') $s['P7']['p'][0]='outer';
    if ($path==='下側の親') $s['P7']['p'][1]='outer';
    if ($path==='別の比') $s['P7']['p']=$good?['p7','p8','W7']:['p7','W7'];
    $h=support46($s,['ability'=>['f7'],'gap'=>['P7',$path==='本人'?'outer':'p7']]);
    probe46('断層支持',$path.(int)$good,$s,$h,$good?'OK':'BANDS621_GAP_SUPPORT');
}

// 1件ずつたどれる実測の写しと、値が等しい別の実測は区別する。Tier B・独立した能力も維持。
foreach (['市場','単複','断層本人','断層の親','双方の写し'] as $path) {
    foreach (['同じ実測','別の実測','独立した能力','Tier B'] as $case) {
        $isGap=str_starts_with($path,'断層');
        $s=$isGap?$gap:$base;
        $s['t7']['v']=16;
        $origin=$isGap?'p7':'w7';
        $s['alt']=$s[$origin];
        $s['inner']=['source_kind'=>'DERIVED','p'=>[$case==='別の実測'?'alt':$origin]]+$s[$origin];
        $s['outer']=['p'=>['inner']]+$s['inner'];
        $s['second']=['source_kind'=>'DERIVED','p'=>[$origin]]+$s[$origin];
        $direct=$case==='別の実測'?'alt':$origin;
        if ($isGap) $s['P7']['p'][0]=$path==='断層の親'?'outer':$direct;
        $support=['win_place'=>['p7',match ($path) {'単複'=>'outer','双方の写し'=>'second',default=>'w7'}]];
        if ($isGap) $support['gap']=['P7',$path==='断層本人'?'outer':$direct];
        else $support['market']=['t7',$path==='単複'?'w7':'outer'];
        if ($case==='独立した能力') $support['ability']=['f7'];
        $h=support46($s,$support,$case==='Tier B'?'B':'A');
        probe46('Tier A',$path.$case,$s,$h,$case==='同じ実測'?'BANDS621_TIER_A_SHARED_SIGNAL':'OK');
    }
}
foreach ($errors as $key=>$count) echo "$key $count 件\n";
echo '断層と引用元 ',json_encode($groups,JSON_UNESCAPED_UNICODE)," 判定 $checked 不一致 $failed\n";
exit((int)($checked!==416 || $failed!==0));
