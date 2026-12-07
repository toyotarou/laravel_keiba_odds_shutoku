<?php
/* Regression for previously published race histories. The read controllers and timestamp logic are real. */
namespace App\Http\Controllers { class Controller {} }
namespace App\Http\Controllers\Api {
    // Freeze elapsed time between the three real GET handlers at exact microsecond boundaries.
    function gettimeofday() { return ['sec'=>1800000000, 'usec'=>0]; }
}
namespace Illuminate\Http { class Request {function __construct(private array $values) {} function query($key,$default=null){return $this->values[$key]??$default;}} }
namespace {
use App\Http\Controllers\Api\{AiController, BaganrikiCandidateSelection, BaganrikiPrompt, BaganrikiPublishedRead, BaganrikiTime, BaganrikiWorker};

$work = realpath($argv[1] ?? (is_dir(__DIR__.'/../work') ? __DIR__.'/../work' : __DIR__.'/../suite/work'));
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
function app($c=null) { if ($c === AiController::class) return $GLOBALS['controller']; return new class { public function runningInConsole() { return true; } }; }
function env($name, $default = null) { $v = getenv($name); return $v === false ? $default : $v; }
function response() { return new class { public function json($body,$code=200,$headers=[]) { return $body; } }; }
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

function readAt(string $clock): array
{
    BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 '.$clock));
    $formal = requestView();
    $detail = compatibleView()['second'] ?? null;
    $day = (new \App\Http\Controllers\Api\HistoryController())->getHorseOddsFinderAiAnalysisByDate(
        new \Illuminate\Http\Request(['date'=>'2026-11-28']));
    return [$formal,$detail,$day['data'][0]['second'] ?? null];
}

$snap->release_version = BaganrikiPrompt::PROMPT_VERSION;
$live->state_revision = 1;
$live->cancellations = '[8]';
$live->active_count = 13;
DB::$tables['baganriki_audit_events'] = [change([], [8], 1)];
DB::$tables['baganriki_audit_events'][0]->happened_at = '2026-11-28 09:50:00';
$common['prompt_version'] = $snap->release_version;
$common['schema_version'] = BaganrikiPrompt::SCHEMA_VERSION;
$snap->common_json = $snap->input_json_1st = json_encode($common);
$snap->snapshot_hash = hash('sha256', $snap->common_json);
function commitRecord($original, $originalIntent, array $numbers, int $ordinal, string $clock): array {
    global $snap, $q;
    $pub = clone $original;
    $intent = clone $originalIntent;
    $rows = array_map(static fn($n) => ['horse_no'=>$n, 'band'=>$n <= 6 ? 'A' : 'B', 'bonus'=>0], $numbers);
    $digest = hash('sha256', BaganrikiPrompt::canonical(['snapshot_hash'=>$snap->snapshot_hash,'quota'=>$q,
        'candidates'=>$rows,'revisions'=>['state'=>1,'response'=>$ordinal+1]]));
    $pub->intent_id = $intent->id = 41 + $ordinal;
    $pub->publication_id = $intent->publication_id = 'pub-'.$snap->race_id.'-0-'.substr($digest,0,12);
    $pub->used_response_revision = $intent->read_response_revision = $ordinal + 1;
    $pub->candidates = json_encode($rows);
    $pub->published_at = $intent->created_at = '2026-11-28 '.$clock;
    $intent->intent_hash = $digest;
    $intent->read_publication_revision = $ordinal;
    return [$pub,$intent];
}
$p1Horses=[1,2,3,7,9]; $p2Horses=[2,3,4,7,10];
[$p1,$i1] = commitRecord($pub,$intent,$p1Horses,0,'09:55:00.000000');
[$p2,$i2] = commitRecord($pub,$intent,$p2Horses,1,'09:57:00.000000');
$live->latest_publication_id = $p2->publication_id;
$live->response_revision = 2;
$live->publication_revision = 2;
$failures = 0;
function decision(string $name, string $clock, ?object $want, ?string $code = null): void {
    global $failures,$assertions;
    [$api,$detail,$day] = readAt($clock);
    $expected = $want->publication_id ?? null;
    $ids = [$api['publication']['publication_id'] ?? null,$detail['prediction']['publication_id'] ?? null,$day['prediction']['publication_id'] ?? null];
    $horses = [$api['publication']['candidates'] ?? null,$detail['prediction']['published_candidate_nos'] ?? null,$day['prediction']['published_candidate_nos'] ?? null];
    if (is_array($horses[0])) { $horses[0]=array_column($horses[0],'horse_no'); }
    $expectedHorses = $want === null ? null : array_column(json_decode($want->candidates, true),'horse_no');
    $actualCode = $api['diagnostics'][0]['code'] ?? null;
    $ok = $ids === [$expected,$expected,$expected] && $horses === [$expectedHorses,$expectedHorses,$expectedHorses]
        && ($code === null || $code === $actualCode);
    printf("%s %s %s\n",$ok?'PASS':'FAIL',$name,json_encode(['ids'=>$ids,'horses'=>$horses,'diagnostic'=>$actualCode],JSON_UNESCAPED_UNICODE));
    if (!$ok) { ++$failures; }
    if ($want !== null && !isset($want->published_at)
        && (($api['publication']['published_at'] ?? null) !== null || ($detail['prediction']['published_at'] ?? null) !== null
        || ($day['prediction']['published_at'] ?? null) !== null)) {
        throw new \RuntimeException('A lower bound cannot be displayed as the publication time.');
    }
    ++$assertions;
}
foreach ([false,true] as $reverse) {
    $suffix = $reverse ? '/reverse' : '/forward';
    DB::$tables['baganriki_publications'] = $reverse ? [$p2,$p1] : [$p1,$p2];
    DB::$tables['baganriki_publication_intents'] = $reverse ? [$i1,$i2] : [$i2,$i1];
    $live->latest_publication_id = $p2->publication_id;
    $live->publication_revision = 2;
    $p1->published_at = '09:55:00';
    $p2->published_at = null;
    $i2->created_at = '2026-11-28 09:57:00.000000';
    decision('future-linked-intent'.$suffix, '09:56:59.999999',null,'PUBLICATION_REFERENCE_MISMATCH');
    decision('at-linked-intent'.$suffix,'09:57:00.000000',$p2);
    $i2->created_at = '2026-11-28 09:58:00.000000';
    decision('at-deadline'.$suffix,'09:59:01',$p2);
    $i2->created_at = '2026-11-28 09:58:00.000001';
    decision('past-deadline'.$suffix,'09:59:01',null,'PUBLICATION_CLOCK_UNAVAILABLE');
    $p2->published_at = '09:57:21';
    decision('created-after-recorded-publication'.$suffix,'09:59:01',null,'PUBLICATION_REFERENCE_MISMATCH');
    $i2->created_at = '2026-11-28 09:57:00';
    decision('earlier-intent-is-compatible'.$suffix,'09:57:21',$p2);
    $p2->published_at = null;
    $i2->created_at = null;
    decision('all-own-times-unknown'.$suffix,'09:57:21',$p2);
    $i1->created_at = '2026-11-28 09:58:02';
    decision('another-commits-time-does-not-prove-this-clock'.$suffix,'09:57:21',$p2);
    $i1->created_at = '2026-11-28 09:55:00.000000';
    unset($live->publication_revision);
    $live->latest_publication_id = $p1->publication_id;
    decision('stale-pointer-without-counter'.$suffix,'09:57:21',null,'PUBLICATION_REFERENCE_MISMATCH');
    $live->latest_publication_id = $p2->publication_id;
    decision('correct-pointer-without-counter'.$suffix,'09:57:21',$p2);
    DB::$tables['baganriki_publication_intents'] = [$i1];
    decision('observed-P2-with-only-P1-intent'.$suffix,'09:57:21',$p2);
}
// Old clock strings can have minute, second or truncated fractional precision.
$live->latest_publication_id = $p2->publication_id;
$live->publication_revision = 2;
DB::$tables['baganriki_publication_intents'] = [$i1,$i2];
$i2->created_at = '2026-11-28 09:57:12.123456';
foreach (['09:57','09:57:12','09:57:12.12','2026-11-28T00:57:12.123Z','09:57:12.123456'] as $rawTime) {
    $p2->published_at = $rawTime;
    decision('narrower-clock-before-intent/'.$rawTime,'09:57:12.123455',null,'PUBLICATION_REFERENCE_MISMATCH');
    decision('narrower-clock-at-intent/'.$rawTime,'09:57:12.123456',$p2);
}
foreach (['09:56','09:57:11','09:57:12.11','2026-11-28T00:57:12.122Z','09:57:12.123455'] as $rawTime) {
    $p2->published_at = $rawTime;
    decision('incompatible-precision/'.$rawTime,'09:57:13',null,'PUBLICATION_REFERENCE_MISMATCH');
}
// A cutoff shortened in the very same microsecond belongs to the publication only when its used state includes it.
DB::$tables['baganriki_publications'] = [$p1,$p2];
DB::$tables['baganriki_publication_intents'] = [$i1,$i2];
$live->publication_revision = 2;
$i2->created_at = '2026-11-28 09:57:00.000000';
$p2->published_at = null;
$transition = change([],[],2);
$transition->happened_at = $i2->created_at;
$live->live_close = '2026-11-28 09:57:59';
$live->state_revision = 2;
$transition->diagnostics = json_encode(['live_close'=>['前'=>null,'後'=>BaganrikiWorker::dbUs($live->live_close)]]);
DB::$tables['baganriki_audit_events'][] = $transition;
$p2->used_state_revision = $i2->read_state_revision = 1;
decision('tied-cutoff-follows-used-state','09:57:02',$p2);
$p2->used_state_revision = $i2->read_state_revision = 2;
decision('tied-cutoff-already-used','09:57:02',null,'PUBLICATION_CLOCK_UNAVAILABLE');
unset($p2->used_state_revision, $i2->read_state_revision);
decision('tied-cutoff-order-unproven','09:57:02',$p2);
// The publication audit stores an explicitly named commit instant in addition to its event timestamp.
function publishedAudit(object $p, object $i, string $time): object {
    global $snap;
    return (object)['snapshot_id'=>$snap->id, 'race_id'=>$snap->race_id,'kind'=>'PUBLISHED',
        'old_revision'=>$i->read_publication_revision,'new_revision'=>$i->read_publication_revision+1,
        'related_id'=>$p->publication_id,'happened_at'=>BaganrikiWorker::toDb(BaganrikiTime::us($time)),
        'diagnostics'=>json_encode(['publication_id'=>$p->publication_id,'intent_hash'=>$i->intent_hash,'committed_at'=>$time])];
}
$live->state_revision = $p2->used_state_revision = $i2->read_state_revision = 1;
$live->live_close = null;
$firstChange = DB::$tables['baganriki_audit_events'][0];
$i2->created_at = null;
$oldEvent = publishedAudit($p1,$i1,'2026-11-28T09:55:00+09:00');
$headEvent = publishedAudit($p2,$i2,'2026-11-28T09:58:00.000001+09:00');
DB::$tables['baganriki_audit_events'] = [$firstChange,$oldEvent,$headEvent];
decision('audited-after-deadline','09:59:00',null,'PUBLICATION_CLOCK_UNAVAILABLE');
$headEvent = publishedAudit($p2,$i2,'2026-11-28T00:58:00.000000Z');
DB::$tables['baganriki_audit_events'] = [$headEvent,$firstChange,$oldEvent];
decision('audited-future','09:57:59.999999',null,'PUBLICATION_REFERENCE_MISMATCH');
decision('audited-exactly-at-deadline','09:58:00.000000',$p2);
DB::$tables['baganriki_publication_intents'] = [$i1];
decision('audited-future-with-lost-own-intent','09:57:59.999999',null,'PUBLICATION_REFERENCE_MISMATCH');
DB::$tables['baganriki_publication_intents'] = [$i1,$i2];
$i2->created_at = '2026-11-28 09:58:00.000001';
decision('intent-after-own-audited-commit','09:59:00',null,'PUBLICATION_REFERENCE_MISMATCH');
$i2->created_at = null;
$p2->published_at = '09:57';
decision('stored-and-audited-clocks-disagree','09:59:00',null,'PUBLICATION_REFERENCE_MISMATCH');
$p2->published_at = '09:58';
decision('audited-commit-matches-rounded-clock','09:59:00',$p2);
$p2->published_at = null;
$other = clone $headEvent; $other->snapshot_id = 25;
$otherRace = clone $headEvent; $otherRace->race_id = '20261129-5-05-7-1';
$otherId = clone $headEvent; $otherId->related_id = $p1->publication_id;
$wrongPayload = clone $headEvent; $wrongPayload->diagnostics = $oldEvent->diagnostics;
$noCommit = clone $headEvent; $noCommit->diagnostics=json_encode(['publication_id'=>$p2->publication_id,'intent_hash'=>$i2->intent_hash]);
DB::$tables['baganriki_audit_events'] = [$firstChange,$oldEvent,$other,$otherRace,$otherId,$wrongPayload,$noCommit];
decision('unrelated-or-unconfirmed-audit-clocks','09:57:00',$p2);
$otherClock = publishedAudit($p2,$i2,'2026-11-28T09:57:59.999999+09:00');
foreach ([[$headEvent,$otherClock],[$otherClock,$headEvent]] as $index=>$events) {
    DB::$tables['baganriki_audit_events'] = array_merge([$firstChange],$events);
    decision('contradictory-own-audits-'.$index,'09:59:00',null,'PUBLICATION_REFERENCE_MISMATCH');
}
DB::$tables['baganriki_audit_events'] = [$firstChange,$headEvent,clone $headEvent];
decision('identical-own-audits','09:58:00',$p2);
echo "$assertions decisions; $failures failures\n";
exit($failures ? 1 : 0);
}
