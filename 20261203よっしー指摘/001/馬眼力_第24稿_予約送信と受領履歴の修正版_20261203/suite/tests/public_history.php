<?php
/* Exercise the public HTTP controller with real read/identity/withdrawal logic. Run: php tests/public_history.php [directory containing the patched PHP files]. */
namespace App\Http\Controllers { class Controller {} }
namespace {
use App\Http\Controllers\Api\{AiController, BaganrikiCandidateSelection, BaganrikiPrompt, BaganrikiPublishedRead, BaganrikiWorker};

$work = realpath($argv[1] ?? __DIR__ . '/../work');
if ($work === false) { throw new \RuntimeException('Source directory required'); }
spl_autoload_register(static function ($class) use ($work) {
    $path = $work . '/' . basename(str_replace('\\', '/', $class)) . '.php';
    if (is_file($path)) { require_once $path; }
});
$config = getenv('BAGANRIKI_PREDICTION_EXPECTED_DIR');
if (!is_file(($config ?: '') . '/config/contract.json')) {
    $config = sys_get_temp_dir() . '/baganriki-public-history-' . bin2hex(random_bytes(8));
    mkdir($config . '/config', 0700, true);
    if (!copy($work . '/contract.json', $config . '/config/contract.json')) { throw new \RuntimeException('contract.json required'); }
    putenv('BAGANRIKI_PREDICTION_EXPECTED_DIR=' . $config);
    register_shutdown_function(static function () use ($config) {
        unlink($config . '/config/contract.json'); rmdir($config . '/config'); rmdir($config);
    });
}
function app() { return new class { public function runningInConsole() { return true; } }; }
function env($name, $default = null) { $v = getenv($name); return $v === false ? $default : $v; }
function response() { return new class { public function json($body,$code,$headers) { return $body; } }; }
class Log { public static function error($message,$context) { throw new RuntimeException($message.' '.($context['message'] ?? '')); } }
class Cache { public static function get($key) { return null; } public static function put($key,$value,$ttl) {} }
class Schema { public static function hasTable($table) { return isset(DB::$tables[$table]); } }
class DB {
    public static $tables = [];
    public static int $locks = 0;
    public static function transaction($callback) { return $callback(); }
    public static function table($name) { return new PublicQuery(self::$tables[$name] ?? []); }
}
class PublicQuery {
    public function __construct(private array $rows) {}
    public function where($key, $value, $bound = null) {
        $this->rows = array_values(array_filter($this->rows, static fn($r) => $value === '>='
            ? isset($r->$key) && $r->$key >= $bound : (string)($r->$key ?? '') === (string)$value));
        return $this;
    }
    public function orderBy($key) { usort($this->rows, static fn($a,$b) => $a->$key <=> $b->$key); return $this; }
    public function lockForUpdate() { ++DB::$locks; return $this; }
    public function exists() { return $this->rows !== []; }
    public function first($columns = null) { return isset($this->rows[0]) ? clone $this->rows[0] : null; }
    public function orderByDesc($key) { usort($this->rows, static fn($a,$b) => ($b->$key ?? null) <=> ($a->$key ?? null)); return $this; }
    public function limit($limit) { $this->rows = array_slice($this->rows, 0, $limit); return $this; }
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
$race=(object)['date'=>'2026-11-28','kaisuu'=>'5','basho'=>'05','day'=>'7','race'=>1,'start_time'=>'10:00:00'];
DB::$tables['t_horse_odds_finder_races']=[$race];
DB::$tables['baganriki_audit_events'][0]->happened_at='2026-11-28 09:55:00';
DB::$tables['baganriki_audit_events'][1]->happened_at='2026-11-28 09:55:40';
$live->live_close=null;
$snap->input_invalid_code=null;
DB::$tables['baganriki_race_runs']=[];
putenv('BAGANRIKI_PREDICTION_PUBLIC=on');
putenv('BAGANRIKI_PREDICTION_HISTORY_TARGETS='.$snap->race_id);
$controller=(new \ReflectionClass(AiController::class))->newInstanceWithoutConstructor();
function requestView() {
    global $controller,$snap;
    return $controller->getBaganrikiPublishedPrediction($snap->race_id);
}
function verifyOriginal($dto) {
    global $id;
    eq('PUBLISHED',$dto['state'],'publication state');
    eq($id,$dto['publication']['publication_id'],'committed ID');
    eq([1,2,3,7,9],array_column($dto['publication']['candidates'],'horse_no'),'exact original horse order');
}
function compatibleView() {
    global $controller;
    return $controller->predictionAnswerFor('2026-11-28',5,'05',7,1);
}
function timeView($stamp) {
    global $snap, $live;
    return BaganrikiPublishedRead::forPublic($snap,$live,BaganrikiWorker::dbUs('2026-11-28 '.$stamp));
}
// The ordinary endpoint reads the head in its transaction. published_at is sampled before SQL commit.
function checkLegacyReads() {
    global $snap,$live,$pub;
    $saved = DB::$tables;
    $legacySnap = clone $snap; $legacySnap->release_version = 'legacy';
    $legacyLive = clone $live; $legacyLive->latest_publication_id = 'L1';
    $first = clone $pub; $first->publication_id = 'L1'; $first->published_at = '2026-11-28 09:55:25';
    $next = clone $pub; $next->publication_id = 'L2'; $next->published_at = '2026-11-28 09:55:23';
    $next->candidates = json_encode([['horse_no'=>10,'band'=>'B','bonus'=>0]]);
    DB::$tables['baganriki_publication_intents'] = [];
    DB::$tables['baganriki_snapshots'] = [$legacySnap];
    DB::$tables['baganriki_live_states'] = [$legacyLive];
    DB::$tables['baganriki_publications'] = [$first];
    BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:55:30'));
    eq('L1',requestView()['publication']['publication_id'],'first real GET observes the first committed revision');
    BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:55:24'));
    $future = requestView();
    eq(null,$future['publication'],'even the legacy head cannot precede its pre-commit time');
    eq('PUBLICATION_REFERENCE_MISMATCH',$future['diagnostics'][0]['code'],'future head is identifiable as inconsistent');
    BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs($first->published_at));
    eq('L1',requestView()['publication']['publication_id'],'a head actually read at or after its recorded time is valid');
    $first->published_at = null;
    eq('L1',requestView()['publication']['publication_id'],'observed legacy head survives unknown historical timestamp');
    $first->published_at = '2026-11-28 09:55:25';
    $legacyLive->latest_publication_id = 'L2'; $legacyLive->publication_revision = 2;
    BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:56:00'));
    foreach (['2026-11-28 09:55:23','2026-11-28 09:55:25'] as $stamp) {
        $next->published_at = $stamp;
        foreach ([[$first,$next],[$next,$first]] as $records) {
            DB::$tables['baganriki_publications'] = $records;
            $dto = requestView();
            eq('L2',$dto['publication']['publication_id'],'observed legacy head wins across timestamp ties and reversals');
            eq([10],array_column($dto['publication']['candidates'],'horse_no'),'original candidate list belongs to that head');
            eq('L2',$dto['live_state']['latest_publication_id'],'public ID agrees with observed live head');
        }
    }
    // Re-publication retained P2's original order. A later withdrawal and sale closure affect only the live fields.
    $roleRows=$next->candidates;
    $previousEvidence=$next->evidence;
    $next->evidence=json_encode(['cancelled'=>[1]]);
    $next->candidates=json_encode(array_map(static fn($n)=>['horse_no'=>$n,'band'=>$n<=6?'A':'B'],[2,3,4,7,8]));
    $legacyLive->cancellations='[1,2]'; $legacyLive->state_revision=2; $legacyLive->active_count=12;
    $cancelOne=change([],[1],1); $cancelOne->happened_at='2026-11-28 09:55:21';
    $cancelTwo=change([1],[1,2],2); $cancelTwo->happened_at='2026-11-28 09:56:10';
    DB::$tables['baganriki_audit_events']=[$cancelOne,$cancelTwo];
    $official=DB::$tables['t_horse_odds_finder_races'][0]; $originalStart=$official->start_time;
    foreach ([['10:00:00','09:57:00',[3,4,7,8]],['10:00:00','09:59:00',[]],['XXX','09:57:00',[]],
              ['?','09:57:00',null],[null,'09:57:00',null]] as [$start,$now,$saleable]) {
        $official->start_time=$start;
        DB::$tables['t_horse_odds_finder_races']=$start===null?[]:[$official];
        BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 '.$now));
        $dto=requestView();
        eq('L2',$dto['publication']['publication_id'],'legacy current-sale outcome cannot hide the verified P2 head');
        eq([2,3,4,7,8],array_column($dto['publication']['candidates'],'horse_no'),'original P2 candidate order after subsequent withdrawals');
        eq([3,4,7,8],$dto['live_state']['uncancelled_candidate_nos'],'original candidates less confirmed cumulative withdrawals');
        eq($saleable,$dto['live_state']['available_candidate_nos'],'saleable candidates use the independent official sale status');
        eq($saleable===null?null:count($saleable),$dto['live_state']['available_candidate_count'],'saleable count distinguishes closed from unknown');
    }
    $salesSaved=$legacySnap->sales_close_at;
    $liveCloseSaved=$legacyLive->live_close;
    foreach ([['XXX',null,null,0],['XXX',$salesSaved,'?',0],['?',null,null,null],['?',$salesSaved,'?',null]] as [$start,$sales,$liveClose,$expected]) {
        $official->start_time=$start; DB::$tables['t_horse_odds_finder_races']=[$official];
        $legacySnap->sales_close_at=$sales; $legacyLive->live_close=$liveClose;
        $view=requestView();
        eq('L2',$view['publication']['publication_id'],'a broken current clock leaves the recorded legacy head readable');
        eq($expected,$view['live_state']['available_candidate_count'],'official start closes sales independently of missing or unreadable deadlines');
        eq(null,$view['live_state']['effective_reply_deadline'],'a known start does not manufacture a reply deadline');
    }
    $legacySnap->sales_close_at=$salesSaved; $legacyLive->live_close=$liveCloseSaved;
    $official->start_time='09:58:00'; DB::$tables['t_horse_odds_finder_races']=[$official];
    BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:57:05'));
    $advanced=requestView();
    eq([],$advanced['live_state']['available_candidate_nos'],'a newly observed official advance closes legacy sales before the frozen deadline');
    eq([3,4,7,8],$advanced['live_state']['uncancelled_candidate_nos'],'sale advance makes no change to withdrawals');
    $official->start_time='10:00:00';
    $legacyLive->active_count=13;
    $legacyLive->cancellations='[1]';
    foreach ([1,2] as $revision) {
        $legacyLive->state_revision=$revision;
        $stale=requestView();
        eq([2,3,4,7,8],array_column($stale['publication']['candidates'],'horse_no'),'W1 keeps the original publication on a contradictory live restore');
        eq(null,$stale['live_state']['uncancelled_candidate_nos'],'dated withdrawal disproves the restored set, even if its count matches');
        eq(null,$stale['live_state']['available_candidate_nos'],'confirmed withdrawn #2 cannot become saleable through stale restoration');
    }
    BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:56:05'));
    eq([2,3,4,7,8],requestView()['live_state']['available_candidate_nos'],'future event is not prior withdrawal evidence');
    BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:56:10'));
    eq(null,requestView()['live_state']['available_candidate_nos'],'withdrawal stops stale saleability after confirmation');
    $eventTime=BaganrikiWorker::dbUs($cancelTwo->happened_at);
    eq([1],BaganrikiPublishedRead::legacyReadRoster($legacySnap,$legacyLive,$next,$eventTime-1)['withdrawn'],'last microsecond before withdrawal');
    eq(null,BaganrikiPublishedRead::legacyReadRoster($legacySnap,$legacyLive,$next,$eventTime),'withdrawal is evidence at its exact event time');
    DB::$tables['baganriki_audit_events']=[];
    $legacyLive->active_count=14; $legacyLive->cancellations='[]';
    eq(null,requestView()['live_state']['uncancelled_candidate_nos'],'withdrawal already recorded by the visible publication cannot be undone by a restore');
    $legacyLive->active_count=13; $legacyLive->cancellations='[1]';
    eq([2,3,4,7,8],requestView()['live_state']['uncancelled_candidate_nos'],'an old publication can agree with the live roster without its audit journal');
    DB::$tables['baganriki_audit_events']=[$cancelOne,$cancelTwo];
    $legacyLive->cancellations='[1,2]';
    BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:57:05'));
    $legacyLive->active_count=14; // incompatible with the two recorded withdrawals
    foreach ([['10:00:00',null],['XXX',0]] as [$start,$count]) {
        $official->start_time=$start;
        $unknownRoster=requestView();
        eq('L2',$unknownRoster['publication']['publication_id'],'unverified current roster cannot hide the committed head');
        eq(null,$unknownRoster['live_state']['uncancelled_candidate_nos'],'do not infer current nonwithdrawn horses from inconsistent counts');
        eq($count,$unknownRoster['live_state']['available_candidate_count'],'confirmed race start closes sales even with an unknown roster');
    }
    $legacyLive->active_count=12;
    $official->start_time=$originalStart; DB::$tables['t_horse_odds_finder_races']=[$official];
    DB::$tables['baganriki_audit_events']=$saved['baganriki_audit_events'];
    $next->candidates=$roleRows; $next->evidence=$previousEvidence; $legacyLive->cancellations='[8,9]';
    BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:56:00'));
    foreach ([null,'unmatched'] as $wrong) {
        $legacyLive->latest_publication_id = $wrong;
        $bad = requestView();
        eq(null,$bad['publication'],'orphaned or unmatched legacy head cannot select an older ID');
        eq('PUBLICATION_REFERENCE_MISMATCH',$bad['diagnostics'][0]['code'],'legacy head inconsistency reported');
    }
    DB::$tables['baganriki_publications'] = []; $legacyLive->latest_publication_id = null;
    $legacyLive->publication_revision = 0;
    $orphan = (object)['id'=>40,'snapshot_id'=>24,'publication_id'=>'orphan','state'=>'COMMITTED','read_publication_revision'=>0];
    DB::$tables['baganriki_publication_intents'] = [$orphan];
    foreach (['legacy',$snap->release_version] as $version) {
        $legacySnap->release_version = $version;
        $broken = requestView();
        eq(null,$broken['publication'],'a committed intent without publication cannot provide an official candidate');
        eq('PUBLICATION_REFERENCE_MISMATCH',$broken['diagnostics'][0]['code'],'orphaned committed intent is distinct from never published');
    }
    $legacySnap->release_version='legacy';
    $orphan->state='PREPARING';
    $empty = requestView();
    DB::$tables['baganriki_publication_intents'] = [];
    eq(null,$empty['publication'],'a consistent empty head has no publication');
    eq(false,in_array('PUBLICATION_REFERENCE_MISMATCH',array_column($empty['diagnostics'],'code'),true),'empty old race has no identity error');
    unset($legacyLive->latest_publication_id,$legacyLive->publication_revision);
    DB::$tables['baganriki_publications'] = [$first];
    eq('L1',requestView()['publication']['publication_id'],'single publication survives in a schema without a head');
    DB::$tables['baganriki_publications'] = [$next,$first];
    $ambiguous = requestView();
    eq(null,$ambiguous['publication'],'multiple legacy rows without a head remain ambiguous');
    eq('PUBLICATION_REFERENCE_MISMATCH',$ambiguous['diagnostics'][0]['code'],'ambiguity is distinct from no publication');
    $other = clone $next; $other->snapshot_id = 25;
    DB::$tables['baganriki_publications'] = [$other,$first];
    eq('L1',requestView()['publication']['publication_id'],'other generations are excluded from legacy identity');
    // Partial restore after two commits: a remaining row proves its own ID, not the lost latest ID.
    $legacyLive->publication_revision = 2;
    DB::$tables['baganriki_publications'] = [$first];
    $first->intent_id = 41; $next->intent_id = 42;
    $olderIntent = (object)['id'=>41,'snapshot_id'=>24,'publication_id'=>'L1','read_publication_revision'=>0,'state'=>'COMMITTED'];
    $laterIntent = (object)['id'=>42,'snapshot_id'=>24,'publication_id'=>'L2','read_publication_revision'=>1,'state'=>'COMMITTED'];
    DB::$tables['baganriki_publication_intents'] = [$laterIntent,$olderIntent];
    $partial = requestView();
    eq(null,$partial['publication'],'older first publication cannot replace a missing second publication');
    eq('PUBLICATION_REFERENCE_MISMATCH',$partial['diagnostics'][0]['code'],'observed count disproves the older row');
    $legacyLive->latest_publication_id = 'L1';
    eq(null,requestView()['publication'],'pointer to an older intent cannot override the confirmed counter');
    $legacyLive->publication_revision = 1;
    $staleLive = requestView();
    eq(null,$staleLive['publication'],'durably committed later intent disproves the restored P1 head and P1 counter');
    eq('PUBLICATION_REFERENCE_MISMATCH',$staleLive['diagnostics'][0]['code'],'a coherent stale copy is still not the current head');
    unset($legacyLive->latest_publication_id,$legacyLive->publication_revision);
    eq(null,requestView()['publication'],'surviving successor intent rules out P1 even if the counter is missing');
    DB::$tables['baganriki_publications'] = [$next];
    eq('L2',requestView()['publication']['publication_id'],'later intent supports the surviving latest row');
    $legacyLive->publication_revision = 2;
    eq('L2',requestView()['publication']['publication_id'],'remaining second row has an independently committed matching revision');
    DB::$tables['baganriki_publications'] = [];
    $legacyLive->latest_publication_id = null;
    eq('PUBLICATION_REFERENCE_MISMATCH',requestView()['diagnostics'][0]['code'],'known commits with no surviving head are distinct from never published');
    DB::$tables['baganriki_publications'] = [$first,$next];
    $legacyLive->latest_publication_id = 'L2';
    $rawCandidates = $next->candidates;
    foreach ([null,'null','{}','[','[{"horse_no":10,"band":"B"},{"horse_no":10,"band":"B"}]'] as $badCandidates) {
        $next->candidates = $badCandidates;
        $partial = requestView();
        eq(null,$partial['publication'],'unreadable current candidate list does not select an older publication');
        eq('PUBLICATION_DATA_INVALID',$partial['diagnostics'][0]['code'],'missing candidates stay distinct from a verified empty list');
        eq(null,$partial['live_state']['available_candidate_count'],'unknown candidates do not become a saleable count of zero');
    }
    $recordedCount = $legacyLive->active_count;
    $next->candidates = '[{"horse_no":10,"band":"B"},{"horse_no":"18","band":"D"}]';
    foreach ([$recordedCount,14] as $count) {
        $legacyLive->active_count = $count;
        $outside = requestView();
        eq(null,$outside['publication'],'a candidate outside this generation cannot be published');
        eq('PUBLICATION_DATA_INVALID',$outside['diagnostics'][0]['code'],'the frozen membership failure is independent of current state');
        eq(null,$outside['live_state']['available_candidate_nos'],'an outside horse can never be offered for sale');
    }
    $legacyLive->active_count = $recordedCount;
    $next->candidates = '[{"horse_no":"10","band":"B"}]';
    $numeric = requestView();
    eq('10',$numeric['publication']['candidates'][0]['horse_no'],'retain the original representation for archived candidates');
    eq([10],$numeric['live_state']['uncancelled_candidate_nos'],'canonical numeric strings match the independently validated roster');
    $oldGone = $legacyLive->cancellations;
    $oldStamp = $next->published_at;
    unset($legacyLive->cancellations,$next->published_at);
    // Laravel converts undefined-property warnings into exceptions when reading an older SQL schema.
    set_error_handler(static function ($level,$message,$file,$line) { throw new \ErrorException($message,0,$level,$file,$line); });
    try {
        $earlySchema = requestView();
    } finally {
        restore_error_handler();
        $legacyLive->cancellations = $oldGone;
        $next->published_at = $oldStamp;
    }
    eq('L2',$earlySchema['publication']['publication_id'],'missing old-schema metadata cannot erase the observed head');
    eq(null,$earlySchema['publication']['published_at'],'older publication without a timestamp remains undated');
    eq(null,$earlySchema['live_state']['uncancelled_candidate_nos'],'absence of the withdrawal column is distinct from no withdrawals');
    eq(true,in_array('LIVE_STATE_UNAVAILABLE',array_column($earlySchema['diagnostics'],'code'),true),'missing withdrawal metadata is reported');
    foreach ([''=>null,'2026-11-31 09:41:00'=>null,'9:41:00.015'=>'9:41:00.015'] as $rawTime=>$shown) {
        $next->published_at=$rawTime;
        $withTime=requestView();
        eq('L2',$withTime['publication']['publication_id'],'an unknown timestamp does not invalidate the selected head');
        eq($shown,$withTime['publication']['published_at'],'invalid timestamp or valid legacy time-only precision');
    }
    $next->published_at=$oldStamp;
    $next->candidates = '[]';
    $emptyCandidates = requestView();
    eq('L2',$emptyCandidates['publication']['publication_id'],'a verified empty list keeps its original publication');
    eq([],$emptyCandidates['publication']['candidates'],'genuine empty list remains distinct from missing');
    $next->candidates = $rawCandidates;
    eq([10],array_column(requestView()['publication']['candidates'],'horse_no'),'fresh read after restoration recovers exactly L2');
    DB::$tables = $saved;
}
checkLegacyReads();
function checkLegacyTimedLedger() {
    global $snap,$pub,$live,$id;
    $saved=DB::$tables;
    $legacy=clone $snap; $legacy->release_version=BaganrikiPrompt::PROMPT_VERSION;
    $head=clone $pub; $latest=clone $live;
    DB::$tables['baganriki_snapshots']=[$legacy]; DB::$tables['baganriki_publications']=[$head];
    DB::$tables['baganriki_live_states']=[$latest];
    $first=change([],[8],1); $first->happened_at='2026-11-28 09:55:00';
    $second=change([8],[8,9],2); $second->happened_at='2026-11-28 09:55:40';
    $third=change([8,9],[7,8,9],3); $third->happened_at=$second->happened_at;
    $stamp=BaganrikiWorker::dbUs($second->happened_at);
    $details=json_decode($second->diagnostics,true); $details['live_close']=['前'=>null,'後'=>$stamp];
    $second->diagnostics=json_encode($details);
    $latest->state_revision=3; $latest->cancellations='[7,8,9]'; $latest->active_count=11;
    $latest->live_close=$second->happened_at;
    foreach ([[$second,$first,$third],[$third,$second,$first]] as $journal) {
        DB::$tables['baganriki_audit_events']=$journal;
        foreach ([[$stamp-1,[8]],[$stamp,[7,8,9]],[$stamp+1,[7,8,9]]] as [$readAt,$withdrawn]) {
            $overlay=BaganrikiPublishedRead::legacyReadRoster($legacy,$latest,$head,$readAt);
            eq($withdrawn,$overlay['withdrawn'],'legacy dated withdrawals at the exact microsecond, independent of physical row order');
        }
        foreach ([['09:55:39',[1,2,3,7,9],[8],1,null],['09:55:41',[],[7,8,9],3,$latest->live_close]] as [$time,$saleable,$withdrawn,$rev,$close]) {
            BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 '.$time)); $view=requestView();
            eq($id,$view['publication']['publication_id'],'publication remains visible across the later live deadline change');
            eq([1,2,3,7,9],array_column($view['publication']['candidates'],'horse_no'),'legacy public order is immutable');
            eq($saleable,$view['live_state']['available_candidate_nos'],'sale cutoff and cancellations each use the query time');
            eq($withdrawn,$view['live_state']['cancellations'],'future withdrawals cannot leak from the latest live row');
            eq($rev,$view['live_state']['state_revision'],'published current numbers and state revision share an instant');
            eq($close,$view['live_state']['live_close'],'future shortened cutoff cannot leak from the latest live row');
        }
    }
    // A later revision is known to be applied, but its damaged body cannot reconstruct the earlier roster.
    $bad=clone $second; $latest->state_revision=2; $latest->active_count=12; $latest->cancellations='[8,9]';
    BaganrikiWorker::setTestNow($stamp-2000000);
    foreach (['{','{}','{"cancellations":null}','{"cancellations":{"前":[],"後":["wrong"]}}','{"live_close":null}'] as $damaged) {
        $bad->diagnostics=$damaged; DB::$tables['baganriki_audit_events']=[$first,$bad];
        $view=requestView();
        eq($id,$view['publication']['publication_id'],'undecodable later transition does not erase the observed publication');
        eq(null,$view['live_state']['cancellations'],'applied future revision with an unreadable delta makes the earlier roster unknown');
        eq(null,$view['live_state']['state_revision'],'cannot label an incomplete earlier view with the latest revision');
    }
    $latest->state_revision=1; $latest->active_count=13; $latest->cancellations='[8]'; $latest->live_close=null;
    eq([8],requestView()['live_state']['cancellations'],'damaged future revision outside the observed live state is irrelevant');
    DB::$tables['baganriki_audit_events']=[];
    eq([8],requestView()['live_state']['cancellations'],'a legacy snapshot without a journal retains its compatible observed roster');
    $latest->state_revision=3; $latest->active_count=11; $latest->cancellations='[7,8,9]'; $latest->live_close=$second->happened_at;
    // A missing transition between the visible prefix and the final state makes historical withdrawals unverifiable.
    DB::$tables['baganriki_audit_events']=[$first,$third];
    eq(null,BaganrikiPublishedRead::legacyReadRoster($legacy,$latest,$head,$stamp-1),'gap before a future withdrawal is not guessed');
    // Reversed stamps straddling the query cannot make revision 3 visible before revision 2.
    $third->happened_at='2026-11-28 09:55:37';
    DB::$tables['baganriki_audit_events']=[$third,$second,$first];
    eq(null,BaganrikiPublishedRead::legacyReadRoster($legacy,$latest,$head,$stamp-1),'crossed legacy times produce no invented read-time roster');
    $third->happened_at=$second->happened_at;
    $latest->state_revision=1; $latest->active_count=13; $latest->cancellations='[8]'; $latest->live_close=null;
    foreach ([['09:55:19.999999','09:56:00',false],['09:55:19.999999','09:56:20',true],
              ['09:55:20.000001','09:56:00',true]] as [$observed,$sales,$valid]) {
        $advance=(object)['snapshot_id'=>$snap->id,'race_id'=>$snap->race_id,'kind'=>'R122_OFFICIAL_CLOSE_OBSERVED',
            'happened_at'=>'2026-11-28 '.$observed,'diagnostics'=>json_encode(['sales_close_us'=>BaganrikiWorker::dbUs('2026-11-28 '.$sales)])];
        DB::$tables['baganriki_audit_events']=[$first,$advance];
        BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:57:00')); $view=requestView();
        eq($valid?$id:null,$view['publication']['publication_id']??null,'historical deadline depends on which official change was already confirmed at publication');
        if (!$valid) eq('PUBLICATION_CLOCK_UNAVAILABLE',$view['diagnostics'][0]['code'],'known late legacy publication is withheld');
    }
    // An old live-state transition can share t2 with the publication. Its fence decides which cutoff applied.
    $clockChange=['前'=>null,'後'=>BaganrikiWorker::dbUs('2026-11-28 09:56:00')];
    $latest->live_close='2026-11-28 09:56:00';
    $combined=clone $first; $combined->happened_at=$head->published_at;
    $combined->diagnostics=json_encode(['cancellations'=>['前'=>[],'後'=>[8]],'live_close'=>$clockChange]);
    DB::$tables['baganriki_audit_events']=[$combined];
    eq(null,requestView()['publication'],'same-microsecond shortening already in the published state forbids an over-deadline P1');
    $suffix=clone $second; $suffix->happened_at=$head->published_at;
    $suffix->diagnostics=json_encode(['cancellations'=>['前'=>[8],'後'=>[8,9]],'live_close'=>$clockChange]);
    DB::$tables['baganriki_audit_events']=[$first,$suffix];
    $latest->cancellations='[8,9]'; $latest->active_count=12; $latest->state_revision=2;
    $prior=requestView();
    eq($id,$prior['publication']['publication_id'],'confirmed same-time shortening after the used revision cannot invalidate P1');
    eq([],$prior['live_state']['available_candidate_nos'],'later sales cutoff still applies to the current overlay');
    unset($head->used_state_revision);
    eq($id,requestView()['publication']['publication_id'],'legacy record without a commit fence cannot be disproved by a tied live change alone');
    DB::$tables=$saved;
}
function checkIndependentPublicEvidence() {
    global $snap,$live,$id,$race;
    $saved = DB::$tables;
    $first = change([],[8],1); $first->happened_at='2026-11-28 09:55:00';
    $second = change([8],[8,9],2); $second->happened_at='2026-11-28 09:55:40';
    $mixed = ['cancellations'=>['前'=>[8],'後'=>[8,9]],'live_close'=>['前'=>null,'後'=>'?']];
    $second->diagnostics=json_encode($mixed);
    $working=clone $snap; $latest=clone $live; $official=clone $race;
    DB::$tables['baganriki_snapshots']=[$working]; DB::$tables['baganriki_live_states']=[$latest];
    DB::$tables['t_horse_odds_finder_races']=[$official]; DB::$tables['baganriki_audit_events']=[$first,$second];
    foreach ([BaganrikiCandidateSelection::VERSION,BaganrikiPrompt::PROMPT_VERSION] as $version) {
        $working->release_version=$version;
        foreach ([['09:55:39',[8],[1,2,3,7,9],1],['09:55:40',[8,9],[1,2,3,7],2]] as [$clock,$withdrawn,$remaining,$revision]) {
            BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 '.$clock));
            $view=requestView(); verifyOriginal($view);
            eq($withdrawn,$view['live_state']['cancellations'],'damaged clock field cannot discard the dated cumulative withdrawal');
            eq($remaining,$view['live_state']['uncancelled_candidate_nos'],'verified public horse order survives a clock-only fault');
            eq($revision,$view['live_state']['state_revision'],'dated roster still has an identified state revision');
            eq($revision === 1 ? $remaining : null,$view['live_state']['available_candidate_nos'],'saleability uses the clock known at query time');
        }
        $official->start_time='XXX'; $view=requestView(); verifyOriginal($view);
        eq([],$view['live_state']['available_candidate_nos'],'official race start still closes sales');
        eq([1,2,3,7],$view['live_state']['uncancelled_candidate_nos'],'start flag leaves independently verified withdrawals visible');
        $official->start_time='10:00:00';
    }
    $working->release_version=BaganrikiCandidateSelection::VERSION;
    $second->happened_at=null; $latest->live_close='2026-11-28 09:57:00';
    $second->diagnostics=json_encode(['live_close'=>['前'=>null,'後'=>BaganrikiWorker::dbUs($latest->live_close)]]);
    $latest->cancellations='[8]'; $latest->active_count=13;
    $view=requestView(); verifyOriginal($view);
    eq([8],$view['live_state']['cancellations'],'undated clock-only successor cannot withdraw a horse');
    eq([1,2,3,7,9],$view['live_state']['uncancelled_candidate_nos'],'saved commit still establishes the original and unwithdrawn order');
    eq(null,$view['live_state']['available_candidate_nos'],'unknown shortening time cannot establish current saleability');
    eq(null,$view['live_state']['state_revision'],'cannot assign the undated clock revision to this read');
    $latest->state_revision=3;
    eq(null,requestView()['publication'],'missing ledger suffix cannot prove the undated change at commit');
    $latest->state_revision=2;
    DB::$tables['baganriki_audit_events'][]=clone $second;
    eq(null,requestView()['publication'],'duplicate undated clock revisions cannot authenticate a suffix');
    array_pop(DB::$tables['baganriki_audit_events']);
    $extra=(object)['race_id'=>$snap->race_id,'snapshot_id'=>$snap->id,'kind'=>'R122_OFFICIAL_CLOSE_OBSERVED',
        'happened_at'=>null,'diagnostics'=>json_encode(['sales_close_us'=>BaganrikiWorker::dbUs('2026-11-28 09:56:00')])];
    DB::$tables['baganriki_audit_events'][]=$extra;
    eq(null,requestView()['publication'],'an undated independent official observation may predate the publication');
    // Two conflicting rows at the very revision used by the committed intent cannot be decided by SQL tie order.
    $latest->cancellations='[8,9]'; $latest->active_count=12; $latest->live_close=null;
    $normal=change([8],[8,9],2); $normal->happened_at='2026-11-28 09:55:40';
    $contradiction=change([],[7],1); $contradiction->happened_at=$first->happened_at;
    foreach ([[$first,$contradiction,$normal],[$contradiction,$first,$normal]] as $events) {
        DB::$tables['baganriki_audit_events']=$events;
        eq(null,requestView()['publication'],'conflicting withdrawal evidence at the signed revision in either physical row order');
    }
    DB::$tables['baganriki_audit_events']=[$first,clone $first,$normal];
    $view=requestView(); verifyOriginal($view);
    eq([8,9],$view['live_state']['cancellations'],'an identical repeated dated record proves the same transition once');
    eq([1,2,3,7],$view['live_state']['available_candidate_nos'],'duplicate proof cannot double-count a withdrawal');
    $differentTime=clone $first; $differentTime->happened_at='2026-11-28 09:55:10';
    DB::$tables['baganriki_audit_events']=[$first,$differentTime,$normal];
    eq($id,requestView()['publication']['publication_id'],'consistent horses already withdrawn at both possible times still prove the same commit');
    $differentTime->happened_at='2026-11-28 09:55:21';
    eq(null,requestView()['publication'],'a tied row confirmed after commit cannot authenticate horses at publication');
    $working->release_version=BaganrikiPrompt::PROMPT_VERSION;
    $normal->happened_at=null; DB::$tables['baganriki_audit_events']=[$first,$normal];
    foreach (['09:55:20','09:55:39'] as $clock) {
        BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 '.$clock));
        $view=requestView(); verifyOriginal($view);
        eq(null,$view['live_state']['cancellations'],'legacy undated successor does not assert #9 already withdrawn at query time');
        eq(null,$view['live_state']['available_candidate_nos'],'unknown withdrawal time cannot authorize the latest roster as a saleable list');
    }
    $normal->diagnostics=$second->diagnostics;
    $latest->cancellations='[8]'; $latest->active_count=13; $latest->live_close='2026-11-28 09:57:00';
    $view=requestView(); verifyOriginal($view);
    eq([8],$view['live_state']['cancellations'],'legacy undated clock-only successor leaves the known withdrawal set intact');
    eq(null,$view['live_state']['state_revision'],'legacy read cannot place an undated clock-only successor at the read time');
    eq(null,$view['live_state']['live_close'],'legacy read cannot assign an undated future cutoff to the current state');
    // A later dated state proves that its undated predecessor already happened by this read.
    $third=change([8],[7,8],3); $third->happened_at='2026-11-28 09:55:35';
    $latest->state_revision=3; $latest->cancellations='[7,8]'; $latest->active_count=12;
    DB::$tables['baganriki_audit_events'][]=$third;
    $view=requestView(); verifyOriginal($view);
    eq([7,8],$view['live_state']['cancellations'],'dated legacy successor establishes the preceding state');
    eq(3,$view['live_state']['state_revision'],'latest dated revision remains observable');
    DB::$tables['baganriki_audit_events']=[];
    $view=requestView(); verifyOriginal($view);
    eq([7,8],$view['live_state']['cancellations'],'compatible legacy live row without a dated journal remains readable');
    DB::$tables=$saved;
}
checkIndependentPublicEvidence();
function checkRepeatedLiveNotifications() {
    global $snap,$live;
    $saved = DB::$tables;
    $working = clone $snap; $latest = clone $live;
    DB::$tables['baganriki_snapshots']=[$working]; DB::$tables['baganriki_live_states']=[$latest];
    $one=change([],[8],1); $one->happened_at='2026-11-28 09:55:00';
    $two=change([8],[8,9],2); $two->happened_at='2026-11-28 09:55:40';
    $repeat=clone $two; $repeat->happened_at='2026-11-28 09:55:50';
    $three=change([8,9],[7,8,9],3); $three->happened_at=$repeat->happened_at;
    $latest->live_close='2026-11-28 09:58:00'; $latest->state_revision=3;
    $latest->cancellations='[7,8,9]'; $latest->active_count=11;
    $movement=['前'=>null,'後'=>BaganrikiWorker::dbUs($latest->live_close)];
    $one->diagnostics=json_encode(['cancellations'=>['前'=>[],'後'=>[8]],'live_close'=>$movement]);
    $copy=clone $one;
    $copy->diagnostics=json_encode(['live_close'=>$movement,'cancellations'=>['後'=>[8],'前'=>[]]]);
    foreach ([BaganrikiCandidateSelection::VERSION,BaganrikiPrompt::PROMPT_VERSION] as $version) {
        $working->release_version=$version;
        foreach ([[$copy,$one,$repeat,$two,$three],[$one,$copy,$two,$repeat,$three]] as $journal) {
            DB::$tables['baganriki_audit_events']=$journal;
            foreach ([['09:55:39',[8],[1,2,3,7,9]],['09:55:40',null,null],
                      ['09:55:49',null,null],['09:55:50',[7,8,9],[1,2,3]]] as [$time,$withdrawn,$remaining]) {
                BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 '.$time));
                $view=requestView(); verifyOriginal($view);
                eq($withdrawn,$view['live_state']['cancellations'],'dated notifications for one revision agree outside their interval');
                eq($remaining,$view['live_state']['uncancelled_candidate_nos'],'distinct revision at the same time still removes its horse');
                eq($remaining,$view['live_state']['available_candidate_nos'],'repeated signed clock shortening is applied exactly once');
            }
            BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs($latest->live_close));
            $view=requestView(); verifyOriginal($view);
            eq([],$view['live_state']['available_candidate_nos'],'repeated shortening still closes sales at the verified instant');
            eq([1,2,3],$view['live_state']['uncancelled_candidate_nos'],'closing sales retains the known nonwithdrawn order');
        }
    }
    DB::$tables=$saved;
}
checkRepeatedLiveNotifications();
checkLegacyTimedLedger();
foreach (['20261128-5-05-7-1garbled','20260230-5-05-7-1','202611281-5-05-7-1','20261128-5-05-7-0'] as $invalid) {
    $bad = $controller->getBaganrikiPublishedPrediction($invalid);
    eq('ENTRY_SET_MISMATCH',$bad['diagnostics'][0]['code'],'malformed race ID must not resolve to another race');
}
foreach (['09:55:20.000000','09:55:30.000000','09:55:39.999999'] as $beforeWithdrawal) {
    $view = timeView($beforeWithdrawal);
    eq([1,2,3,7,9],$view['available'],'candidate still available at '.$beforeWithdrawal);
    eq([8],$view['roster']['withdrawn'],'withdrawal history at '.$beforeWithdrawal);
}
eq([1,2,3,7],timeView('09:55:40.000000')['available'],'withdrawal effective at exact confirmation time');
eq([1,2,3,7],timeView('09:58:59.999999')['available'],'before sales close');
eq([],timeView('09:59:00.000000')['available'],'sales close exact microsecond');
try { timeView('09:55:19.999999'); throw new RuntimeException('future publication leaked'); }
catch (InvalidArgumentException $e) { eq('PUBLICATION_REFERENCE_MISMATCH',$e->getMessage(),'one microsecond before commit'); }
BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:55:30'));
$historicalLive=requestView();
eq([1,2,3,7,9],$historicalLive['live_state']['available_candidate_nos'],'ordinary endpoint before later withdrawal');
eq(13,$historicalLive['live_state']['active_count'],'active count at query time');
eq(1,$historicalLive['live_state']['state_revision'],'overlay belongs to the visible revision');
BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:56:00'));
$open=requestView(); verifyOriginal($open);
eq([1,2,3,7],$open['live_state']['available_candidate_nos'],'while on sale; #9 withdrew after publication');
$compat=compatibleView();
eq($id,$compat['second']['prediction']['publication_id'],'compat trusted original');
eq([1,2,3,7,9],$compat['second']['prediction']['published_candidate_nos'],'compat original order');
eq([1,2,3,7],$compat['second']['prediction']['active_candidate_nos'],'compat current withdrawal');
$pub->publication_quota=null; verifyOriginal(requestView());
eq($q,requestView()['publication']['publication_quota'],'recovered digest-bound quota');
$pub->publication_quota=json_encode($q);
$race->start_time='XXX';
$started=requestView(); verifyOriginal($started);
eq(0,DB::$locks,'reading the public API takes no write locks');
eq([], $started['live_state']['available_candidate_nos'],'no currently saleable horses after start');
eq(0,$started['live_state']['available_candidate_count'],'known zero after start');
eq([1,2,3,7],$started['live_state']['uncancelled_candidate_nos'],'remaining nonwithdrawn horses');
eq([8,9],$started['live_state']['cancellations'],'both current withdrawals');
eq(false,BaganrikiWorker::deadlines($snap,$live,false,true)['ok'],'no live action after start');
try { BaganrikiPublishedRead::checkPrevious($snap,$live); throw new \RuntimeException('write gate accepted XXX'); }
catch (\InvalidArgumentException $e) { eq('PUBLICATION_CLOCK_UNAVAILABLE',$e->getMessage(),'strict previous-head check'); }
$race->start_time='?'; $unknown=requestView(); verifyOriginal($unknown);
eq(null,$unknown['live_state']['available_candidate_nos'],'saleability unknown');
eq(null,$unknown['live_state']['available_candidate_count'],'unknown is distinct from zero');
eq([1,2,3,7],$unknown['live_state']['uncancelled_candidate_nos'],'withdrawals remain verifiable without a sale clock');
$race->start_time='10:00:00'; BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:59:01'));
eq([],requestView()['live_state']['available_candidate_nos'],'after close even before XXX');
DB::$tables['t_horse_odds_finder_races']=[]; $missing=requestView(); verifyOriginal($missing);
eq(null,$missing['live_state']['available_candidate_nos'],'missing current official row');
DB::$tables['t_horse_odds_finder_races']=[$race];
$event=array_pop(DB::$tables['baganriki_audit_events']);
$broken=requestView(); verifyOriginal($broken);
eq(null,$broken['live_state']['cancellations'],'missing later withdrawal not inferred at query time');
eq(null,$broken['live_state']['uncancelled_candidate_nos'],'old cancellation set not copied to today');
$compat=compatibleView();
eq('LIVE_STATE_UNAVAILABLE',$compat['state'],'compat unavailable current state');
eq([1,2,3,7,9],$compat['second']['prediction']['published_candidate_nos'],'compat retains verified original');
eq(null,$compat['second']['prediction']['active_candidate_nos'],'compat unknown live candidates');
eq(null,$compat['second']['prediction']['cancelled'],'compat unknown withdrawals');
DB::$tables['baganriki_audit_events'][]=$event;
$live->cancellations='[8,10]'; $wrong=compatibleView();
eq('LIVE_STATE_UNAVAILABLE',$wrong['state'],'structurally valid but wrong withdrawals');
eq(null,$wrong['second']['prediction']['active_candidate_nos'],'unverified cancellation never removes #10');
$live->cancellations='[8,9]';
$event->happened_at=null; $undated=requestView(); verifyOriginal($undated);
eq(null,$undated['live_state']['cancellations'],'undated separate later withdrawal has unknown effective time');
$event->happened_at='2026-11-28 09:55:40';

$firstEvent=DB::$tables['baganriki_audit_events'][0];
$firstEvent->happened_at='2026-11-28 09:55:20.000001';
eq(null, requestView()['publication'], 'commit cannot use a future withdrawal revision');
$firstEvent->happened_at='2026-11-28 09:55:00';
$event->happened_at='2026-11-28 09:55:19.999999';
eq(null, requestView()['publication'], 'commit cannot ignore a verified earlier withdrawal');
$event->happened_at='2026-11-28 09:55:20.000000';
verifyOriginal(requestView()); // Equal database timestamps, distinct authenticated revisions.
$event->happened_at='2026-11-28 09:55:40';
// Revisions supply the order when SQL timestamps tie. A time query must see exactly a revision prefix.
$baselineEvents = DB::$tables['baganriki_audit_events'];
$newSecond = clone $event;
$third = change([8,9],[7,8,9],3);
$newSecond->happened_at = '2026-11-28 09:55:45';
$third->happened_at = '2026-11-28 09:55:40';
DB::$tables['baganriki_audit_events'] = [$third,$firstEvent,$newSecond];
$live->state_revision = 3; $live->cancellations = '[7,8,9]'; $live->active_count = 11;
BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:56:00'));
$settled = requestView(); verifyOriginal($settled);
eq([1,2,3],$settled['live_state']['available_candidate_nos'],'both confirmed revisions are visible despite crossed event times');
eq(3,$settled['live_state']['state_revision'],'settled overlay uses the last confirmed revision');
eq([1,2,3,7,9],timeView('09:55:39.999999')['available'],'query before both crossed revisions');
$between = timeView('09:55:40.000000');
eq($id,$between['pub']->publication_id,'a gap in the current chronology preserves the confirmed publication');
eq(null,$between['uncancelled'],'later revision cannot be applied without the previous one');
eq('LIVE_STATE_UNAVAILABLE',$between['live_issue'],'ambiguous current revision reported');
eq([1,2,3],timeView('09:55:45.000000')['available'],'current chronology becomes determinate at the last confirmation');
$newSecond->happened_at = $third->happened_at = $pub->published_at;
$tied = timeView('09:55:20.000000');
eq([1,2,3,7,9],array_column($tied['candidates'],'horse_no'),'original order survives two simultaneous later withdrawals');
eq([1,2,3],$tied['available'],'all later withdrawals confirmed in the query microsecond are visible');
eq([7,8,9],$tied['roster']['withdrawn'],'same timestamp keeps all confirmed withdrawals');

$live->state_revision = 2; $live->cancellations = '[8,9]'; $live->active_count = 12;
DB::$tables['baganriki_audit_events'] = [$firstEvent,$newSecond];
function recordClose($event, $closeTime) {
    $data=json_decode($event->diagnostics,true);
    $data['live_close']=['前'=>null,'後'=>BaganrikiWorker::dbUs($closeTime)];
    $event->diagnostics=json_encode($data);
}
$live->live_close = '2026-11-28 09:56:00';
recordClose($newSecond,$live->live_close);
$tiedClose = requestView(); verifyOriginal($tiedClose);
eq([],$tiedClose['live_state']['available_candidate_nos'],'current sale closes at the revision after commit');
eq([1,2,3,7],$tiedClose['live_state']['uncancelled_candidate_nos'],'later revision still removes the withdrawn horse');

$newFirst = clone $firstEvent; $newFirst->happened_at = $pub->published_at;
DB::$tables['baganriki_audit_events'] = [$newFirst,$event];
$live->live_close = '2026-11-28 09:56:20';
recordClose($newFirst,$live->live_close);
verifyOriginal(requestView()); // The signed revision permits publication exactly on its own effective deadline.
$live->live_close = '2026-11-28 09:56:19.999999';
recordClose($newFirst,$live->live_close);
eq(null,requestView()['publication'],'one microsecond after the deadline of a signed revision is too late');

// A later signed revision cannot authenticate a publication before an earlier revision it includes.
$newFirst = clone $firstEvent; $newFirst->happened_at = '2026-11-28 09:55:25';
$closeOnly = clone $event; $closeOnly->happened_at = '2026-11-28 09:55:17'; $closeOnly->diagnostics = '{}';
$live->live_close = '2026-11-28 09:58:55';
recordClose($closeOnly,$live->live_close);
DB::$tables['baganriki_audit_events'] = [$closeOnly,$newFirst];
$live->cancellations = '[8]'; $live->active_count = 13;
$resigned = $intentData; $resigned['revisions']['state'] = 2;
$resignedHash = hash('sha256',BaganrikiPrompt::canonical($resigned));
$resignedId = 'pub-'.$snap->race_id.'-0-'.substr($resignedHash,0,12);
$pub->used_state_revision = $intent->read_state_revision = 2;
$pub->publication_id = $intent->publication_id = $live->latest_publication_id = $resignedId;
$intent->intent_hash = $resignedHash;
$futureRevision = requestView();
eq(null,$futureRevision['publication'],'non-final signed withdrawal cannot occur after publication');
eq('PUBLICATION_REFERENCE_MISMATCH',$futureRevision['diagnostics'][0]['code'],'inconsistent signed history refused');
$newFirst->happened_at = '2026-11-28 09:55:19';
$settledCommit = requestView();
eq($resignedId,$settledCommit['publication']['publication_id'],'every included revision was confirmed by commit');
eq([1,2,3,7,9],$settledCommit['live_state']['available_candidate_nos'],'fully settled signed state remains readable');
$pub->used_state_revision = $intent->read_state_revision = 1;
$pub->publication_id = $intent->publication_id = $live->latest_publication_id = $id;
$intent->intent_hash = $digest;
DB::$tables['baganriki_audit_events'] = $baselineEvents;
$live->live_close = null; $live->cancellations = '[8,9]'; $live->active_count = 12;
BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:59:01'));

// Two separate commits can share a timestamp with two withdrawals. The head ID and each signed state order them.
$sameSecond = clone $event; $sameSecond->happened_at = $pub->published_at;
$sameThird = change([8,9],[7,8,9],3); $sameThird->happened_at = $pub->published_at;
DB::$tables['baganriki_audit_events'] = [$sameThird,$firstEvent,$sameSecond];
$secondPub = clone $pub; $secondIntent = clone $intent;
$secondIntent->id = $secondPub->intent_id = 33;
$secondPub->used_state_revision = $secondIntent->read_state_revision = 2;
$secondIntent->read_publication_revision = 1;
$secondRows = [];
foreach ([3,2,1,7,10] as $no) { $secondRows[] = ['horse_no'=>$no,'band'=>$no <= 6 ? 'A' : 'B','bonus'=>0]; }
$secondData = $intentData; $secondData['revisions']['state'] = 2; $secondData['candidates'] = $secondRows;
$secondIntent->intent_hash = hash('sha256',BaganrikiPrompt::canonical($secondData));
$secondId = 'pub-'.$snap->race_id.'-0-'.substr($secondIntent->intent_hash,0,12);
$secondIntent->publication_id = $secondPub->publication_id = $live->latest_publication_id = $secondId;
$secondPub->candidates = json_encode($secondRows); $secondPub->active_count = 12;
$secondPub->evidence = json_encode(['cancelled'=>[8,9],'shortfalls'=>[],'fill'=>[],'actual_quota'=>$q]);
$live->publication_revision = 2; $live->state_revision = 3;
$live->active_count = 11; $live->cancellations = '[7,8,9]';
DB::$tables['baganriki_publication_intents'] = [$secondIntent,$intent];
BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs($pub->published_at));
foreach ([[$pub,$secondPub],[$secondPub,$pub]] as $twoPublications) {
    DB::$tables['baganriki_publications'] = $twoPublications;
    $latest = requestView();
    eq($secondId,$latest['publication']['publication_id'],'head identifies the later same-microsecond publication');
    eq([3,2,1,7,10],array_column($latest['publication']['candidates'],'horse_no'),'later publication used the second cancellation state');
    eq([3,2,1,10],$latest['live_state']['available_candidate_nos'],'third cancellation overlays only the current candidates');
}
$older = BaganrikiPublishedRead::load($snap,$live,$intent);
eq([1,2,3,7,9],array_column($older['candidates'],'horse_no'),'earlier same-time commit still has its own candidate order');
eq([8],$older['roster']['withdrawn'],'earlier same-time commit used only its signed revision');

// P2's t2 is captured before commit. Two real reads can still observe P1 and P2 on either side of the commit.
$secondPub->published_at = '2026-11-28 09:55:55';
$sameSecond->happened_at = '2026-11-28 09:55:40';
DB::$tables['baganriki_audit_events'] = [$firstEvent,$sameSecond];
DB::$tables['baganriki_publication_intents'] = [$intent]; DB::$tables['baganriki_publications'] = [$pub];
$live->latest_publication_id = $id; $live->publication_revision = 1; $live->state_revision = 2;
$live->active_count = 12; $live->cancellations = '[8,9]';
foreach (['09:55:50','09:55:55.000001'] as $when) {
    BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 '.$when));
    $readBeforeCommit = requestView();
    verifyOriginal($readBeforeCommit);
    eq([1,2,3,7],$readBeforeCommit['live_state']['available_candidate_nos'],'P1 as actually observed after the withdrawal');
}
DB::$tables['baganriki_publication_intents'] = [$intent,$secondIntent]; DB::$tables['baganriki_publications'] = [$pub,$secondPub];
$live->latest_publication_id = $secondId; $live->publication_revision = 2;
BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:55:55.000010'));
$readAfterCommit = requestView();
eq($secondId,$readAfterCommit['publication']['publication_id'],'fresh transaction observes P2 after commit');
eq([3,2,1,7,10],$readAfterCommit['live_state']['available_candidate_nos'],'candidate display refreshed with newly visible P2');
// A retry may request P1 after P2 was committed. The retry returns P1's saved result, the public endpoint stays on P2.
$applied = ['state'=>2,'response'=>1];
$replayFirst = static fn() => BaganrikiPublishedRead::replay($snap,$live,$intent,$digest,['state'=>1,'response'=>1]);
$replaySecond = static fn() => BaganrikiPublishedRead::replay($snap,$live,$secondIntent,$secondIntent->intent_hash,$applied);
eq([1,2,3,7,9],array_column($replayFirst()['candidates'],'horse_no'),'retry of P1 returns its own original order');
eq([3,2,1,7,10],array_column($replaySecond()['candidates'],'horse_no'),'retry of P2 returns the original head order');
eq($secondId,requestView()['publication']['publication_id'],'retries leave the current publication unchanged');
DB::$tables['baganriki_publications'] = [$pub];
eq(null,requestView()['publication'],'missing P2 row never substitutes P1');
foreach ([$replayFirst,$replaySecond] as $retryRead) {
    try { $retryRead(); throw new RuntimeException('replayed without a committed head'); }
    catch (InvalidArgumentException $error) { eq('PUBLICATION_REFERENCE_MISMATCH',$error->getMessage(),'both retries require the committed head'); }
}
DB::$tables['baganriki_publications'] = [$secondPub,$pub];
eq([3,2,1,7,10],array_column($replaySecond()['candidates'],'horse_no'),'retry succeeds after the partial record is restored');
eq($secondId,requestView()['publication']['publication_id'],'same head after restoration and retry');

try { timeView('09:55:50'); throw new RuntimeException('current head leaked into an unobserved past view'); }
catch (InvalidArgumentException $error) { eq('PUBLICATION_REFERENCE_MISMATCH',$error->getMessage(),'today’s head cannot prove which ID a past read observed'); }

DB::$tables['baganriki_publication_intents'] = [$intent]; DB::$tables['baganriki_publications'] = [$pub];
DB::$tables['baganriki_audit_events'] = $baselineEvents;
$live->latest_publication_id = $id; $live->publication_revision = 1; $live->state_revision = 2;
$live->active_count = 12; $live->cancellations = '[8,9]';
BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:59:01'));

$savedEvidence=$pub->evidence;
$transferRows=[];
foreach ([1,2,7,9,10] as $n) { $transferRows[]=['horse_no'=>$n,'band'=>$n<=6?'A':'B','bonus'=>0]; }
$transferIntent=$intentData; $transferIntent['candidates']=$transferRows;
$transferHash=hash('sha256',BaganrikiPrompt::canonical($transferIntent));
$transferId='pub-'.$snap->race_id.'-0-'.substr($transferHash,0,12);
$intent->publication_id=$pub->publication_id=$live->latest_publication_id=$transferId;
$intent->intent_hash=$transferHash;
$pub->candidates=json_encode($transferRows);
$pub->evidence=json_encode(['cancelled'=>[8], 'shortfalls'=>[],
    'actual_quota'=>['A'=>2,'B'=>3,'D'=>0], 'fill'=>[['horse_no'=>9,'requested'=>'A','actual'=>'B']]]);
$rawTransfer=$pub->evidence;
$transfer=requestView();
eq($transferId,$transfer['publication']['publication_id'],'unsealed annotation cannot hide the signed original');
eq([1,2,7,9,10],array_column($transfer['publication']['candidates'],'horse_no'),'signed order is retained');
eq([['horse_no'=>10,'requested'=>'A','actual'=>'B']],$transfer['publication']['evidence']['fill'],'last verified donor-band horse took the vacancy');
eq('RECONSTRUCTED_FROM_PUBLICATION_ORDER',$transfer['publication']['evidence']['fill_source'],'annotation origin disclosed');
eq($rawTransfer,$pub->evidence,'display must not rewrite the original');
try { BaganrikiPublishedRead::checkPrevious($snap,$live); throw new RuntimeException('unverified transfer entered a write'); }
catch (InvalidArgumentException $e) { eq('PUBLICATION_DATA_INVALID',$e->getMessage(),'new commits do not inherit display-only reconstruction'); }
$intent->publication_id=$pub->publication_id=$live->latest_publication_id=$id;
$intent->intent_hash=$digest; $pub->candidates=json_encode($rows); $pub->evidence=$savedEvidence;
$intent->created_at='2026-11-28 09:55:20.000001';
eq(null,requestView()['publication'],'publication cannot predate the committed intent');
$intent->created_at='2026-11-28 09:55:20'; verifyOriginal(requestView());
$time=$pub->published_at; $pub->published_at='2026-11-28 10:00:01';
eq(null,requestView()['publication'],'future publication rejected');
$pub->published_at='2026-11-28 09:58:59';
eq(null,requestView()['publication'],'publication after the recorded effective deadline rejected');
$pub->published_at=$time;
$intent->intent_hash=str_repeat('0',64);
eq(null,requestView()['publication'],'invalid commit must not be shown as history');
eq(null,compatibleView()['second']['prediction']['publication_id'] ?? null,'compat rejects a different digest');
$intent->intent_hash=$digest;
$live->latest_publication_id=null;
eq(null,requestView()['publication'],'no verified head');
$race->start_time='XXX'; $live->publication_revision=0; $live->state_revision=3;
$live->active_count=0; $live->cancellations=json_encode(range(1,14));
DB::$tables['baganriki_publication_intents']=[]; DB::$tables['baganriki_publications']=[];
$all=change([8,9],range(1,14),3); $all->happened_at='2026-11-28 09:55:55';
DB::$tables['baganriki_audit_events'][]=$all;
$allClosed=requestView();
eq('CANCELLED',$allClosed['state'],'verified all withdrawals even if no head and the race has started');
eq(0,$allClosed['live_state']['active_count'],'empty active roster without publication');
eq(null,$allClosed['publication'],'cancelled race does not create a publication');
echo "PASS public API: $assertions history, saleability, clock and identity assertions\n";
}
