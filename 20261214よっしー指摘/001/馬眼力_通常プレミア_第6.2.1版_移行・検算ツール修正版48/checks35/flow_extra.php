<?php
declare(strict_types=1);
// php flow_extra.php /path/to/rev35 [--json]
// 実送信・実ハッシュは対象外。6頭の合成凍結資料で回答の出典欄と診断の整合を検査。
// 検証に使う出典は明示された原資料。間接出典で単複の組が成立する例は使わない。
use App\Support\Baganriki\Bands621 as CheckFlow;
if ($argc<2) exit(2);
require $argv[1].'/php/Bands621.php';
function flowCase(string $role, string $case): array {
    $rev='baganriki-v041-r12-2-w2-score7-yellow-v2-bands621';
    $q=['A'=>4,'B'=>0,'D'=>0];
    $id=['race_id'=>'check6','schema_version'=>$rev,'prompt_version'=>$rev.'-20261213','ai_role'=>$role,
         'snapshot_hash'=>str_repeat($role==='1st'?'a':'b',64)];
    $cfg=$id+['role_cap'=>4,'selection_enabled'=>true,'target_count'=>4,'quota'=>$q,'role_quota'=>$q,
              'mode'=>'MIXED','mode_status'=>'CONFIRMED','allocation_mode'=>'MIXED','mode_policy_id'=>'test','learning_stage'=>'COLLECT_ONLY'];
    $ranks=['A'=>range(1,6),'B'=>[],'D'=>[]];
    $empty=['incumbent'=>null,'challenger'=>null,'decision'=>'NO_BOUNDARY'];
    $f=$cfg+['N'=>6,'input_freeze_at'=>'2026-12-13T15:04:00+09:00','prompt_text_revision'=>'SCORE7_YELLOW_BANDS621_20261213'];
    $a=$cfg+['public_candidates'=>range(1,4),'shortfalls'=>[],'validation_issues'=>[],
        'band_ranks'=>$ranks,'evidence_band_ranks'=>$ranks,'selection_ranks'=>$ranks,
        'yellow_reviews'=>['A'=>['incumbent'=>4,'challenger'=>5,'decision'=>'EVIDENCE_BASIS'],'B'=>$empty,'D'=>$empty]];
    $r=$id+['base_ranks'=>$ranks,'rank_sources'=>array_fill_keys(['A','B','D'],null)];
    $f['yellow_expected_v2']=['basis'=>'PREMIUM_YELLOW_ROUTED_6M_V2','race_id'=>$f['race_id'],'input_freeze_at'=>$f['input_freeze_at'],
        'method_by_band'=>array_fill_keys(['A','B','D'],'CAL_3IN_ALL_V6'),'valid_counts'=>['A'=>6,'B'=>0,'D'=>0]];
    $records=[];
    foreach(range(1,6) as $h) {
        $f['runners'][]=['horse_no'=>$h,'win_rank'=>$h,'band'=>'A'];
        $f['yellow_expected_v2']['rows'][]=['horse_no'=>$h,'win_rank'=>$h,'rank_x2'=>[0,2,4,6,8,12,10][$h],'status'=>'READY'];
        $finish="f$h"; $win="w$h"; $min="l$h"; $max="u$h"; $rank="r$h";
        $omit=$h===6 && in_array($case,['gap_diagnosed','gap_undiagnosed'],true);
        foreach ([[$finish,'finish',2,null],[$win,'win_odds',3.0+$h,6],[$min,'place_min',1.5+0.1*$h,6],
                  [$max,'place_max',2.0+0.1*$h,6],[$rank,'win_rank',$h,6]] as [$ref,$field,$val,$slot]) {
            if ($omit && $ref===$rank) continue;
            $records[$ref]=['h'=>[$h],'s'=>$slot,'v'=>$val,'f'=>$field,'scope'=>'HORSE','dependency_role'=>'SIGNAL','p'=>[]];
        }
        if ($omit && $case==='gap_diagnosed') $a['validation_issues'][]=[
            'horse_no'=>$h,'code'=>'MISSING_RANK','severity'=>'WARNING','field'=>'scores.H3','reason'=>'最下位の固定人気の出典が未登録'];
        $eligible=$h<=4;
        $last=$h===6 && !$omit;
        $row=['horse_no'=>$h,'band'=>'A','tier'=>'A','eligibility'=>'ELIGIBLE','rank_basis'=>'EVIDENCE',
            'rank_reason'=>'過去走と単複の関係で比較','evidence_rank_reason'=>'同等のため馬番順','explanation'=>'前走2着と複勝支持',
            'evidence_rank_evidence_ids'=>['e1','e2'],'public_candidate'=>$eligible,'nonselect_reason'=>$eligible?null:['code'=>'BAND_QUOTA','reason'=>'枠外'],
            'counterevidence'=>[],'scores'=>['H1'=>13,'H2'=>null,'H3'=>$last?0:null,'H4'=>null,'H5'=>3,'V2'=>2,'V5'=>2],
            'observed_sum'=>20,'observed_cap'=>$last?58:46,'score_status'=>'partial','total_score'=>null];
        foreach ([['ability','e1',[$finish],'前走2着'],['win_place','e2',[$win,$min],'単勝に比べ複勝支持']] as [$fam,$eid,$refs,$why]){
            $facts=[]; foreach($refs as $key) $facts[]=['source_ref'=>$key,'value'=>$records[$key]['v']];
            $row['evidence'][]=['family'=>$fam,'evidence_id'=>$eid,'source_refs'=>$refs,'facts'=>$facts,'dependency_group'=>$fam,
                                'observation'=>$why,'interpretation'=>$why];
            $row['family_review'][$fam]=['status'=>'SUPPORTED','evidence_ids'=>[$eid],'source_refs'=>$refs,'reason'=>$why];
        }
        foreach(['market'=>'過去の価格なし','gap'=>'ペアまたは人気出典欠測','similar_value'=>'集計なし'] as $fam=>$why){
            $gap=$last && $fam==='gap';
            $row['family_review'][$fam]=['status'=>$gap?'NO_SUPPORT':'DATA_MISSING','evidence_ids'=>[],
                'source_refs'=>$gap?[$rank]:[],'reason'=>$gap?'最下位':$why];
        }
        $refs=['H1'=>[$finish],'H2'=>[],'H3'=>$last?[$rank]:[],'H4'=>[],'H5'=>[$win,$min],'V2'=>[$finish,$win],'V5'=>[$min,$max]];
        if ($h===4) {
            if ($case==='H5_place_only') $refs['H5']=[$min,$max];
            if ($case==='V2_no_price') $refs['V2']=[$finish];
            if ($case==='V5_lower_only') $refs['V5']=[$min];
            if ($case==='H5_other_horse') $refs['H5']=['w5','l5'];
            if ($case==='H5_empty') $refs['H5']=[];
        }
        $reasons=['H1'=>'前走2着','H2'=>'時系列なし','H3'=>$last?'最下位':'出典不足','H4'=>'集計なし','H5'=>'単複の支持差','V2'=>'前走と単勝を照合','V5'=>'複勝幅を照合'];
        foreach($refs as $key=>$list) $row['score_evidence'][$key]=['source_refs'=>$list,'reason'=>$reasons[$key]];
        $a['horses'][]=$row;
        $r['horses'][]=array_diff_key($row,['public_candidate'=>1,'nonselect_reason'=>1]);
    }
    if ($role==='1st') $f['source_dict']=['race_id'=>$f['race_id'],'entries'=>$records];
    else {
        $tab=['race_id'=>$f['race_id'],'columns'=>['source_ref','horse_nos','slot_offset','value','field','scope','dependency_role','parents']];
        foreach($records as $key=>$src) $tab['rows'][]=[$key,...array_values($src)];
        $f['source_table']=$tab;
    }
    return [$f,$a,$r];
}
$all=[]; $counts=['expected_pass'=>0,'expected_reject'=>0,'unexpected_pass'=>0,'unexpected_reject'=>0];
foreach (['normal','gap_diagnosed','H5_empty','H5_other_horse','H5_place_only','V2_no_price','V5_lower_only','gap_undiagnosed'] as $case) {
    [$left]=flowCase('1st',$case); [$right]=flowCase('2nd',$case);
    CheckFlow::checkFrozenPair($left,$right,true);
    foreach(['1st','2nd'] as $role) {
        [$f,$a,$r]=flowCase($role,$case);
        CheckFlow::checkYellowInput($f,true);
        foreach(['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$out) {
            if ($method==='checkRecovery' && str_starts_with($case,'gap_')) continue;
            $expect=in_array($case,['normal','gap_diagnosed'],true);
            $err=''; $before=serialize([$f,$out]);
            try { CheckFlow::$method($f,$out,true); }
            catch(InvalidArgumentException $e) { $err=$e->getMessage(); }
            if (serialize([$f,$out])!==$before) throw new RuntimeException('原本が変化');
            $ok=$err==='';
            $key=($ok===$expect?'expected_':'unexpected_').($ok?'pass':'reject');
            ++$counts[$key];
            if (($argv[2]??null)==='--json') $all[]=[$case,$role,$method,$key,$out];
            else echo "$case $role $method $key $err\n";
        }
    }
}
if (($argv[2]??null)==='--json') {echo json_encode($all,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit(0);}
echo json_encode($counts),PHP_EOL;
exit($counts['unexpected_pass']+$counts['unexpected_reject']>0?1:0);
