<?php
// Shared standalone W1 fixture: Laravel/DB and SDK are test doubles; prediction methods come from the project argument.
namespace App\Http\Controllers { class Controller {} }
namespace App\Jobs {
    class PredictionJob {
        public static array $queued=[];
        public static function ready(): bool { return true; }
        public static function dispatch(...$args): self { self::$queued[]=[static::class,$args]; return new self(); }
        public function delay($when): self { return $this; }
    }
    class PredictionFreezeRaceJob extends PredictionJob {}
    class LocalRunRoleJob extends PredictionJob {}
    class PredictionAggregateRaceJob extends PredictionJob {}
}
namespace App\Constants { class Constants { const ODDS_DB_FIRST=999; const ODDS_DB_LAST=0; } }
namespace App\Http\Controllers\Api {
    class BaganrikiExpectedFiles {
        public static function path(string $file): string { $flat=$GLOBALS['workerSourceDir'].'/'.basename($file);
            return is_file($flat) ? $flat : $GLOBALS['workerProjectDir'].'/storage/app/baganriki/prompts/expected/'.$file; }
    }
}
namespace {
use App\Http\Controllers\Api\{AiController,BaganrikiPrompt,BaganrikiRaceState,BaganrikiResponse,BaganrikiTime,BaganrikiWorker};
$project=realpath($argv[1] ?? '');
if (!$project || !is_file($project.'/app/Http/Controllers/Api/AiController.php')) {
    throw new RuntimeException('Pass the directory containing app/Http/Controllers/Api.');
}
$GLOBALS['workerProjectDir']=$project;
$GLOBALS['workerSourceDir']=$project.'/app/Http/Controllers/Api';
spl_autoload_register(static function(string $class): void {
    $f=$GLOBALS['workerSourceDir'].'/'.basename(str_replace('\\','/',$class)).'.php';
    if (is_file($f)) require_once $f;
});
function app(?string $class=null): object {
    return $class === null ? new class { function runningInConsole(): bool { return true; } }
        : (new ReflectionClass($class))->newInstanceWithoutConstructor();
}
function now(): object { return new class { function addSeconds($seconds) { return $seconds; } }; }
function env($name,$default=null) {
    return $GLOBALS['sendSettings'][$name] ?? ['BAGANRIKI_PREDICTION_PROMPT'=>'on','BAGANRIKI_PREDICTION_PROMPT_DIR'=>$GLOBALS['promptDir']][$name] ?? $default;
}
class CaptureFreezeSend extends AiController {
    public array $captured=[];
    public ?Closure $afterResolution=null;
    public ?string $reply=null;
    public function acceptedHorsesOf(int $snapshotId,string $role): array {
        $resolved=parent::acceptedHorsesOf($snapshotId,$role);
        if ($this->afterResolution!==null) { $hook=$this->afterResolution; $this->afterResolution=null; $hook(); }
        return $resolved;
    }
    public function callPredictionAi(string $role,string $system,string $user,int $timeout,?int $snapshotId=null): array {
        $this->captured[]=[$role,$user];
        if ($this->reply!==null) {
            $raw=$this->reply; $this->reply=null; $now=BaganrikiWorker::nowUs();
            return ['ok'=>true,'code'=>'OK','raw'=>$raw,'complete'=>true,'sent_at_us'=>$now,'sent_at'=>BaganrikiTime::toJst($now),
                'arrived'=>['us'=>$now,'sha256'=>hash('sha256',$raw)]];
        }
        return ['code'=>'CAPTURED','reason'=>'test transport','skip_attempt_update'=>true];
    }
}
class Log {
    static ?string $expectedMessage=null;
    static function info($message,$data) {}
    static function error($message,$data) {
        if (isset($data['message']) && $data['message']!==self::$expectedMessage) throw new RuntimeException($message.' '.$data['message']);
    }
}
class Schema { static function hasTable($table) { return array_key_exists($table,DB::$rows); } }
class DB {
    static array $rows=[];
    static ?\Closure $beforeNextTransaction=null;
    static bool $failNextValidation=false;
    static int $depth=0;
    static bool $liveLocked=false, $snapshotLocked=false;
    static array $beforeAuditWrite=[];
    static ?Closure $afterUnlock=null;
    static ?string $failInsertOnce=null;
    static function table($table) { return new Query($table); }
    static function transaction(callable $fn) {
        if (self::$beforeNextTransaction) {
            $hook=self::$beforeNextTransaction; self::$beforeNextTransaction=null; $hook();
        }
        $before=unserialize(serialize(self::$rows)); ++self::$depth;
        try { return $fn(); } catch (Throwable $ex) { self::$rows=$before; throw $ex; } finally {
            if (--self::$depth===0) {
                self::$liveLocked=self::$snapshotLocked=false;
                $waiter=self::$afterUnlock; self::$afterUnlock=null;
                if ($waiter!==null) $waiter();
            }
        }
    }
}
class ResultRows extends ArrayObject {
    public function keyBy(string $field): array {
        $rows=[]; foreach ($this as $row) { $rows[$row->$field]=$row; }
        return $rows;
    }
}
class Query {
    private array $filter=[];
    private array $minimum=[], $maximum=[], $notNull=[];
    private ?string $sort=null;
    private bool $descending=false;
    private ?int $limit=null;
    function __construct(private string $table) {}
    function where($k,$v,$bound=null) {
        if ($v==='>=') { $this->minimum[$k]=$bound; return $this; }
        return $this->whereIn($k,[$v]);
    }
    function whereIn($k,$values) { $this->filter[$k]=$values; return $this; }
    function whereNotNull($k) { $this->notNull[]=$k; return $this; }
    function whereBetween($k,$range) { [$this->minimum[$k],$this->maximum[$k]]=$range; return $this; }
    function orderBy($k) { $this->sort=$k; return $this; }
    function orderByDesc($k) { $this->sort=$k; $this->descending=true; return $this; }
    function limit($n) { $this->limit=$n; return $this; }
    function distinct() { return $this; }
    function lockForUpdate() {
        if (DB::$depth===0) throw new RuntimeException('Row lock outside transaction');
        if ($this->table==='baganriki_live_states') DB::$liveLocked=true;
        if ($this->table==='baganriki_snapshots') DB::$snapshotLocked=true;
        return $this;
    }
    function get($cols=null) {
        $found=[];
        foreach (DB::$rows[$this->table] ?? [] as $row) {
            foreach ($this->filter as $k=>$values) { if (!in_array($row->$k ?? null,$values)) continue 2; }
            foreach ($this->minimum as $k=>$minimum) { if (!isset($row->$k) || $row->$k < $minimum) continue 2; }
            foreach ($this->maximum as $k=>$maximum) { if (!isset($row->$k) || $row->$k > $maximum) continue 2; }
            foreach ($this->notNull as $k) { if (!isset($row->$k)) continue 2; }
            $found[]=$row;
        }
        if ($this->sort!==null) {
            $key=$this->sort; $sign=$this->descending?-1:1;
            usort($found,static fn($a,$b)=>$sign*(($a->$key??null)<=>($b->$key??null)));
        }
        return new ResultRows(array_slice($found,0,$this->limit));
    }
    function count($k=null) { return count($this->get()); }
    function first($cols=null) { $row=$this->get()[0] ?? null; return $row ? clone $row : null; }
    function value($k) { return $this->first()->$k ?? null; }
    function exists() { return $this->count()>0; }
    function insertGetId($data) {
        $write = $this->table === 'baganriki_audit_events' ? ($data['kind'] ?? null) : $this->table;
        if (isset(DB::$beforeAuditWrite[$write])) {
            $waiter=DB::$beforeAuditWrite[$write]; unset(DB::$beforeAuditWrite[$write]);
            $locked=$write===AiController::PATH_FIXED_AUDIT_KIND ? DB::$snapshotLocked : DB::$liveLocked;
            if ($locked) DB::$afterUnlock=$waiter;
            else $waiter();
        }
        if (DB::$failInsertOnce !== null && DB::$failInsertOnce === $write) {
            DB::$failInsertOnce=null;
            throw new RuntimeException('test interruption inserting '.$write);
        }
        if ($this->table==='baganriki_validation_results' && DB::$failNextValidation) {
            DB::$failNextValidation=false; throw new RuntimeException('injected validation write failure');
        }
        if ($this->table === 'baganriki_snapshots' && DB::table($this->table)
            ->where('race_id',$data['race_id'])->where('generation',$data['generation'])->exists()) { throw new RuntimeException('uq_snap'); }
        $id=count(DB::$rows[$this->table] ?? [])+1; DB::$rows[$this->table][]=(object)($data+['id'=>$id]); return $id;
    }
    function insert($data) { return $this->insertGetId($data)>0; }
    function insertOrIgnore($data) { return $this->insertGetId($data); }
    function update($data) {
        $rows=$this->get();
        foreach ($rows as $row) foreach ($data as $k=>$v) $row->$k=$v;
        return count($rows);
    }
}
function check($got,$want,string $message): void {
    if ($got!==$want) throw new RuntimeException($message.' expected '.json_encode($want).' got '.json_encode($got,JSON_UNESCAPED_UNICODE));
}
function notifyWithdrawal(object $race,array $rows): array {
    return AiController::syncLiveFromAcquisition($race,json_encode($rows,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
}
function payload(int $no): array { return [['num'=>(string)$no, 'tan'=>'取消']]; }
function prepareRace(): object {
    $base=['date'=>'2026-11-28', 'kaisuu'=>5,'basho'=>'05','day'=>7,'race'=>1];
    $race=(object)($base+['start_time'=>'10:00:00']);
    DB::$rows=array_fill_keys(['baganriki_snapshots','baganriki_live_states','baganriki_race_runs',
        'baganriki_audit_events','baganriki_acquisition_batches','t_horse_odds_finder_odds'],[]);
    DB::$rows['t_horse_odds_finder_races']=[$race,(object)(['race'=>2]+(array)$race)];
    DB::$rows['t_horse_odds_finder_horses']=array_map(static fn($n)=>(object)($base+['num'=>$n,'name'=>'H'.$n]),range(1,14));
    $raw=json_encode(array_map(static fn($n)=>['num'=>(string)$n,'tan'=>number_format($n+1,1,'.',''),'fuku_min'=>'1.2','fuku_max'=>'2.0'],range(1,14)));
    $t=BaganrikiTime::us('2026-11-28T09:54:00+09:00'); $to=[BaganrikiWorker::class,'toDb'];
    DB::$rows['baganriki_acquisition_batches'][]=(object)['slot'=>6,'batch_id'=>'ordinary-six','race_id'=>RACE,
        'slot_scheduled_at'=>$to($t),'request_started_at'=>$to($t),'response_received_at'=>$to($t+1000000),
        'available_at'=>$to($t+2000000),'source_updated_at'=>null,'committed'=>1,'payload_hash'=>hash('sha256',$raw),'raw_payload'=>$raw];
    BaganrikiWorker::setTestNow(BaganrikiTime::us('2026-11-28T09:55:10+09:00'));
    return $race;
}
function freeze(array $options=[],string $kind='PRODUCTION'): array {
    return app(AiController::class)->freezePredictionInput('2026-11-28',5,'05',7,1,$options,$kind,false);
}
function repairableReply(string $roleJson,bool $withOneRow=false): string {
    $input=json_decode($roleJson,true,512,JSON_THROW_ON_ERROR);
    $fields=['prompt_version','schema_version','race_id','ai_role','snapshot_hash','mode','mode_status','allocation_mode',
        'mode_policy_id','role_cap','role_quota','target_count','selection_enabled','learning_stage','display_rating','quota'];
    $reply=array_intersect_key($input,array_flip($fields));
    $ranks=['A'=>[],'B'=>[],'D'=>[]];
    if (!\App\Http\Controllers\Api\BaganrikiScoreMaterials::usesR14Rules($input['prompt_version'])) {
        foreach ($input['runners'] as $runner) { $ranks[$runner['band']][]=$runner['horse_no']; }
    }
    $reply['band_ranks']=$reply['evidence_band_ranks']=$ranks;
    $reply['horses']=[]; // Missing rows grant a real correction for this response.
    if ($withOneRow) {
        $runner=$input['runners'][0];
        $scores=array_keys(\App\Http\Controllers\Api\BaganrikiDiagnose::SCORE_CAP);
        $reply['horses'][]=['horse_no'=>$runner['horse_no'],'band'=>$runner['band'],'tier'=>'UNVERIFIED','eligibility'=>'UNVERIFIED',
            'family_review'=>array_fill_keys(\App\Http\Controllers\Api\BaganrikiDiagnose::FAMILIES,['status'=>'DATA_MISSING']),
            'evidence'=>[],'counterevidence'=>[],'scores'=>array_fill_keys($scores,null),
            'score_evidence'=>array_fill_keys($scores,['source_refs'=>[],'reason'=>'Insufficient data']),
            'score_status'=>'partial','total_score'=>null,'observed_sum'=>0,'observed_cap'=>0,'rank_basis'=>'NOT_RANKED',
            'rank_reason'=>'Insufficient data','public_candidate'=>false,'nonselect_reason'=>['code'=>'UNVERIFIED','reason'=>'Insufficient data'],
            'explanation'=>'Insufficient data','evidence_rank_evidence_ids'=>[],'evidence_rank_reason'=>'Insufficient data'];
    }
    return BaganrikiResponse::BEGIN."\n".json_encode($reply,JSON_THROW_ON_ERROR)."\n".BaganrikiResponse::END;
}
function eligibilityReply(string $roleJson,array $eligible,?int $omit=null): string {
    $single=BaganrikiResponse::extract(repairableReply($roleJson,true))['json'];
    $template=$single['horses'][0]; $single['horses']=[];
    foreach (json_decode($roleJson)->runners as $runner) {
        $no=$runner->horse_no;
        if ($no===$omit) continue;
        $row=array_replace($template,['horse_no'=>$no,'band'=>$runner->band]);
        if (in_array($no,$eligible,true)) {
            $row=array_replace($row,['eligibility'=>'ELIGIBLE','tier'=>'B','nonselect_reason'=>null,'rank_basis'=>'EVIDENCE']);
            $row['family_review']['market']=['status'=>'SUPPORTED','source_refs'=>['h'.$no.'_win_odds_6']];
        }
        $single['horses'][]=$row;
    }
    return BaganrikiResponse::BEGIN."\n".json_encode($single,JSON_THROW_ON_ERROR)."\n".BaganrikiResponse::END;
}
const RACE='20261128-5-05-7-1';
// The 11/20 set contains the W2 prompt texts. This test supplies the markers checked by the
// older W1 builder in inert fixtures. No request is generated for a real AI service.
$promptDir=sys_get_temp_dir().'/baganriki-receipt-'.bin2hex(random_bytes(6)); mkdir($promptDir,0700);
$body=implode("\n",[BaganrikiPrompt::BEGIN,BaganrikiPrompt::END,BaganrikiPrompt::SCHEMA_VERSION,BaganrikiPrompt::PROMPT_VERSION,'【最優先規則】','【出力形式】','【実入力】']);
foreach (BaganrikiPrompt::FILES as $filename) file_put_contents($promptDir.'/'.$filename,$body);
register_shutdown_function(static function() use ($promptDir) {
    foreach (BaganrikiPrompt::FILES as $filename) unlink($promptDir.'/'.$filename);
    rmdir($promptDir);
});

$race=prepareRace();
$base=DB::$rows['baganriki_acquisition_batches'][0];
foreach ([9,12,15,18,21] as $slot) {
    $row=clone $base; $row->slot=$slot; $row->batch_id='ordinary-'.$slot;
    $scheduled=BaganrikiTime::us('2026-11-28T10:00:00+09:00')-60_000_000*$slot;
    $row->slot_scheduled_at=$row->request_started_at=BaganrikiWorker::toDb($scheduled);
    $row->response_received_at=BaganrikiWorker::toDb($scheduled+1_000_000);
    $row->available_at=BaganrikiWorker::toDb($scheduled+2_000_000);
    DB::$rows['baganriki_acquisition_batches'][]=$row;
}
$frozen=freeze();
check($frozen['ok'],true,'all six regular committed batches allow a selectable W1 freeze');

$snap=DB::$rows['baganriki_snapshots'][0];
$originalSecond = $snap->input_json_2nd;
$sendSettings = ['BAGANRIKI_PREDICTION_QUEUE'=>'on','BAGANRIKI_PREDICTION_TARGETS'=>RACE,'BAGANRIKI_PREDICTION_JOBS'=>'1'];
$capture = app(CaptureFreezeSend::class);
$dispatch=static fn()=>$capture->dispatchPredictionJobs('2026-11-28',5,'05',7,1);
DB::$rows['baganriki_ai_attempts']=[];
$beginRoles=static function(?string $whole=null) use($capture,$snap) {
    check($capture->sendInitialAiRequest($snap->id,'2nd')['code'],'CAPTURED','send via the owning role path');
    $attempt=DB::table('baganriki_ai_attempts')->where('role','2nd')->first();
    check(BaganrikiWorker::receive($attempt->token,$whole ?? '{"horses":[',$whole!==null,BaganrikiWorker::nowUs())['code'],'OK','receive 2nd');
    $first=BaganrikiWorker::reserve($snap->id,'1st',0,BaganrikiWorker::nowUs());
    check(BaganrikiWorker::fail($first['token'],'known peer failure',BaganrikiWorker::nowUs())['code'],'OK','first role terminates');
};
$whole=eligibilityReply($originalSecond,[1]);
$beginRoles($whole);
$inspection=$capture->inspectAiResponse($snap->id,'2nd');
check([$inspection['code'],$inspection['needs_fix'],count($inspection['normal'])],['OK',false,14],
    'the original 14-horse second-role reply includes a verified market source for horse 1');
check(AiController::processingPathOf($snap->id),'SYNC','fallback starts before the role Job is installed');
}
