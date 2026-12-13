<?php
declare(strict_types=1);
// php checks30/check_evidence30.php 展開先
// 両役・通常/復旧の抜粋を使い、同じ合計点でも成立しない点と出典の組合せを調べる。
use App\Support\Baganriki\Bands621 as Check30;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks/check_mode_copy15.php';
ob_end_clean();

$summary30 = $miss30 = [];
function testEvidence30(string $group, string $method, array $left, array $right, string $code=''): void {
    global $summary30,$miss30;
    $before=serialize([$left,$right]);
    $error='';
    try {
        $out=Check30::$method($left,$right);
        if ($method==='sourceDictForJson' && $code==='' && $out!==$left)
            throw new RuntimeException('辞書の変更');
    } catch (InvalidArgumentException $e) { $error=$e->getMessage(); }
    if ($before!==serialize([$left,$right])) throw new RuntimeException('原本の変更');
    $label=$group.($code===''?'_accept':'_reject');
    $summary30[$label]=1+($summary30[$label]??0);
    if ($error!==($code===''?'':'BANDS621_'.$code)) {
        $key=$group.'/'.$code.'/'.($error?:'受理');
        $miss30[$key]=1+($miss30[$key]??0);
    }
}
function bothEvidence30(array $f, array $a, string $group, string $code=''): void {
    testEvidence30($group,'checkReply',$f,$a,$code);
    $r=['horses'=>$a['horses'],'ai_role'=>$a['ai_role'],'base_ranks'=>$a['band_ranks'],
        'rank_sources'=>array_fill_keys(['A','B','D'],null)];
    foreach ($r['horses'] as &$h) unset($h['public_candidate'],$h['nonselect_reason']);
    unset($h);
    testEvidence30($group,'checkRecovery',$f,$r,$code);
}
function details30(array $h, string $ref='0', mixed $value=3): array {
    $h['family_review']=array_fill_keys(['ability','market','gap','win_place','similar_value'],
        ['status'=>'NO_SUPPORT','source_refs'=>['q'],'evidence_ids'=>[],'reason'=>'支持なし']);
    $h['family_review']['ability']=['status'=>'SUPPORTED','source_refs'=>[$ref],
        'evidence_ids'=>['e'],'reason'=>'同条件実績'];
    $h['evidence']=[['family'=>'ability','evidence_id'=>'e','dependency_group'=>'past',
        'source_refs'=>[$ref],'facts'=>[['source_ref'=>$ref,'value'=>$value]],
        'observation'=>'過去成績','interpretation'=>'能力を評価']];
    $h['score_evidence']=array_fill_keys(array_keys($h['scores']),['source_refs'=>['q'],'reason'=>'検算']);
    $h['score_evidence']['H1']['source_refs']=[$ref];
    return $h;
}
function rescore30(array $h, array $changes): array {
    $h['scores']=array_replace($h['scores'],$changes);
    $cap=0;
    foreach (['H1'=>26,'H2'=>17,'H3'=>12,'H4'=>11,'H5'=>6,'V2'=>10,'V5'=>4] as $key=>$max) {
        if ($h['scores'][$key]!==null) $cap+=$max;
        else $h['score_evidence'][$key]=['source_refs'=>[],'reason'=>'資料なし'];
    }
    $h['observed_sum']=array_sum($h['scores']);
    $h['observed_cap']=$cap;
    $h['score_status']=$cap===86?'complete':'partial';
    $h['total_score']=$cap===86?$h['observed_sum']:null;
    return $h;
}
function auto30(mixed $auto, array $entry=[], string $err=''): void {
    $wire=['field_auto'=>$auto, 'entries'=>['h2_win_6'=>$entry+['s'=>6,'v'=>4.2]]];
    testEvidence30('source','sourceDictForJson',$wire,['h2_win_6'=>'win'],$err);
}
foreach ([0, false, '不正'] as $bad) {
    auto30($bad,[],'SOURCE_DEFAULTS');
    auto30(['win'=>$bad],[],'SOURCE_DEFAULTS');
    foreach (['os'=>'o','as'=>'a'] as $key=>$explicit) {
        auto30(['win'=>[$key=>$bad]],[],'SOURCE_DEFAULTS');
        auto30(['win'=>[$key=>$bad]],[$explicit=>null]); // 未使用の時刻は調べない
    }
}
foreach ([0,-1,9,[],false,"\u{200B}"] as $bad) {
    auto30(['win'=>['d'=>$bad]],[],'SOURCE_DEPENDENCY');
    auto30(['win'=>['d'=>$bad]],['d'=>'本人']);
}
foreach ([3,'h{h}_win','0'] as $d) auto30((object)['win'=>(object)['d'=>$d]]);
foreach ([INF,-INF,NAN,"\x80"] as $v) auto30([],['v'=>$v],'SOURCE_VALUE');
foreach ([0,false,'0.1',null,1.2] as $v) auto30([],['v'=>$v]);

foreach (['1st','2nd'] as $role) foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $state) {
    [$f,$a]=modeFixture15($role,$state);
    $f['prompt_text_revision']='SCORE7_YELLOW_BANDS621_20261213';
    $f['input_freeze_at']='2026-12-13T09:00:00+09:00';
    foreach ($a['yellow_reviews'] as &$v) if ($v['decision']==='KEEP') $v['decision']='YELLOW_UNAVAILABLE';
    unset($v);
    // 同一出典の値と型。配列順や数値に見えるキーによる混同を防ぐ。
    foreach ([false,0,'0',3.2,3,3.0] as $v) {
        $x=$a;
        $x['horses'][0]=details30($x['horses'][0],'0',$v);
        $x['horses'][6]=details30($x['horses'][6],'0',$v);
        $x['horses'][12]=details30($x['horses'][12],'00',9);
        bothEvidence30($f,$x,'facts');
        $x['horses'][6]['evidence'][0]['facts'][0]['value']=$v===3?3.0:3;
        bothEvidence30($f,$x,'facts','FACT_CONFLICT');
        $x['horses']=array_reverse($x['horses']);
        bothEvidence30($f,$x,'facts','FACT_CONFLICT');
    }
    foreach ([0,6,12,16,17] as $ix) {
        $x=$a;
        $h=details30($a['horses'][$ix]);
        $x['horses'][$ix]=$h;
        bothEvidence30($f,$x,'scores');
        foreach (['H2'=>'market','H3'=>'gap','H5'=>'win_place'] as $k=>$family) {
            $x['horses'][$ix]=rescore30($h,['H1'=>19,$k=>1]);
            bothEvidence30($f,$x,'scores',$ix===17 && $k==='H3'?'GAP_SCORE':'FAMILY_SCORE_'.$k);
            $x['horses'][$ix]=$h;
            $x['horses'][$ix]['family_review'][$family]['status']='DATA_MISSING';
            bothEvidence30($f,$x,'scores','FAMILY_SCORE_'.$k);
            if ($ix>=16) {
                $x['horses'][$ix]=rescore30($x['horses'][$ix],[$k=>null]);
                bothEvidence30($f,$x,'scores');
                $x['horses'][$ix]=rescore30($h,[$k=>null]);
                bothEvidence30($f,$x,'scores','FAMILY_SCORE_'.$k);
            }
        }
        $x['horses'][$ix]=$h;
        $x['horses'][$ix]['family_review']['similar_value']['status']='DATA_MISSING';
        bothEvidence30($f,$x,'scores','FAMILY_SCORE_H4');
        if ($ix>=16) {
            $x['horses'][$ix]=rescore30($x['horses'][$ix],['H4'=>null]);
            bothEvidence30($f,$x,'scores'); // V5は複勝レンジでも採点できる
            $x['horses'][$ix]=rescore30($h,['V5'=>null]);
            bothEvidence30($f,$x,'scores','FAMILY_SCORE_V5');
            $x['horses'][$ix]=rescore30($h,['H1'=>null]);
            bothEvidence30($f,$x,'scores','FAMILY_SCORE_H1');
            $m=$x['horses'][$ix];
            $m['tier']=$m['eligibility']='UNVERIFIED';
            $m['evidence']=[];
            $m['family_review']['ability']=['status'=>'DATA_MISSING','source_refs'=>[],
                'evidence_ids'=>[],'reason'=>'資料なし'];
            $x['horses'][$ix]=$m;
            bothEvidence30($f,$x,'scores','FAMILY_SCORE_V2');
            $x['horses'][$ix]=rescore30($m,['V2'=>null]);
            bothEvidence30($f,$x,'scores');
        }
        $x['horses'][$ix]=$h;
        $x['horses'][$ix]['family_review']['gap']['source_refs']=['0'];
        $x['horses'][$ix]['score_evidence']['H3']['source_refs']=['00'];
        bothEvidence30($f,$x,'last',$ix===17?'GAP_RANK_REF':'');
        $x['horses'][$ix]['score_evidence']['H3']['source_refs'][]='0';
        bothEvidence30($f,$x,'last');
        // 順不同のfacts。4件目が非数値でも独立した3値があれば候補。
        foreach ([[[6,9,8],true], [[6,9,8,'注'],true], [[8,8,6],false],
                  [[7,7.0,7],false], [[6,9,6.0,'補助'],false]] as [$prices,$ok]) {
            $x=$a;
            $ev=['family'=>'market','evidence_id'=>'e','dependency_group'=>'market',
                'market_claim'=>['kind'=>'ACCELERATION','metric'=>'place_min'],
                'observation'=>'支持加速（12→9→6分）','interpretation'=>'支持推移'];
            foreach ($prices as $i=>$price) {
                $ev['source_refs'][]='ref'.$i;
                $ev['facts'][]=['source_ref'=>'ref'.$i,'value'=>$price];
            }
            $x['horses'][$ix]['evidence']=[$ev];
            bothEvidence30($f,$x,'odds',$ok?'':'MARKET_ODDS');
        }
    }
}
echo '試験件数 ',json_encode($summary30),' 合計 ',array_sum($summary30),PHP_EOL;
echo '不一致 ',array_sum($miss30),' ',json_encode($miss30,JSON_UNESCAPED_UNICODE),PHP_EOL;
if ($miss30) exit(1);
