<?php
declare(strict_types=1);
// 実際の肯定根拠だけを使い、⑦の同じ6分前オッズを別の系統として二重に数えない。
use App\Support\Baganriki\Bands621 as Tier45;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/checks38/regression.php';

$checked=$diff=0;
$issues=[];
foreach ([
    ['市場・単複で単勝を共有',['market','win_place'],true],
    ['支持加速・単複で単勝を共有',['acc','win_place'],true],
    ['変化率の元単勝を共有',['change','win_place'],true],
    ['単複・断層で複勝を共有',['win_place','gap'],true],
    ['市場・未補正OPIで単勝を共有',['market','opi'],true],
    ['市場・単複・断層が間接的に重なる',['gap','market','win_place'],true],
    ['順序とラベルを変えても同じ',['win_place','market','gap'],true],
    ['異なる時点の単勝',['old','win_place'],false],
    ['単勝と複勝が独立',['market','gap'],false],
    ['単勝の出典と複勝の未補正OPI',['market','place_opi'],false],
    ['能力資料が独立',['market','win_place','ability'],false],
    ['類似成績が独立',['sample','win_place','market'],false],
    ['能力に余分な価格を加えても統合しない',['ability_extra','market'],false],
    ['通常の独立した能力と単複',['ability','win_place'],false],
] as [$case,$parts,$shared]) {
    $src=sample37('1st','ACCEL_RAW')[0]['source_dict']['entries'];
    if (in_array('gap',$parts,true)) { $src['p8']['v']=4; $src['u8']['v']=5; $src['P7']['v']=2; $src['P8']['v']=0.5; }
    $src['f7']['v']=10;
    $src['pct']=['f'=>'win_odds_change_9_6','v'=>0.25,'unit'=>'ratio',
        'p'=>['t7','w7'],'source_kind'=>'DERIVED']+$src['w7'];
    $src['idx']=['f'=>'raw_opi','v'=>1.1,'source_kind'=>'DERIVED','dependency_role'=>'CONTEXT',
        'p'=>[in_array('place_opi',$parts,true)?'p7':'w7']]+$src['w7'];
    $src['a7']['v']=0.6;
    $registry=[];
    foreach ($src as $ref=>$row) {
        $line=[$ref];
        foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a'] as $k) $line[]=$row[$k];
        $registry[]=$line;
    }
    foreach (['1st','2nd'] as $role) foreach (['A','B'] as $tier) {
        // 独立性の正本判定は呼出側。ここで要求する拒否は、共有が確定したTier Aだけ。
        if (!$shared && $tier==='B') continue;
        [$f,$a,$r]=sample37($role,'complete');
        if ($role==='1st') $f['source_dict']['entries']=$src;
        else $f['source_table']['rows']=array_reverse($registry);
        $h=&$a['horses'][6];
        $h['tier']=$tier;
        $h['evidence']=$h['evidence_rank_evidence_ids']=[];
        foreach ($h['family_review'] as $name=>&$family) {
            $family['status']='NO_SUPPORT'; $family['evidence_ids']=[]; $family['reason']='支持なし';
        }
        unset($family);
        $h['scores']['H1']=0;
        foreach ($parts as $i=>$part) {
            [$family,$refs,$key,$text]=match($part) {
                'market'=>['market',['t7','w7'],'H2','9→6分で単勝短縮'],
                'acc'=>['market',['w7','x7','t7'],'H2','支持加速（12→9→6分）'],
                'change'=>['market',['pct'],'H2','9→6分で単勝短縮'],
                'old'=>['market',['x7','t7'],'H2','12→9分で単勝短縮'],
                'gap'=>['gap',['p7','P7'],'H3','複勝下限の比が2倍'],
                'win_place'=>['win_place',['p7','w7'],'H5','単勝に比べ複勝が低い'],
                'opi'=>['similar_value',['idx','w7'],'H4','未補正OPIを確認'],
                'place_opi'=>['similar_value',['idx','p7'],'H4','複勝の未補正OPI'],
                'sample'=>['similar_value',['a7','n7'],'H4','類似10件の3着内率60％'],
                'ability','ability_extra'=>['ability',$part==='ability'?['f7']:['f7','w7'],'H1','過去走を確認'],
            };
            $id='e'.($i+1);
            $h['evidence_rank_evidence_ids'][]=$id;
            $e=['family'=>$family,'evidence_id'=>$id,'source_refs'=>$refs,'dependency_group'=>'行'.($i+1),
                'interpretation'=>$text,'observation'=>$text];
            if ($family==='market') {
                $e['market_claim']=$part==='acc'?['kind'=>'ACCELERATION','metric'=>'win_odds']:['kind'=>'OTHER','metric'=>null];
                if ($part!=='acc') $e['observation']='市場比較（支持加速を根拠にしない）';
            }
            foreach($refs as $ref) $e['facts'][]=['source_ref'=>$ref,'value'=>$src[$ref]['v']];
            $h['evidence'][]=$e;
            $h['family_review'][$family]=['status'=>'SUPPORTED','source_refs'=>$refs,'evidence_ids'=>[$id],'reason'=>$text];
            if ($key!=='H4') $h['score_evidence'][$key]['source_refs']=$refs;
            if (!in_array($part,['opi','place_opi'],true)) $h['scores'][$key]=4;
        }
        // B帯先頭の⑦を維持し、末席の⑨・⑩には手を加えない。
        $h['scores']['V2']=10; $h['scores']['V5']=4;
        $h['scores']['H4']=6;
        $h['total_score']=$h['observed_sum']=array_sum($h['scores']);
        $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
        unset($h);
        $expected=$shared && $tier==='A'?'BANDS621_TIER_A_SHARED_SIGNAL':'OK';
        foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$reply) {
            $before=serialize([$f,$reply]);
            try { Tier45::$method($f,$reply,true); $actual='OK'; }
            catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
            if ($before!==serialize([$f,$reply])) throw new RuntimeException('原本が変化');
            ++$checked;
            if ($actual!==$expected) {
                ++$diff; $issues["$case $tier 期待=$expected 実際=$actual"][]="$role/$method";
            }
        }
    }
}
foreach ($issues as $key=>$values) echo "$key ".count($values)."件\n";
echo "Tier Aの元価格共有 判定 $checked 不一致 $diff\n";
exit((int)($diff!==0 || $checked!==84));
