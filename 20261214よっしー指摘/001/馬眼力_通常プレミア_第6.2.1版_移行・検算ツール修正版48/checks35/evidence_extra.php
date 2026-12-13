<?php
declare(strict_types=1);
// 実行例 php evidence_extra.php 修正版35の展開先
// 同梱の18頭の合成データと試験用の圧縮処理を利用。外部接続なし。
use App\Support\Baganriki\Bands621 as VerifyEvidence;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks34/check_evidence34.php';
ob_end_clean();
require_once __DIR__.'/fixture35.php';

function probeExtra(string $name, array $packet, array $records, bool $expected) : void {
    global $resultsExtra, $firstInputsExtra;
    [$f,$a,$r]=wireEvidence34($packet,$records);
    [$f,$a,$r]=json_decode(json_encode([$f,$a,$r],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION),true,64,JSON_THROW_ON_ERROR);
    VerifyEvidence::checkYellowInput($f,true);
    // 同じ資料を辞書と表に変換しても、両役で差がないことを確認。
    if ($f['ai_role']==='1st') $firstInputsExtra[$name]=$f;
    else VerifyEvidence::checkFrozenPair($firstInputsExtra[$name],$f,true);
    foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$data) {
        try { VerifyEvidence::$method($f,$data,true); $actual=true; $description='受理'; }
        catch (InvalidArgumentException $e) { $actual=false; $description=$e->getMessage(); }
        $result=($actual===$expected)?'OK':'NG';
        $resultsExtra[$result]++;
        echo implode("\t", [$name,$f['ai_role'],$method,$expected?'受理を期待':'拒否を期待',$description,$result]),PHP_EOL;
    }
}
$resultsExtra=['OK'=>0,'NG'=>0];
foreach (['1st','2nd'] as $roleExtra) {
    $recordsExtra=[];
    $baseExtra=packet35($roleExtra,$recordsExtra);
    foreach (range(1,18) as $nExtra) {
        $recordsExtra['h'.$nExtra.'_rank']=source33([$nExtra],2);
        $recordsExtra['q'.$nExtra]=source33([$nExtra],$nExtra,'win_rank',6);
    }
    // 支持加速。9分前だけを変更。12分前40倍・9分前35.2倍・6分前25倍は正しい加速。
    foreach ([['win_odds','odds',true],['place_min','odds',false],['past_last_3f','seconds',false]] as [$fieldExtra,$unitExtra,$expectedExtra]) {
        $seriesExtra=['t12'=>source33([12],40,'win_odds',12),
                      't9'=>['unit'=>$unitExtra]+source33([12],35.2,$fieldExtra,9),
                      't6'=>source33([12],25,'win_odds',6)];
        $exampleExtra=addClaim33($baseExtra,12,'market',$seriesExtra);
        $exampleExtra[1]['horses'][11]['score_evidence']['H2']['source_refs']=array_keys($seriesExtra);
        probeExtra('加速 9分前='.$fieldExtra,$exampleExtra,$recordsExtra+$seriesExtra,$expectedExtra);
    }
    // 断層。6番人気の上側5.1倍、7番人気の下側10.2倍が2倍の境界。親だけを変更。
    $pairExtra=['gap'=>['scope'=>'PAIR','dependency_role'=>'CONTEXT','p'=>['below','own']]
                         +source33([6,7],2.0,'W',6), 'own'=>source33([6],5.1,'win_odds',6)];
    $exampleExtra=addClaim33($baseExtra,6,'gap',$pairExtra);
    $exampleExtra[1]['horses'][5]['score_evidence']['H3']['source_refs']=array_keys($pairExtra);
    foreach ([['正常',source33([7],10.2,'win_odds',6),true],
              ['2倍未満',source33([7],10.1,'win_odds',6),false],
              ['人気で代用',source33([7],7,'win_rank',6),false]] as [$labelExtra,$lowerExtra,$expectedExtra]) {
        probeExtra('断層 '.$labelExtra,$exampleExtra,$recordsExtra+$pairExtra+['below'=>$lowerExtra],$expectedExtra);
    }
    // 最下位。固定人気の出典は常に q18 として存在。どちらの根拠欄にも同じ出典を引用。
    foreach ([['q18',true],['past_finish',false],['h18_rank',false]] as [$nameExtra,$expectedExtra]) {
        $exampleExtra=$baseExtra;
        $exampleExtra[1]['horses'][17]['score_evidence']['H3']['source_refs']=[$nameExtra];
        $exampleExtra[1]['horses'][17]['family_review']['gap']['source_refs']=[$nameExtra];
        // 同梱例で能力根拠「過去走2着」に使われた h18_rank の値を18着に変更。
        // いずれのケースも過去着順は18着、6分前の人気も18番人気。引用対象だけが異なる。
        $exampleExtra[1]['horses'][17]['evidence'][0]['facts'][0]['value']=18;
        $exampleExtra[1]['horses'][17]['evidence'][0]['observation']='過去走18着';
        $exampleExtra[1]['horses'][17]['evidence'][0]['interpretation']='過去走の着順';
        $exampleExtra[1]['horses'][17]['family_review']['ability']['reason']='過去走18着';
        $otherExtra=['past_finish'=>source33([18],18,'finish',null),
                     'h18_rank'=>['unit'=>'rank']+source33([18],18,'rank',null)];
        probeExtra('最下位 '.$nameExtra,$exampleExtra,$otherExtra+$recordsExtra,$expectedExtra);
    }
}
echo '合計 ',array_sum($resultsExtra),' 一致 ',$resultsExtra['OK'],' 不一致 ',$resultsExtra['NG'],PHP_EOL;
exit($resultsExtra['NG']?1:0);
