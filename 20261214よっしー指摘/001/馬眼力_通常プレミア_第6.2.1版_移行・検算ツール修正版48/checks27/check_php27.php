<?php
declare(strict_types=1);

// php checks27/check_php27.php 展開先
// 合成の1st・2nd回答を対象に、外部の出典辞書なしで判定できる矛盾だけを検査する。
use App\Support\Baganriki\Bands621 as Check27;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks/check_mode_copy15.php';
ob_end_clean();

function verify27(array $f, array $r, string $group = 'valid', string $why = '', bool $both = true): void {
    global $tests27, $failed27;
    $packets = ['checkReply'=>$r];
    if ($both) {
        $rescue = array_intersect_key($r, array_flip(['ai_role','race_id','snapshot_hash','schema_version',
            'prompt_version','horses']));
        $rescue['rank_sources'] = array_fill_keys(['A','B','D'], null);
        $rescue['base_ranks'] = $r['band_ranks'];
        foreach ($rescue['horses'] as &$horse) unset($horse['public_candidate'], $horse['nonselect_reason']);
        unset($horse);
        $packets['checkRecovery'] = $rescue;
    }
    foreach ($packets as $method=>$answer) {
        $before = serialize([$f, $answer]);
        $got = '';
        try { Check27::$method($f, $answer); }
        catch (InvalidArgumentException $e) { $got = $e->getMessage(); }
        if ($before !== serialize([$f, $answer])) throw new RuntimeException('検査で原本が変化');
        $tests27[$group] = ($tests27[$group] ?? 0) + 1;
        if ($got !== ($why === '' ? '' : 'BANDS621_'.$why)) {
            $label = $group.'/'.$method.'/'.($got === '' ? '受理' : $got);
            $failed27[$label] = ($failed27[$label] ?? 0) + 1;
        }
    }
}

// 同じ馬に対する2種類の資料。順序が異なる対応参照や「0」と「00」の区別も正しく扱う。
function evidence27(array $row): array {
    $row['evidence'][0] += ['source_refs'=>['0','00'],
        'facts'=>[['source_ref'=>'00','value'=>3], ['source_ref'=>'0','value'=>0]],
        'observation'=>'同条件で3走', 'interpretation'=>'同条件での好走を確認'];
    $row['family_review'] = array_fill_keys(['ability','market','gap','win_place','similar_value'],
        ['status'=>'NO_SUPPORT','source_refs'=>['0'],'evidence_ids'=>[],'reason'=>'確認して支持なし']);
    $row['family_review']['ability'] =
        ['status'=>'SUPPORTED','source_refs'=>['00','0'],'evidence_ids'=>['e'],'reason'=>'条件に合う'];
    $row['family_review']['market'] =
        ['status'=>'DATA_MISSING','source_refs'=>[],'evidence_ids'=>[],'reason'=>'比較元が不足'];
    $row['score_evidence'] = array_fill_keys(array_keys($row['scores']), ['source_refs'=>['0'],'reason'=>'採点用の資料']);
    $row['counterevidence'] = [['source_refs'=>['00'],'reason'=>'反証も確認']];
    $row['rank_reason'] = $row['evidence_rank_reason'] = $row['band'] === 'REF' ? '参考区分' : '同条件を評価';
    $row['explanation'] = '同条件の成績で評価';
    if (!$row['public_candidate']) $row['nonselect_reason']['reason'] = '対象外';
    return $row;
}

$tests27 = $failed27 = [];
// 旧版との比較時のみ旧配列をそのままJSONへ渡して、空辞書・連番キーの崩れを確認する。
foreach ([[], ['0'], ['0','1'], ['1','0'], ['00','0'], ['h1_win_6'], ["\0x"]] as $keys) {
    $fields = $entries = [];
    foreach ($keys as $k) {
        $fields[$k] = 'win';
        $entries[$k] = ['v'=>'0.1','s'=>6,'h'=>[1],'p'=>[]];
    }
    $dict = ['entries'=>&$entries];
    $before = serialize([$dict,$fields]);
    $plain = Check27::prepareSourceDict($dict,$fields);
    $wire = method_exists(Check27::class,'sourceDictForJson') ? Check27::sourceDictForJson($dict,$fields) : $plain;
    $json = json_encode($wire, JSON_THROW_ON_ERROR);
    if ($before !== serialize([$dict,$fields]) || json_decode($json, true, 64, JSON_THROW_ON_ERROR) !== $plain)
        throw new RuntimeException('出典または元値が変化');
    $tests27['wire'] = ($tests27['wire'] ?? 0) + 1;
    if (!str_starts_with($json, '{"entries":{')) $failed27['wire'] = ($failed27['wire'] ?? 0) + 1;
}
foreach (['1st','2nd'] as $role) foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $state) {
    [$f,$r] = modeFixture15($role, $state);
    $f['race_id'] = $r['race_id'] = 'test27';
    $f['schema_version'] = $r['schema_version'] = 'baganriki-v041-r12-2-w2-score7-yellow-v2-bands621';
    $f['prompt_version'] = $r['prompt_version'] = $r['schema_version'].'-20261213';
    $f['snapshot_hash'] = $r['snapshot_hash'] = str_repeat('a', 64);
    $r['validation_issues'] = [['horse_no'=>17,'reason'=>'試験の診断']];
    foreach ([0,6,12,16] as $ix) $r['horses'][$ix] = evidence27($r['horses'][$ix]);
    verify27($f,$r);
    foreach (['race_id'=>'test28','snapshot_hash'=>str_repeat('b',64),'ai_role'=>$role==='1st'?'2nd':'1st',
              'schema_version'=>'older','prompt_version'=>'older'] as $k=>$v) {
        verify27($f,array_replace($r,[$k=>$v]),'copy',strtoupper($k));
    }
    foreach ([str_repeat('a',63),str_repeat('A',64),str_repeat('a',64)."\n"] as $invalid) {
        $drop = ['snapshot_hash'=>$invalid];
        verify27(array_replace($f,$drop),array_replace($r,$drop),'copy','SNAPSHOT_HASH');
    }
    foreach ([false,0,'0.1',0.1] as $scalar) {
        $x = $r;
        $x['horses'][16]['evidence'][0]['facts'][0]['value'] = $scalar;
        verify27($f,$x);
    }
    if ($r['selection_enabled']) {
        // D帯全員が根拠なしのケース。欠員理由が必要。
        $short = $r;
        foreach (['band_ranks','evidence_band_ranks','selection_ranks'] as $list) $short[$list]['D'] = [];
        $short['yellow_reviews']['D'] = ['decision'=>'NO_BOUNDARY','incumbent'=>null,'challenger'=>null];
        array_pop($short['public_candidates']);
        $short['shortfalls'][] = ['band'=>'D','requested'=>1,'eligible'=>0,'missing'=>1,'reason'=>'根拠不足'];
        foreach ([12,13,14,15] as $ix) {
            $h =& $short['horses'][$ix];
            $h['tier'] = 'C';
            $h['eligibility'] = 'NO_EVIDENCE';
            $h['evidence'] = $h['evidence_rank_evidence_ids'] = [];
            $h['rank_basis'] = 'NOT_RANKED';
            $h['public_candidate'] = false;
            $h['nonselect_reason'] = ['code'=>'NO_EVIDENCE','reason'=>'根拠なし'];
            if ($ix === 12) $h['family_review']['ability'] = $h['family_review']['market'] = $h['family_review']['gap'];
            unset($h);
        }
        verify27($f,$short);
        $short['shortfalls'][0]['reason'] = "\u{3000}";
        verify27($f,$short,'text','SHORTFALL_REASON',false);
    }
    $bad = $r;
    $bad['validation_issues'][0]['reason'] = "\t\u{200B}";
    verify27($f,$bad,'text','VALIDATION_ISSUE_REASON',false);
    $bad = $r;
    $bad['horses'][16]['nonselect_reason']['reason'] = "\u{FEFF}";
    verify27($f,$bad,'text','NONSELECT_REASON',false);
    foreach ([0,6,12,16] as $ix) {
        foreach ([
            ['family','family_review.ability.status','NO_SUPPORT','FAMILY_STATUS'],
            ['family','family_review.ability.evidence_ids',['other'],'FAMILY_IDS'],
            ['family','family_review.gap.evidence_ids',['e'],'FAMILY_IDS'],
            ['family','family_review.market.status','SUPPORTED','FAMILY_STATUS'],
            ['family','family_review.ability.source_refs',['00'],'FAMILY_REFS'],
            ['family','family_review.gap.source_refs',[],'FAMILY_REFS'],
            ['refs','evidence.0.source_refs',['0','0'],'EVIDENCE_REFS'],
            ['refs','evidence.0.facts.0.source_ref','0','EVIDENCE_FACTS'],
            ['refs','evidence.0.facts.0.source_ref','other','EVIDENCE_FACTS'],
            ['refs','evidence.0.facts.0.value',null,'EVIDENCE_FACTS'],
            ['refs','evidence.0.facts.0.value',[],'EVIDENCE_FACTS'],
            ['refs','evidence.0.facts.0.value',(object)['value'=>1],'EVIDENCE_FACTS'],
            ['refs','evidence.0.facts.0.value',INF,'EVIDENCE_FACTS'],
            ['refs','evidence.0.facts.0.value',-INF,'EVIDENCE_FACTS'],
            ['refs','evidence.0.facts.0.value',NAN,'EVIDENCE_FACTS'],
            ['refs','evidence.0.facts',[],'EVIDENCE_FACTS'],
            ['refs','evidence.0.source_refs',['0','00','1','2','3'],'EVIDENCE_REFS'],
            ['refs','score_evidence.H5.source_refs',[],'SCORE_REFS'],
            ['refs','score_evidence.H3',[],'SCORE_REFS'],
            ['refs','counterevidence.0.source_refs',["\u{3000}"],'COUNTER_REFS'],
            ['refs','counterevidence',array_fill(0,2,['source_refs'=>['0'],'reason'=>'反証']),'COUNTER_LIMIT'],
            ['text','explanation',"\u{3000}\u{200B}",'EXPLANATION'],
            ['text','rank_reason',null,'RANK_REASON'],
            ['text','evidence_rank_reason',"\u{FE0F}",'EVIDENCE_RANK_REASON'],
            ['text','score_evidence.H2.reason',' ','SCORE_REASON'],
            ['text','family_review.gap.reason',"\u{2800}",'FAMILY_REASON'],
            ['text','counterevidence.0.reason',"\r\n",'COUNTER_REASON'],
            ['text','evidence.0.observation',"\u{200B}",'OBSERVATION'],
            ['text','evidence.0.interpretation',"\u{2060}",'INTERPRETATION']
        ] as [$group,$path,$value,$error]) {
            $bad = $r;
            $field =& $bad['horses'][$ix];
            foreach (explode('.', $path) as $key) $field =& $field[$key];
            $field = $value;
            unset($field);
            verify27($f,$bad,$group,$error);
        }
        // 適格馬でも他系統が欠測なら、その項目の参照が空のままのpartialを保持できる。
        if ($ix === 16) {
            $partial = $r;
            $h =& $partial['horses'][$ix];
            $h['scores']['H2'] = $h['total_score'] = null;
            $h['score_status'] = 'partial';
            $h['observed_cap'] -= 17;
            $h['score_evidence']['H2'] = ['reason'=>'両時点の資料なし','source_refs'=>[]];
            unset($h);
            verify27($f,$partial);
        }
    }
    // 根拠なし。未評価の系統が残ればUNVERIFIED、全系統が支持なしならC。
    foreach (['C'=>'NO_EVIDENCE','UNVERIFIED'=>'UNVERIFIED'] as $tier=>$eligible) {
        $x = $r;
        $h =& $x['horses'][16];
        $h['evidence'] = [];
        $h['tier'] = $tier;
        $h['eligibility'] = $eligible;
        $h['family_review']['ability'] = $h['family_review']['gap'];
        if ($tier === 'C') $h['family_review']['market'] = $h['family_review']['gap'];
        unset($h);
        verify27($f,$x);
        $x['horses'][16]['tier'] = $tier === 'C' ? 'UNVERIFIED' : 'C';
        $x['horses'][16]['eligibility'] = $tier === 'C' ? 'UNVERIFIED' : 'NO_EVIDENCE';
        verify27($f,$x,'family','FAMILY_TIER');
    }
}
echo '判定数 ',json_encode($tests27),PHP_EOL;
if ($failed27) {
    echo '期待と不一致 ',array_sum($failed27),'件 ',json_encode($failed27,JSON_UNESCAPED_UNICODE),PHP_EOL;
    exit(1);
}
echo '正常受理・異常拒否・原本保持　合格',PHP_EOL;
