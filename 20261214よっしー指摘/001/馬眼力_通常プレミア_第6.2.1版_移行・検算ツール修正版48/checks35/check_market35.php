<?php
declare(strict_types=1);
// 検算用。根拠・採点、出典一覧・辞書・表、両役と片役の運用用引数を別々に確認。
use App\Support\Baganriki\Bands621 as M35;
if ($argc!==2 || PHP_SAPI!=='cli') exit(2);
ob_start();
require $argv[1].'/checks34/check_evidence34.php';
ob_end_clean();
require_once __DIR__.'/fixture35.php';
$results35=$miss35=[];
function tryMarket35(string $label,string $method,array $args,string $expected=''):void {
    global $results35,$miss35;
    $actual='';
    $before=serialize($args);
    $args[]=true;
    try { M35::$method(...$args); }
    catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
    array_pop($args);
    if ($before!==serialize($args)) throw new RuntimeException('検査による入力の変更');
    $key=$method.($expected===''?'_accept':'_reject');
    $results35[$key]=1+($results35[$key]??0);
    if ($actual!==($expected===''?'':'BANDS621_'.$expected)) $miss35[]=[$label,$method,$actual,$expected];
}
function answers35(string $label, array $packet, string $error=''):void {
    [$f,$a,$r]=$packet;
    tryMarket35($label,'checkReply',[$f,$a],$error);
    tryMarket35($label,'checkRecovery',[$f,$r],$error);
}
function inputs35(string $label, array $packet, string $error=''):void {
    tryMarket35($label,'checkYellowInput',[$packet[0]],$error);
    answers35($label,$packet,$error);
}
$marketPairs35=[];
foreach (['1st','2nd'] as $ai35) {
    $src35=$records34;
    $base35=packet35($ai35,$src35);
    $x35=source33([7],10,'win_odds',9);
    $y35=source33([7],8,'win_odds',6);
    $d35=['p'=>['x','y']]+source33([7],0.2,'diff',6);
    $z35=['p'=>['d']]+source33([7],0.2,'outer',6);
    $both35=['x'=>$x35,'y'=>$y35];
    $tests35=[
        ['9・6分',$both35,[],true],
        ['横ばい',['x'=>['v'=>8]+$x35,'y'=>$y35],[],true],
        ['21・18分',['x'=>['s'=>21]+$x35,'y'=>['s'=>18]+$y35],[],true],
        ['順位',['x'=>source33([7],8,'win_rank',9),'q7'=>$src35['q7']],[],true],
        ['複勝下限',['x'=>['f'=>'place_min']+$x35,'y'=>['f'=>'place_min']+$y35],[],true],
        ['順序違いと別馬',['t'=>source33([2],2,'win_odds',12),'y'=>$y35,'x'=>$x35],[],true],
        ['直接の親',['d'=>$d35],$both35,true],
        ['間接の親',['z'=>$z35],['d'=>$d35]+$both35,true],
        ['親が1時点',['d'=>['p'=>['y']]+$d35],$both35,false],
        ['単独',['y'=>$y35],[],false],
        ['別馬',['x'=>['h'=>[8]]+$x35,'y'=>$y35],[],false],
        ['別指標',['x'=>['f'=>'place_min']+$x35,'y'=>$y35],[],false],
        ['過去走',['x'=>['f'=>'past_finish']+$x35,'y'=>$y35],[],false],
        ['同時点',['x'=>['s'=>6]+$x35,'y'=>$y35],[],false],
        ['未来時点',['x'=>['s'=>3]+$x35,'y'=>$y35],[],false],
        ['時点なし',['x'=>['s'=>null]+$x35,'y'=>$y35],[],false],
        ['別単位',['x'=>['unit'=>'sec']+$x35,'y'=>$y35],[],false],
        ['別用途',['x'=>['dependency_role'=>'CONTEXT']+$x35,'y'=>$y35],[],false],
        ['不正値',['x'=>['v'=>0.8]+$x35,'y'=>$y35],[],false],
    ];
    foreach ($tests35 as [$label35,$series35,$parents35,$pass35]) {
        $packet35=addClaim33($base35,7,'market',$series35);
        $item35=&$packet35[1]['horses'][6]['evidence'][1];
        $item35['market_claim']=['kind'=>'OTHER','metric'=>null];
        $item35['observation']='市場比較（支持加速を根拠にしない）';
        unset($item35);
        $packet35[1]['horses'][6]['score_evidence']['H2']['source_refs']=array_keys($series35);
        $built35=wireEvidence34($packet35,$src35+$series35+$parents35);
        answers35($label35,$built35,$pass35?'':'MARKET_COMPARISON');
    }
    $wire35=wireEvidence34($base35,$src35);
    inputs35('圧縮',$wire35);
    $bare35=$wire35;
    unset($bare35[0]['source_table'],$bare35[0]['source_dict']);
    inputs35('出典なし',$bare35,'SOURCE_REQUIRED');
    $empty35=$wire35;
    if ($ai35==='1st') $empty35[0]['source_dict']['entries']=[];
    else $empty35[0]['source_table']['rows']=[];
    inputs35('圧縮空',$empty35,'SOURCE_REQUIRED');
    $reg35=$bare35;
    $reg35[0]['source_registry']=[];
    inputs35('展開空',$reg35,'SOURCE_REQUIRED');
    $reg35[0]['source_registry']=registry35($src35);
    inputs35('非圧縮',$reg35);
    $double35=$wire35;
    $double35[0]['source_registry']=$reg35[0]['source_registry'];
    inputs35('一覧と圧縮出典が一致',$double35);
    $double35[0]['source_registry']['h1_rank']['value']=8;
    inputs35('圧縮前後で食い違い',$double35,'PAIR_SOURCE_VALUE');
    $list35=$reg35;
    $list35[0]['source_registry']=[];
    foreach ($reg35[0]['source_registry'] as $id35=>$record35)
        $list35[0]['source_registry'][]=['source_ref'=>$id35]+$record35;
    inputs35('非圧縮リスト',$list35);
    $bad35=$list35;
    unset($bad35[0]['source_registry'][0]['source_ref']);
    inputs35('リストの出典名なし',$bad35,'SOURCE_REF');
    $bad35=$reg35;
    $bad35[0]['source_registry']['h1_rank']['race_id']='different';
    inputs35('別レース',$bad35,'SOURCE_RACE');
    $bad35=$reg35;
    $bad35[0]['source_registry']['h1_rank']['value']=1;
    answers35('非圧縮・事実の不一致',$bad35,'FACT_VALUE');
    $bad35=$reg35;
    $bad35[0]['source_registry']['q18']['value']=17;
    inputs35('非圧縮・固定人気違い',$bad35,'SOURCE_RANK');
    foreach (['H2','H5','V2','V5'] as $key35) {
        $bad35=$wire35;
        foreach ([1,2] as $i35) $bad35[$i35]['horses'][6]['score_evidence'][$key35]['source_refs']=['q7'];
        answers35('0点の順位代用',$bad35,$key35==='H2'?'MARKET_COMPARISON':'SCORE_MATERIAL_'.$key35);
    }
    $bad35=$wire35;
    foreach ([1,2] as $i35) $bad35[$i35]['horses'][6]['score_evidence']['H2']['source_refs']=['ws7'];
    answers35('H2の採点資料だけが1時点',$bad35,'MARKET_COMPARISON');
    foreach (['H5'=>['ls7','ws7'],'V2'=>['ws7','zs7'],'V5'=>['us7','ls7']] as $score35=>$row35) {
        $bad35=$reg35;
        // H2など他の採点で使う共通価格は残し、当該欄だけ時点のない価格を引用する。
        $bad35[0]['source_registry']['undated']=['slot_offset'=>null]+$reg35[0]['source_registry'][$row35[0]];
        foreach ([1,2] as $i35)
            $bad35[$i35]['horses'][6]['score_evidence'][$score35]['source_refs']=['undated',$row35[1]];
        answers35('価格の時点未収録',$bad35,'SCORE_MATERIAL_'.$score35);
    }
    $marketPairs35[]=[$wire35[0],$reg35[0],$list35[0],$bare35[0]];
}
$unversioned35=$marketPairs35[0][0];
unset($unversioned35['schema_version'],$unversioned35['prompt_version']);
$unversioned35['prompt_text_revision']=null;
$other35=$unversioned35;
$other35['ai_role']='2nd';
tryMarket35('両役とも本文版が空','checkFrozenPair',[$unversioned35,$other35],'PROMPT_TEXT_REVISION');
foreach ($marketPairs35[0] as $i35=>$left35) foreach ($marketPairs35[1] as $j35=>$right35) {
    tryMarket35('両役の出典','checkFrozenPair',[$left35,$right35],max($i35,$j35)===3?'SOURCE_REQUIRED':'');
    if ($j35===1 && $i35<3) {
        $right35['source_registry']['h1_rank']['value']=1;
        tryMarket35('片側だけ変更','checkFrozenPair',[$left35,$right35],'PAIR_SOURCE_VALUE');
    }
}
echo '通常の市場比較・採点・運用時の出典 ',json_encode($results35),' 合計 ',array_sum($results35),' 不一致 ',count($miss35),PHP_EOL;
if ($miss35 || array_sum($results35)!==198) {echo json_encode($miss35,JSON_UNESCAPED_UNICODE),PHP_EOL;exit(1);}
