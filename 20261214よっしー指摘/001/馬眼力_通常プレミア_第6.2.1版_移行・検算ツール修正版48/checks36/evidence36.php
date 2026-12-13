<?php
declare(strict_types=1);
// 1stの辞書・2ndの表を使用。各確認欄、採点、好走根拠の資料は別々に変える。
use App\Support\Baganriki\Bands621 as Proof36;
if ($argc !== 2 || PHP_SAPI !== 'cli') exit(2);
ob_start();
require $argv[1].'/checks34/check_evidence34.php';
ob_end_clean();
require_once __DIR__.'/../checks35/fixture35.php';
$errors36 = $counts36 = [];
function probe36(string $case, array $packet, array $sources, string $error=''): void {
    global $counts36,$errors36;
    [$f,$a,$r]=wireEvidence34($packet,$sources);
    Proof36::checkYellowInput($f,true);
    foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
        $want = $error === '' ? '' : 'BANDS621_'.$error;
        $actual = '';
        $snapshot=serialize([$f,$answer]);
        try { Proof36::$method($f,$answer,true); }
        catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
        if (serialize([$f,$answer])!==$snapshot) throw new RuntimeException('検査で原本が変化');
        $label=$method.($error===''?'_accept':'_reject');
        $counts36[$label]=($counts36[$label]??0)+1;
        if ($actual!==$want) {
            $key=$case.'/'.$error.'/'.($actual?:'受理');
            $errors36[$key]=($errors36[$key]??0)+1;
        }
    }
}
foreach (['1st','2nd'] as $role36) {
    $src36=$records34;
    $base36=packet35($role36,$src36);
    foreach ([
        'zero'=>['sample_size',0], 'fraction'=>['sample_size',1.5], 'countText'=>['sample_size','9'],
        'rateBad'=>['similar_top3_rate',1.1,'ratio'], 'percent'=>['similar_top5_rate',100,'percent'],
        'unitBad'=>['top3_rate',0.5,'odds'], 'percentBad'=>['similar_top5_rate',101,'percent'],
        'ratio'=>['top5_rate',1,'ratio'], 'zeroFinish'=>['finish',0], 'decimalFinish'=>['past_finish',1.5],
        'validFinish'=>['past_finish',20,'rank'], 'ratePast'=>['past_top3_rate',0.65,'rate'],
        'pastBad'=>['past_top5_rate',1.1,'ratio'], 'bad3f'=>['past_last_3f',36.0,'kg'],
        'good3f'=>['past_last_3f',36.0,'seconds'], 'opi'=>['raw_opi',1.2,null,6],
        'inverted'=>['place_max',1.8,'odds',6], 'early'=>['place_min',3.2,'odds',9],
        'late'=>['place_min',2.3,'odds',3], 'prev'=>['place_min',4.0,'odds',12],
        'earlierWin'=>['win_odds',16,'odds',12],
    ] as $name36=>$data36) {
        $src36[$name36]=['unit'=>$data36[2]??null]+source33([7],$data36[1],$data36[0],$data36[3]??null);
    }
    $src36['joint']=['p'=>['rts7','ns7']]+source33([7],0,'verified_aggregate');
    $src36['half']=['p'=>['rts7']]+source33([7],0,'partial_aggregate');
    $src36['context']=['scope'=>'COHORT','ah'=>[7,8],'dependency_role'=>'CONTEXT']+source33([],0,'similar_top3_rate');
    $src36['sample']=['scope'=>'COHORT','ah'=>[7,8],'dependency_role'=>'CONTEXT']+source33([],7,'denominator');
    $src36['other']=['ah'=>[6,8]]+$src36['sample'];
    $rates36=[['rts7 ns7','percent ns7','ratio ns7','joint','context sample'],
              ['q7','rts7','ns7','rts7 zero','rts7 fraction','rts7 countText','rateBad ns7',
               'unitBad ns7','percentBad ns7','rts7 ns8','context other','half']];
    $cases36=[
        'H1'=>[['zs7','validFinish','good3f','ratePast','zeroFinish zs7'],
               ['q7','ws7','zeroFinish','decimalFinish','bad3f','pastBad']],
        'H4'=>[$rates36[0],[...$rates36[1],'ls7 us7','opi']],
        'H5'=>[['ws7 ls7 us7','ws7 ls7 inverted ts7 early'],['ws7 ls7 inverted']],
        'V2'=>[['validFinish ws7','zs7 ls7 us7','zs7 ws7 ls7 inverted','zs7 opi'],
               ['zs7 ls7 inverted','zeroFinish ws7','decimalFinish ws7','pastBad ws7','bad3f ws7']],
        'V5'=>[[...$rates36[0],'ls7 inverted rts7 ns7'],$rates36[1]],
        'market'=>[['ts7 ws7','ls7 early','ls7 inverted early prev'],['ws7','ls7 late','ls7 inverted early','ws7 ls7']],
        'win_place'=>[['ws7 ls7','ws7 us7'],['ws7','ls7 us7','ws7 ls7 inverted']],
        'similar_value'=>[[...$rates36[0],'opi'],[...$rates36[1],'ls7 us7']],
    ];
    foreach ($cases36 as $key36=>$groups36) foreach ($groups36 as $bad36=>$choices36)
    foreach ($choices36 as $choice36) {
        $pkt36=$base36;
        $family36=['market'=>'H2','win_place'=>'H5','similar_value'=>'SIMILAR'];
        $group36=isset($family36[$key36])?'family_review':'score_evidence';
        $pkt36[1]['horses'][6][$group36][$key36]['source_refs']=explode(' ',$choice36);
        $err36=$key36==='market'?'MARKET_COMPARISON':'SCORE_MATERIAL_'.($family36[$key36]??$key36);
        probe36($key36.' '.$choice36,$pkt36,$src36,$bad36?$err36:'');
    }
    // 率または母数が欠ける場合、H4の欠測とV5の複勝幅による既知点を両立できる。
    $missing36=$base36;
    $row36=&$missing36[1]['horses'][16]; // REFも全頭評価し、帯の順位方式には影響を与えない。
    $row36['scores']['H4']=$row36['total_score']=null;
    $row36['score_status']='partial';
    $row36['observed_cap']=75;
    $row36['score_evidence']['H4']=['source_refs'=>['rts17'],'reason'=>'母数の資料なし'];
    $row36['family_review']['similar_value']=['source_refs'=>['rts17'],'reason'=>'母数の資料なし',
                                             'status'=>'DATA_MISSING','evidence_ids'=>[]];
    unset($row36);
    $few36=$src36;
    unset($few36['ns17']);
    probe36('母数なし',$missing36,$few36);
    foreach (['win_place'=>['H5',['ws7 ls7','ws7','ls7 us7']],
              'similar_value'=>['SIMILAR',['rts7 ns7','rts7','ns7']]] as $fam36=>[$code36,$choices36]) {
        foreach ($choices36 as $i36=>$choice36) {
            $selected36=array_intersect_key($src36,array_flip(explode(' ',$choice36)));
            $pkt36=addClaim33($base36,7,$fam36,$selected36);
            probe36('支持 '.$fam36.' '.$choice36,$pkt36,$src36,$i36?'SCORE_MATERIAL_'.$code36:'');
        }
    }
    foreach (['prev early ls7','prev early ls7 inverted'] as $i36=>$choice36) {
        $selected36=array_intersect_key($src36,array_flip(explode(' ',$choice36)));
        $pkt36=addClaim33($base36,7,'market',$selected36);
        $pkt36[1]['horses'][6]['evidence'][1]['market_claim']['metric']='place_min';
        probe36('加速 '.$choice36,$pkt36,$src36,$i36?'MARKET_TIMES':'');
    }
    // H2・市場根拠で単勝比較は維持。複勝の別時点が有効なら比較できる。
    foreach (['early ls7','early ls7 inverted prev','early ls7 inverted','ts7 ws7 ls7 inverted'] as $i36=>$choice36) {
        $refs36=explode(' ',$choice36);
        $part36=$base36;
        $part36[1]['horses'][6]['score_evidence']['H2']['source_refs']=$refs36;
        $error36=$i36===2?'MARKET_COMPARISON':'';
        probe36('H2 '.$choice36,$part36,$src36,$error36);
        $pkt36=addClaim33($base36,7,'market',array_intersect_key($src36,array_flip($refs36)));
        $pkt36[1]['horses'][6]['evidence'][1]['market_claim']=['kind'=>'OTHER','metric'=>null];
        $pkt36[1]['horses'][6]['evidence'][1]['observation']='市場比較（支持加速を根拠にしない）';
        probe36('支持 market '.$choice36,$pkt36,$src36,$error36);
    }
    // 断層の上側か下側に逆転が明示されていればPは無効。正しいWは別に扱う。
    $src36['lower']=source33([8],4,'place_min',6);
    $src36['lowerHigh']=source33([8],3.9,'place_max',6);
    $src36['lowerWin']=source33([8],24,'win_odds',6);
    foreach ([['P','ls7','lower'],['W','ws7','lowerWin']] as [$type36,$top36,$low36]) {
        $src36[$type36]=['scope'=>'PAIR','dependency_role'=>'CONTEXT','p'=>[$top36,$low36]]
            +source33([7,8],2.0,$type36,6);
    }
    foreach (['P ls7','P ls7 inverted','P ls7','W ws7 ls7 inverted'] as $i36=>$choice36) {
        $gap36=$src36;
        if ($i36===2) $gap36['P']['p'][]='lowerHigh';
        $selected36=array_intersect_key($gap36,array_flip(explode(' ',$choice36)));
        $pkt36=addClaim33($base36,7,'gap',$selected36);
        $pkt36[1]['horses'][6]['score_evidence']['H3']['source_refs']=array_keys($selected36);
        probe36('断層 '.$i36,$pkt36,$gap36,in_array($i36,[1,2],true)?'GAP_SUPPORT':'');
    }
}
echo '採点・資料・複勝上下限 ',json_encode($counts36),' 合計 ',array_sum($counts36),' 不一致 ',array_sum($errors36),PHP_EOL;
if ($errors36 || array_sum($counts36)!==448) { echo json_encode($errors36, JSON_UNESCAPED_UNICODE),PHP_EOL; exit(1); }
