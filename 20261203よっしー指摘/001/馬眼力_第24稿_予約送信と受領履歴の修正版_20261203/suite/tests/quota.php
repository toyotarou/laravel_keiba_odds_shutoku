<?php
/* Run with php tests/quota.php [directory containing the patched PHP files]. */
namespace App\Http\Controllers { class Controller {} }
namespace {
use App\Http\Controllers\Api\{AiController, BaganrikiAnswer, BaganrikiCandidateSelection, BaganrikiHistoryQuota, BaganrikiPrompt, BaganrikiPublishedRead};

$work = realpath($argv[1] ?? __DIR__ . '/../work');
if ($work === false) { throw new \RuntimeException('Source directory required'); }
spl_autoload_register(static function ($class) use ($work) {
    $path = $work . '/' . basename(str_replace('\\', '/', $class)) . '.php';
    if (is_file($path)) { require_once $path; }
});
$config = getenv('BAGANRIKI_PREDICTION_EXPECTED_DIR');
if (!is_file(($config ?: '') . '/config/contract.json')) {
    $config = sys_get_temp_dir() . '/baganriki-quota-' . bin2hex(random_bytes(8));
    mkdir($config . '/config', 0700, true);
    if (!copy($work . '/contract.json', $config . '/config/contract.json')) { throw new \RuntimeException('contract.json required'); }
    putenv('BAGANRIKI_PREDICTION_EXPECTED_DIR=' . $config);
    register_shutdown_function(static function () use ($config) {
        unlink($config . '/config/contract.json'); rmdir($config . '/config'); rmdir($config);
    });
}
class Schema { public static function hasTable($table) { return isset(DB::$tables[$table]); } }
class DB {
    public static $tables = [];
    public static $failRevisionOnRead = 0;
    public static $failNextTable = null;
    public static function table($name) {
        if ($name === self::$failNextTable) { self::$failNextTable=null; throw new \RuntimeException('Transient read error'); }
        return new QuotaQuery(self::$tables[$name] ?? []);
    }
}
class QuotaQuery {
    public function __construct(private array $rows) {}
    public function where($key, $value) {
        $this->rows = array_values(array_filter($this->rows, static fn($r) => (string)($r->$key ?? '') === (string)$value));
        return $this;
    }
    public function orderBy($key) { usort($this->rows, static fn($a,$b) => $a->$key <=> $b->$key); return $this; }
    public function exists() { return $this->rows !== []; }
    public function first($columns = null) { return isset($this->rows[0]) ? clone $this->rows[0] : null; }
    public function value($key) {
        if ($key === 'response_revision' && DB::$failRevisionOnRead > 0 && --DB::$failRevisionOnRead === 0) {
            throw new \RuntimeException('Simulated unavailable response revision');
        }
        return $this->rows[0]->$key ?? null;
    }
    public function get($columns = null) { return $this->rows; }
}
$assertions = 0;
function eq($expected, $actual, string $label) {
    global $assertions;
    if ($actual !== $expected) { throw new \RuntimeException($label . ': ' . json_encode([$expected,$actual], JSON_UNESCAPED_UNICODE)); }
    ++$assertions;
}
$q = ['A'=>3,'B'=>2,'D'=>0];
$frozen = ['A'=>3,'B'=>2,'D'=>1];
$runners = [];
foreach (range(1,14) as $n) { $runners[] = ['horse_no'=>$n,'win_rank'=>$n,'band'=>$n<=6?'A':($n<=10?'B':'D')]; }
$common = ['race_id'=>'20261128-5-05-7-1','prompt_version'=>BaganrikiCandidateSelection::VERSION,
    'N'=>14,'target_count'=>6,'allocation_mode'=>'MIXED','selection_enabled'=>true,'quota'=>$frozen,
    'time_contract'=>['sales_close_at'=>'2026-11-28T09:59:00+09:00'],'runners'=>$runners];
$raw = json_encode($common);
$snap = (object)['id'=>24,'generation'=>0,'race_id'=>$common['race_id'],'release_version'=>$common['prompt_version'],
    'common_json'=>$raw,'snapshot_hash'=>hash('sha256',$raw),'frozen_nums'=>json_encode(range(1,14)),
    'input_json_1st'=>$raw,'quota_1st'=>json_encode($frozen),'sales_close_at'=>'2026-11-28 09:59:00'];
$rows = [];
foreach ([1,2,3,7,9] as $n) { $rows[] = ['horse_no'=>$n,'band'=>$n<=6?'A':'B','bonus'=>0]; }
$intentData = ['snapshot_hash'=>$snap->snapshot_hash,'quota'=>$q,'candidates'=>$rows,'revisions'=>['state'=>1,'response'=>1]];
$digest = hash('sha256',BaganrikiPrompt::canonical($intentData));
$id = 'pub-'.$snap->race_id.'-0-'.substr($digest,0,12);
$intent = (object)['id'=>32,'snapshot_id'=>24,'publication_id'=>$id,'intent_hash'=>$digest,'state'=>'COMMITTED',
    'read_state_revision'=>1,'read_response_revision'=>1,'read_publication_revision'=>0];
$pub = (object)['snapshot_id'=>24,'intent_id'=>32,'publication_id'=>$id,'published_at'=>'2026-11-28 09:55:20',
    'publication_target_count'=>'5','publication_quota'=>json_encode($q),'candidates'=>json_encode($rows),'active_count'=>13,
    'used_state_revision'=>1,'used_response_revision'=>1,'shortfalls'=>'[]',
    'evidence'=>json_encode(['cancelled'=>[8],'shortfalls'=>[],'fill'=>[],'actual_quota'=>$q])];
$live = (object)['snapshot_id'=>24,'latest_publication_id'=>$id,'publication_revision'=>1,'state_revision'=>2,
    'response_revision'=>1,'active_count'=>12,'cancellations'=>'[8,9]'];
function change($before,$after,$rev) {
    global $snap;
    return (object)['snapshot_id'=>24,'race_id'=>$snap->race_id,'kind'=>'R122_LIVE_APPLIED',
        'old_revision'=>$rev-1,'new_revision'=>$rev,'diagnostics'=>json_encode(['cancellations'=>['前'=>$before,'後'=>$after]])];
}
DB::$tables = ['baganriki_snapshots'=>[$snap],'baganriki_publications'=>[$pub],'baganriki_live_states'=>[$live],
    'baganriki_publication_intents'=>[$intent],'baganriki_audit_events'=>[change([],[8],1),change([8],[8,9],2)]];
$known = ['quota'=>$q,'target'=>5]; $targetOnly = ['quota'=>null,'target'=>5]; $unknown = ['quota'=>null,'target'=>null];
eq($known,BaganrikiHistoryQuota::resolve($snap,$pub),'complete saved allocation');
$cacheable=true; DB::$failNextTable='baganriki_publication_intents';
eq($targetOnly,BaganrikiHistoryQuota::resolve($snap,$pub,$cacheable),'a temporarily unavailable intent preserves the recorded target');
eq(false,$cacheable,'do not cache the transiently incomplete quota');
$originalEvidence=$pub->evidence;
$pub->evidence=null; $pub->publication_quota='{"A":2,"B":2,"D":1}';
eq($known,BaganrikiHistoryQuota::resolve($snap,$pub),'same total, wrong bands: confirm linked hash and recover original allocation');
$rename=$snap->release_version; $snap->release_version='archived-release';
eq($targetOnly,BaganrikiHistoryQuota::resolve($snap,$pub),'unregistered rule cannot recover same-total mismatch');
$pub->publication_quota=json_encode($q);
eq($known,BaganrikiHistoryQuota::resolve($snap,$pub),'unregistered rule can read the exact normalized allocation bound to the intent');
$snap->release_version=$rename; $pub->evidence=$originalEvidence;
foreach ([null,'{"A":3}','{"A":3,"B":2,"D":1}'] as $damaged) {
    $pub->publication_quota = $damaged;
    eq($known,BaganrikiHistoryQuota::resolve($snap,$pub),'authenticated original revision');
    eq($damaged,$pub->publication_quota,'read-only');
}
$pub->publication_quota = null; $pub->publication_target_count = 6;
eq($known,BaganrikiHistoryQuota::resolve($snap,$pub),'tampered target independently restored');
$pub->publication_target_count = 5;
try { BaganrikiPublishedRead::load($snap,$live,$intent); throw new \RuntimeException('strict read accepted a missing quota'); }
catch (\InvalidArgumentException $error) { eq('PUBLICATION_DATA_INVALID',$error->getMessage(),'normal verification stays strict'); }
$events = DB::$tables['baganriki_audit_events'];
DB::$tables['baganriki_audit_events'] = [$events[1]];
eq($targetOnly,BaganrikiHistoryQuota::resolve($snap,$pub),'missing applied-revision evidence');
DB::$tables['baganriki_audit_events'] = $events;
$intent->intent_hash = str_repeat('0',64);
eq($targetOnly,BaganrikiHistoryQuota::resolve($snap,$pub),'unrelated intent hash');
$intent->intent_hash = $digest;
$legacy = clone $snap; $legacy->release_version = 'older';
eq($targetOnly,BaganrikiHistoryQuota::resolve($legacy,$pub),'other version cannot reconstruct');
unset($pub->intent_id); // Older unlinked records only have the stored target and quota.
$pub->publication_quota = '[3,2,0]';
eq($known,BaganrikiHistoryQuota::resolve($legacy,$pub),'complete legacy array');
$pub->publication_quota = '{"A":3,"B":2,"D":1}';
eq($unknown,BaganrikiHistoryQuota::resolve($legacy,$pub),'conflicting complete map and target');
$pub->publication_quota = '{"A":3}';
eq($targetOnly,BaganrikiHistoryQuota::resolve($legacy,$pub),'partial is not zero in omitted bands');
$pub->publication_target_count = 4;
eq($unknown,BaganrikiHistoryQuota::resolve($legacy,$pub),'published count includes later-cancelled number 9');
$pub->publication_target_count = null;
eq($unknown,BaganrikiHistoryQuota::resolve($legacy,$pub),'missing target and bands');
$pub->publication_target_count = 0; $pub->publication_quota='[0,0,0]'; $pub->candidates='[]';
$pub->evidence=null;
eq(['quota'=>['A'=>0,'B'=>0,'D'=>0],'target'=>0],BaganrikiHistoryQuota::resolve($legacy,$pub),'known zero is distinct');
$pub->candidates='{}';
eq($unknown,BaganrikiHistoryQuota::resolve($legacy,$pub),'malformed list cannot imply zero');
$pub->publication_target_count=5; $pub->publication_quota=json_encode($q); $pub->candidates=json_encode($rows);
$pub->evidence='{"actual_quota":"broken","fill":[]}';
eq($targetOnly,BaganrikiHistoryQuota::resolve($legacy,$pub),'malformed fill evidence');
$pub->evidence=null;
$other = clone $pub; $other->snapshot_id++;
eq($unknown,BaganrikiHistoryQuota::resolve($snap,$other),'another frozen snapshot');
$impossible = clone $pub; $impossible->active_count=4;
eq($unknown,BaganrikiHistoryQuota::resolve($legacy,$impossible),'target cannot exceed original active count');
$pub->publication_quota = null;
$pub->intent_id=32;
$controller = (new \ReflectionClass(AiController::class))->newInstanceWithoutConstructor();
$render = new \ReflectionMethod(AiController::class,'predictionPublishedAnswer');
$render->setAccessible(true);
$view = static function ($s, $p, $cancelled) use ($controller, $render) {
    return $render->invoke($controller,$s,$p,$cancelled,'2026-11-28',5,'05',7,1)['second'];
};
$atPublication = $view($snap,$pub,[8]);
eq(5,$atPublication['prediction']['target_count'],'rendered recovered target');
eq(0,$atPublication['prediction']['filled'],'frozen sixth reference not appended');
eq([1,2,3,7,9],array_column($atPublication['merged_horses'],'num'),'published horses');
$afterWithdrawal = $view($snap,$pub,[8,9]);
eq(5,$afterWithdrawal['prediction']['target_count'],'target stays at publication revision');
$visible = array_filter($afterWithdrawal['merged_horses'],static fn($horse) => !($horse['fill_slot'] ?? false));
eq([1,2,3,7],array_values(array_column($visible,'num')),'remaining formal horses');
eq(false,in_array(9,array_column($afterWithdrawal['merged_horses'],'num'),true),'withdrawn number cannot reappear as reference');
$pub->publication_quota = '{"A":3}';
$onlyTarget = $view($legacy,$pub,[8,9]);
eq([5,null,0,null],[$onlyTarget['prediction']['target_count'],$onlyTarget['prediction']['publication_quota'],
    $onlyTarget['prediction']['filled'],$onlyTarget['prediction']['fill_status']],'target-only metadata');
eq([1,2,3,7],array_column($onlyTarget['merged_horses'],'num'),'target-only display keeps official list');

// Reference vacancies are explained with the bands and sort key actually used for this horse.
$shortQuota = ['A'=>0,'B'=>1,'D'=>1];
unset($pub->intent_id); // A separate compact publication for the reference-order fixtures.
$pub->publication_quota=json_encode($shortQuota); $pub->publication_target_count=2;
$pub->candidates=json_encode([['horse_no'=>7,'band'=>'B','bonus'=>0]]);
$pub->evidence=json_encode(['rank_source'=>['2nd'=>['B'=>'RESPONSE']]]);
$cancelD=range(11,14);
$ranked = new class extends AiController {
    public string $savedSource = 'RESPONSE';
    public function __construct() {}
    public function acceptedHorsesOf(int $sid,string $role):array {
        return ['ok'=>$role==='2nd','complete'=>true,'merged'=>[]];
    }
    public function markResponseUsed(int $sid,string $role,array $accepted):array {
        return ['band_ranks'=>['B'=>[9,8,10]],'rank_source'=>['B'=>$this->savedSource]];
    }
};
foreach (['RESPONSE'=>'2ndの検証済み帯内順位','PREVIOUS'=>'2ndの検証済み初回順位','PREVIOUS_KEPT'=>'2ndの検証済み初回順位',
          'EVIDENCE_RANK'=>'2ndの検証済み根拠順位','EXPLICIT_FALLBACK'=>'検証済みの代替順位'] as $source=>$label) {
    $ranked->savedSource=$source; $pub->evidence=json_encode(['rank_source'=>['2nd'=>['B'=>$source]]]);
    $ref=$render->invoke($ranked,$snap,$pub,$cancelD,'2026-11-28',5,'05',7,1)['second']['merged_horses'][1];
    eq(9,$ref['num'],'cross-band horse follows '.$source);
    eq(true,str_contains($ref['reason'],'D帯に参考表示できる馬が残っていないため、B帯の9番を'.$label.'で選びました。'),'accurate '.$source);
    eq(true,$ref['fill_slot'],'reference remains outside formal list');
}
$live->response_revision++;
$ref=$render->invoke($ranked,$snap,$pub,$cancelD,'2026-11-28',5,'05',7,1)['second']['merged_horses'][1];
eq(8,$ref['num'],'future response cannot rank a previous publication');
eq(true,str_contains($ref['reason'],'B帯の8番を6分前単勝人気順'),'source switches with actual order');
$live->response_revision--;
DB::$failRevisionOnRead=2;
$unconfirmedRank=$render->invoke($ranked,$snap,$pub,$cancelD,'2026-11-28',5,'05',7,1)['second']['merged_horses'];
eq([7,8],array_column($unconfirmedRank,'num'),'unavailable second revision read preserves formal horse and degrades reference order');
eq([['num'=>8,'band'=>'B']],AiController::predictionFillRows($common,$shortQuota,[['num'=>7,'band'=>'B']],$cancelD),'compatibility of existing fill API');
$post=$view($snap,$pub,[7]);
eq('公開候補は全馬取消・除外となりました（元の馬番 7）。',$post['prediction']['zero_candidate_reason'],'after-publication withdrawal');
eq(0,$post['prediction']['regular_count'],'references cannot become official');
function zeroProof($nos) {
    return ['category'=>$nos ? 'ALL_ELIGIBLE_WITHDRAWN_BEFORE_PUBLICATION':'EVALUATED_NO_ELIGIBLE',
        'complete'=>true,'eligible_by_role'=>['1st'=>$nos,'2nd'=>$nos],'eligible_nos'=>$nos,'eligible_count'=>count($nos),
        'withdrawn_eligible_nos'=>$nos,'withdrawn_eligible_count'=>count($nos),'active_eligible_nos'=>[],'active_eligible_count'=>0];
}
$pub->candidates='[]';
foreach ([[[],'評価済み・正式候補0頭です。'],[[4],'公開時の正式候補は0頭です。理由は未確認です。']] as [$eligible,$reason]) {
    $proof=zeroProof($eligible);
    $pub->evidence=json_encode(['cancelled'=>$eligible,'zero_candidate_evidence'=>$proof]);
    $zero=$view($snap,$pub,$eligible);
    eq($reason,$zero['prediction']['zero_candidate_reason'],'saved reason for zero publication');
    eq(true,str_contains($zero['merged_horses'][0]['reason'],$reason),'reference explains zero cause');
    eq(0,$zero['prediction']['regular_count'],'zero evidence does not promote references');
}
$proof=zeroProof([4]); $proof['eligible_count']=2;
$pub->evidence=json_encode(['cancelled'=>[4],'zero_candidate_evidence'=>$proof]);
$bad=$view($snap,$pub,[4]);
eq('公開時の正式候補は0頭です。理由は未確認です。',$bad['prediction']['zero_candidate_reason'],'inconsistent proof cannot assert a cause');
$pub->evidence=null;
eq($bad['prediction']['zero_candidate_reason'],$view($snap,$pub,[])['prediction']['zero_candidate_reason'],'old record with no proof');
$pub->publication_quota=null; $pub->publication_target_count=null;
$noRows=$view($legacy,$pub,[]);
eq([],$noRows['merged_horses'],'unknown quota: no invented reference');
eq('公開時の正式候補は0頭です。理由は未確認です。',$noRows['analysis_text'],'zero reason visible without horse rows');
$noPub=$view($snap,null,[]);
eq('正式公開はありません。',$noPub['prediction']['zero_candidate_reason'],'no formal publication is not a failed evaluation');
$noMode=clone $snap; $noMode->mode_status='UNRESOLVED'; $noMode->allocation_mode=null;
eq('市場分類が確定せず、選出を停止しました。',$view($noMode,null,[])['prediction']['zero_candidate_reason'],'selection disabled');

// A formal transfer already occupies the requested slot, including after a later withdrawal.
$transfer = clone $pub;
$transfer->publication_quota = json_encode($frozen);
$transfer->publication_target_count = 6;
$transfer->active_count = 14;
$formal = [];
foreach ([1,2,9,8,7,11] as $no) {
    $formal[] = ['horse_no'=>$no, 'band'=>$no <= 6 ? 'A' : ($no <= 10 ? 'B' : 'D'), 'bonus'=>0, 'score'=>100];
}
$transfer->candidates = json_encode($formal);
$actual = ['A'=>2, 'B'=>3, 'D'=>1];
$transfer->evidence = json_encode(['cancelled'=>[], 'actual_quota'=>$actual,
    'fill'=>[['horse_no'=>7,'requested'=>'A','actual'=>'B']], 'shortfalls'=>[]]);
// Within B, saved direct picks are 9,8 and the transferred horse is 7. All three have display score 100.
foreach ([[11,12,'D'],[7,3,'A'],[9,10,'B']] as [$withdrawn,$next,$vacancy]) {
    $after = $view($snap,$transfer,[$withdrawn]);
    $visible = $after['merged_horses'];
    $ref = end($visible);
    eq([true,$next,$vacancy],[$ref['fill_slot'],$ref['num'],$ref['band']],'reference fills the vacated formal slot');
    eq([5,1,6],[$after['prediction']['regular_count'],$after['prediction']['filled'],$after['prediction']['target_count']],'five formal plus one reference');
    eq(true,str_contains($ref['reason'],$vacancy.'帯の6分前単勝人気順'),'reference points to actual order source');
}
eq([7,8,9],array_values(array_column(array_filter($view($snap,$transfer,[])['merged_horses'],
    static fn($h)=>$h['band']==='B'),'num')),'recommended order differs from saved order without changing vacancy assignment');
eq(0,$view($legacy,$transfer,[11])['prediction']['filled'],'unsupported historical transfer rule cannot create a reference');

// A metrics-era transfer changed the allocation before publication. An unrelated D withdrawal still opens D.
$moves = clone $transfer;
$candidates = array_values(array_filter($formal, static fn($h)=>$h['horse_no']!==7));
$candidates[] = ['horse_no'=>12,'band'=>'D','bonus'=>0,'score'=>100];
$moves->candidates = json_encode($candidates);
$moves->evidence = json_encode(['cancelled'=>[], 'actual_quota'=>['A'=>2,'B'=>2,'D'=>2],
    'fill'=>[], 'shortfalls'=>[], 'metrics_selection'=>['status'=>'APPLIED',
        'policy'=>\App\Http\Controllers\Api\BaganrikiMetricsSelection::POLICY,
        'removed'=>3,'added'=>12,'source_band'=>'A','target_band'=>'D']]);
$metricsView = $view($snap,$moves,[11]);
$extra = end($metricsView['merged_horses']);
eq([13,'D',true],[$extra['num'],$extra['band'],$extra['fill_slot']],'published metrics reallocation retains its effective slots');
eq($frozen,$metricsView['prediction']['publication_quota'],'original structural quota stays available');

// A real legacy policy decision replaces the last donor with the next horse in the other band.
$policy = \App\Http\Controllers\Api\BaganrikiMetricsSelection::class;
$adjustment = $policy::decide(['target_count'=>6,'base_quota'=>$frozen,'pools'=>['A'=>[1,2,3],'B'=>[7,8],'D'=>[11,12]],
    'market_supported'=>['B'=>[],'D'=>[12]],'metrics'=>['wave'=>5,'lower'=>1,'big'=>5]]);
eq(['APPLIED',8,12],[$adjustment['status'],$adjustment['removed'],$adjustment['added']],'historical policy selected the control move');
$labelPub = clone $transfer;
$labelPicks = [];
foreach ($adjustment['after'] as $no) { $labelPicks[]=['horse_no'=>$no,'band'=>$no<=6?'A':($no<=10?'B':'D'),'score'=>100,'bonus'=>0]; }
$labelPub->candidates = json_encode($labelPicks);
$showMove = static function ($input, $move, $cancel=[], $listReferences=false) use ($snap,$view,$labelPub) {
    $copy = clone $snap;
    $copy->release_version = $input['prompt_version'];
    $copy->common_json = json_encode($input); $copy->snapshot_hash = hash('sha256',$copy->common_json);
    DB::$tables['baganriki_snapshots'] = [$copy];
    $labelPub->evidence=json_encode(['cancelled'=>[],'actual_quota'=>['A'=>3,'B'=>1,'D'=>2],
        'fill'=>[],'shortfalls'=>[],'metrics_selection'=>$move]);
    $out=$view($copy,$labelPub,$cancel);
    DB::$tables['baganriki_snapshots'] = [$snap];
    if ($listReferences) {
        $refs=array_filter($out['merged_horses'],static fn($row)=>!empty($row['fill_slot']));
        return [$out['prediction']['active_candidate_nos'],array_values(array_column($refs,'num'))];
    }
    $marked=array_values(array_column(array_filter($out['merged_horses'],static fn($row)=>$row['metrics_slot']??false),'num'));
    $markedText=array_values(array_column(array_filter($out['merged_horses'],static fn($row)=>str_contains($row['reason'],'指標反映（')),'num'));
    eq($marked,$markedText,'metric badge and explanation agree');
    return [$out['prediction']['metrics_selection'], $marked, $out['prediction']['published_candidate_nos']];
};
$metricsInput = array_replace($common,['prompt_text_revision'=>$policy::TEXT_REVISIONS[0]]);
[$annotation,$marked,$saved] = $showMove($metricsInput,$adjustment);
eq([8,12,'B','D',true,[12],$adjustment['after']],[$annotation['removed'],$annotation['added'],$annotation['source_band'],
    $annotation['target_band'],$annotation['shown'],$marked,$saved],'verified old adjustment displays on exactly the selected horse');
[$annotation,$marked,$saved]=$showMove($metricsInput,$adjustment,[12]);
eq([false,[],$adjustment['after']],[$annotation['shown'],$marked,$saved],'after later withdrawal only the historical annotation remains');
$premium = array_replace($metricsInput,['prompt_version'=>'baganriki-v041-r12-2-w2-score7-yellow-v2-20261201-r24']);
foreach ([[$common,$adjustment],[$premium,$adjustment],
          [$metricsInput,array_replace($adjustment,['policy'=>'OTHER'])],
          [$metricsInput,array_replace($adjustment,['removed'=>4,'before'=>[1,2,3,4,7,11]])],
          [$metricsInput,array_replace($adjustment,['target_band'=>'B'])],
          [$metricsInput,array_replace($adjustment,['before'=>[1,2,3,8,7,11]])],
          [$metricsInput,array_replace($adjustment,['after'=>[1,2,3,7,11,10]])],
          [$metricsInput,array_replace($adjustment,['before'=>null])]] as [$frozenInput,$unconfirmed]) {
    eq([null,[],$adjustment['after']],$showMove($frozenInput,$unconfirmed),'unverified move only suppresses the annotation');
}
$remaining = [1,2,3,7,11];
eq([$remaining,[13]],$showMove($metricsInput,$adjustment,[12],true),'a genuine changed D quota opens its own vacancy');
eq([$remaining,[8]],$showMove($common,$adjustment,[12],true),'an inapplicable quota adjustment cannot change the band charged for the withdrawn transfer');
$badAdjustment=array_replace($adjustment,['after'=>[1,2,3,7,11,13]]);
eq([$remaining,[]],$showMove($metricsInput,$badAdjustment,[12],true),'ambiguous transfer or adjustment retains formal horses without inventing a reference');

// An empty signed publication can prove a pre-publication withdrawal via its own official revision.
$zeroPub = clone $transfer;
$zeroPub->intent_id=41; $zeroPub->used_state_revision=1; $zeroPub->used_response_revision=1;
$zeroPub->active_count=13; $zeroPub->publication_target_count=5;
$zeroPub->publication_quota=json_encode($q); $zeroPub->candidates='[]';
$zeroShort=[['band'=>'A','requested'=>3,'filled'=>0,'missing'=>3],['band'=>'B','requested'=>2,'filled'=>0,'missing'=>2]];
$zeroPub->shortfalls=json_encode($zeroShort);
$zeroData=['snapshot_hash'=>$snap->snapshot_hash,'quota'=>$q,'candidates'=>[],'revisions'=>['state'=>1,'response'=>1]];
$zeroHash=hash('sha256',BaganrikiPrompt::canonical($zeroData));
$zeroPub->publication_id='pub-'.$snap->race_id.'-0-'.substr($zeroHash,0,12);
$zeroIntent=clone $intent; $zeroIntent->id=41; $zeroIntent->publication_id=$zeroPub->publication_id; $zeroIntent->intent_hash=$zeroHash;
$live->latest_publication_id=$zeroPub->publication_id;
DB::$tables['baganriki_publications']=[$zeroPub];
DB::$tables['baganriki_publication_intents']=[$zeroIntent];
$makeZeroEvidence = static fn($nos) => json_encode(['zero_candidate_evidence'=>zeroProof($nos),'cancelled'=>$nos,
    'fill'=>[],'shortfalls'=>$zeroShort,'actual_quota'=>['A'=>0,'B'=>0,'D'=>0]]);
$zeroPub->evidence=$makeZeroEvidence([8]); // Rev 1 contains 8, rev 2 adds 9.
$beforeReason='評価時の適格馬が公開前にすべて取消・除外となり、正式候補は0頭でした。';
$uncertain='公開時の正式候補は0頭です。理由は未確認です。';
eq($beforeReason,$view($snap,$zeroPub,[8,9])['prediction']['zero_candidate_reason'],'verified pre-publication cause');
$cacheable=true; DB::$failNextTable='baganriki_live_states';
eq($uncertain,BaganrikiAnswer::noRegularReason($snap,$zeroPub,json_decode($zeroPub->evidence,true),[8,9],$cacheable),'temporary official-ledger outage');
eq(false,$cacheable,'do not cache an unconfirmed explanation after a ledger outage');
eq($uncertain,$view($snap,$zeroPub,[])['prediction']['zero_candidate_reason'],'claimed withdrawal absent from current cumulative roster');
$zeroPub->evidence=$makeZeroEvidence([9]);
eq($uncertain,$view($snap,$zeroPub,[8,9])['prediction']['zero_candidate_reason'],'a later official withdrawal cannot explain the earlier empty publication');
$zeroPub->used_state_revision=0;
eq($uncertain,$view($snap,$zeroPub,[8,9])['prediction']['zero_candidate_reason'],'initial state revision cannot contain post-freeze withdrawals');

// Successful rank projection and the zero-evidence writer enumerate the same admitted roles.
$none = ['A'=>'NONE','B'=>'NONE','D'=>'NONE'];
$evaluated = '評価済み・正式候補0頭です。';
$zeroPub->used_state_revision = 1;
$readZero = static function ($byRole, $source, $issues) use ($snap,$zeroPub,$view) {
    $proof = zeroProof([]);
    $proof['eligible_by_role'] = $byRole;
    $zeroPub->evidence = json_encode(['cancelled'=>[8],'zero_candidate_evidence'=>$proof,
        'rank_source'=>$source,'role_issues'=>$issues]);
    return $view($snap,$zeroPub,[8,9])['prediction']['zero_candidate_reason'];
};
eq($evaluated,$readZero(['1st'=>[]],['1st'=>$none],['2nd'=>'EXPECTED_ROLE_NOT_VERIFIED']),'a single verified empty role is sufficient');
eq($uncertain,$readZero(['1st'=>[],'2nd'=>[]],['1st'=>$none],[]),'proof includes a role that was not admitted');
eq($uncertain,$readZero(['1st'=>[]],['1st'=>$none,'2nd'=>$none],[]),'proof omits an admitted role');
eq($uncertain,$readZero(['1st'=>[]],['1st'=>$none],['1st'=>'EXPECTED_ROLE_NOT_VERIFIED']),'explicitly rejected role cannot prove zero eligible');
eq($evaluated,$readZero(['2nd'=>[],'1st'=>[]],['1st'=>$none,'2nd'=>$none],[]),'role sets agree regardless of key order');
foreach (['RESPONSE','PREVIOUS','PREVIOUS_KEPT','EVIDENCE_RANK','EXPLICIT_FALLBACK'] as $rankType) {
    $rankedB = array_replace($none, ['B'=>$rankType]);
    eq($uncertain,$readZero(['1st'=>[],'2nd'=>[]],['1st'=>$none,'2nd'=>$rankedB],[]),'an explicitly ranked band cannot prove zero eligible');
}
$oneEligible = zeroProof([8]);
$oneEligible['eligible_by_role'] = ['1st'=>[8], '2nd'=>[]];
$causeFor = static function ($sources) use ($view,$snap,$zeroPub,$oneEligible) {
    $zeroPub->evidence=json_encode(['cancelled'=>[8],'rank_source'=>$sources,'zero_candidate_evidence'=>$oneEligible]);
    return $view($snap,$zeroPub,[8,9])['prediction']['zero_candidate_reason'];
};
eq($beforeReason,$causeFor(['1st'=>array_replace($none,['B'=>'RESPONSE']),'2nd'=>$none]),'only the first role ranked the pre-publication withdrawal');
eq($uncertain,$causeFor(['1st'=>$none,'2nd'=>$none]),'all bands NONE contradict an eligible withdrawn horse');
eq($uncertain,$causeFor(['1st'=>array_replace($none,['B'=>'RESPONSE']),'2nd'=>['B'=>'RESPONSE']]),'second role ranked a horse despite its own empty eligible set');
eq($beforeReason,$causeFor(['1st'=>['A'=>'NONE'],'2nd'=>[]]),'absence of an old band source does not contradict eligibility proved independently');

// A verified rank in one band or role does not decide availability of a rank in another band.
$mixed = clone $transfer;
$picks = [];
foreach ([1,2,3,7,8,11] as $no) { $picks[] = ['horse_no'=>$no, 'band'=>$no<=6?'A':($no<=10?'B':'D'), 'bonus'=>0, 'score'=>100]; }
$mixed->candidates=json_encode($picks);
$twoRoles = new class extends AiController {
    public array $ranks = ['1st'=>['A'=>[1,2,3],'B'=>[],'D'=>[]], '2nd'=>['A'=>[],'B'=>[7,8,10,9],'D'=>[11]]];
    public function __construct() {}
    public function acceptedHorsesOf(int $sid, string $role): array { return ['ok'=>true,'complete'=>true,'merged'=>[]]; }
    public function markResponseUsed(int $sid, string $role, array $accepted): array {
        return ['band_ranks'=>$this->ranks[$role], 'rank_source'=>array_map(static fn($row)=>$row ? 'RESPONSE' : 'NONE', $this->ranks[$role])];
    }
};
$reference = static function ($issues=[], $omitSource=null) use ($mixed,$render,$twoRoles,$snap,$frozen) {
    $sources=[];
    foreach (['1st','2nd'] as $role) {
        if ($role!==$omitSource) { $sources[$role]=$twoRoles->markResponseUsed(24,$role,[])['rank_source']; }
    }
    $mixed->evidence=json_encode(['cancelled'=>[], 'actual_quota'=>$frozen, 'fill'=>[], 'shortfalls'=>[],
        'rank_source'=>$sources,'role_issues'=>$issues]);
    $out=$render->invoke($twoRoles,$snap,$mixed,[8],'2026-11-28',5,'05',7,1)['second'];
    eq([1,2,3,7,11],array_values(array_column(array_filter($out['merged_horses'],static fn($row)=>empty($row['fill_slot'])),'num')),'same five surviving formal horses');
    foreach ($out['merged_horses'] as $row) { if (!empty($row['fill_slot'])) { return [$row['num'],$row['reason']]; } }
    throw new \RuntimeException('reference missing');
};
[$no,$why]=$reference();
eq([10,true],[$no,str_contains($why,'2ndの検証済み帯内順位')],'first role A rank does not hide second role B rank');
$twoRoles->ranks['1st']['B']=[7,8];
[$no,$why]=$reference();
eq([10,true],[$no,str_contains($why,'2ndの検証済み帯内順位')],'use the second role after every first-role B horse is used or withdrawn');
$twoRoles->ranks['1st']['B']=[7,8,9];
[$no,$why]=$reference();
eq([9,true],[$no,str_contains($why,'1stの検証済み帯内順位')],'an available horse on the first-role order takes precedence');
[$no,$why]=$reference(['1st'=>'EXPECTED_ROLE_NOT_VERIFIED']);
eq([10,true],[$no,str_contains($why,'2ndの検証済み帯内順位')],'an explicitly unverified role cannot supply a reference');
[$no,$why]=$reference([],'1st');
eq([10,true],[$no,str_contains($why,'2ndの検証済み帯内順位')],'missing first publication rank retains verified second-role ranks');
$twoRoles->ranks['1st']['B']=[];
[$no,$why]=$reference([],'2nd');
eq([9,true],[$no,str_contains($why,'6分前単勝人気順')],'use popularity only when neither admitted role has an available recorded rank');

// A reference may itself withdraw. Recompute each band's own slots before lending any of its survivors.
$e=json_decode($mixed->evidence,true);
$e['rank_source']['2nd']=$twoRoles->markResponseUsed(24,'2nd',[])['rank_source'];
$mixed->evidence=json_encode($e);
$sequenceView = static function ($cancelled) use ($twoRoles,$snap,$mixed,$render) {
    $out=$render->invoke($twoRoles,$snap,$mixed,$cancelled,'2026-11-28',5,'05',7,1)['second'];
    $visible=$out['merged_horses'];
    eq([1,2,3,7,8,11],$out['prediction']['published_candidate_nos'],'original list survives cumulative withdrawals');
    eq([],array_values(array_intersect(array_column($visible,'num'),$cancelled)),'withdrawn candidates and references stay off the display');
    return array_values(array_map(static fn($h)=>[$h['num'],$h['reason']],
        array_filter($visible,static fn($h)=>!empty($h['fill_slot']))));
};
$directB='参考表示。B帯の2ndの検証済み帯内順位を使いました。';
$crossD=static fn($b,$no)=>'参考表示。'.$b.'帯に参考表示できる馬が残っていないため、D帯の'.$no.'番を6分前単勝人気順で選びました。';
eq([[10,$directB]],$sequenceView([8]),'initial B withdrawal uses the highest verified B reference');
eq([[9,$directB]],$sequenceView([8,10]),'withdrawn B reference is replaced by the remaining ranked B horse');
$scarce=[[12,$crossD('A',12)],[9,$directB]];
eq($scarce,$sequenceView([8,10,3,4,5,6]),'retain the sole B horse for B and lend D to A');
eq($scarce,$sequenceView([3,4,5,6,8,10]),'same reference source and labels with reversed sequence');
eq([[13,$crossD('A',13)],[12,$crossD('B',12)]],$sequenceView([8,10,3,4,5,6,9]),'when B is also empty its D transfer precedes the A transfer');
eq([[10,$directB]],$sequenceView([11,12,13,14,9,8]),'D cannot take the sole surviving B reference while B itself is short');
eq([[10,$directB]],$sequenceView([8,9,11,12,13,14]),'D and B withdrawals commute when few horses remain');

// In older normalized publications the signed post-eligibility quota could be smaller than the structural quota.
$old = clone $pub;
$old->intent_id=17; $old->active_count=13; $old->used_state_revision=1; $old->used_response_revision=1;
$old->shortfalls='[]'; $old->evidence=null;
$oldIntent = clone $intent;
$oldIntent->id = 17;
$signOld = static function ($quota, $nos) use ($snap,$old,$oldIntent,$live) {
    $picks = [];
    foreach ($nos as $no) { $picks[] = ['horse_no'=>$no,'band'=>$no<=6?'A':($no<=10?'B':'D'),'bonus'=>0]; }
    $old->publication_quota = json_encode($quota);
    $old->publication_target_count = array_sum($quota);
    $old->candidates = json_encode($picks);
    $oldIntent->intent_hash = hash('sha256',BaganrikiPrompt::canonical(['snapshot_hash'=>$snap->snapshot_hash,
        'quota'=>$quota,'candidates'=>$picks,'revisions'=>['state'=>1,'response'=>1]]));
    $oldIntent->publication_id = $old->publication_id = 'pub-'.$snap->race_id.'-0-'.substr($oldIntent->intent_hash,0,12);
    $live->latest_publication_id = $old->publication_id;
    DB::$tables['baganriki_publications'] = [$old];
    DB::$tables['baganriki_publication_intents'] = [$oldIntent];
};
$oldQuota = ['A'=>2,'B'=>1,'D'=>0];
$oldResult = ['quota'=>$oldQuota,'target'=>3];
$signOld($oldQuota,[1,2,7]);
$verified = BaganrikiPublishedRead::load($snap,$live,$oldIntent);
eq([3,5],[$verified['pub']->publication_target_count,$verified['allocation']['target_count']],'strict historical quota is smaller than the structural quota');
foreach ([[5,json_encode($oldQuota)],[3,null],[5,null],[null,null],[3,'{"A":1,"B":2,"D":0}']] as [$goal,$map]) {
    $old->publication_target_count=$goal; $old->publication_quota=$map;
    eq($oldResult,BaganrikiHistoryQuota::resolve($snap,$old),'recover exactly the signed historic allocation');
    eq([$map,$goal],[$old->publication_quota,$old->publication_target_count],'recovery is read-only');
}
$shortOld = ['A'=>2,'B'=>1,'D'=>1];
$signOld($shortOld,[1,2,7]);
$old->publication_quota=null; $old->publication_target_count=null;
eq(['quota'=>$shortOld,'target'=>4],BaganrikiHistoryQuota::resolve($snap,$old),'signed underfilled quota differs from both occupied and structural bands');
$originalPicks = $old->candidates;
$old->candidates = str_replace('"horse_no":7','"horse_no":10',$old->candidates);
eq($unknown,BaganrikiHistoryQuota::resolve($snap,$old),'a changed official horse invalidates reconstruction of an underfilled quota');
$old->candidates = $originalPicks;
DB::$tables['baganriki_audit_events'] = [$events[1]];
eq($unknown,BaganrikiHistoryQuota::resolve($snap,$old),'signed quota alone cannot replace a missing cancellation timeline');
DB::$tables['baganriki_audit_events'] = $events;
$signOld($oldQuota,[1,2,8]); // No. 8 was withdrawn before this publication.
$old->publication_quota=null; $old->publication_target_count=null;
eq($unknown,BaganrikiHistoryQuota::resolve($snap,$old),'a signed but unavailable official horse invalidates reconstruction');
$signOld($oldQuota,[1,2,7]);
$old->publication_quota=null; $old->publication_target_count=null;
eq($unknown,BaganrikiHistoryQuota::resolve($legacy,$old),'an unregistered writer cannot use registered reconstruction rules');
$old->evidence=json_encode(['actual_quota'=>$oldQuota,'fill'=>[],'shortfalls'=>[]]);
eq($unknown,BaganrikiHistoryQuota::resolve($snap,$old),'a modern structural publication cannot claim the historical exception');

// Two later withdrawals free their own original slots, even though the display scores tie.
$replacements = static fn($cancelled) => array_values(array_map(static fn($row)=>[$row['num'],$row['band']],
    array_filter($view($snap,$transfer,$cancelled)['merged_horses'],static fn($row)=>$row['fill_slot'] ?? false)));
eq([[10,'B'],[12,'D']],$replacements([9,11]),'consecutive withdrawals free the original B and D slots');
eq($replacements([9,11]),$replacements([11,9]),'the same cumulative withdrawals have order-independent references');
echo 'quota: '.$assertions." assertions passed\n";
}
