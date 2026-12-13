<?php
declare(strict_types=1);
// php checks31/check_reply31.php 展開先
// 凍結側の脱落・両役の同じ誤り・回答からの混入を個別に試す。全て検算用のデータ。
use App\Support\Baganriki\Bands621 as B31;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks/check_mode_copy15.php';
ob_end_clean();

$results31 = $errors31 = [];
function tryReply31(string $method, array $args, string $expected = ''): void {
    global $results31, $errors31;
    $before = serialize($args);
    $error = '';
    try { B31::$method(...$args); }
    catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
    if ($before !== serialize($args)) throw new RuntimeException('検査で原本が変化しました');
    $key = $method.($expected === '' ? '_accept' : '_reject');
    $results31[$key] = ($results31[$key] ?? 0) + 1;
    if ($error !== ($expected === '' ? '' : 'BANDS621_'.$expected)) {
        $message = $method.' expected='.$expected.' got='.($error ?: 'accepted');
        $errors31[$message] = ($errors31[$message] ?? 0) + 1;
    }
}

function packetReply31(string $role, string $state, string $mode): array {
    [$f, $a] = modeFixture15($role,$state,$mode);
    $v = 'baganriki-v041-r12-2-w2-score7-yellow-v2-bands621';
    $id = ['race_id'=>'R31','schema_version'=>$v,'prompt_version'=>$v.'-20261213',
           'snapshot_hash'=>str_repeat($role==='1st'?'a':'b',64)];
    $a += $id;
    $at = '2026-12-13T15:04:00+09:00';
    $f += $id + ['input_freeze_at'=>$at,'prompt_text_revision'=>'SCORE7_YELLOW_BANDS621_20261213'];
    $y = ['basis'=>'PREMIUM_YELLOW_ROUTED_6M_V2','race_id'=>$id['race_id'],'input_freeze_at'=>$at,
          'method_by_band'=>array_fill_keys(['A','B','D'],'CAL_3IN_ALL_V6'),
          'valid_counts'=>['A'=>6,'B'=>6,'D'=>4]];
    $r = $id + ['ai_role'=>$role, 'base_ranks'=>$a['band_ranks'],'rank_sources'=>array_fill_keys(['A','B','D'],null)];
    foreach ($a['horses'] as $i=>$h) {
        $p = $h['horse_no'];
        $y['rows'][] = ['horse_no'=>$p,'win_rank'=>$p,'status'=>$p>16?'UNAVAILABLE':'READY',
                        'rank_x2'=>$p>16 ? null : 2*(1+($p-1)%6)];
        $ref = 'h'.$p.'_rank';
        $h += ['explanation'=>'検算用','rank_reason'=>'検算用','evidence_rank_reason'=>'検算用','counterevidence'=>[]];
        $h['evidence'][0] += ['source_refs'=>[$ref], 'facts'=>[['source_ref'=>$ref,'value'=>2]],
            'observation'=>'過去走2着','interpretation'=>'入着実績','dependency_group'=>'過去走'];
        $h['family_review'] = array_fill_keys(['ability','market','gap','win_place','similar_value'],
            ['status'=>'NO_SUPPORT','source_refs'=>['q'.$p],'evidence_ids'=>[],'reason'=>'支持なし']);
        $h['family_review']['ability'] = ['status'=>'SUPPORTED','source_refs'=>[$ref],'evidence_ids'=>['e'],'reason'=>'2着'];
        $h['score_evidence'] = array_fill_keys(array_keys($h['scores']),['source_refs'=>['q'.$p],'reason'=>'検算用']);
        $h['score_evidence']['H1']['source_refs'] = [$ref];
        if (!$h['public_candidate']) $h['nonselect_reason']['reason'] = '検算用';
        $a['horses'][$i] = $h;
        $r['horses'][] = array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
    }
    $f['yellow_expected_v2'] = $y;
    return [$f, $a, $r];
}

foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $state) foreach (['FIRM','MIXED','VOLATILE'] as $mode) {
    [$one] = packetReply31('1st',$state,$mode);
    [$two] = packetReply31('2nd',$state,$mode);
    tryReply31('checkFrozenPair', [$one, $two]);
    foreach (['', "　", "\u{200b}"] as $blank) {
        $bad = ['mode_policy_id'=>$blank];
        tryReply31('checkFrozenPair', [$bad+$one,$bad+$two], 'MODE_POLICY_ID');
    }
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r] = packetReply31($role,$state,$mode);
        $without = array_diff_key($r,array_flip(['ai_role','snapshot_hash','race_id']));
        tryReply31('checkRecovery',[$f,$without]); // 復旧原本で省略できる項目
        tryReply31('checkRecovery',[$f,$r+['input_freeze_at'=>$f['input_freeze_at'],'N'=>18]]);
        foreach (['N'=>17,'input_freeze_at'=>'2026-12-13T15:10:00+09:00'] as $k=>$v)
            tryReply31('checkRecovery',[$f,$r+[$k=>$v]],strtoupper($k));
        $lost = array_diff_key($f,array_flip(['target_count','selection_enabled','role_cap','role_quota','allocation_mode','quota']));
        tryReply31('checkYellowInput',[$lost],'ENABLED');
        tryReply31('checkRecovery',[$lost,$r],'ENABLED');
        foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$data) {
            tryReply31($method,[$f,$data]);
            tryReply31($method,[['buy_recommended'=>false]+$f,$data]);
            foreach (['race_id','snapshot_hash','input_freeze_at'] as $key) {
                $in = array_diff_key($f,[$key=>1]);
                $out = $data;
                // 照合元が欠けたとき、黄色だけ利用不能と申告して検査をすり抜けない。
                if ($method==='checkReply' && $key!=='snapshot_hash') {
                    foreach ($out['yellow_reviews'] as &$rev)
                        if ($rev['decision']==='KEEP') $rev['decision']='YELLOW_UNAVAILABLE';
                    unset($rev);
                }
                tryReply31($method,[$in,$out],strtoupper($key));
            }
            foreach (['', "　","\u{200b}"] as $blank) {
                $bad = ['mode_policy_id'=>$blank];
                tryReply31($method,[$bad+$f,$bad+$data],'MODE_POLICY_ID');
            }
            foreach ([true,0,null,'false'] as $x) {
                $bad = ['buy_recommended'=>$x]+$f;
                tryReply31($method,[$bad,$data],'BUY_RECOMMENDED');
                if ($method==='checkReply') tryReply31('checkYellowInput',[$bad],'BUY_RECOMMENDED');
            }
            foreach ([0,6,12,16,17] as $i) {
                $bad=$data;
                $bad['horses'][$i]['buy_recommended']=true;
                tryReply31($method,[$f,$bad],'HORSE_FIELDS');
            }
        }
        $keys = ['schema_version','prompt_version','race_id','snapshot_hash'];
        for ($mask=1; $mask<16; ++$mask) {
            $drop=[];
            foreach ($keys as $index=>$key) if ($mask & (1<<$index)) $drop[$key]=1;
            tryReply31('checkReply',[$f,array_diff_key($a,$drop)],strtoupper(array_key_first($drop)));
        }
        foreach (['race_id','snapshot_hash','input_freeze_at'] as $k)
            tryReply31('checkRecovery',[array_diff_key($f,[$k=>1]),$without],strtoupper($k));
        foreach ([false,true,null] as $v)
            tryReply31('checkRecovery',[$f,$r+['buy_recommended'=>$v]],'RECOVERY_PUBLIC');
        $issue = ['horse_no'=>17,'severity'=>'INFO','code'=>'TEST','reason'=>'検算用','field'=>null];
        tryReply31('checkReply',[$f,['validation_issues'=>[$issue]]+$a]);
        foreach (['code','severity','field','reason'] as $k)
            tryReply31('checkReply',[$f,['validation_issues'=>[array_diff_key($issue,[$k=>1])]]+$a],'VALIDATION_ISSUE_FIELDS');
        tryReply31('checkReply',[$f,['validation_issues'=>[$issue+['free'=>1]]]+$a],'VALIDATION_ISSUE_FIELDS');
        $extra = $a;
        $extra['horses'][16]['nonselect_reason']['buy_recommended']=true;
        tryReply31('checkReply',[$f,$extra],'NONSELECT_FIELDS');
        $extra = $a;
        $extra['horses'][17]['win_rank']=18;
        tryReply31('checkReply',[$f,$extra],'HORSE_FIELDS');
        if (!$f['selection_enabled']) continue;
        // B帯の全員が根拠なし。正常な不足行を維持し、理由の抜け・余分な欄を検出。
        $short = $a;
        foreach ($short['horses'] as &$h) {
            if ($h['band']!=='B') continue;
            $h['family_review']['ability']['status']='NO_SUPPORT';
            $h['family_review']['ability']['evidence_ids']=[];
            $h['tier']='C';
            $h['eligibility']='NO_EVIDENCE';
            $h['rank_basis']='NOT_RANKED';
            $h['evidence_rank_evidence_ids']=$h['evidence']=[];
            $h['total_score']=$h['observed_sum']=$h['scores']['H1']=0;
            $h['public_candidate']=false;
            $h['nonselect_reason']=['code'=>'NO_EVIDENCE','reason'=>'根拠なし'];
        }
        unset($h);
        $short['public_candidates']=array_values(array_diff($a['public_candidates'],$a['band_ranks']['B']));
        foreach (['band_ranks','selection_ranks','evidence_band_ranks'] as $k) $short[$k]['B']=[];
        $short['yellow_reviews']['B']=['decision'=>'NO_BOUNDARY','incumbent'=>null,'challenger'=>null];
        $q=$f['role_quota']['B'];
        $missing=['band'=>'B','requested'=>$q,'eligible'=>0,'missing'=>$q,'reason'=>'適格馬なし'];
        $short['shortfalls']=[$missing];
        tryReply31('checkReply',[$f,$short]);
        foreach ([array_diff_key($missing,['reason'=>1]),$missing+['extra'=>0],
                  ['extra'=>0]+array_diff_key($missing,['reason'=>1])] as $bad)
            tryReply31('checkReply',[$f,['shortfalls'=>[$bad]]+$short],'SHORTFALL_FIELDS');
    }
}
echo json_encode($results31),' 合計 ',array_sum($results31),'件、不一致 ',array_sum($errors31),'件',PHP_EOL;
if ($errors31) { echo json_encode($errors31,JSON_UNESCAPED_UNICODE),PHP_EOL; exit(1); }
