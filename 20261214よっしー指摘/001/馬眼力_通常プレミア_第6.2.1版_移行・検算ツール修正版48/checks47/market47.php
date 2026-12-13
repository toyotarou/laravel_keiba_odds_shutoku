<?php
declare(strict_types=1);
// php checks47/market47.php 展開先
// 人気の算出元の観測順、Tier Aの実測共有、W・Pの両側を確認する。
use App\Support\Baganriki\Bands621 as Market47;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/checks38/regression.php';

$checked=$failed=0;
$groups=$errors=[];
function probe47(string $group, string $label, array $sources, array $horse, string $expected, string $sample="complete"): void {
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
        [$f,$a,$r]=sample37($role,$sample);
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
            try { Market47::$method($input,$reply,true); $actual='OK'; }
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
function support47(array $src, array $support, string $tier='A'): array {
    $h=sample37('1st','complete')[1]['horses'][6];
    $h['tier']=$tier;
    $h['scores']['H1']=0;
    $h['scores']['V2']=10; $h['scores']['V5']=4;
    $h['evidence']=$h['evidence_rank_evidence_ids']=[];
    $h['family_review']['ability']=['status'=>'NO_SUPPORT','source_refs'=>['f7'],'evidence_ids'=>[],'reason'=>'支持なし'];
    foreach ($support as $family=>$refs) {
        [$item,$point,$text]=match ($family) {
            'ability'=>['H1',6,'過去走の成績'],
            'market'=>['H2',10,str_starts_with($refs[0],'rank')?'9→6分で人気上昇':'9→6分で単勝短縮'],
            'similar_value'=>['H4',6,'未補正OPIを確認'],
            'win_place'=>['H5',4,'単勝に比べ複勝が低い'],
            'gap'=>['H3',6,'6分前の複勝比2倍'],
        };
        $h['scores'][$item]=$point;
        if ($item!=='H4') $h['score_evidence'][$item]['source_refs']=$refs;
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
$early='2026-12-13T06:03:00Z';
$late='2026-12-13T15:06:00+09:00';
$h0=$a0['horses'][6];
$h2=sample37('1st','H2')[1]['horses'][6];
$rankError='BANDS621_MARKET_COMPARISON';
$shared='BANDS621_TIER_A_SHARED_SIGNAL';
// 9分・6分の実測が逆の場合、人気の写しや全頭から再計算した人気が比較の抜け道にならない。
// 派生行には元観測と無関係な時刻を与え、判定が元観測に従うことを確認する。
foreach (['win_rank','place_rank'] as $name) {
    $types=$name==='win_rank'?['写し','全頭']:['写し'];
    foreach ($types as $kind) foreach (['前だけ','後だけ','両方'] as $which) {
        foreach ([
            ['順方向',$early,$late,true],
            ['同時刻',$early,$early,true],
            ['時刻欠落',null,$early,true],
            ['逆方向',$late,$early,false],
            ['1ナノ秒差','2026-12-13T06:03:00.000000001Z',$early,false],
        ] as [$label,$start,$end,$ok]) {
            $s=$base;
            foreach (['t'=>[9,$start],'w'=>[6,$end]] as $prefix=>[$slot,$actual]) {
                $s[$prefix.'7']['o']=$actual;
                $s[$prefix.'7']['a']=$late;
                $s['raw'.$slot]=['f'=>$name,'v'=>7,'unit'=>'rank']+$s[$prefix.'7'];
                $parent=$kind==='写し'?['raw'.$slot]:array_map(static fn($h)=>$prefix.$h,range(1,18));
                $derived=$which==='両方'||($which==='前だけ')===($slot===9);
                $s['rank'.$slot]=$derived?
                    ['source_kind'=>'DERIVED','p'=>$parent,'o'=>$slot===9?$late:$early]+$s['raw'.$slot]:
                    $s['raw'.$slot];
            }
            $s['r7']['o']=$end;
            $h=$h0;
            $h['family_review']['market']['source_refs']=$h['score_evidence']['H2']['source_refs']=['rank9','rank6'];
            $title="$name $kind $which $label";
            probe47('人気比較',$title,$s,$h,$ok?'OK':$rankError);
            if ($which==='両方') {
                probe47('欠測',$title,$s,$h2,$ok?'BANDS621_FALSE_MISSING_H2':'OK','H2');
                $s['valid']=['o'=>$early]+$s['raw9'];
                $h['family_review']['market']['source_refs'][]='valid';
                $h['score_evidence']['H2']['source_refs'][]='valid';
                probe47('他の比較',$title,$s,$h,'OK');
            }
        }
    }
}
// 計算された単勝人気と未補正OPI。価格の一致だけでは同一の元信号にしない。
foreach (['全頭単勝','実測人気','単一親OPI','価格の写しとOPI','過去平均付きOPI'] as $kind) {
    foreach (['同じ実測','別の実測','能力も支持','Tier B'] as $case) {
        $s=$base;
        $s['t7']['v']=16;
        $s['alt']=$s['w7'];
        $ref=$case==='別の実測'?'alt':'w7';
        $s['a7']['v']=0.6;
        if (in_array($kind,['全頭単勝','実測人気'],true)) {
            foreach (['t'=>9,'w'=>6] as $prefix=>$slot) {
                $r=['f'=>'win_rank','v'=>$slot===9?10:7,'unit'=>'rank']+$s[$prefix.'7'];
                // 9分前は⑦・⑪が16倍。同値は馬番順なので⑦は10位。
                $parents=array_map(static fn($h)=>$h===7&&$slot===6?$ref:$prefix.$h,range(1,18));
                $s['rank'.$slot]=$kind==='実測人気'?$r:['source_kind'=>'DERIVED','p'=>$parents]+$r;
            }
            $support=['market'=>['rank9','rank6'],'win_place'=>['w7','p7']];
        } else {
            $s['copied']=['source_kind'=>'DERIVED','p'=>[$ref]]+$s[$ref];
            $s['idx']=['f'=>'raw_opi','v'=>1.1,'source_kind'=>'DERIVED',
                       'p'=>[$kind==='単一親OPI'?$ref:'copied']]+$s['w7'];
            if ($kind==='過去平均付きOPI') {
                $s['mean']=['f'=>'past_mean_win_odds','v'=>13.2,'s'=>null,'dependency_role'=>'CONTEXT']+$s['w7'];
                $s['idx']['p'][]='mean';
            }
            $support=['market'=>['t7','w7'],'similar_value'=>['idx']];
        }
        if ($case==='能力も支持') $support['ability']=['f7'];
        $h=support47($s,$support,$case==='Tier B'?'B':'A');
        probe47('独立性',"$kind $case",$s,$h,$kind!=='実測人気'&&$case==='同じ実測'?$shared:'OK');
    }
}
// 価格の欄名に余白・大小文字の違いがあっても、別の指標や欠測をW・Pの片側にできない。
foreach (['W'=>'w','P'=>'p'] as $ratio=>$prefix) foreach ([7,8] as $h) {
    $own=$prefix.$h;
    foreach (['正常','異なる券種','別馬','別時点','欠測','別の価格','正常な別経路'] as $case) {
        $s=$base;
        $s['inner']=['source_kind'=>'DERIVED','p'=>[$own],
                     'f'=>'　'.strtoupper($s[$own]['f']).' ']+$s[$own];
        if ($case==='異なる券種') $s['inner']['f']=$prefix==='w'?' Place_Min ':' WIN_ODDS　';
        if ($case==='別馬') $s['inner']['h']=[9];
        if ($case==='別時点') $s['inner']['s']=9;
        if ($case==='欠測') $s['inner']['v']=null;
        if ($case==='別の価格'||$case==='正常な別経路') ++$s['inner']['v'];
        $s['outer']=['source_kind'=>'DERIVED','p'=>['inner']]+$s[$own];
        if ($case==='正常な別経路') $s['outer']['p'][]=$own;
        $s[$ratio.'7']['p'][$h-7]='outer';
        $ok=in_array($case,['正常','正常な別経路'],true);
        probe47('親の写し',"$ratio $h $case",$s,$h0,$ok?'OK':'BANDS621_SCORE_MATERIAL_H3');
        if (!in_array($case,['正常','別の価格','正常な別経路'],true)) {
            $s[$ratio.'7']['p'][$h-7]='inner';
            probe47('直接の親',"$ratio $h $case",$s,$h0,'BANDS621_SCORE_MATERIAL_H3');
        }
    }
}
// P=4/2。上側本人の資料と、計算元として引用する価格の写しの双方を確認する。
foreach (['本人','親'] as $kind) foreach (['正常','時点不明','親が別馬','親が異なる価格','同じ元信号','独立した元信号'] as $case) {
    $s=$base;
    $s['p8']['v']=4; $s['u8']['v']=5; $s['P7']['v']=2; $s['P8']['v']=0.5;
    $s['copy']=['f'=>'　Place_Min ','source_kind'=>'DERIVED','p'=>['p7']]+$s['p7'];
    $s['alt']=$s['p7'];
    if ($case==='時点不明') $s['copy']['s']=null;
    if ($case==='親が別馬') $s['copy']['p']=['p9'];
    if ($case==='親が異なる価格') { ++$s['alt']['v']; $s['copy']['p']=['alt']; }
    $own=$kind==='本人'?'copy':'p7';
    if ($kind==='親') $s['P7']['p'][0]='copy';
    $support=['gap'=>['P7',$own]];
    if ($case==='同じ元信号'||$case==='独立した元信号') {
        $support['win_place']=['w7',$case==='同じ元信号'?'p7':'alt'];
    } else $support['ability']=['f7'];
    $expected=match($case) {
        '正常','独立した元信号'=>'OK','同じ元信号'=>$shared,default=>'BANDS621_GAP_SUPPORT'
    };
    probe47('断層支持',"$kind $case",$s,support47($s,$support),$expected);
}
foreach ($errors as $key=>$count) echo "$key $count 件\n";
echo '人気と元信号 ',json_encode($groups,JSON_UNESCAPED_UNICODE)," 判定 $checked 不一致 $failed\n";
exit((int)($checked!==1208 || $failed!==0));
