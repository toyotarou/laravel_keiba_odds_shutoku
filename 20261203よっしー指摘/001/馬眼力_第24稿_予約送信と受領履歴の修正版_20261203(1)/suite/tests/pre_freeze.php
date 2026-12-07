<?php
// The real import hook, production freeze writer, merge of official cancellations and first roster check.
// The database double schedules a deterministic interleaving at the freeze transaction boundary.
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
        public static function path(string $file): string { return dirname(__DIR__).'/work/'.basename($file); }
    }
}
namespace {
use App\Http\Controllers\Api\{AiController,BaganrikiPrompt,BaganrikiRaceState,BaganrikiResponse,BaganrikiTime,BaganrikiWorker};
spl_autoload_register(static function(string $class): void {
    $f=dirname(__DIR__).'/work/'.basename(str_replace('\\','/',$class)).'.php';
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
foreach ([['09:57:00',false],['09:57:05',false],['09:57:08',true]] as [$watchRequest,$recover]) {
    // The race moves from 10:00 to 09:58, then 09:59, and finally back to 10:00.
    $race = prepareRace();
    foreach ([['09:58:00',4,'09:57:04'],['09:59:00',8,'09:57:06']] as [$start,$no,$when]) {
        $race->start_time = $start;
        BaganrikiWorker::setTestNow(BaganrikiTime::us('2026-11-28T'.$when.'+09:00'));
        notifyWithdrawal($race,payload($no));
    }
    DB::$rows['t_horse_odds_finder_odds'][]=(object)((array)$race+[
        'num'=>4,'minutes_before_start'=>3,'odds'=>'取消','fuku_min'=>null,'fuku_max'=>null]);
    $race->start_time = '10:00:00';
    $watch = clone DB::$rows['baganriki_acquisition_batches'][0];
    $watch->slot = 3; $watch->batch_id = 'signed-three-minute-watch'; $watch->validation_result = 'ADOPTED';
    $watch->slot_scheduled_at = '2026-11-28 09:57:00';
    $watch->request_started_at = '2026-11-28 '.$watchRequest;
    $requestUs = BaganrikiWorker::dbUs($watch->request_started_at);
    $watch->response_received_at = BaganrikiWorker::toDb($requestUs+100_000);
    $watch->available_at = BaganrikiWorker::toDb($requestUs+200_000);
    $watch->raw_payload = json_encode(payload(4),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $watch->payload_hash = hash('sha256',$watch->raw_payload);
    DB::$rows['baganriki_acquisition_batches'][] = $watch;
    BaganrikiWorker::setTestNow(BaganrikiTime::us('2026-11-28T09:57:10+09:00'));
    if ($recover) {
        DB::$failInsertOnce = 'R122_PRE_FREEZE_WITHDRAWAL';
        try { notifyWithdrawal($race,payload(4)); } catch (RuntimeException $log) {
            check(str_contains($log->getMessage(),'test interruption inserting R122_PRE_FREEZE_WITHDRAWAL'),true,'receipt write interrupted');
        }
    }
    $result = freeze(); check($result['ok'],true,'freeze after original post time restored');
    $live = DB::table('baganriki_live_states')->first();
    $snap = DB::table('baganriki_snapshots')->first();
    check(json_decode($snap->frozen_nums,true),range(1,14),'watch odds never change the frozen field');
    check([json_decode($live->cancellations,true),$live->active_count,$result['counts']['active']],
        $recover ? [[4],13,13] : [[],14,14], 'only an acquisition sent after the last different schedule can reconfirm');
}
foreach ([['09:50:00','09:47:01',null],['09:58:00','09:55:01',null],
          ['09:58:00','09:55:01',4],['09:50:00','09:47:01',8]] as [$oldStart,$received,$currentNo]) {
    $race = prepareRace();
    $race->start_time = $oldStart;
    BaganrikiWorker::setTestNow(BaganrikiTime::us('2026-11-28T'.$received.'+09:00'));
    foreach ([1,2] as $delivery) {
        check(notifyWithdrawal($race,payload(4))['withdrawal_saved'] ?? false,true,'stored old-schedule notification');
    }
    // The writer committed an updated old-schedule watch for two horses. Only the first notification survived.
    $oldWatch = clone DB::$rows['baganriki_acquisition_batches'][0];
    $oldWatch->slot = 3; $oldWatch->batch_id = 'old-two-withdrawals'; $oldWatch->validation_result = 'ADOPTED';
    $oldAnchor = BaganrikiTime::us('2026-11-28T'.$oldStart.'+09:00');
    $oldWatch->slot_scheduled_at = BaganrikiWorker::toDb($oldAnchor-180_000_000);
    $receivedUs = BaganrikiTime::us('2026-11-28T'.$received.'+09:00');
    $oldWatch->request_started_at = BaganrikiWorker::toDb($receivedUs);
    $oldWatch->response_received_at = BaganrikiWorker::toDb($receivedUs+100_000);
    $oldWatch->available_at = BaganrikiWorker::toDb($receivedUs+200_000);
    $oldWatch->raw_payload = json_encode(array_merge(payload(4),payload(11)),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $oldWatch->payload_hash = hash('sha256',$oldWatch->raw_payload);
    DB::$rows['baganriki_acquisition_batches'][] = $oldWatch;
    foreach ([4,11] as $no) {
        DB::$rows['t_horse_odds_finder_odds'][]=(object)((array)$race+[
            'num'=>$no,'minutes_before_start'=>3,'odds'=>'取消','fuku_min'=>null,'fuku_max'=>null]);
    }
    $race->start_time = '10:00:00';
    BaganrikiWorker::setTestNow(BaganrikiTime::us('2026-11-28T09:55:10+09:00'));
    if ($currentNo !== null) { notifyWithdrawal($race,payload($currentNo)); }
    $result = freeze();
    check($result['ok'],true,'freeze after change of official start');
    $live = DB::table('baganriki_live_states')->first();
    $snap = DB::table('baganriki_snapshots')->first();
    $expected = $currentNo === null ? [] : [$currentNo];
    check(json_decode($snap->frozen_nums,true),range(1,14),'six-minute roster stays frozen at fourteen');
    check([json_decode($live->cancellations,true),$live->active_count,$result['counts']['active']],
        [$expected,14-count($expected),14-count($expected)],'only current-schedule withdrawals affect first live state');
}
// A restored 10:00 post time starts a new interval. An identical payload can be re-confirmed
// in that interval, and a duplicate in the same interval must have no extra effect.
foreach ([[false,false],[true,false],[false,true],[true,true]] as [$old,$current]) {
    $race = prepareRace();
    if ($old) { notifyWithdrawal($race, payload(4)); }
    $race->start_time = '09:59:00';
    BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:55:15'));
    notifyWithdrawal($race, [['num'=>'8','tan'=>'3.5']]);
    $race->start_time = '10:00:00';
    BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-28 09:55:25'));
    if ($current) {
        notifyWithdrawal($race,payload(4));
        notifyWithdrawal($race,payload(4));
    }
    $result = freeze();
    check($result['ok'],true,'freeze after two schedule changes');
    $live = DB::table('baganriki_live_states')->first();
    check([json_decode($live->cancellations,true),$live->active_count],
        $current ? [[4],13] : [[],14], 'only the current occurrence of the post time can exclude #4');
    $records = array_filter(BaganrikiRaceState::pendingWithdrawalEvents(RACE), static fn($r) => $r['horse_nos'] === [4]);
    check(count($records),(int)$old+(int)$current,'idempotent within the same schedule interval');
}
$race=prepareRace();
$receipt=notifyWithdrawal($race,[['num'=>'4','tan'=>'3.5'],['num'=>'8','tan'=>'除外'],['num'=>'17','tan'=>'取消']]);
check([$receipt['code'],$receipt['withdrawal_saved'] ?? false],['NO_SNAPSHOT',true],'the official event survives without a snapshot');
notifyWithdrawal($race,[['num'=>'4','tan'=>'3.5'],['num'=>'8','tan'=>'除外'],['num'=>'17','tan'=>'取消']]);
notifyWithdrawal($race,[['num'=>'7','tan'=>'取消'],['num'=>'07','tan'=>'3.1']]);
notifyWithdrawal($race,[['num'=>'5','tan'=>'取消','fuku_max'=>'2.1']]);
notifyWithdrawal(DB::$rows['t_horse_odds_finder_races'][1],payload(3));
check(count(BaganrikiRaceState::pendingWithdrawalEvents(RACE)),1,'duplicate source, ambiguous horse and other race');
DB::$beforeNextTransaction=static function() use ($race) { notifyWithdrawal($race,payload(12)); };
$result=freeze();
if (!($result['ok'] ?? false)) throw new RuntimeException('freeze '.json_encode($result,JSON_UNESCAPED_UNICODE));
$snap=DB::table('baganriki_snapshots')->first(); $live=DB::table('baganriki_live_states')->first();
check(json_decode($snap->frozen_nums,true),range(1,14),'frozen runners from before the receipt');
check([json_decode($live->cancellations,true),$live->active_count,$live->state_revision],[[8,12],12,1],'post-freeze first read, no redelivery');
check($result['counts']['active'],12,'freeze result');
check(BaganrikiWorker::sendRosterIssue($snap,$live),null,'ordinary send roster check');
check(notifyWithdrawal($race,payload(8))['code'],'NO_CHANGE','redelivery is idempotent');
check(notifyWithdrawal($race,[['num'=>'5','tan'=>'除外','fuku_min'=>'1.2']])['code'],'NO_CHANGE','conflicting current quote');
check(count(DB::table('baganriki_audit_events')->where('kind','R122_LIVE_APPLIED')->get()),1,'one applied revision');
$stale=clone $race; $stale->start_time='09:58:00';
check(notifyWithdrawal($stale,payload(1))['code'],'WITHDRAWAL_SCHEDULE_UNCONFIRMED','old schedule callback after freeze');
check(notifyWithdrawal($stale,[])['code'],'WITHDRAWAL_SCHEDULE_UNCONFIRMED','old close-only callback');
check(notifyWithdrawal($stale,payload(8))['code'],'WITHDRAWAL_SCHEDULE_UNCONFIRMED','old close with an already withdrawn horse');
check(DB::table('baganriki_live_states')->first()->live_close,null,'stale schedule cannot shorten the real deadline');
check(json_decode(DB::table('baganriki_live_states')->first()->cancellations,true),[8,12],'stale update did not affect another horse');
$race=prepareRace(); $stale=clone $race;
DB::$beforeNextTransaction=static function() use ($race) { $race->start_time='10:05:00'; notifyWithdrawal($race,payload(3)); };
$rescheduled=freeze(['start_time'=>'10:00:00', 'input_freeze_us'=>BaganrikiTime::us('2026-11-28T09:55:00+09:00')]);
check($rescheduled['code'],'TOO_EARLY','new schedule is re-read and the old cutoff discarded');
check(DB::table('baganriki_snapshots')->exists(),false,'old-schedule snapshot was not written');
check(count(BaganrikiRaceState::pendingWithdrawalEvents(RACE)),1,'new-schedule receipt preserved for the new freeze');
check(notifyWithdrawal($stale,payload(2))['code'],'WITHDRAWAL_SCHEDULE_UNCONFIRMED','stale schedule before freeze');
$race=prepareRace();
DB::$beforeNextTransaction=static function() { check(freeze()['ok'],true,'freeze wins the race-row lock'); };
$late=notifyWithdrawal($race,payload(8));
check($late['code'],'APPLIED','callback that initially saw no snapshot rechecks the committed freeze');
check(json_decode(DB::table('baganriki_live_states')->first()->cancellations,true),[8],'reverse ordering applies only the captured horse');
check(count(BaganrikiRaceState::pendingWithdrawalEvents(RACE)),0,'no orphan pending event after snapshot commit');
$race=prepareRace(); notifyWithdrawal($race,payload(8));
DB::$rows['baganriki_audit_events'][0]->related_id=str_repeat('0',64);
check(freeze()['code'],'WITHDRAWAL_HISTORY_UNAVAILABLE','damaged receipt cannot authorize a freeze');
check(DB::table('baganriki_snapshots')->exists(),false,'damaged receipt did not publish a snapshot');
$race=prepareRace();
foreach (['1garbled',1.5,true,'000'] as $value) {
    $wrong=clone $race; $wrong->race=$value;
    check(notifyWithdrawal($wrong,payload(4))['code'],'RACE_ID_UNCONFIRMED','malformed race number');
}
$wrong=clone $race; $wrong->date.='garbled';
check(notifyWithdrawal($wrong,payload(4))['code'],'RACE_ID_UNCONFIRMED','malformed race date');
check(count(BaganrikiRaceState::pendingWithdrawalEvents(RACE)),0,'invalid keys cannot create receipts for race one');
$invalidFreeze=app(AiController::class)->freezePredictionInput('2026-11-28',5,'05',7,'1garbled',[],'PRODUCTION',false);
check($invalidFreeze['code'],'RACE_ID_UNCONFIRMED','malformed freeze target');
check(DB::table('baganriki_snapshots')->exists(),false,'malformed freeze must not claim race one');
$winner=null;
DB::$beforeNextTransaction=static function() use ($race,&$winner) {
    notifyWithdrawal($race,payload(8)); $winner=freeze();
};
$loser=freeze();
check([$winner['ok'],$winner['counts']['active']], [true,13], 'first freeze stored thirteen active');
check([$loser['skipped'],$loser['snapshot_hash'],$loser['counts']], [true,$winner['snapshot_hash'],[]],
    'losing freeze cannot return the fourteen active runners from its abandoned calculation');
$race->start_time='10:05:00';
$retry=freeze();
check([$retry['ok'],$retry['skipped'],$retry['snapshot_hash'],$retry['counts']], [true,true,$winner['snapshot_hash'],[]],
    'a delayed start does not hide a committed snapshot');
$wrong=clone $race; $wrong->race='1garbled';
check(notifyWithdrawal($wrong,payload(4))['code'],'RACE_ID_UNCONFIRMED','malformed key cannot alter a committed race');
check(json_decode(DB::table('baganriki_live_states')->first()->cancellations,true),[8],'another horse was not withdrawn');
$equivalent=clone $race; $equivalent->race='01'; $equivalent->date=new DateTimeImmutable('2026-11-28');
check(notifyWithdrawal($equivalent,payload(4))['code'],'APPLIED','zero-padded number and database date resolve the same race');
check(json_decode(DB::table('baganriki_live_states')->first()->cancellations,true),[4,8],'the confirmed horse was applied');
$race=prepareRace();
check(freeze([],'archive')['code'],'INVALID_RUN_KIND','unknown kind cannot create a production row');
$batches=DB::$rows['baganriki_acquisition_batches']; DB::$rows['baganriki_acquisition_batches']=[];
$incomplete=freeze();
check([$incomplete['ok'],DB::table('baganriki_snapshots')->exists()], [false,false], 'a failed initial freeze leaves no reusable snapshot');
notifyWithdrawal($race,payload(8));
DB::$rows['baganriki_acquisition_batches']=$batches;
$recovered=freeze();
check([$recovered['ok'],$recovered['counts']['active']], [true,13], 'new batch permits a retry with the saved withdrawal');
check(DB::table('baganriki_race_runs')->where('status','INPUT_INVALID')->count(),1,'the failed attempt remains in history');
$race=prepareRace();
$firstReplay=null;
DB::$beforeNextTransaction=static function() use (&$firstReplay) { $firstReplay=freeze([],'REPLAY'); };
$secondReplay=freeze([],'replay');
check([$firstReplay['generation'],$secondReplay['skipped'],$secondReplay['snapshot_hash']], [900,true,$firstReplay['snapshot_hash']],
    'two replay writers reuse the winner of generation 900');
check(DB::table('baganriki_snapshots')->where('generation',0)->exists(),false,'replay did not claim production');
notifyWithdrawal($race,payload(8));
$production=freeze();
check([$production['generation'],$production['counts']['active']], [0,13], 'production consumes its receipt after an independent replay');
$prodRow=DB::table('baganriki_snapshots')->where('generation',0)->first();
$replayRow=DB::table('baganriki_snapshots')->where('generation',900)->first();
check(json_decode(DB::table('baganriki_live_states')->where('snapshot_id',$replayRow->id)->first()->cancellations,true),[],
    'official production cancellation cannot change replay');
$resume=static fn($raceNumber=1)=>app(AiController::class)->resumePredictionFreeze('2026-11-28',5,'05',7,$raceNumber);
check($resume('1abc')['code'],'RACE_ID_UNCONFIRMED','resume rejects an ambiguous race');
check([$resume()['code'],$resume()['snapshot_hash']],['ALREADY',$prodRow->snapshot_hash],'valid stored identity on resume');
foreach (['snapshot_hash'=>null,'common_json'=>'{}','input_json_1st'=>null,'input_json_2nd'=>$prodRow->input_json_1st,
        'input_invalid_code'=>'ENTRY_SET_MISMATCH'] as $field=>$badValue) {
    DB::table('baganriki_snapshots')->where('id',$prodRow->id)->update([$field=>$badValue]);
    $invalid=freeze();
    check([$invalid['ok'],$invalid['skipped'],$invalid['code'],$invalid['snapshot_hash']], [false,false,'INVALID_SAVED_INPUT',null], 'invalid '.$field);
    check($resume()['code'],'INVALID_SAVED_INPUT','resume damaged '.$field);
    check(freeze([],'REPLAY')['snapshot_hash'],$firstReplay['snapshot_hash'],'damaged production did not hide replay');
    DB::table('baganriki_snapshots')->where('id',$prodRow->id)->update([$field=>$prodRow->$field ?? null]);
}
$changedBody=str_replace('"N":14','"N":13',$prodRow->input_json_2nd);
check($changedBody!==$prodRow->input_json_2nd,true,'fixture modified a common value');
DB::table('baganriki_snapshots')->where('id',$prodRow->id)->update(['input_json_2nd'=>$changedBody]);
check($resume()['code'],'INVALID_SAVED_INPUT','a matching header cannot authenticate changed role input');
DB::table('baganriki_snapshots')->where('id',$prodRow->id)->update(['input_json_2nd'=>$prodRow->input_json_2nd]);
DB::table('baganriki_snapshots')->where('id',$prodRow->id)->update(['common_json'=>null]);
check($resume()['code'],'ALREADY','legacy whole-role originals independently reproduce the saved common hash');
check(count(DB::$rows['baganriki_snapshots']),2,'immutable rows were not overwritten or duplicated');

$race=prepareRace();
$winner=null;
DB::$beforeNextTransaction=static function() use (&$winner) { $winner=freeze(); };
$late=$resume();
check([$late['ran'],$late['code'],$late['snapshot_hash']], [false,'ALREADY',$winner['snapshot_hash']],
    'a resume that loses the write race reports the committed freeze as already present');
check(DB::table('baganriki_race_runs')->count(),1,'the other writer recorded the only freeze run');
$snap=DB::$rows['baganriki_snapshots'][0];
$jsonFlags=JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR;
$disabled=json_decode($snap->input_json_2nd);
check([$disabled->selection_enabled,$disabled->role_cap,$disabled->role_quota],[false,0,null],'selection disabled baseline');
$disabled->role_cap=6; $disabled->role_quota=(object)['A'=>6,'B'=>0,'D'=>0];
$snap->input_json_2nd=json_encode($disabled,$jsonFlags);
check($resume()['code'],'INVALID_SAVED_INPUT','a disabled role cannot claim a live allocation');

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
$send=static fn($role)=>app(AiController::class)->assemblePredictionRequest('2026-11-28',5,'05',7,1,$role);
$originalSecond=$snap->input_json_2nd;
$second=json_decode($originalSecond);
check([$second->selection_enabled,(array)$second->quota,(array)$second->role_quota,$second->role_cap],
    [true,['A'=>3,'B'=>2,'D'=>1],['A'=>2,'B'=>2,'D'=>1],5],'actual W1 allocations are derived before storage');
$firstRaw=repairableReply($snap->input_json_1st);
$finished=['snapshot_id'=>$snap->id,'role'=>'1st','attempt_no'=>0,'status'=>BaganrikiWorker::RECEIVED,'complete'=>1,
    'raw_response'=>$firstRaw,'response_hash'=>hash('sha256',$firstRaw),'received_at'=>BaganrikiWorker::toDb(BaganrikiWorker::nowUs())];
DB::table('baganriki_ai_attempts')->insert($finished);
$sendSettings=['BAGANRIKI_PREDICTION_QUEUE'=>'on','BAGANRIKI_PREDICTION_TARGETS'=>RACE];
$capture=app(CaptureFreezeSend::class);
$firstBody=$send('1st')['user'];
$beforePath=serialize(DB::$rows);
$dispatch=static fn()=>$capture->dispatchPredictionJobs('2026-11-28',5,'05',7,1);
$pathRows=DB::table('baganriki_audit_events')->where('kind',AiController::PATH_FIXED_AUDIT_KIND);
// With the role Job unavailable the original sweep can start synchronously. Once the
// job path has already claimed this race, that same fallback must not send an initial.
$sendSettings['BAGANRIKI_PREDICTION_JOBS']='1';
check([$dispatch()['code'],$pathRows->count()],['JOBS_MISSING',0],'missing job class cannot claim an unstarted race');
$unownedSweep=$capture->sweepPendingPredictions(['role'=>'2nd']);
check([$unownedSweep['first_codes'],AiController::processingPathOf($snap->id),count($capture->captured)],
    [['2nd:CAPTURED'],'SYNC',1],'unclaimed race retains the available synchronous fallback');
DB::$rows=unserialize($beforePath); $snap=DB::$rows['baganriki_snapshots'][0]; $capture->captured=[];
AiController::fixProcessingPath($snap->id,'JOB');
$claimedSweep=$capture->sweepPendingPredictions(['role'=>'2nd']);
check([$claimedSweep['rows'],$capture->captured,$pathRows->count(),AiController::processingPathOf($snap->id)],
    [[RACE.':PATH_OWNED_BY_OTHER'],[],1,'JOB'],'a missing worker cannot move the claimed race onto the synchronous sender');
DB::$rows=unserialize($beforePath); $snap=DB::$rows['baganriki_snapshots'][0];
// The second role has a verified reply and the first role has failed. Keep the race's
// publication owner across a change in worker availability or a crash after settlement.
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
$capture->afterResolution=static function() { class_alias(\App\Jobs\LocalRunRoleJob::class,\App\Jobs\PredictionRunRoleJob::class); };
$beforeRoleReview=serialize(DB::$rows); $atSettlement=null;
DB::$beforeAuditWrite['R122_ROLE_SETTLED']=static function() use(&$atSettlement) { $atSettlement=serialize(DB::$rows); };
$ended=$capture->resumeReceivedRole($snap->id,'2nd');
$pubs=DB::table('baganriki_publications')->where('snapshot_id',$snap->id);
$history=static fn()=>array_column(json_decode($pubs->first()->candidates ?? '[]',true),'horse_no');
check([$ended['publish']['code'],$history(),$pubs->count(),\App\Jobs\PredictionJob::$queued,count($capture->captured)],
    ['PUBLISHED',[1],1,[],1],'restoring the Job during review cannot divert the sync-owned publication to an empty queue');
DB::$rows=unserialize($atSettlement); $snap=DB::$rows['baganriki_snapshots'][0];
check($pubs->count(),0,'restart begins immediately after the settlement commit and before publication');
$recovered=$capture->sweepPendingPredictions(['role'=>'2nd']); $committed=$pubs->first()->publication_id ?? null;
$repeatSweep=$capture->sweepPendingPredictions(['role'=>'1st']);
check([$recovered['rows'][1]['publish'] ?? null,$repeatSweep['rows'][1]['publish'] ?? null,is_string($committed),
    $pubs->first()->publication_id ?? null,$history(),$pubs->count(),DB::table('baganriki_ai_attempts')->count(),
    count($capture->captured),\App\Jobs\PredictionJob::$queued],['PUBLISHED','ALREADY',true,$committed,[1],1,2,1,[]],
    'either sweep recovers one committed candidate with one publication ID and no new role request');

check([$recovered['published'],$repeatSweep['published']],[1,0],'only the sweep committing a publication counts it');
unset($sendSettings['BAGANRIKI_PREDICTION_JOBS']);
foreach ([false,true] as $peerCommits) {
    DB::$rows=unserialize($beforeRoleReview); $snap=DB::$rows['baganriki_snapshots'][0]; $elsewhere=null;
    if ($peerCommits) {
        DB::$beforeAuditWrite['R122_ROLE_SETTLED']=static function() use($snap,&$elsewhere) {
            $elsewhere=app(AiController::class)->publishWhenReady($snap->id)['code'];
        };
    }
    $tick=BaganrikiWorker::nowUs()+(AiController::SWEEP_RECEIVE_GRACE_SEC+1)*1_000_000;
    $sweep=$capture->sweepPendingPredictions(['role'=>'2nd','now_us'=>$tick]);
    check([$sweep['published'],$sweep['rows'][0]['publish'],$elsewhere,$pubs->count(),$history()],
        [$peerCommits?0:1,$peerCommits?'ALREADY':'PUBLISHED',$peerCommits?'PUBLISHED':null,1,[1]],
        'count a nested resumed-role commit once and exclude a different worker’s commit');
}
DB::$rows=unserialize($beforePath); $snap=DB::$rows['baganriki_snapshots'][0]; DB::$rows['baganriki_ai_attempts']=[]; $capture->captured=[];
$failedFirst=BaganrikiWorker::reserve($snap->id,'1st',0,BaganrikiWorker::nowUs());
BaganrikiWorker::fail($failedFirst['token'],'known peer failure',BaganrikiWorker::nowUs());
$capture->reply=$whole;
$fresh=$capture->sweepPendingPredictions(['role'=>'2nd']);
check([$fresh['first_sent'],$fresh['published'],$fresh['rows'][0]['publish'],$pubs->count(),$history()],
    [1,1,'PUBLISHED',1,[1]],'an initial reply published inside its sender is reported once with the right status');

// Two targets share a scan. One has already committed. The other publishes its initial
// inside the sender, or publishes a revised selection inside a resumed correction.
$race2='20261128-5-05-7-2';
$sendSettings['BAGANRIKI_PREDICTION_TARGETS']=RACE.','.$race2;
foreach (DB::$rows['t_horse_odds_finder_horses'] as $row) {
    $horse=clone $row; $horse->race=2; DB::$rows['t_horse_odds_finder_horses'][]=$horse;
}
foreach (DB::$rows['baganriki_acquisition_batches'] as $row) {
    $batch=clone $row; $batch->race_id=$race2; $batch->batch_id='r2-'.$batch->batch_id; DB::$rows['baganriki_acquisition_batches'][]=$batch;
}
$secondFreeze=$capture->freezePredictionInput('2026-11-28',5,'05',7,2,[],'PRODUCTION',false);
check($secondFreeze['ok'],true,'independent second race freeze');
$snap2=DB::table('baganriki_snapshots')->where('race_id',$race2)->first();
$firstPeer=BaganrikiWorker::reserve($snap2->id,'1st',0,BaganrikiWorker::nowUs());
check(BaganrikiWorker::fail($firstPeer['token'],'known peer failure',BaganrikiWorker::nowUs())['code'],'OK','second race peer terminal');
$beforeRace2=serialize(DB::$rows);
$previousId=$pubs->first()->publication_id;
$race2Pubs=DB::table('baganriki_publications')->where('snapshot_id',$snap2->id)->orderByDesc('id');
$capture->reply=eligibilityReply($snap2->input_json_2nd,[2]);
$mixed=$capture->sweepPendingPredictions(['role'=>'2nd']);
$initialId=$race2Pubs->first()->publication_id;
check([$mixed['published'],array_column($mixed['rows'],'publish','race_id'),array_column($mixed['rows'],'publication_id','race_id')],
    [1,[RACE=>'ALREADY',$race2=>'PUBLISHED'],[RACE=>$previousId,$race2=>$initialId]],
    'each race names the publication ID this sweep actually created or reused');

DB::$rows=unserialize($beforeRace2); $startTime=BaganrikiWorker::nowUs();
$capture->reply=eligibilityReply($snap2->input_json_2nd,[2],3);
check($capture->sendInitialAiRequest($snap2->id,'2nd')['code'],'OK','stored initial with one missing row');
$fix=DB::table('baganriki_ai_attempts')->where('snapshot_id',$snap2->id)->where('role','2nd')->where('attempt_no',1)->first();
$dl=BaganrikiWorker::deadlines($snap2,DB::table('baganriki_live_states')->where('snapshot_id',$snap2->id)->first());
BaganrikiWorker::setTestNow($dl['reply']);
$prior=$capture->publishWhenReady($snap2->id);
check([$prior['code'],array_column($prior['candidates'],'horse_no')],['PUBLISHED',[2]],'initial publication uses the only verified candidate before correction');
$corrected=eligibilityReply($snap2->input_json_2nd,[2,3]);
check(BaganrikiWorker::receive($fix->token,$corrected,true,$dl['reply'])['code'],'OK','correction arrived at the allowed boundary');
$changed=$capture->sweepPendingPredictions(['role'=>'2nd']);
$latest=$race2Pubs->first();
check([$changed['published'],array_column($changed['rows'],'publish','race_id'),array_column($changed['rows'],'publication_id','race_id'),
    $latest->publication_id!==$prior['publication_id'],array_column(json_decode($latest->candidates,true),'horse_no')],
    [1,[RACE=>'ALREADY',$race2=>'PUBLISHED'],[RACE=>$previousId,$race2=>$latest->publication_id],true,[2,3]],
    'only the corrected race gets a new publication ID and a changed candidate list');
check(BaganrikiWorker::receive($fix->token,$corrected,true,$dl['reply'])['code'],'IDEMPOTENT','repeat the identical correction');
$repeat=$capture->sweepPendingPredictions(['role'=>'1st']);
check([$repeat['published'],array_column($repeat['rows'],'publish','race_id'),array_column($repeat['rows'],'publication_id','race_id'),
    $pubs->count(),$race2Pubs->count()],[0,[RACE=>'ALREADY',$race2=>'ALREADY'],[RACE=>$previousId,$race2=>$latest->publication_id],1,2],
    'the repeated correction and the next sweep both preserve the latest publication ID');
BaganrikiWorker::setTestNow($startTime); $sendSettings['BAGANRIKI_PREDICTION_TARGETS']=RACE;
$sendSettings['BAGANRIKI_PREDICTION_JOBS']='1';

DB::$rows=unserialize($beforePath); $snap=DB::$rows['baganriki_snapshots'][0]; DB::$rows['baganriki_ai_attempts']=[]; $capture->captured=[];
check($dispatch()['code'],'DISPATCHED','the job path starts with an aggregate already scheduled');
$beginRoles();
$capture->afterResolution=static function() use(&$sendSettings) { unset($sendSettings['BAGANRIKI_PREDICTION_JOBS']); };
$ended=$capture->resumeReceivedRole($snap->id,'2nd');
$failureHistory=DB::table('baganriki_audit_events')->where('kind','PREDICTION_NOT_PUBLISHED');
check([$ended['publish']['code'],$failureHistory->count(),AiController::processingPathOf($snap->id),count($capture->captured)],
    ['HANDED_TO_AGGREGATE',0,'JOB',1],'disabling the Job setting during review preserves the existing aggregate handoff');
DB::$rows=unserialize($beforePath); $snap=DB::$rows['baganriki_snapshots'][0]; $capture->captured=[];
\App\Jobs\PredictionJob::$queued=[]; unset($sendSettings['BAGANRIKI_PREDICTION_JOBS']);
$jobResult=null;
DB::$beforeAuditWrite[AiController::PATH_FIXED_AUDIT_KIND]=static function() use($dispatch,&$jobResult,&$sendSettings) {
    $sendSettings['BAGANRIKI_PREDICTION_JOBS']='1';
    try { $jobResult=$dispatch(); } finally { unset($sendSettings['BAGANRIKI_PREDICTION_JOBS']); }
};
$sync=$capture->sendInitialAiRequest($snap->id,'2nd');
check([$sync['code'],$jobResult['code'],$pathRows->count(),AiController::processingPathOf($snap->id),
    count($capture->captured),\App\Jobs\PredictionJob::$queued],['CAPTURED','PATH_IS_SYNC',1,'SYNC',1,[]],
    'a simultaneous job dispatch cannot enter the race claimed by the sync sender');
DB::$rows=unserialize($beforePath); $snap=DB::$rows['baganriki_snapshots'][0]; $capture->captured=[];
$sendSettings['BAGANRIKI_PREDICTION_JOBS']='1';
DB::$beforeAuditWrite[AiController::PATH_FIXED_AUDIT_KIND]=static function() use($capture,$snap,&$sync,&$sendSettings) {
    unset($sendSettings['BAGANRIKI_PREDICTION_JOBS']);
    try { $sync=$capture->sendInitialAiRequest($snap->id,'2nd'); } finally { $sendSettings['BAGANRIKI_PREDICTION_JOBS']='1'; }
};
$jobResult=$dispatch();
check([$sync['code'],$jobResult['code'],$pathRows->count(),AiController::processingPathOf($snap->id),
    $capture->captured,in_array('role:2nd',$jobResult['dispatched'],true)],['PATH_OWNED_BY_OTHER','DISPATCHED',1,'JOB',[],true],
    'when the job dispatcher is first, the sync sender does not acquire an AI slot');
DB::$rows=unserialize($beforePath); $snap=DB::$rows['baganriki_snapshots'][0]; $capture->captured=[];
\App\Jobs\PredictionJob::$queued=[]; unset($sendSettings['BAGANRIKI_PREDICTION_JOBS']);

foreach ([
    ['count-preserving change',['A'=>0,'B'=>5,'D'=>0],5],
    ['numeric string',['A'=>'2','B'=>2,'D'=>1],5],
    ['cap only',['A'=>2,'B'=>2,'D'=>1],'5'],
] as [$name,$quota,$cap]) {
    $second->role_quota=(object)$quota; $second->role_cap=$cap;
    $snap->input_json_2nd=json_encode($second,$jsonFlags);
    check([freeze()['code'],$resume()['code']],['INVALID_SAVED_INPUT','INVALID_SAVED_INPUT'],'invalid saved pair: '.$name);
    $badSend=$send('2nd');
    check([$badSend['ok'],$badSend['code'],array_column($badSend['issues'],'code')],
        [false,'SEND_SELF_CHECK_FAILED',['ROLE_ALLOCATION_MISMATCH']],'invalid outgoing 2nd allocation: '.$name);
    $first=$send('1st');
    check([$first['ok'],$first['user']], [true,$firstBody], 'the other role retains its sendable original');
    check($capture->sendInitialAiRequest($snap->id,'2nd')['code'],'INVALID_SAVED_INPUT','the scheduled first send rejects '.$name);
}
check([$capture->captured,DB::table('baganriki_ai_attempts')->count()],[[],1],'a broken role reserves no attempt and reaches no transport');
$snap->input_json_2nd=null;
check([$send('2nd')['code'],$send('1st')['ok'],$resume()['code']],
    ['NO_SAVED_INPUT',true,'INVALID_SAVED_INPUT'],'one missing role remains isolated on a per-role send');
$snap->input_json_2nd=$originalSecond;
check([$resume()['code'],$send('2nd')['user']],['ALREADY',$originalSecond],'restoring the saved second body makes only its original bytes sendable');
check((array) DB::table('baganriki_ai_attempts')->first(), $finished+['id'=>1], 'the completed peer attempt was preserved');
check(DB::table('baganriki_snapshots')->count(),1,'all retries keep the same production generation');
$initial=$capture->sendInitialAiRequest($snap->id,'2nd');
check([$initial['code'],$capture->captured],[ 'CAPTURED',[['2nd',$originalSecond]] ],'valid original reaches the W1 first-send transport');
check($capture->sendInitialAiRequest($snap->id,'2nd')['code'],'ALREADY','second call leaves the existing sent slot intact');
$secondAttempt=DB::table('baganriki_ai_attempts')->where('role','2nd')->where('attempt_no',0);
$beforeArrival=serialize(DB::$rows);
$secondRaw=repairableReply($originalSecond);
$received=BaganrikiWorker::receive($secondAttempt->first()->token,$secondRaw,true,BaganrikiWorker::nowUs());
check([$received['code'],$received['response_hash']],['OK',hash('sha256',$secondRaw)],'the real receive stores the first reply and its digest');
$sendSettings['BAGANRIKI_PREDICTION_JOBS']='1';
$wrongResume=$capture->sendInitialAiRequest($snap->id,'2nd');
$wrongSweep=$capture->sweepPendingPredictions(['role'=>'2nd']);
check([$wrongResume['code'],$capture->resumeReceivedRole($snap->id,'2nd')['code'],$wrongSweep['rows'],$wrongSweep['dispatched'],
    count($capture->captured),DB::table('baganriki_ai_attempts')->where('attempt_no',1)->count()],
    ['PATH_OWNED_BY_OTHER','PATH_OWNED_BY_OTHER',[RACE.':PATH_OWNED_BY_OTHER'],0,1,0],
    'a job-side restart or sweep cannot send or enqueue a correction owned by sync');
unset($sendSettings['BAGANRIKI_PREDICTION_JOBS']);
$beforeResume=serialize(DB::$rows);
$baseCaptures=$capture->captured;
DB::$rows['baganriki_validation_results']=[];
$attemptId=$secondAttempt->first()->id;
$diagnosis=DB::table('baganriki_validation_results')->where('attempt_id',$attemptId);
$secondAttempt->update(['raw_response'=>'temporarily unreadable receipt']);
$provisional=$capture->resumeReceivedRole($snap->id,'2nd');
check([$provisional['inspect']['code'],$provisional['settled'],AiController::roleNeedsWork($snap->id,'2nd')],
    ['RESPONSE_HASH_MISMATCH',null,true],'a failed source check cannot finalize the received role');
check(json_decode($diagnosis->first()->diagnostics,true)['code'],'RESPONSE_HASH_MISMATCH','the temporary failure remains diagnosable');
// A settlement recorded by the preceding release for this exact broken read must not suppress the retry.
AiController::markRoleSettled($snap->id,'2nd',['resolve_ok'=>false,'merged'=>0,'inspect_code'=>'RESPONSE_HASH_MISMATCH']);
$secondAttempt->update(['raw_response'=>$secondRaw]);
$restarted=$capture->sendInitialAiRequest($snap->id,'2nd');
$freshDiagnostic=json_decode($diagnosis->first()->diagnostics,true);
check([$restarted['code'],$freshDiagnostic['code'],$freshDiagnostic['previous_source_issue']['code'],$diagnosis->count()],
    ['RESUMED_RECEIVED','REPAIRABLE','RESPONSE_HASH_MISMATCH',1],'restoration refreshes the unique diagnosis and resumes the original receipt');
check([count($capture->captured),json_decode($capture->captured[1][1],true)['first_response']],
    [2,$secondRaw],'the restored receipt generated one correction and no repeated initial provider call');
DB::$rows=unserialize($beforeResume); $snap=DB::$rows['baganriki_snapshots'][0]; $capture->captured=$baseCaptures;
DB::$rows['baganriki_validation_results']=[];
DB::$failNextValidation=true;
try {
    $capture->resumeReceivedRole($snap->id,'2nd');
} catch (RuntimeException $failure) {
    if (!str_contains($failure->getMessage(),'injected validation write failure')) { throw $failure; }
}
check([AiController::roleNeedsWork($snap->id,'2nd'),$diagnosis->count(),$capture->captured],[true,0,$baseCaptures],
    'failure to write an actual diagnosis leaves the initial receipt available for retry');
check($capture->sendInitialAiRequest($snap->id,'2nd')['code'],'RESUMED_RECEIVED','restart after a transient validation write error');
check([count($capture->captured),$diagnosis->count()],[2,1],'the recovered writer sends one correction');
DB::$rows=unserialize($beforeArrival); $snap=DB::$rows['baganriki_snapshots'][0]; $capture->captured=$baseCaptures;
$usableFirst=repairableReply($originalSecond,true);
check(BaganrikiWorker::receive($secondAttempt->first()->token,$usableFirst,true,BaganrikiWorker::nowUs())['code'],'OK','save initial with one usable row');
$one=$capture->inspectAiResponse($snap->id,'2nd');
check(count($one['normal']),1,'one verified initial row survives the omitted peers');
check($capture->sendCorrectionRequest($snap->id,'2nd',$one)['code'],'CAPTURED','send correction for the missing rows');
$fixAttempt=DB::table('baganriki_ai_attempts')->where('role','2nd')->where('attempt_no',1);
$beforeFixArrival=serialize(DB::$rows);
$newRows=BaganrikiResponse::extract($usableFirst)['json'];
$additional=$newRows['horses'][0];
$additional['horse_no']=$second->runners[1]->horse_no; $additional['band']=$second->runners[1]->band;
$newRows['horses'][]=$additional;
$twoHorseFix=BaganrikiResponse::BEGIN."\n".json_encode($newRows,JSON_THROW_ON_ERROR)."\n".BaganrikiResponse::END;
// A second resume reaches the decision while the first writer is between its read and INSERT.
// The double releases a waiting writer only after commit when the same live row is locked.
$oldVersion=AiController::roleResponseVersion($snap->id,'2nd');
$marker=DB::table('baganriki_audit_events')->where('kind','R122_ROLE_SETTLED')->where('related_id','2nd');
$peerResult=null;
DB::$beforeAuditWrite['R122_ROLE_SETTLED']=static function() use($capture,$snap,&$peerResult) {
    $peerResult=$capture->resumeReceivedRole($snap->id,'2nd');
};
$firstWriter=$capture->sendInitialAiRequest($snap->id,'2nd');
check([$firstWriter['code'],$peerResult['settled']['already'],$marker->count(),count($capture->captured)],
    ['RESUMED_RECEIVED',true,1,2],'two workers record the same decision once, without repeating either provider call');
DB::$rows=unserialize($beforeFixArrival); $snap=DB::$rows['baganriki_snapshots'][0];
$capture->afterResolution=static function() use($fixAttempt,$twoHorseFix) {
    check(BaganrikiWorker::receive($fixAttempt->first()->token,$twoHorseFix,true,BaganrikiWorker::nowUs())['code'],'OK','concurrent correction saves a second verified horse');
};
$changed=$capture->sendInitialAiRequest($snap->id,'2nd');
check([$changed['ok'],$changed['code'],$marker->count(),AiController::roleNeedsWork($snap->id,'2nd')],
    [false,'STATE_CHANGED',0,true],'earlier one-horse result must not settle the newer two-horse receipt');
// Exactly the record produced by the previous release in the demonstrated interleaving.
AiController::markRoleSettled($snap->id,'2nd',['resolve_ok'=>true,'resolve_code'=>'REPAIRABLE','merged'=>1,'inspect_code'=>'REPAIRABLE']);
check([$marker->count(),AiController::roleNeedsWork($snap->id,'2nd')],[1,true],'an old first-only settlement cannot hide a received correction');
DB::$failInsertOnce='R122_ROLE_SETTLED';
Log::$expectedMessage='test interruption inserting R122_ROLE_SETTLED';
$interrupted=$capture->sendInitialAiRequest($snap->id,'2nd');
Log::$expectedMessage=null;
check([$interrupted['ok'],$interrupted['code'],$marker->count(),AiController::roleNeedsWork($snap->id,'2nd')],
    [false,'RESUME_FAILED',1,true],'failure to persist the final settlement is reported as retryable work');
$again=$capture->sendInitialAiRequest($snap->id,'2nd');
$finalMarker=json_decode($marker->orderByDesc('id')->first()->diagnostics,true,512,JSON_THROW_ON_ERROR);
check([$again['ok'],$again['code'],$marker->count(),$finalMarker['merged'],$finalMarker['version'],
    count($capture->captured),$capture->sendInitialAiRequest($snap->id,'2nd')['code']],
    [true,'RESUMED_RECEIVED',2,2,AiController::roleResponseVersion($snap->id,'2nd'),2,'ALREADY'],
    'one retry records the exact corrected result and never repeats either provider request');
// Previously released concurrent writers could append old, already-evaluated marks after
// the corrected verdict. Twenty such writes must not bury the committed two-horse result.
$staleInfo=array_replace($finalMarker,['version'=>$oldVersion,'resolve_code'=>'REPAIRABLE','merged'=>1]);
for ($i=0;$i<20;$i++) {
    BaganrikiWorker::event(RACE,$snap->id,'R122_ROLE_SETTLED',null,1,$staleInfo,'2nd',BaganrikiWorker::nowUs());
}
$current=BaganrikiRaceState::roleSettled($snap->id,'2nd',$usable);
check([$current['settled'],$usable,AiController::roleNeedsWork($snap->id,'2nd'),$capture->sendInitialAiRequest($snap->id,'2nd')['code'],
    $marker->count(),count($capture->captured)],[true,true,false,'ALREADY',22,2],'old late markers do not hide the current committed decision');
DB::$rows=unserialize($beforeFixArrival); $snap=DB::$rows['baganriki_snapshots'][0];
check(BaganrikiWorker::receive($fixAttempt->first()->token,$secondRaw,false,BaganrikiWorker::nowUs())['code'],'OK','persist the received partial correction');
$partial=$capture->inspectAiResponse($snap->id,'2nd',1);
$kept=$capture->acceptedHorsesOf($snap->id,'2nd');
check([$partial['ok'],$partial['complete'],$partial['code'],$kept['code'],$kept['complete'],$kept['merged']],
    [false,false,'INCOMPLETE_RESPONSE','FIX_NOT_USABLE',true,$one['normal']],'an incomplete fix leaves every verified initial row intact');
$capture->resumeReceivedRole($snap->id,'2nd');
check([$capture->sendInitialAiRequest($snap->id,'2nd')['code'],count($capture->captured),$fixAttempt->count()],
    ['ALREADY',2,1],'a terminal incomplete correction is never transmitted again');
DB::$rows=unserialize($beforeFixArrival); $snap=DB::$rows['baganriki_snapshots'][0];
check(BaganrikiWorker::receive($fixAttempt->first()->token,$secondRaw,true,BaganrikiWorker::nowUs())['code'],'OK','control: complete correction received');
$fixAttempt->update(['raw_response'=>'unverified correction bytes']);
$recoverable=$capture->resumeReceivedRole($snap->id,'2nd');
check([$recoverable['resolve']['code'],$recoverable['resolve']['merged'],$recoverable['settled'],AiController::roleNeedsWork($snap->id,'2nd')],
    ['FIX_NOT_USABLE',1,null,true],'a damaged received correction preserves the first response while its own result remains pending');
$fixAttempt->update(['raw_response'=>$secondRaw]);
check($capture->sendInitialAiRequest($snap->id,'2nd')['code'],'RESUMED_RECEIVED','reinspect a restored, already received correction');
check([$capture->sendInitialAiRequest($snap->id,'2nd')['code'],count($capture->captured),$fixAttempt->count()],
    ['ALREADY',2,1],'restoring a received correction never creates another transmission or slot');
DB::$rows=unserialize($beforeResume); $snap=DB::$rows['baganriki_snapshots'][0]; $capture->captured=$baseCaptures;
$firstInspection=$capture->inspectAiResponse($snap->id,'1st');
$secondInspection=$capture->inspectAiResponse($snap->id,'2nd');
check([$secondInspection['code'],$secondInspection['complete'],$secondInspection['needs_fix'],
    AiController::correctionPolicyAllows($secondInspection)['allow']],['REPAIRABLE',true,true,true],'the second role qualifies for correction');
$second->role_quota=(object)['A'=>0,'B'=>5,'D'=>0]; $second->role_cap=5;
$snap->input_json_2nd=json_encode($second,$jsonFlags);
check($capture->sendCorrectionRequest($snap->id,'2nd',$secondInspection)['code'],'INVALID_SAVED_INPUT','the W1 correction cannot reuse a damaged role assignment');
check([count($capture->captured),DB::table('baganriki_ai_attempts')->count()],[1,2],'invalid correction creates no fix slot or transport call');
$snap->input_json_2nd=$originalSecond;
check($capture->sendCorrectionRequest($snap->id,'2nd',$firstInspection)['code'],'REPAIR_SOURCE_MISMATCH','an inspection for the other role cannot grant a correction');
$secondAttempt->update(['raw_response'=>$firstRaw]);
check($capture->inspectAiResponse($snap->id,'2nd')['code'],'RESPONSE_HASH_MISMATCH','a restarted inspection verifies actual persisted bytes');
check($capture->sendCorrectionRequest($snap->id,'2nd',$secondInspection)['code'],'RESPONSE_HASH_MISMATCH','copying the peer reply after inspection cannot send it for correction');
$secondAttempt->update(['response_hash'=>hash('sha256',$firstRaw)]);
check($capture->sendCorrectionRequest($snap->id,'2nd',$secondInspection)['code'],'REPAIR_SOURCE_MISMATCH','a stale inspection cannot authorize another intact response');
check($capture->sendCorrectionRequest($snap->id,'2nd',$firstInspection)['code'],'REPAIR_SOURCE_MISMATCH','even a matching peer digest belongs to a different attempt');
$snap->input_json_2nd=$snap->input_json_1st;
check($capture->inspectAiResponse($snap->id,'2nd')['code'],'INVALID_SAVED_INPUT','a first-role response and input cannot stand in for a second-role attempt');
check([count($capture->captured),DB::table('baganriki_ai_attempts')->count()],[1,2],'all mismatched sources stop before acquiring the only repair slot');
$snap->input_json_2nd=$originalSecond;
$secondAttempt->update(['raw_response'=>$secondRaw,'response_hash'=>$received['response_hash']]);
check($capture->sendCorrectionRequest($snap->id,'2nd',$secondInspection)['code'],'CAPTURED','the intact role and its own received response can be sent for correction');
$correction=json_decode($capture->captured[1][1],true,512,JSON_THROW_ON_ERROR);
check([$correction['first_response'],$correction['input']['role_quota']],[$secondRaw,['A'=>2,'B'=>2,'D'=>1]],
    'the valid second-role correction used its own frozen allocation and own receipt');
// Isolate publication from the score validator: seed its accepted-row result, then use the real
// frozen source, stored response, ranking, publication transaction and retry entry point.
class AcceptedSecondForPublication extends AiController {
    public function acceptedHorsesOf(int $snapshotId, string $role): array {
        if ($role !== '2nd') { throw new RuntimeException('The missing first-role original was used'); }
        $snapshot=DB::table('baganriki_snapshots')->where('id',$snapshotId)->first();
        $merged=[];
        foreach (json_decode($snapshot->input_json_2nd,true)['runners'] as $row) {
            $merged[$row['horse_no']]=['horse_no'=>$row['horse_no'],'band'=>$row['band'],
                'eligibility'=>'ELIGIBLE','family_review'=>[]];
        }
        return ['ok'=>true,'complete'=>true,'code'=>'OK','merged'=>$merged];
    }
}
$beforePublication = unserialize(serialize(DB::$rows));
$oldAudit=DB::$rows['baganriki_audit_events']; $oldLive=DB::$rows['baganriki_live_states'];
foreach ([['R122_LIVE_APPLIED',1],['QUEUE_RECEIVED',3],['PUBLISHED',1]] as [$kind,$newRevision]) {
    DB::$rows['baganriki_live_states']=[];
    DB::$rows['baganriki_audit_events']=[(object)['snapshot_id'=>$snap->id,'race_id'=>RACE,'kind'=>$kind,
        'old_revision'=>$newRevision-1,'new_revision'=>$newRevision,'diagnostics'=>'{"cancellations":{"前":[],"後":[8]}}']];
    check(BaganrikiWorker::sendRosterIssue($snap,null)['code'],'LIVE_STATE_UNAVAILABLE','missing established state cannot authorize a send');
    $beforeWrite=$capture->publishPrediction($snap->id);
    check([$beforeWrite['code'],DB::table('baganriki_live_states')->count(),DB::table('baganriki_publications')->count()],
        ['LIVE_STATE_UNAVAILABLE',0,0],'an already advanced '.$kind.' cannot be initialized as an untouched race');
}
DB::$rows['baganriki_audit_events']=[
    (object)['snapshot_id'=>$snap->id+100,'race_id'=>RACE,'kind'=>'R122_LIVE_APPLIED','new_revision'=>1],
    (object)['snapshot_id'=>$snap->id,'race_id'=>RACE,'kind'=>'QUEUE_RESERVED','new_revision'=>null],
];
BaganrikiWorker::ensureLive($snap->id,BaganrikiWorker::nowUs());
check(DB::table('baganriki_live_states')->where('snapshot_id',$snap->id)->first()->state_revision,0,
    'genuinely uninitialized older snapshot still creates its first live state');
DB::$rows['baganriki_audit_events']=$oldAudit; DB::$rows['baganriki_live_states']=$oldLive;
$snap->input_json_1st = null;
$liveForPublication = DB::table('baganriki_live_states')->where('snapshot_id',$snap->id)->first();
check($liveForPublication->active_count,14,'all fourteen remain active with just the second-role original');
$ordinary = $capture->publishPrediction($snap->id);
check($ordinary['code'],'NO_RESPONSE','missing first input does not turn an unqualified second response into all-withdrawn');
$publisher=app(AcceptedSecondForPublication::class);
$beforeHead=DB::table('baganriki_live_states')->where('snapshot_id',$snap->id)->first();
foreach (['baganriki_publications','PUBLISHED'] as $interruption) {
    // The first failure follows the intent write. The second follows the publication and head updates.
    DB::$failInsertOnce=$interruption;
    try { $publisher->publishPrediction($snap->id); throw new RuntimeException('missing simulated SQL exception'); }
    catch (RuntimeException $error) { check(str_contains($error->getMessage(),'test interruption inserting '.$interruption),true,
        'the publication transaction reached the intended interrupted write'); }
    $afterFailure=DB::table('baganriki_live_states')->where('snapshot_id',$snap->id)->first();
    check([DB::table('baganriki_publication_intents')->count(),DB::table('baganriki_publications')->count(),
        $afterFailure->publication_revision,$afterFailure->latest_publication_id],
        [0,0,$beforeHead->publication_revision,$beforeHead->latest_publication_id],'failed write rolls back intent, publication and head');
}
$firstPublish=$publisher->publishPrediction($snap->id);
check($firstPublish['code'],'PUBLISHED','valid second-role selection can publish after loss of the first input');
$committedId=$firstPublish['publication_id'];
$published=DB::table('baganriki_publications')->where('publication_id',$committedId)->first();
check(array_column(json_decode($published->candidates,true),'horse_no'),[1,2,3,7,8,11],
    'published candidates follow the intact second-role frozen bands and ranks');
$repeat=$publisher->publishPrediction($snap->id);
check([$repeat['code'],$repeat['publication_id'],DB::table('baganriki_publications')->count()],
    ['ALREADY',$committedId,1],'repeating the same accepted intent preserves one publication');
class RecheckedSecondForPublication extends AcceptedSecondForPublication {
    public function acceptedHorsesOf(int $snapshotId, string $role): array {
        $result = parent::acceptedHorsesOf($snapshotId,$role);
        unset($result['merged'][1]);
        return $result;
    }
}
$rechecked = app(RecheckedSecondForPublication::class);
$prior = serialize(DB::$rows);
foreach (['known','read_state_revision','read_response_revision','publication_revision'] as $field) {
    DB::$rows = unserialize($prior);
    if ($field==='publication_revision') unset(DB::$rows['baganriki_live_states'][0]->publication_revision);
    elseif ($field!=='known') unset(DB::$rows['baganriki_publication_intents'][0]->$field);
    $r=$rechecked->publishPrediction($snap->id);
    $expectedCode=['known'=>'ALREADY','publication_revision'=>'LIVE_STATE_UNAVAILABLE'][$field] ?? 'PUBLICATION_REFERENCE_MISMATCH';
    check([$r['code'],count(DB::$rows['baganriki_publications']),DB::$rows['baganriki_live_states'][0]->latest_publication_id],
        [$expectedCode,1,$committedId],'W1 preserves a committed selection when reassessing the same revisions: '.$field);
    echo json_encode(['w1'=>$field,'result'=>$r['code'],'count'=>count(DB::$rows['baganriki_publications']),
        'head'=>DB::$rows['baganriki_live_states'][0]->latest_publication_id,'original'=>$committedId]),PHP_EOL;
}
DB::$rows=unserialize($prior);
$savedLiveRows=DB::$rows['baganriki_live_states'];
DB::$rows['baganriki_live_states']=[];
$missingLive=$publisher->publishPrediction($snap->id);
check([$missingLive['ok'],$missingLive['code'],DB::table('baganriki_live_states')->count(),
    DB::table('baganriki_publications')->count(),DB::table('baganriki_publication_intents')->count()],
    [false,'LIVE_STATE_UNAVAILABLE',0,1,1],'missing live head after commit cannot reset revisions or publish a second ID');
DB::$rows['baganriki_live_states']=$savedLiveRows;
$savedPublicationRows=DB::$rows['baganriki_publications'];
DB::$rows['baganriki_publications']=[];
$incomplete=$publisher->publishPrediction($snap->id);
check([$incomplete['ok'],$incomplete['code'],$incomplete['publication_id']],
    [false,'PUBLICATION_REFERENCE_MISMATCH',null],'a surviving intent alone cannot be replayed as a committed publication');
DB::$rows['baganriki_publications']=$savedPublicationRows;
$headRow=DB::$rows['baganriki_publications'][0];
$originalCandidates=$headRow->candidates;
$tampered=json_decode($originalCandidates,true);
[$tampered[0],$tampered[1]]=[$tampered[1],$tampered[0]];
$headRow->candidates=json_encode($tampered,JSON_PRESERVE_ZERO_FRACTION);
$wrongOrder=$publisher->publishPrediction($snap->id);
check([$wrongOrder['ok'],$wrongOrder['code'],$wrongOrder['publication_id']],[false,'PUBLICATION_DATA_INVALID',null],
    'retry checks the saved ordered candidate identities against the original intent');
$headRow->candidates=$originalCandidates;
$retry=$publisher->publishPrediction($snap->id);
check([$retry['code'],$retry['publication_id'],DB::table('baganriki_publications')->count()],
    ['ALREADY',$committedId,1],'restoring the complete result makes the same intent readable again');
// Republish after a withdrawal, fail after the head write, and resume the exact same second publication.
$cancelOne=$publisher->applyLiveChange($snap->id,['cancellations'=>[1]]);
check([$cancelOne['code'],$cancelOne['cancellations']],['APPLIED',[1]],'first withdrawal is independently committed after P1');
DB::$failInsertOnce='PUBLISHED';
try { $publisher->publishPrediction($snap->id); throw new RuntimeException('missing interruption before P2 commit'); }
catch (RuntimeException $error) { check(str_contains($error->getMessage(),'test interruption inserting PUBLISHED'),true,'P2 transaction was interrupted'); }
$stillFirst=DB::table('baganriki_live_states')->where('snapshot_id',$snap->id)->first();
check([$stillFirst->latest_publication_id,$stillFirst->publication_revision,$stillFirst->state_revision,
    DB::table('baganriki_publications')->count(),DB::table('baganriki_publication_intents')->count()],
    [$committedId,1,1,1,1],'P2 rollback keeps P1 and the first withdrawal');
$secondPublish=$publisher->publishPrediction($snap->id); $secondId=$secondPublish['publication_id'];
check([$secondPublish['code'],$secondId!==$committedId,array_column($secondPublish['candidates'],'horse_no')],
    ['PUBLISHED',true,[2,3,4,7,8]],'retry P2 recomputes the thirteen-horse allocation without the withdrawn candidate');
$retryAfter=$publisher->publishPrediction($snap->id);
check([$retryAfter['code'],$retryAfter['publication_id'],DB::table('baganriki_publications')->count()],
    ['ALREADY',$secondId,2],'same P2 intent cannot create a third publication');

// A partially restored W1 live row must not erase the withdrawal that established P2.
$intact=serialize(DB::$rows);
foreach ([['[]',14],['not-json',13]] as [$damaged,$count]) {
    DB::$rows=unserialize($intact);
    $restored=DB::$rows['baganriki_live_states'][0];
    $restored->cancellations=$damaged; $restored->active_count=$count;
    $before=$restored->state_revision;
    $recorded=DB::table('baganriki_audit_events')->where('kind','R122_LIVE_APPLIED')->count();
    $republication=$publisher->publishPrediction($snap->id);
    $notification=notifyWithdrawal($race,payload(2));
    check([$republication['code'],$notification['code'],$restored->cancellations,$restored->state_revision,
        DB::table('baganriki_publications')->count(),DB::table('baganriki_audit_events')->where('kind','R122_LIVE_APPLIED')->count()],
        ['LIVE_STATE_UNAVAILABLE','LIVE_STATE_UNAVAILABLE',$damaged,$before,2,$recorded],
        'an inconsistent W1 live row cannot republish a withdrawn horse or overwrite its cancellation history');
}
// Legacy installations can retain only one of the two independent records of the first withdrawal.
foreach (['publication','audit'] as $proofSource) {
    DB::$rows=unserialize($intact);
    if ($proofSource==='publication') {
        DB::$rows['baganriki_audit_events']=array_values(array_filter(DB::$rows['baganriki_audit_events'],
            static fn($event)=>$event->kind!=='R122_LIVE_APPLIED'));
    } else {
        $pub=DB::table('baganriki_publications')->where('publication_id',$secondId)->first();
        $evidence=json_decode($pub->evidence,true);
        unset($evidence['cancelled']);
        $pub->evidence=json_encode($evidence);
        foreach (DB::$rows['baganriki_audit_events'] as $event) {
            if ($event->kind==='R122_LIVE_APPLIED') { $event->happened_at=null; }
        }
        $healthy=serialize(DB::$rows);
    }
    $restored=DB::$rows['baganriki_live_states'][0];
    $restored->cancellations='[]'; $restored->active_count=14;
    $blocked=notifyWithdrawal($race,payload(2));
    check([$blocked['code'],$restored->cancellations,DB::table('baganriki_publications')->count()],
        ['LIVE_STATE_UNAVAILABLE','[]',2],'either surviving W1 source independently protects the historical withdrawal');
}
DB::$rows=unserialize($healthy);
$undated=notifyWithdrawal($race,payload(2));
check([$undated['code'],DB::$rows['baganriki_live_states'][0]->cancellations],['APPLIED','[1,2]'],
    'an undated historical W1 notification still permits a consistent cumulative withdrawal');
DB::$rows=unserialize($intact);
// A restored live row can also lose a withdrawal during calculation without changing its revision.
$rollbackLive=static function() {
    $row=DB::$rows['baganriki_live_states'][0]; $row->cancellations='[]'; $row->active_count=14;
};
$cancelTwo=$publisher->applyLiveChange($snap->id,['cancellations'=>[2]]);
check([$cancelTwo['code'],$cancelTwo['cancellations']],['APPLIED',[1,2]],'official withdrawals accumulate after P2');
$savedAfterSecondNotice=serialize(DB::$rows);
$interrupted=$publisher->publishPrediction($snap->id,['test_before_commit'=>$rollbackLive]);
check([$interrupted['code'],DB::table('baganriki_publications')->count()],['LIVE_STATE_UNAVAILABLE',2],
    'W1 revalidates withdrawals under the commit lock even if the state counter stayed unchanged');
DB::$rows=unserialize($savedAfterSecondNotice);
foreach ([$committedId=>[1,2,3,7,8,11],$secondId=>[2,3,4,7,8]] as $publicationId=>$originalOrder) {
    $original=DB::table('baganriki_publications')->where('publication_id',$publicationId)->first();
    check(array_column(json_decode($original->candidates,true),'horse_no'),$originalOrder,'later withdrawals preserve both original committed candidate lists');
}
DB::$rows=$beforePublication;
$snap=DB::$rows['baganriki_snapshots'][0];
// This synthetic previous-revision row checks that an independently saved allocation takes precedence.
$legacy='baganriki-v041-r12-2-w2-e35-r14-20261104';
$oldHash=$snap->snapshot_hash;
$snap->release_version=$legacy;
$snap->common_json=str_replace(BaganrikiPrompt::PROMPT_VERSION,$legacy,$snap->common_json);
$snap->snapshot_hash=hash('sha256',$snap->common_json);
foreach (['1st','2nd'] as $role) {
    $field='input_json_'.$role;
    $snap->$field=str_replace([BaganrikiPrompt::PROMPT_VERSION,$oldHash],[$legacy,$snap->snapshot_hash],$snap->$field);
}
$legacySecond=json_decode($snap->input_json_2nd);
$legacySecond->role_quota=(object)['D'=>1,'A'=>1,'B'=>3];
$snap->input_json_2nd=json_encode($legacySecond,$jsonFlags);
$snap->quota_2nd='{"B":3,"D":1,"A":1}';
check($resume()['code'],'ALREADY','an older revision uses its recorded per-role allocation independent of member order');
$olderFirst=repairableReply($snap->input_json_2nd,true);
$secondAttempt->update(['raw_response'=>$olderFirst,'response_hash'=>hash('sha256',$olderFirst)]);
$olderInspection=$capture->inspectAiResponse($snap->id,'2nd');
check([$olderInspection['complete'],count($olderInspection['normal'])],[true,1],'the older W2 revision retains its verified initial row');
$olderFix=repairableReply($snap->input_json_2nd);
check(BaganrikiWorker::receive($fixAttempt->first()->token,$olderFix,false,BaganrikiWorker::nowUs())['code'],'OK','save partial response from the synthetic prior-revision fixture');
$olderKept=$capture->acceptedHorsesOf($snap->id,'2nd');
check([$olderKept['code'],$olderKept['complete'],$olderKept['merged']],['FIX_NOT_USABLE',true,$olderInspection['normal']],
    'the previously frozen W2 role also keeps its complete first evaluation after a partial correction');
$snap->quota_2nd='{"A":2,"B":2,"D":1}';
check($resume()['code'],'INVALID_SAVED_INPUT','older role body must still match its original per-role allocation');
echo "PASS pre-freeze withdrawals, race identity, schedule changes, concurrent resume and per-role frozen allocations\n";
}
