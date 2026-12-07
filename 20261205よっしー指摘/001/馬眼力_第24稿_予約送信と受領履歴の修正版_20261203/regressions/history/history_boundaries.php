<?php
/* Regression for previously published race histories. The read controllers and timestamp logic are real. */
namespace App\Http\Controllers { class Controller {} }
namespace Illuminate\Http { class Request {function __construct(private array $values) {} function query($key,$default=null){return $this->values[$key]??$default;}} }
namespace {
use App\Http\Controllers\Api\{AiController, BaganrikiCandidateSelection, BaganrikiPrompt, BaganrikiPublishedRead, BaganrikiWorker};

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

function checkHead(array $views, ?string $expected, ?string $code = null): array
{
    [$formal,$detail,$day] = $views;
    eq([$expected,$expected,$expected],[$formal['publication']['publication_id'] ?? null,
        $detail['prediction']['publication_id'] ?? null,$day['prediction']['publication_id'] ?? null],'formal/detail/day head');
    $wanted = $expected === null ? null : [1,2,3,7,9];
    eq($wanted,isset($formal['publication']['candidates']) ? array_column($formal['publication']['candidates'],'horse_no') : null,'stored list');
    eq($wanted,$detail['prediction']['published_candidate_nos'] ?? null,'detail stored list');
    eq($wanted,$day['prediction']['published_candidate_nos'] ?? null,'day stored list');
    if ($code !== null) { eq($code,$formal['diagnostics'][0]['code'] ?? null,'failure classification'); }
    return $formal;
}

// A changed cutoff belongs to the later state. The signed predecessor, read-time roster,
// and present-day saleability have different evidence requirements.
[$first,$second] = DB::$tables['baganriki_audit_events'];
$live->live_close = '2026-11-28 09:58:20';
$note = ['cancellations'=>['前'=>[8],'後'=>[8,9]],'live_close'=>['前'=>null,'後'=>'?']];
$second->diagnostics = json_encode($note);
$before = checkHead(readAt('09:55:30'),$id);
eq([8],$before['live_state']['cancellations'],'old withdrawal confirmed');
$after = checkHead(readAt('09:55:45'),$id);
eq([8,9],$after['live_state']['cancellations'],'new withdrawal confirmed');
eq(null,$after['live_state']['available_candidate_nos'],'unverified changed cutoff cannot authorize sales');
$third=change([8,9],[7,8,9],3);
$third->happened_at='2026-11-28 09:55:50';
$live->cancellations='[7,8,9]'; $live->active_count=11; $live->state_revision=3;
DB::$tables['baganriki_audit_events'][]=$third;
$afterMore=checkHead(readAt('09:55:51'),$id);
eq([7,8,9],$afterMore['live_state']['cancellations'],'additional successor cannot erase a dated decision');
array_pop(DB::$tables['baganriki_audit_events']);
checkHead(readAt('09:55:51'),null,'PUBLICATION_CLOCK_UNAVAILABLE');
$live->cancellations='[8,9]'; $live->active_count=12; $live->state_revision=2;
$second->happened_at='2026-11-28 09:55:20';
checkHead(readAt('09:55:45'),$id);
$second->happened_at='2026-11-28 09:55:19.999999';
checkHead(readAt('09:55:45'),null,'PUBLICATION_REFERENCE_MISMATCH');
$second->happened_at='2026-11-28 09:55:40';
$note['live_close']['前']=BaganrikiWorker::dbUs('2026-11-28 09:58:45');
$second->diagnostics=json_encode($note);
checkHead(readAt('09:55:45'),null,'PUBLICATION_CLOCK_UNAVAILABLE');
$note['live_close']['前']=null;
$note['live_close']['後']=BaganrikiWorker::dbUs($live->live_close);
$second->diagnostics=json_encode($note);
$ok=checkHead(readAt('09:55:45'),$id);
eq([1,2,3,7],$ok['live_state']['available_candidate_nos'],'readable later cutoff');

// The last change has no horse component. A dated earlier withdrawal can still be rewound.
$snap->release_version = BaganrikiPrompt::PROMPT_VERSION;
$second->diagnostics=json_encode(['cancellations'=>['前'=>[8],'後'=>[8,9]]]);
$third=change([],[],3);
$third->happened_at=null;
$third->diagnostics=json_encode(['live_close'=>['前'=>null,'後'=>BaganrikiWorker::dbUs($live->live_close)]]);
$live->state_revision=3;
DB::$tables['baganriki_audit_events']=[$first,$second,$third];
$before=checkHead(readAt('09:55:30'),$id);
eq([8],$before['live_state']['cancellations'],'undated future clock leaves earlier withdrawn set intact');
eq(13,$before['live_state']['active_count'],'undated future clock leaves earlier active count intact');
eq(1,$before['live_state']['state_revision'],'known predecessor revision');
$after=checkHead(readAt('09:55:45'),$id);
eq([8,9],$after['live_state']['cancellations'],'latest confirmed withdrawals retained');
eq(null,$after['live_state']['state_revision'],'ambiguous clock revision');
$third->diagnostics=json_encode(['cancellations'=>['前'=>[8,9],'後'=>[7,8,9]]]);
$live->cancellations='[7,8,9]'; $live->active_count=11;
$unknown=checkHead(readAt('09:55:45'),$id);
eq(null,$unknown['live_state']['cancellations'],'undated withdrawal cannot be treated as dated');

// Exercise the historical public ID, detail response and day list at valid and invalid boundaries.
DB::$tables['baganriki_audit_events']=[$first];
$live->state_revision=1; $live->cancellations='[8]'; $live->active_count=13; $live->live_close=null;
foreach (['09:55:20.123456','9:55:20.123456','2026-11-28 09:55:20.123456','2026-11-28T09:55:20.123456+09:00',
          '2026-11-28T00:55:20.123456Z','2026-11-27T19:55:20.123456-05:00'] as $value) {
    $pub->published_at=$value;
    checkHead(readAt('09:55:19'),null,'PUBLICATION_REFERENCE_MISMATCH');
    $valid=checkHead(readAt('09:55:21'),$id);
    eq($value,$valid['publication']['published_at'],'original date/time spelling and precision');
}
foreach (['09:58','09:58:00.000000','2026-11-28T00:58:00Z'] as $value) {
    $pub->published_at=$value;
    checkHead(readAt('09:58:01'),$id);
}
foreach (['09:59','09:58:00.000001','2026-11-28T00:58:00.000001Z','2026-11-27T19:58:00.000001-05:00'] as $value) {
    $pub->published_at=$value;
    checkHead(readAt('09:59:10'),null,'PUBLICATION_CLOCK_UNAVAILABLE');
}
foreach ([null,'','2026-11-31 09:55:00','24:01:00'] as $value) {
    $pub->published_at=$value;
    $undated=checkHead(readAt('09:55:45'),$id);
    eq(null,$undated['publication']['published_at'],'invalid time remains unknown on verified old head');
}
echo "PASS publication history fixes ($assertions assertions)\n";
}
