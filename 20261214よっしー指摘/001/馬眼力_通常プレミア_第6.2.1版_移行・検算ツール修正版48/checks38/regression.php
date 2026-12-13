<?php
declare(strict_types=1);
// php regression.php 修正版37の展開先
// 終了値 0 は全件一致、1 は想定と異なる判定あり、2 は引数不備。
// 外部通信なし。ハッシュ・本文・時刻・値は合成例。展開先からクラス定義だけを読み込む。
use App\Support\Baganriki\Bands621 as Verifier;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/php/Bands621.php';

function sample37(string $role, string $case): array {
    $trueMissing=$case==='H2_GENUINE';
    if ($trueMissing) $case='H2';
    $isFirst=$role==='1st';
    $isMissing=in_array($case,['H4','V2','H2','H3','H5'],true);
    $accelerating=str_starts_with($case,'ACCEL');
    $rev='baganriki-v041-r12-2-w2-score7-yellow-v2-bands621';
    $id=['ai_role'=>$role,'race_id'=>'SYNTHETIC-18','schema_version'=>$rev,'prompt_version'=>$rev.'-20261213',
         'snapshot_hash'=>str_repeat($isFirst?'a':'b',64)];
    $quota=['A'=>3,'B'=>3,'D'=>1];
    $roleQuota=['A'=>$isFirst?3:1]+$quota;
    $common=$id+['target_count'=>7,'selection_enabled'=>true,'quota'=>$quota,'role_quota'=>$roleQuota,
        'role_cap'=>array_sum($roleQuota),'mode'=>'MIXED','allocation_mode'=>'MIXED','mode_status'=>'CONFIRMED',
        'mode_policy_id'=>'test','learning_stage'=>'COLLECT_ONLY'];
    $at='2026-12-13T15:06:00+09:00';
    $f=$common+['N'=>18,'input_freeze_at'=>$at,'prompt_text_revision'=>'SCORE7_YELLOW_BANDS621_20261213'];
    $f['yellow_expected_v2']=['basis'=>'PREMIUM_YELLOW_ROUTED_6M_V2','race_id'=>$id['race_id'],'input_freeze_at'=>$at,
        'method_by_band'=>array_fill_keys(['A','B','D'],'CAL_3IN_ALL_V6'),'valid_counts'=>['A'=>6,'B'=>6,'D'=>4]];
    // 再計算方法は、展開先で python3 -B -c "import yellow_621 as y; print(y.project({h:h+5 for h in range(1,19)})['ranks'])"
    $ranks2=[1=>2,6,4,8,12,10,8,6,4,2,12,10,6,4,8,2,null,null];
    $ranks=['A'=>range(1,6),'B'=>range(7,12),'D'=>range(13,16)];
    $a=$common+['band_ranks'=>$ranks,'evidence_band_ranks'=>$ranks,'selection_ranks'=>$ranks,'public_candidates'=>[],
                'shortfalls'=>[],'validation_issues'=>[]];
    $r=$id+['base_ranks'=>$ranks,'rank_sources'=>array_fill_keys(['A','B','D'],null)];
    foreach(['A'=>'KEEP','B'=>$isMissing?'EVIDENCE_BASIS':'SWAP','D'=>'SWAP'] as $b=>$decision){
        $q=$roleQuota[$b];
        [$i,$j]=array_slice($ranks[$b],$q-1,2);
        $a['yellow_reviews'][$b]=['incumbent'=>$i,'challenger'=>$j,'decision'=>$decision];
        if ($decision==='SWAP') array_splice($a['selection_ranks'][$b],$q-1,2,[$j,$i]);
        array_push($a['public_candidates'],...array_slice($a['selection_ranks'][$b],0,$q));
    }
    $src=[];
    foreach(range(1,18) as $h) {
        $b=$h<=6?'A':($h<=12?'B':($h<=16?'D':'REF'));
        $f['runners'][]=['horse_no'=>$h,'win_rank'=>$h,'band'=>$b];
        $f['yellow_expected_v2']['rows'][]=['horse_no'=>$h,'win_rank'=>$h,
            'rank_x2'=>$ranks2[$h],'status'=>$b==='REF'?'UNAVAILABLE':'READY'];
        $focus=$h===7 && $accelerating;
        $w=$h+5;
        foreach([['f','finish',2,null],['w','win_odds',$w,6],['p','place_min',2,6],['u','place_max',3,6],
                 ['r','win_rank',$h,6],['t','win_odds',$focus?16:$w,9],['a','top3_rate',0,null],['n','sample_size',10,null]]
                 as [$name,$field,$v,$s]) {
            $src[$name.$h]=['f'=>$field,'v'=>$v,'s'=>$s,'scope'=>'HORSE','h'=>[$h],'dependency_role'=>'SIGNAL',
                            'source_kind'=>'RAW','p'=>[]];
        }
        if ($focus) {
            // 疑似12分値は9分値のみを親に持つ派生値であり、12分前の元オッズがない。
            $derived=$case==='ACCEL_DERIVED';
            $src['x7']=['v'=>20,'s'=>$case==='ACCEL_WRONG_SLOT'?9:12,
                        'source_kind'=>$derived?'DERIVED':'RAW','p'=>$derived?['t7']:[]]+$src['w7'];
        }
        if ($h<18) {
            $j=$h+1;
            foreach(['W'=>'w','P'=>'p'] as $name=>$prefix) {
                $src[$name.$h]=['f'=>$name,'v'=>$name==='W'?($w+1)/$w:1,'s'=>6,'scope'=>'PAIR','h'=>[$h,$j],
                    'dependency_role'=>'CONTEXT','source_kind'=>'DERIVED','p'=>[$prefix.$h,$prefix.$j]];
            }
        }
        $refs=['H1'=>["f$h"],'H2'=>$focus?['x7','t7','w7']:["t$h","w$h"],'H3'=>$h<18?["W$h","P$h"]:["r$h"],
               'H4'=>["a$h","n$h"],'H5'=>["w$h","p$h"],'V2'=>["f$h","w$h"],'V5'=>["p$h","u$h"]];
        if ($trueMissing && $h===7) {
            unset($src['t7']);
            $refs['H2']=['w7'];
        }
        $points=['H1'=>20,'H2'=>$focus?12:0,'H3'=>0,'H4'=>0,'H5'=>0,'V2'=>0,'V5'=>0];
        $missing=$h===7 && $isMissing;
        if ($missing) $points[$case]=null;
        $selected=in_array($h,$a['public_candidates'],true);
        $row=['horse_no'=>$h,'band'=>$b,'tier'=>$focus?'A':'B','eligibility'=>'ELIGIBLE','scores'=>$points,
            'score_status'=>$missing?'partial':'complete','observed_cap'=>$missing?['H4'=>75,'V2'=>76,'H2'=>69,'H3'=>74,'H5'=>80][$case]:86,
            'total_score'=>$missing?null:array_sum($points),'observed_sum'=>array_sum($points),
            'rank_basis'=>$b==='REF'?'NOT_RANKED':($isMissing&&$b==='B'?'EVIDENCE':'SCORE'),
            'rank_reason'=>$b==='REF'?'参考区分':'基礎順位を検算','evidence_rank_reason'=>$b==='REF'?'参考区分':'過去実績を比較',
            'evidence_rank_evidence_ids'=>$b==='REF'?[]:['e1'],'counterevidence'=>[],'explanation'=>'過去走で2着',
            'public_candidate'=>$selected,'nonselect_reason'=>$selected?null:['code'=>$b==='REF'?'REFERENCE_ONLY':'BAND_QUOTA','reason'=>'枠外']];
        foreach(['ability'=>'H1','market'=>'H2','gap'=>'H3','similar_value'=>'H4','win_place'=>'H5'] as $family=>$key){
            $ok=$key==='H1'||($key==='H2'&&$focus);
            $eid=$key==='H1'?'e1':'e2';
            $row['family_review'][$family]=['status'=>$ok?'SUPPORTED':'NO_SUPPORT','source_refs'=>$refs[$key],
                'evidence_ids'=>$ok?[$eid]:[],'reason'=>$ok?'支持あり':($key==='H4'?'10件で3着内率0％':'支持なし')];
            if($missing && $case===$key && $key!=='H4'){ $row['family_review'][$family]['status']='DATA_MISSING'; $row['family_review'][$family]['reason']='資料なし'; }
            if(!$ok) continue;
            $entry=['evidence_id'=>$eid,'family'=>$family,'source_refs'=>$refs[$key],'dependency_group'=>$family,
                    'observation'=>$key==='H1'?'過去走2着':'支持加速（12→9→6分）',
                    'interpretation'=>$key==='H1'?'過去の入着実績':'単勝の短縮率が拡大'];
            if ($key==='H2') $entry['market_claim']=['kind'=>'ACCELERATION','metric'=>'win_odds'];
            foreach ($refs[$key] as $ref) $entry['facts'][]=['source_ref'=>$ref,'value'=>$src[$ref]['v']];
            $row['evidence'][]=$entry;
        }
        foreach ($refs as $key=>$list)
            $row['score_evidence'][$key]=['source_refs'=>$list,'reason'=>$points[$key]===null?'資料なし':'元資料を照合'];
        $a['horses'][]=$row;
        $r['horses'][]=array_diff_key($row,['public_candidate'=>1,'nonselect_reason'=>1]);
    }
    // 実測は各スロットの時刻、その他は上限までに利用できるという合成条件で固定する。
    foreach ($src as $ref=>&$line) {
        $minute=$line['s']===12?'15:00':($line['s']===9?'15:03':'15:06');
        $line['o']=$line['a']='2026-12-13T'.$minute.':00+09:00';
        if ($line['f']==='top3_rate') $line['unit']='rate';
        elseif ($line['f']==='sample_size') $line['unit']='count';
        else $line['unit']=null;
    }
    unset($line);
    if ($isFirst) $f['source_dict']=['race_id'=>$id['race_id'],'entries'=>$src];
    else {
        $columns=['field'=>'f','value'=>'v','slot_offset'=>'s','scope'=>'scope','horse_nos'=>'h',
                  'dependency_role'=>'dependency_role','source_kind'=>'source_kind','parents'=>'p','unit'=>'unit','observed_at'=>'o','available_at'=>'a'];
        $table=['race_id'=>$id['race_id'],'columns'=>['source_ref',...array_keys($columns)]];
        foreach($src as $ref=>$source) {
            $line=[$ref];
            foreach($columns as $key) $line[]=$source[$key];
            $table['rows'][]=$line;
        }
        $f['source_table']=$table;
    }
    return [$f,$a,$r];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;

$failures=$checks=0;
$cases=['complete'=>true,'H2_GENUINE'=>true,'H4'=>false,'V2'=>false,'H2'=>false,'H3'=>false,'H5'=>false,'ACCEL_RAW'=>true,'ACCEL_WRONG_SLOT'=>false,'ACCEL_DERIVED'=>false];
if(getenv('SAMPLE37_JSON')==='1') {
    foreach (array_keys($cases) as $tag)
        foreach (['1st','2nd'] as $role)
            echo json_encode([$tag,...sample37($role,$tag)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),PHP_EOL;
    exit(0);
}
foreach ($cases as $case=>$want) {
    $one=sample37('1st',$case);
    $two=sample37('2nd',$case);
    Verifier::checkFrozenPair($one[0],$two[0],true);
    foreach ([$one,$two] as [$f,$a,$r]) {
        Verifier::checkYellowInput($f,true);
        echo $case,' ',$f['ai_role'],' 期待=',($want?'受理':'拒否'),' B帯候補=',implode(',',array_intersect($a['public_candidates'],range(7,12)));
        foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
            $error='';
            try { Verifier::$method($f,$answer,true); }
            catch (InvalidArgumentException $e) { $error=$e->getMessage(); }
            ++$checks;
            $expected = $want ? '' : (str_starts_with($case,'ACCEL') ? 'BANDS621_MARKET_TIMES' : 'BANDS621_FALSE_MISSING_'.$case);
            $match = $error === $expected;
            if (!$match) ++$failures;
            echo ' ',$method,'=',($error?:'受理'),($match?'':'【不一致】');
        }
        echo PHP_EOL;
    }
}
echo '通常・復旧の判定 ',$checks,' 件、期待と異なる判定 ',$failures,' 件',PHP_EOL;
exit($failures?1:0);
