<?php
declare(strict_types=1);
// php checks34/check_flow34.php 展開先
// 通常と復旧の合成データ。旧抜粋の受理と、明細のある回答の必須欄を分けて確認する。
use App\Support\Baganriki\Bands621 as Flow34;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks31/check_reply31.php';
ob_end_clean();
require $argv[1].'/checks35/fixture35.php';
$counts34 = $errors34 = [];
function checkFlow34(string $method, array $frozen, array $reply, string $error=''): void {
    global $counts34, $errors34;
    $before = serialize([$frozen, $reply]);
    $actual = '';
    try {
        if ($method === 'checkYellowInput') Flow34::checkYellowInput($frozen, true);
        else Flow34::$method($frozen, $reply, true);
    }
    catch (InvalidArgumentException $exc) { $actual = $exc->getMessage(); }
    if (serialize([$frozen, $reply]) !== $before) throw new RuntimeException('照合元の変更');
    $label = $method.($error === '' ? '_accept' : '_reject');
    $counts34[$label] = 1 + ($counts34[$label] ?? 0);
    if ($actual !== ($error === '' ? '' : 'BANDS621_'.$error)) {
        $code = $label.'/'.($error ?: 'accept').'/'.($actual ?: 'accept');
        $errors34[$code] = 1 + ($errors34[$code] ?? 0);
    }
}

foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $state34)
foreach (['FIRM','MIXED','VOLATILE'] as $mode34)
foreach (['1st','2nd'] as $role34) {
    // 修正版35の運用検査用に凍結資料を付与。従来の3,780件の期待判定は維持。
    $records35=[];
    [$f34,$a34,$r34] = packet35($role34,$records35,$state34,$mode34);
    $f34['source_registry']=registry35($records35);
    foreach (range(1,18) as $no34) {
        $baseSource34=['scope'=>'HORSE','horse_nos'=>[$no34],'dependency_role'=>'SIGNAL','unit'=>'rank'];
        $f34['source_registry']['h'.$no34.'_rank']=['field'=>'rank','value'=>2]+$baseSource34;
        $f34['source_registry']['q'.$no34]=['field'=>'win_rank','slot_offset'=>6,'value'=>$no34]+$baseSource34;
    }
    $bare34 = array_diff_key($f34,['schema_version'=>1,'prompt_version'=>1]);
    checkFlow34('checkYellowInput',$bare34,[]);
    checkFlow34('checkYellowInput',array_diff_key($bare34,['prompt_text_revision'=>1]),[],'PROMPT_TEXT_REVISION');
    $optional34 = array_diff_key($r34,array_flip(['ai_role','schema_version','prompt_version','race_id','snapshot_hash']));
    foreach (['checkReply'=>$a34,'checkRecovery'=>$r34] as $method34=>$data34) {
        checkFlow34($method34,$f34,$data34);
        $minimal34 = $method34 === 'checkReply' ? $a34 : $optional34;
        checkFlow34($method34,$bare34,$minimal34);
        checkFlow34($method34,array_diff_key($bare34,['prompt_text_revision'=>1]),$minimal34,'PROMPT_TEXT_REVISION');
        checkFlow34($method34,array_diff_key($bare34,['snapshot_hash'=>1]),$minimal34,'SNAPSHOT_HASH');
        checkFlow34($method34,array_diff_key($f34,
            ['prompt_text_revision'=>1,'input_freeze_at'=>1,'yellow_expected_v2'=>1]),$minimal34,'PROMPT_TEXT_REVISION');

        // 全頭から説明や確認欄が消えても、残った採点資料・好走根拠を順位だけの旧抜粋と混同しない。
        $lost34 = $data34;
        foreach (['family_review','counterevidence','rank_reason','evidence_rank_reason','explanation','score_evidence'] as $field34) {
            foreach ($lost34['horses'] as &$row34) unset($row34[$field34]);
            unset($row34);
            if ($field34 === 'explanation' || $field34 === 'score_evidence')
                checkFlow34($method34,$f34,$lost34,'HORSE_FIELDS');
        }
        foreach ([0,6,12,16,17] as $i34) {
            $base34 = $data34;
            $base34['horses'][$i34]['counterevidence'][] = ['source_refs'=>['q'.($i34+1)],'reason'=>'検算用の反証'];
            checkFlow34($method34,$f34,$base34);
            foreach (['family_review'=>'FAMILY_REASON','score_evidence'=>'SCORE_REASON','counterevidence'=>'COUNTER_REASON']
                     as $group34=>$err34) {
                foreach ($base34['horses'][$i34][$group34] as $key34=>$_) {
                    $bad34 = $base34;
                    unset($bad34['horses'][$i34][$group34][$key34]['reason']);
                    checkFlow34($method34,$f34,$bad34,$err34);
                }
            }
            foreach ([['dependency_group'],['observation'],['interpretation'],['source_refs','facts']] as $drop34) {
                $bad34 = $base34;
                foreach ($drop34 as $key34) unset($bad34['horses'][$i34]['evidence'][0][$key34]);
                checkFlow34($method34,$f34,$bad34,'EVIDENCE_FIELDS');
            }
        }
    }
    foreach ($a34['horses'] as $i34=>$row34) {
        if ($row34['public_candidate']) continue;
        $bad34 = $a34;
        unset($bad34['horses'][$i34]['nonselect_reason']['reason']);
        checkFlow34('checkReply',$f34,$bad34,'NONSELECT_FIELDS');
    }
}
echo '通常・復旧の理由、根拠、識別欄 ', json_encode($counts34),' 合計 ',array_sum($counts34),
     '件、不一致 ',array_sum($errors34),'件',PHP_EOL;
if ($errors34 || array_sum($counts34)!==3780) { echo json_encode($errors34), PHP_EOL; exit(1); }
