<?php
declare(strict_types=1);
// php checks33/check_flow33.php 展開先
// 両役の合成回答を使い、版の脱落、復旧時の暫定値、取消を含む統合記録を照合する。
use App\Support\Baganriki\Bands621 as Flow33;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks31/check_reply31.php';
ob_end_clean();
$counts33=$errors33=[];
function checkFlow33(string $method, array $args, string $reject=''): void {
    global $counts33,$errors33;
    $expect=$reject===''?'':'BANDS621_'.$reject;
    $snapshot=serialize($args);
    $got='';
    try { Flow33::$method(...$args); }
    catch (InvalidArgumentException $ex) { $got=$ex->getMessage(); }
    if (serialize($args)!==$snapshot) throw new RuntimeException('入力の変更');
    $label=$method.($reject===''?'_accept':'_reject');
    $counts33[$label]=1+($counts33[$label]??0);
    if ($got!==$expect) {
        $key=$label.'/'.($expect?:'accept').'/'.($got?:'accept');
        $errors33[$key]=1+($errors33[$key]??0);
    }
}
foreach (['FIRM','MIXED','VOLATILE'] as $mode33) {
    foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $state33) {
        foreach (['1st','2nd'] as $role33) {
            [$f33,$a33,$r33]=packetReply31($role33,$state33,$mode33);
            $f33['model_version']=null;
            if ($state33==='PROVISIONAL') $f33['S']=null;
            foreach (['checkReply'=>$a33, 'checkRecovery'=>$r33] as $method33=>$packet33) {
                checkFlow33($method33,[$f33,$packet33]);
                $lost33=array_diff_key($f33,['prompt_text_revision'=>true]);
                checkFlow33($method33,[$lost33,$packet33],'PROMPT_TEXT_REVISION');
                // 凍結側だけ版IDを2個とも省略できる。本文版と通常回答の版IDは保つ。
                $bare33=array_diff_key($f33,['schema_version'=>true,'prompt_version'=>true]);
                checkFlow33($method33,[$bare33,$packet33]);
                $withoutIds33=array_diff_key($packet33,array_flip(['schema_version','prompt_version','race_id','snapshot_hash']));
                checkFlow33($method33,[$bare33,$withoutIds33],$method33==='checkReply'?'SCHEMA_VERSION':'');
                foreach (['mode_status'=>'UNRESOLVED ', 'mode'=>'UNKNOWN '] as $k33=>$x33) {
                    checkFlow33($method33,[[$k33=>$x33]+$f33,[$k33=>$x33]+$packet33],strtoupper($k33));
                    checkFlow33($method33,[$f33,[$k33=>$x33]+$packet33],strtoupper($k33));
                }
                foreach ([0,6,12,16,17] as $i33) {
                    foreach (['family_review','score_evidence','counterevidence','rank_reason','evidence_rank_reason','explanation'] as $key33) {
                        $bad33=$packet33;
                        unset($bad33['horses'][$i33][$key33]);
                        checkFlow33($method33,[$f33,$bad33],'HORSE_FIELDS');
                    }
                    $bad33=$packet33;
                    $bad33['horses'][$i33]['win_rank']=$i33+1;
                    checkFlow33($method33,[$f33,$bad33],'HORSE_FIELDS');
                }
            }
            // 復旧では原本が許す省略と明示nullを維持。暫定状態は凍結側で決める。
            checkFlow33('checkRecovery',[$f33,['model_version'=>null,'S'=>null]+$r33]);
            foreach ([0,false,'モデル'] as $x33) {
                checkFlow33('checkRecovery',[$f33,['model_version'=>$x33]+$r33],'MODEL_VERSION');
                if ($state33==='PROVISIONAL') {
                    foreach ([[],['mode_status'=>$state33]] as $stateFields33) {
                        checkFlow33('checkRecovery',[$f33,['S'=>$x33]+$stateFields33+$r33],'PROVISIONAL_S');
                    }
                }
            }
        }
        // 全取消、参考馬だけ残存、全馬残存を同じ記録規則で確認する。
        [$f33,$a33]=packetReply31('1st',$state33,$mode33);
        foreach ([[],[17,18],range(1,18)] as $active33) {
            $merged33=['mode_status'=>$state33,'mode'=>$f33['mode'],'selection_enabled'=>$f33['selection_enabled'],
                'allocation_mode'=>$f33['allocation_mode'],'learning_stage'=>'COLLECT_ONLY','model_version'=>null,
                'mode_policy_id'=>'試験','public_candidates'=>count($active33)===18?$a33['public_candidates']:[],
                'fill'=>[],'shortfalls'=>[]];
            foreach (array_unique([null,$f33['allocation_mode']]) as $alloc33) {
                $args33=[$f33['runners'],$active33];
                checkFlow33('checkMerge',[...$args33,$merged33,$alloc33]);
                foreach (['model_version'=>[0,false,'モデル'], 'learning_stage'=>[null,'ACTIVE','COLLECT_ONLY '],
                          'mode_policy_id'=>['',"　","\u{200B}"]] as $k33=>$badValues33) {
                    foreach ($badValues33 as $x33)
                        checkFlow33('checkMerge',[...$args33,[$k33=>$x33]+$merged33,$alloc33],strtoupper($k33));
                }
            }
        }
    }
}
echo '通常・復旧の凍結版と全馬明細、暫定状態、統合時の学習状態 ',json_encode($counts33),' 合計 ',array_sum($counts33),
     '件、不一致 ',array_sum($errors33),'件',PHP_EOL;
if ($errors33) { echo json_encode($errors33),PHP_EOL; exit(1); }
