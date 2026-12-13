<?php
declare(strict_types=1);
// php checks35/evidence_more.php 展開先
// 同梱の18頭の合成例。既知の異なる指標と、正本で照合する独自名・派生出典を区別する。
use App\Support\Baganriki\Bands621 as Evidence35;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks34/check_evidence34.php';
ob_end_clean();
require_once __DIR__.'/fixture35.php';

$totals35 = $miss35 = [];
function verifyEvidence35(string $label, array $packet, array $sources, string $error=''): void {
    global $totals35, $miss35;
    [$f,$a,$r]=wireEvidence34($packet,$sources);
    Evidence35::checkYellowInput($f,true);
    foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $name=>$answer) {
        $actual='';
        try { Evidence35::$name($f,$answer,true); }
        catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
        $key=$label.($error===''?'_accept':'_reject');
        $totals35[$key]=($totals35[$key]??0)+1;
        if ($actual!==($error===''?'':'BANDS621_'.$error)) {
            $why=$key.'/'.($actual?:'受理');
            $miss35[$why]=($miss35[$why]??0)+1;
        }
    }
}

foreach (['1st','2nd'] as $role35) {
    $packet35=packet35($role35,$records34);
    foreach (['win_odds','place_min','place_max'] as $metric35) {
        $prices35=[];
        foreach ([12=>40,9=>35.2,6=>25] as $slot35=>$v35) {
            $prices35['t'.$slot35]=source33([12],$v35,$metric35,$slot35);
        }
        $claim35=addClaim33($packet35,12,'market',$prices35);
        $claim35[1]['horses'][11]['evidence'][1]['market_claim']['metric']=$metric35;
        $claim35[1]['horses'][11]['score_evidence']['H2']['source_refs']=array_keys($prices35);
        foreach ($prices35 as $id35=>$s35) {
            foreach ([['past_last_3f',null],['past_finish','odds'],['sample_size',null],
                      ['OPI',null],['top3_rate',null],[$metric35,'SECOND'],[$metric35,'秒'],
                      [$metric35,'kg'],['feed_value','sec']] as [$field35,$unit35]) {
                $bad35=$prices35;
                $bad35[$id35]=['f'=>$field35,'unit'=>$unit35]+$s35;
                verifyEvidence35('market',$claim35,$records34+$bad35,'MARKET_TIMES');
            }
        }
        $alias35=array_map(fn($s)=>['f'=>'feed_'.$metric35,'unit'=>'odds']+$s,$prices35);
        verifyEvidence35('market',$claim35,$records34+$alias35);
    }
    foreach (['W'=>'win_odds','P'=>'place_min'] as $type35=>$metric35) {
        $pair35=['gap'=>['scope'=>'PAIR','dependency_role'=>'CONTEXT','p'=>['own','lower']]
                          +source33([12,13],2.0,$type35,6),
                 'own'=>source33([12],5.1,$metric35,6)];
        $claim35=addClaim33($packet35,12,'gap',$pair35);
        foreach (['win_rank','place_rank','rank','finish','past_last_3f','past_finish','sample_size'] as $field35) {
            $wrong35=['lower'=>source33([13],13,$field35,6)];
            verifyEvidence35('gap',$claim35,$records34+$pair35+$wrong35,'GAP_SUPPORT');
            $three35=$pair35;
            $three35['gap']['p'][]='q13';
            verifyEvidence35('gap',$claim35,$records34+$three35+$wrong35,'GAP_SUPPORT');
        }
        $right35=['lower'=>source33([13],10.2,$metric35,6)];
        $alias35=['lower'=>['p'=>['raw'],'unit'=>'odds']+source33([13],10.2,'feed_'.$metric35,6),
                  'raw'=>$right35['lower']];
        // 旧例は支持根拠が2倍、採点は別の2倍未満のペアを引用していた。
        // 旧回答は不整合として残し、正しい0点は根拠と同じペアで照合する。
        $linked35=$claim35;
        $linked35[1]['horses'][11]['score_evidence']['H3']['source_refs']=['gap'];
        foreach ([$three35+$right35, $pair35+$alias35] as $src35) {
            verifyEvidence35('gap_wrong_pair',$claim35,$records34+$src35,'SCORE_MATERIAL_H3');
            verifyEvidence35('gap',$linked35,$records34+$src35);
        }
    }
    // 過去の着順を使った例と、別名で登録した固定人気を使う例を区別する。
    foreach ([['past_rank','rank',false],['win_rank','seconds',false],['place_rank','rank',false],
              ['feed_win_rank','rank',true],['win_rank','rank',true]] as [$f35,$u35,$ok35]) {
        $x35=$records34;
        $x35['q18']=['f'=>$f35,'unit'=>$u35]+$x35['q18'];
        verifyEvidence35('last',$packet35,$x35,$ok35?'':'GAP_RANK_REF');
    }
}
echo json_encode($totals35),' 合計 ',array_sum($totals35),' 不一致 ',array_sum($miss35),' ',
    json_encode($miss35,JSON_UNESCAPED_UNICODE),PHP_EOL;
if ($miss35 || array_sum($totals35)!==500) exit(1);
