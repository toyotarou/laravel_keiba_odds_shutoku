<?php
/** Advance/postpone before the background update, stale reads, retry order and snapshot isolation. */
namespace App\Http\Controllers { class Controller {} }
namespace App\Http\Controllers\Api {
    // This deadline replay advances its clock explicitly via BaganrikiWorker::setTestNow.
    function gettimeofday(bool $asFloat=false) {
        return $asFloat ? 1700000000.0 : ['sec'=>1700000000, 'usec'=>0];
    }
}
namespace Illuminate\Database { interface ConnectionInterface {} }
namespace App\Services {
    final class AnthropicService {
        public function __construct(private object $response) {}
        public function sendWithRetry(...$args): object { return $this->response; }
    }
}
namespace App\Jobs {
    final class PredictionUpdateRaceLiveJob {
        public static array $pending = [];
        public static function dispatch(int $snapshotId, array $change): void { self::$pending[] = [$snapshotId, $change]; }
    }
}
namespace {
use App\Http\Controllers\Api\{AiController,BaganrikiRaceState,BaganrikiTime,BaganrikiWorker};
use App\Jobs\PredictionUpdateRaceLiveJob;

$source = $argv[1] ?? dirname(__DIR__) . '/work';
spl_autoload_register(static function (string $class) use ($source) {
    $file = $source . '/' . basename(str_replace('\\', '/', $class)) . '.php';
    if (is_file($file)) require_once $file;
});
function env($key, $default = null) {
    // The clock cases run the synthetic race and the archived r24_frozen14.json race.
    if ($key === 'BAGANRIKI_PREDICTION_TARGETS') return '20261128-5-05-7-1,20261108-5-08-2-4';
    return in_array($key, ['BAGANRIKI_PREDICTION_QUEUE','BAGANRIKI_PREDICTION_JOBS'], true) ? 'on' : $default;
}
function app($class = null) {
    return $class === null ? new class { public function runningInConsole() { return true; } }
        : (new ReflectionClass($class))->newInstanceWithoutConstructor();
}
class Log {
    public static bool $expectError = false;
    public static function info($message, $context) {}
    public static function error($message, $context) {
        if (str_starts_with($message,'[PREDICTION-WIRE]')) return;
        if (!self::$expectError) throw new RuntimeException($message . json_encode($context));
    }
    public static function warning($message,$context) {}
}
class Schema { public static function hasTable($table) { return true; } }
class SimulatedDeadlock extends RuntimeException {}
function config($key) { return []; }
class DB {
    public static array $rows = [];
    public static ?array $repeatableAuditView = null;
    public static ?Closure $afterTokenSnapshotRead = null;
    public static ?string $failAudit = null;
    public static ?int $afterUsageUs = null;
    public static ?Closure $beforeUsage = null;
    public static int $receiptDeadlocks = 0;
    public static function table(string $name): Query { return new Query($name); }
    public static function connection($name): \Illuminate\Database\ConnectionInterface {
        return new class implements \Illuminate\Database\ConnectionInterface {
            public function table($table) { return DB::table($table); }
        };
    }
    public static function transaction(callable $fn, int $attempts=1) {
        for ($i=1;;++$i) {
            $before = self::$rows;
            try { return $fn(); }
            catch (Throwable $failure) {
                self::$rows=$before;
                if (!($failure instanceof SimulatedDeadlock) || $i >= $attempts) throw $failure;
            }
        }
    }
}
final class Query {
    private array $criteria = [];
    private ?string $order = null;
    private bool $locked = false;
    public function __construct(private string $table) {}
    public function lockForUpdate(): self { $this->locked = true; return $this; }
    public function orderBy(string $column): self { $this->order = $column; return $this; }
    public function where(string $key, $value): self { $this->criteria[$key] = $value; return $this; }
    private function matches(array $row): bool {
        foreach ($this->criteria as $key=>$value) if (($row[$key] ?? null) != $value) return false;
        return true;
    }
    public function get(array $fields = ['*']): array {
        $rows = [];
        $source = DB::$rows[$this->table] ?? [];
        if (!$this->locked && $this->table === 'baganriki_audit_events' && DB::$repeatableAuditView !== null) {
            $source = DB::$repeatableAuditView;
        }
        foreach ($source as $row) {
            if ($this->matches($row)) $rows[] = (object) $row;
        }
        if ($this->order !== null) {
            $key = $this->order;
            usort($rows, static fn($a,$b) => ($a->$key ?? null) <=> ($b->$key ?? null));
        }
        return $rows;
    }
    public function first(array $fields = ['*']) {
        $row=$this->get($fields)[0] ?? null;
        if ($this->table==='baganriki_ai_attempts' && !$this->locked && $fields===['snapshot_id'] && DB::$afterTokenSnapshotRead!==null) {
            $hook=DB::$afterTokenSnapshotRead; DB::$afterTokenSnapshotRead=null; $hook();
        }
        return $row;
    }
    public function exists(): bool { return $this->first() !== null; }
    public function insert(array $row): void {
        if ($this->table==='baganriki_audit_events' && $row['kind']==='QUEUE_RECEIVED' && DB::$receiptDeadlocks>0) {
            --DB::$receiptDeadlocks;
            throw new SimulatedDeadlock('Deadlock found when trying to get lock',40001);
        }
        if ($this->table==='baganriki_audit_events' && $row['kind']==='R122_USAGE' && DB::$beforeUsage!==null) {
            $callback=DB::$beforeUsage; DB::$beforeUsage=null; $callback();
        }
        if (DB::$failAudit !== null && $this->table === 'baganriki_audit_events' && $row['kind'] === DB::$failAudit) {
            DB::$failAudit = null;
            throw new RuntimeException('injected audit failure');
        }
        DB::$rows[$this->table][] = $row;
        if ($this->table === 'baganriki_audit_events' && $row['kind'] === 'R122_USAGE' && DB::$afterUsageUs !== null) {
            BaganrikiWorker::setTestNow(DB::$afterUsageUs);
        }
    }
    public function update(array $change): int {
        $n = 0;
        foreach (DB::$rows[$this->table] ?? [] as $i=>$row) {
            if ($this->matches($row)) { DB::$rows[$this->table][$i] = array_replace($row,$change); ++$n; }
        }
        return $n;
    }
}
function check($actual, $expected, string $label): void {
    global $checks; if ($actual !== $expected) throw new RuntimeException($label . ': '.json_encode($actual).' expected '.json_encode($expected));
    ++$checks;
}
function micros(string $clock): int { return BaganrikiTime::us('2026-11-28T'.$clock.'+09:00'); }
function resetRace(): array {
    DB::$rows = [];
    DB::$repeatableAuditView = null;
    DB::$afterTokenSnapshotRead = null;
    DB::$afterUsageUs = null;
    DB::$beforeUsage=null;
    DB::$receiptDeadlocks=0;
    $id = '20261128-5-05-7-1';
    DB::table('baganriki_snapshots')->insert(['id'=>1,'race_id'=>$id,'sales_close_at'=>'2026-11-28 15:00:00.000000','release_version'=>'legacy','frozen_nums'=>'[1,2]']);
    DB::table('baganriki_live_states')->insert(['snapshot_id'=>1,'cancellations'=>'[]','state_revision'=>0,
        'active_count'=>2,'response_revision'=>0,'publication_revision'=>0,'live_close'=>null]);
    DB::table('t_horse_odds_finder_races')->insert(['date'=>'2026-11-28','kaisuu'=>'5','basho'=>'05','day'=>'7','race'=>1,'start_time'=>'15:01:00']);
    PredictionUpdateRaceLiveJob::$pending = [];
    return [DB::table('baganriki_snapshots')->where('id',1)->first(),DB::table('baganriki_live_states')->where('snapshot_id',1)->first()];
}
function official(string $post): void { DB::table('t_horse_odds_finder_races')->where('race',1)->update(['start_time'=>$post]); }
function times(array $r): array {return [$r['live_close'],$r['reply'],$r['publish']];}
function revision(): int {return (int) DB::table('baganriki_live_states')->where('snapshot_id',1)->first()->state_revision;}
function observed(): array {return DB::table('baganriki_audit_events')->where('snapshot_id',1)->where('kind','R122_OFFICIAL_CLOSE_OBSERVED')->get();}
$checks=0;
[$snap,$stale] = resetRace();
BaganrikiWorker::setTestNow(micros('14:54:00'));
check(times(BaganrikiWorker::deadlines($snap,$stale)),[null,micros('14:58:30'),micros('14:59:00')],'frozen clock');
official('14:59:00'); // early sales close at 14:58
DB::$failAudit='R122_WITHDRAWAL_SCHEDULE';
$notice=BaganrikiRaceState::syncLiveStartTime(1,'repairStartTime');
check(DB::$failAudit,null,'withdrawal schedule journal failure exercised');
official('15:00:00'); // postponement, previous queue entry would still be waiting
$d=BaganrikiWorker::deadlines($snap,$stale,true,true);
if (($argv[2] ?? '') === '--before') {
    check($notice['code'],'JOB_DISPATCHED','legacy queued the official advance');
    check(times($d),[micros('14:59:00'),micros('14:57:30'),micros('14:58:00')],'legacy deadline regression');
    echo "REPRODUCED original: 14:57:10 receipt and 14:57:45 publication permitted\n"; exit(0);
}
$early=[micros('14:58:00'),micros('14:56:30'),micros('14:57:00')];
check($notice['code'],'APPLIED','advance persisted before queue');
check(count(PredictionUpdateRaceLiveJob::$pending),0,'official advance requires no job');
check(times($d),$early,'stale live row with later current official close');
check(micros('14:57:10') <= $d['reply'],false,'late reply');
check(micros('14:57:45') <= $d['publish'],false,'late publication');
foreach ([BaganrikiWorker::FIRST, BaganrikiWorker::FIX] as $attempt) {
    check(BaganrikiWorker::reserve(1,'1st',$attempt,micros('14:57:10'))['code'],'DEADLINE_PASSED','reservation gate');
    DB::table('baganriki_ai_attempts')->insert(['token'=>'send'.$attempt,'snapshot_id'=>1,'role'=>'1st',
        'attempt_no'=>$attempt,'status'=>BaganrikiWorker::RESERVED]);
    check(BaganrikiWorker::allowSend('send'.$attempt,micros('14:57:10'))['code'],'DEADLINE_PASSED','initial/correction dispatch gate');
    DB::table('baganriki_ai_attempts')->insert(['token'=>'reply'.$attempt,'snapshot_id'=>1,'role'=>'1st',
        'attempt_no'=>$attempt,'status'=>BaganrikiWorker::SENT]);
    check(BaganrikiWorker::receive('reply'.$attempt,'{}',true,micros('14:57:10'))['code'],'DEADLINE_PASSED','initial/correction receive gate');
}
check(app(AiController::class)->publishPrediction(1,['now_us'=>micros('14:57:45')])['code'],'DEADLINE_PASSED','new publication gate');
check(BaganrikiRaceState::syncLiveStartTime(1,'repairStartTime')['code'],'NO_CHANGE','later notice');
official('14:59:00');
check(BaganrikiRaceState::syncLiveStartTime(1,'sweep')['ran'],false,'duplicate earlier notification');
foreach (['14:59:00','14:58:00','14:59:00'] as $close) {
    check(app(AiController::class)->applyLiveChange(1,['live_close_us'=>micros($close)])['code'],'NO_CHANGE','redelivered old update');
}
check(revision(),1,'single durable state revision');
check(count(DB::table('baganriki_audit_events')->where('kind','R122_LIVE_APPLIED')->get()),1,'single state audit revision');
official('XXX');
check(BaganrikiWorker::deadlines($snap,$stale,false,true)['code'],'RACE_STARTED','official started veto');

[$snap,$stale] = resetRace();
BaganrikiWorker::setTestNow(micros('14:54:00'));
official('14:59:00');
check(times(BaganrikiWorker::deadlines($snap,$stale)),$early,'direct read before notification');
check(revision(),0,'ordinary deadline read retains live-state revision');
$at14m54=observed()[0]->happened_at;
official('15:00:00');
check(times(BaganrikiWorker::deadlines($snap,$stale)),$early,'direct observation retained after postponement');
check(count(observed()),1,'duplicate read adds no confirmation');
BaganrikiWorker::setTestNow(micros('14:55:00'));
official('14:58:00');
$earlier=[micros('14:57:00'),micros('14:55:30'),micros('14:56:00')];
check(times(BaganrikiWorker::deadlines($snap,$stale)),$earlier,'second earlier schedule');
check(count(observed()),2,'both confirmed advances retained for dated replay');
$events=observed();
$past=array_filter($events,fn($row)=>$row->happened_at <= $at14m54);
check(array_map(fn($row)=>json_decode($row->diagnostics,true)['sales_close_us'],array_values($past)),[micros('14:58:00')],'original observation time excludes later information');
$other=clone $snap; $other->id=2;
DB::table('baganriki_live_states')->insert(['snapshot_id'=>2,'cancellations'=>'[]','state_revision'=>0]);
official('15:01:00');
check(times(BaganrikiWorker::deadlines($other,null)),[null,micros('14:58:30'),micros('14:59:00')],'independent frozen generation');

// The old replay checked a test-side filter. Exercise the actual read at and on either side
// of the first confirmed instant, after both the schedule and the current live row have changed.
[$snap,$stale] = resetRace();
$frozen = [null,micros('14:58:30'),micros('14:59:00')];
$snap->input_freeze_at = BaganrikiWorker::toDb(micros('14:50:00'));
BaganrikiWorker::setTestNow(micros('14:57:00'));
official('14:59:00');
check(BaganrikiRaceState::syncLiveStartTime(1,'repairStartTime')['code'],'APPLIED','official change stored');
$firstStamp = BaganrikiWorker::dbUs(observed()[0]->happened_at);
$fromFirst = DB::table('baganriki_live_states')->where('snapshot_id',1)->first();
BaganrikiWorker::setTestNow(micros('14:57:15'));
official('14:58:00');
check(times(BaganrikiWorker::deadlines($snap,$fromFirst)),$earlier,'second direct confirmation stored');
$secondStamp = BaganrikiWorker::dbUs(observed()[1]->happened_at);
official('XXX');
$auditCount = count(DB::$rows['baganriki_audit_events']);
$at = static fn(int $when) => BaganrikiWorker::deadlines($snap,$fromFirst,false,false,$when);
check(times($at($firstStamp-1)),$frozen,'future overlay and future receipt excluded');
check(times($at($firstStamp)),$early,'first confirmation exactly at query instant');
check(times($at($secondStamp-1)),$early,'second confirmation not yet available');
check(times($at($secondStamp)),$earlier,'second confirmation exactly at query instant');
check($at($firstStamp)['race_started'],null,'current XXX is not historical start evidence');
check($at(micros('14:49:59'))['ok'],false,'snapshot not available before freeze');
check(BaganrikiWorker::deadlines($snap,$fromFirst,false,true,$firstStamp)['ok'],false,'replay cannot authorize live action');
check(count(DB::$rows['baganriki_audit_events']),$auditCount,'historical clock is read-only');
$other=clone $snap; $other->id=2;
DB::table('baganriki_live_states')->insert(['snapshot_id'=>2,'live_close'=>null,'state_revision'=>0]);
official('15:01:00');
check(times(BaganrikiWorker::deadlines($other,$fromFirst)),$frozen,'ignore another generation cached live row');
check(times(BaganrikiWorker::deadlines($other,$fromFirst,false,false,$secondStamp)),$frozen,'ignore another generation observation history');

// A response already received under the first clock must survive a stricter clock confirmed while
// accounting runs. A genuinely late response under the second clock is still rejected.
foreach ([['beforeChange', micros('14:56:50'), 'OK'], ['afterChange',$secondStamp,'DEADLINE_PASSED']] as [$token,$arrived,$code]) {
    DB::table('baganriki_ai_attempts')->insert(['token'=>$token,'snapshot_id'=>1,'role'=>'1st','attempt_no'=>0,'status'=>BaganrikiWorker::SENT]);
    check(BaganrikiWorker::receive($token,'{}',true,$arrived)['code'],$code,'receipt relative to confirmed clock for '.$token);
}

// Historic releases wrote R122_LIVE_APPLIED only. An undated SQL cutoff alone cannot be replayed.
[$snap,$stale]=resetRace();
BaganrikiWorker::setTestNow(micros('14:54:00'));
app(AiController::class)->applyLiveChange(1,['live_close_us'=>micros('14:58:00')]);
$legacyAt=BaganrikiWorker::dbUs(DB::table('baganriki_audit_events')->where('kind','R122_LIVE_APPLIED')->first()->happened_at);
check(times(BaganrikiWorker::deadlines($snap,$stale,false,false,$legacyAt-1)),$frozen,'legacy audit before apply');
check(times(BaganrikiWorker::deadlines($snap,$stale,false,false,$legacyAt)),$early,'legacy audit at apply');
DB::$rows['baganriki_audit_events']=[];
check(BaganrikiWorker::deadlines($snap,$stale,false,false,$legacyAt)['code'],'TIME_UNCOMPUTABLE','unknown time of old overlay');

// Independently retained confirmation survives a rollback of the live-state update.
[$snap,$stale]=resetRace();
official('14:59:00'); DB::$failAudit='R122_LIVE_APPLIED'; Log::$expectError=true;
$failed=BaganrikiRaceState::syncLiveStartTime(1,'repairStartTime'); Log::$expectError=false;
check([$failed['ran'],$failed['code'],revision(),count(observed())],[false,'EXCEPTION',0,1],'failed overlay reports failure, earliest evidence retained');
official('15:00:00');
check(times(BaganrikiWorker::deadlines($snap,$stale)),$early,'postponement after overlay rollback');
check(BaganrikiRaceState::syncLiveStartTime(1,'sweep')['code'],'APPLIED','repair earlier overlay from confirmed receipt');
check([revision(),count(observed())],[1,1],'idempotent recovery of earlier confirmation');

[$snap,$stale]=resetRace();
official('14:59:00');
$read = static fn() => BaganrikiWorker::readClock($snap,$stale,micros('14:55:00'));
check(times($read()),$early,'customer view includes current official advance');
check(count(observed()),0,'viewing current official advance does not write audit');
BaganrikiRaceState::syncLiveStartTime(1,'repairStartTime');
official('15:00:00');
$countBefore=count(DB::$rows['baganriki_audit_events']);
check(times($read()),$early,'current read-only view combines retained earlier confirmation and postponement');
official('XXX'); check($read()['code'],'RACE_STARTED','current read-only view recognizes official start');
official('invalid'); check($read()['code'],'START_TIME_UNREADABLE','current read-only view recognizes unreadable official row');
check(count(DB::$rows['baganriki_audit_events']),$countBefore,'viewing current and terminal states never adds evidence');

// Old writers did not have a separate observation row. Duplicate JSON keys, missing before
// values and lost predecessor changes must not reconstruct a later, unauthorized deadline.
[$snap,$stale]=resetRace();
$when = micros('14:57:30');
$toDb = [BaganrikiWorker::class,'toDb'];
$legacyRow=['snapshot_id'=>1,'race_id'=>$snap->race_id,'kind'=>'R122_LIVE_APPLIED','old_revision'=>0,
    'new_revision'=>1,'happened_at'=>$toDb($when)];
$asOf = static fn(int $us) => BaganrikiWorker::deadlines($snap,$stale,false,false,$us);
$current = micros('14:58:00');
$record = static fn($before,$after)=>json_encode(['live_close'=>['前'=>$before,'後'=>$after]],JSON_THROW_ON_ERROR);
DB::table('baganriki_live_states')->where('snapshot_id',1)->update(['live_close'=>$toDb($current),'state_revision'=>1]);
foreach ([
    '{"live_close":{"後":'.$current.'}}',
    '{"live_close":{"前":null,"後":'.micros('14:57:00').',"後":'.$current.'}}',
    $record(micros('14:57:00'),$current),
] as $bad) {
    DB::$rows['baganriki_audit_events']=[$legacyRow+['diagnostics'=>$bad]];
    check($asOf($when)['code'],'TIME_UNCOMPUTABLE','malformed legacy clock cannot settle an as-of deadline');
}
DB::$rows['baganriki_audit_events']=[$legacyRow+['diagnostics'=>$record(micros('14:59:00'),$current)]];
check($asOf($when-1)['code'],'TIME_UNCOMPUTABLE','missing predecessor may already apply one microsecond before event');
DB::$rows['baganriki_audit_events']=[$legacyRow+['diagnostics'=>$record(null,$current)]];
$cancel=$legacyRow; $cancel['old_revision']=1; $cancel['new_revision']=2; $cancel['happened_at']=null;
$cancel['diagnostics']=json_encode(['cancellations'=>['前'=>[],'後'=>[2]]]);
DB::$rows['baganriki_audit_events'][]=$cancel;
check(times($asOf($when)),$early,'missing date of withdrawal alone leaves the verified clock usable');
$cancel['diagnostics']=json_encode(['cancellations'=>['前'=>[],'後'=>[2]],'live_close'=>['前'=>$current,'後'=>micros('14:57:00')]]);
DB::$rows['baganriki_audit_events'][1]=$cancel;
check($asOf($when)['code'],'TIME_UNCOMPUTABLE','undated combined withdrawal and clock cannot be dated');

// Two changes at precisely the same microsecond use stored revision order, not DB row order.
$one=$legacyRow+['diagnostics'=>$record(null,micros('14:59:00'))];
$two=$legacyRow+['diagnostics'=>$record(micros('14:59:00'),$current)]; $two['old_revision']=1; $two['new_revision']=2;
DB::$rows['baganriki_audit_events']=[$two,$one];
DB::table('baganriki_live_states')->where('snapshot_id',1)->update(['state_revision'=>2]);
check(times($asOf($when-1)),$frozen,'before two simultaneous confirmations');
check(times($asOf($when)),$early,'both simultaneous confirmations apply at their exact time');
$atRevision = static fn($r) => BaganrikiWorker::deadlines($snap,$stale,false,false,$when,$r);
check(times($atRevision('0')),$frozen,'publication before both equal-time changes retains its frozen clock');
check(times($atRevision('1')),[micros('14:59:00'),micros('14:57:30'),micros('14:58:00')],'publication between equal-time changes retains the first clock');
check(times($atRevision('2')),$early,'publication after both equal-time changes uses the earliest close');
check($atRevision('3')['code'],'TIME_UNCOMPUTABLE','publication cannot claim a future live revision');
$one['happened_at']=$toDb($when+1); $two['happened_at']=$toDb($when-1);
DB::$rows['baganriki_audit_events']=[$one,$two];
check(times($asOf($when-2)),$frozen,'before both reversed wall-clock readings');
check($asOf($when)['code'],'TIME_UNCOMPUTABLE','between reversed wall-clock readings');
check(times($asOf($when+1)),$early,'after both observations use the unbroken state revision chain');
$observedAt=micros('14:56:30'); $sentAt=$observedAt-1000;
$arrivalRace=static function() use($toDb,$observedAt,$sentAt,$current) {
    [$race]=resetRace();
    BaganrikiWorker::setTestNow($observedAt+50000);
    DB::table('baganriki_audit_events')->insert(['snapshot_id'=>1,'race_id'=>$race->race_id,
        'kind'=>'R122_OFFICIAL_CLOSE_OBSERVED','happened_at'=>$toDb($observedAt),'diagnostics'=>json_encode(['sales_close_us'=>$current])]);
    foreach (['1st','2nd'] as $role) {
        DB::table('baganriki_audit_events')->insert(['snapshot_id'=>1,'race_id'=>$race->race_id,'kind'=>'QUEUE_SENT',
            'related_id'=>$role.'#0','happened_at'=>$toDb($sentAt),'diagnostics'=>json_encode(['role'=>$role,'attempt_no'=>0])]);
    }
};
$try=static function(string $token, int $reservedAt, string $role='1st') use($toDb) {
    DB::table('baganriki_ai_attempts')->insert(['token'=>$token,'snapshot_id'=>1,'role'=>$role,'attempt_no'=>0,
        'status'=>BaganrikiWorker::SENT,'reserved_at'=>$toDb($reservedAt)]);
};
$arrivalRace(); $try('dispatch',$sentAt-10);
check(BaganrikiWorker::receive('dispatch','{}',true,$sentAt-11)['code'],'RECEIVE_ORDER','receipt 1us before reservation');
DB::$repeatableAuditView=[]; // view taken before dispatch and the shortening both committed
check(BaganrikiWorker::receive('dispatch','{}',true,$sentAt-1)['code'],'RECEIVE_ORDER','receipt 1us before concurrently committed dispatch approval');
check(DB::table('baganriki_live_states')->first()->response_revision,0,'impossible receipts do not advance revision');
check(BaganrikiWorker::receive('dispatch','{}',true,$sentAt)['code'],'OK','equal dispatch and reception timestamps');
$arrivalRace(); $try('after-deadline',$sentAt); DB::$repeatableAuditView=[];
check(BaganrikiWorker::receive('after-deadline','{}',true,$observedAt+1)['code'],'DEADLINE_PASSED','as-of fallback sees a concurrently committed cutoff one microsecond before arrival');
$arrivalRace(); $try('at-deadline',$sentAt);
check(BaganrikiWorker::receive('at-deadline','{}',true,$observedAt)['code'],'OK','simultaneous confirmation and receipt at new deadline');
$beforeDuplicate=DB::table('baganriki_live_states')->first();
check(BaganrikiWorker::receive('at-deadline','{}',true,$sentAt-20)['code'],'IDEMPOTENT','backdated duplicate reuses original receipt');
check(DB::table('baganriki_ai_attempts')->where('token','at-deadline')->first()->received_at,$toDb($observedAt),'duplicate cannot rewrite first receipt time');
check(DB::table('baganriki_live_states')->first()->response_revision,$beforeDuplicate->response_revision,'duplicate cannot advance version');
$try('buffered',$sentAt,'2nd');
check(BaganrikiWorker::receive('buffered','different',true,$sentAt+1)['code'],'OK','delayed processing retains verified earlier arrival');
check(DB::table('baganriki_ai_attempts')->where('token','buffered')->first()->received_at,$toDb($sentAt+1),'buffered response stores original arrival time');
check(DB::table('baganriki_live_states')->first()->updated_at >= $beforeDuplicate->updated_at,true,'publishing a later revision cannot backdate the live row');
[$snap,$stale]=resetRace();
DB::table('baganriki_audit_events')->insert(['snapshot_id'=>1,'race_id'=>$snap->race_id,'kind'=>'R122_OFFICIAL_CLOSE_OBSERVED',
    'happened_at'=>$toDb($observedAt),'diagnostics'=>'{"sales_close_us":'.micros('14:57:00').',"sales_close_us":'.$current.'}']);
check(BaganrikiWorker::deadlines($snap,$stale)['code'],'TIME_UNCOMPUTABLE','duplicate source keys also block a current live action');

class TimedProviderController extends AiController {
    public int $arrivalUs = 0;
    public ?int $afterParsingUs = null;
    public bool $returnMarker = true;
    public int $inspections = 0;
    public ?Closure $onInspection = null;
    public int $callCount=0;
    public array $response=['ok'=>true,'code'=>'OK','complete'=>true,'raw'=>'{"correction":true}'];
    public function assembleCorrectionRequest(int $snapshotId, string $role, array $insp): array {
        return ['ok'=>true,'system'=>'test','user'=>'{}','user_bytes'=>2,'sha256'=>hash('sha256','{}')];
    }
    public function callPredictionAi(string $role,string $system,string $user,int $timeout,?int $snapshotId=null): array {
        ++$this->callCount;
        $call=$this->response;
        $call['sent_at_us']=BaganrikiWorker::nowUs();
        $call['sent_at']=BaganrikiTime::toJst($call['sent_at_us']);
        BaganrikiWorker::setTestNow($this->arrivalUs-10000);
        if ($this->returnMarker) $call['arrived']=['us'=>$this->arrivalUs,'sha256'=>hash('sha256',$call['raw'])];
        if ($this->returnMarker) BaganrikiWorker::setTestNow($this->afterParsingUs ?? $this->arrivalUs+10000);
        return $call;
    }
    public function inspectAiResponse(int $snapshotId, string $role, int $attemptNo=0):array {
        if ($this->onInspection !== null) ($this->onInspection)();
        return ['stage'=>'ok','normal_kept'=>++$this->inspections === 1 ? [] : [['eligibility'=>'ELIGIBLE']]];
    }
}
class DeadlineReply {
    public ?Closure $onUsage = null;
    public function __construct(private string $text) {}
    public function failed():bool { return false; }
    public function json($path=null) {
        if ($path === 'usage' && $this->onUsage !== null) {
            ($this->onUsage)(); $this->onUsage = null;
        }
        return ['choices.0.finish_reason'=>'stop', 'choices.0.message.content'=>$this->text,
            'usage'=>['completion_tokens'=>1], 'usage.completion_tokens'=>1][$path] ?? null;
    }
}
foreach (['early-marked'=>-1,'late-marked'=>1,'returned-before-accounting'=>0] as $case=>$offset) {
    resetRace(); BaganrikiWorker::setTestNow(micros('14:54:00'));
    DB::table('baganriki_ai_attempts')->insert(['snapshot_id'=>1,'role'=>'1st','attempt_no'=>0,
        'token'=>'first','status'=>BaganrikiWorker::RECEIVED,'complete'=>1,'received_at'=>$toDb(micros('14:53:00'))]);
    DB::$afterUsageUs=micros('14:58:31');
    $ctl=(new ReflectionClass(TimedProviderController::class))->newInstanceWithoutConstructor();
    $ctl->arrivalUs=micros('14:58:30')+$offset;
    $ctl->returnMarker=$case!=='returned-before-accounting';
    $result=$ctl->sendCorrectionRequest(1,'1st',[]);
    check($result['code'],$offset>0?'DEADLINE_PASSED':'OK','correction through send, usage and receive: '.$case);
    if ($case==='early-marked') {
        $saved=DB::table('baganriki_ai_attempts')->where('attempt_no',1)->first();
        check($saved->received_at,$toDb($ctl->arrivalUs),'correction records the time of its verified bytes');
    }
}
$retry=new ReflectionMethod(AiController::class,'resendAbandoned');
if (PHP_VERSION_ID<80100) $retry->setAccessible(true);
foreach (['postponed-validation','shortened-before-send','all-withdrawn-before-send'] as $case) {
    resetRace(); $start=micros('14:54:00'); BaganrikiWorker::setTestNow($start);
    $ctl=(new ReflectionClass(TimedProviderController::class))->newInstanceWithoutConstructor();
    $first=new DeadlineReply('{"horses":[]}');
    $second=new DeadlineReply('{"horses":[{"horse_no":1,"evidence":[{}]}]}');
    if ($case==='postponed-validation') {
        $ctl->onInspection=static function() {
            BaganrikiWorker::setTestNow(micros('14:57:02'));
            official('14:59:00'); BaganrikiRaceState::syncLiveStartTime(1,'repairStartTime');
        };
    } else {
        $first->onUsage=static function() use($case) {
            if ($case==='all-withdrawn-before-send') {
                DB::table('baganriki_live_states')->where('snapshot_id',1)->update(['active_count'=>0,'cancellations'=>'[1,2]']);
            } else {
                official('14:56:00');
            }
        };
    }
    $sends=0; $out=[];
    $send=static function($tokens,$timeout) use(&$sends,$second) {
        ++$sends; BaganrikiWorker::setTestNow(micros('14:57:00')); return $second;
    };
    $args=['2nd',$first,$send,['runners'=>[['horse_no'=>1],['horse_no'=>2]]],10000,300,$start-1000000,
        micros('14:58:30'),&$out,'fake-model',1];
    $chosen=$retry->invokeArgs($ctl,$args);
    check($sends,$case==='postponed-validation'?1:0,'retry provider calls: '.$case);
    check($chosen===$second,$case==='postponed-validation','chosen response: '.$case);
    if ($case==='postponed-validation') {
        check($out['resent']['sends'][1]['late'],false,'retry arrived before the stricter deadline was confirmed');
    }
}
resetRace();
$wireArrival=micros('14:58:29.500000');
BaganrikiWorker::setTestNow($wireArrival);
$defaultReply = new class {
    public function failed(): bool { return false; }
    public function json($key) {
        if ($key === 'content') return [['type'=>'text','text'=>" \n{\"ok\":1}\n "]];
        if ($key === 'stop_reason') {
            BaganrikiWorker::setTestNow(micros('14:58:31'));
            return 'end_turn';
        }
        return null;
    }
};
$wire=(new AiController(new \App\Services\AnthropicService($defaultReply)))->callPredictionAi('1st','test','{}',60);
check([$wire['ok'],$wire['complete'],$wire['raw']],[true,true,'{"ok":1}'],'default provider returns the legacy stored bytes');
check($wire['arrived']['sha256']??null,hash('sha256',$wire['raw']),'default provider hashes exactly the normalized stored bytes');
$timeFor=new ReflectionMethod(AiController::class,'receivedAtFor');
if (PHP_VERSION_ID<80100) $timeFor->setAccessible(true);
$storedWireTime=$timeFor->invoke(null,$wire);
check($storedWireTime >= $wireArrival && $storedWireTime < micros('14:58:30'),true,'default provider timing available before processing crosses cutoff');

// Two independent slots of a single role retain their own bytes and arrival,
// even if the first response is delivered again after the correction.
resetRace();
$baseUs=micros('14:55:00');
BaganrikiWorker::setTestNow($baseUs);
$bodies = ['{"result":"first"}','{"result":"fix"}'];
$tokens = [];
foreach ($bodies as $slot=>$bytes) {
    $reserveUs=$baseUs+4*$slot;
    $reservation=BaganrikiWorker::reserve(1,'1st',$slot,$reserveUs);
    check($reservation['code'],'OK','reserve ordered slot '.$slot);
    $tokens[$slot]=$token=$reservation['token'];
    check(BaganrikiWorker::allowSend($token,$reserveUs-2)['code'],'CLOCK_BACKWARD','clock rollback preserves unsent slot '.$slot);
    check(DB::table('baganriki_ai_attempts')->where('token',$token)->first()->status,BaganrikiWorker::RESERVED,'rolled-back clock produces no send '.$slot);
    check(BaganrikiWorker::allowSend($token,$reserveUs)['code'],'OK','retry at reservation time '.$slot);
    check(BaganrikiWorker::receive($token,$bytes,true,$reserveUs+3)['code'],'OK','receipt in its own slot '.$slot);
}
foreach ($tokens as $slot=>$token) {
    check(BaganrikiWorker::receive($token,$bodies[1-$slot],true,$baseUs+10)['code'],'RESPONSE_MISMATCH','opposite slot cannot overwrite '.$slot);
    check(BaganrikiWorker::receive($token,$bodies[$slot],false,$baseUs+10)['code'],'RESPONSE_MISMATCH','same bytes with different end flag '.$slot);
    check(BaganrikiWorker::receive($token,$bodies[$slot],true,micros('15:02:00'))['code'],'IDEMPOTENT','delayed genuine retry after both receipts '.$slot);
    $saved=DB::table('baganriki_ai_attempts')->where('token',$token)->first();
    check([$saved->raw_response,$saved->received_at],[$bodies[$slot],BaganrikiWorker::toDb($baseUs+4*$slot+3)],'original slot bytes and arrival stay immutable '.$slot);
}
DB::table('baganriki_ai_attempts')->where('token',$tokens[0])->update(['raw_response'=>$bodies[1]]);
check(BaganrikiWorker::receive($tokens[0],$bodies[0],true,$baseUs+10)['code'],'RESPONSE_MISMATCH','old digest cannot confirm a different stored original');
DB::table('baganriki_ai_attempts')->where('token',$tokens[1])->update(['complete'=>2]);
check(BaganrikiWorker::receive($tokens[1],$bodies[1],false,$baseUs+10)['code'],'RESPONSE_MISMATCH','invalid stored end flag cannot confirm an incomplete receipt');
check(DB::table('baganriki_live_states')->first()->response_revision,4,'replays and refusals never increment the response version');
check(count(DB::table('baganriki_audit_events')->where('kind','QUEUE_RECEIVED')->get()),2,'one receipt per independent slot');

resetRace();
BaganrikiWorker::setTestNow($baseUs);
foreach ([0,1] as $slot) {
    $reserveUs=$baseUs+3*$slot;
    $token=BaganrikiWorker::reserve(1,'2nd',$slot,$reserveUs)['token'];
    BaganrikiWorker::allowSend($token,$reserveUs);
    check(BaganrikiWorker::receive($token,'{}',true,$reserveUs+2)['code'],'OK','identical bytes first and fix still receive separately '.$slot);
    $saved=DB::table('baganriki_ai_attempts')->where('token',$token)->first();
    check($saved->received_at,BaganrikiWorker::toDb($reserveUs+2),'identical body keeps its own arrival '.$slot);
}
$readSent=new ReflectionMethod(AiController::class,'inspectionSentAt');
if (PHP_VERSION_ID<80100) $readSent->setAccessible(true);
foreach (['complete','truncated','equal','late','retry-db','exhaust-db','provider-error'] as $case) {
    [$snap]=resetRace();
    $at=micros('14:54:00'); $cut=micros('14:58:30');
    BaganrikiWorker::setTestNow($at);
    foreach (['1st','2nd'] as $role) {
        $token=BaganrikiWorker::reserve(1,$role,0,$at)['token'];
        BaganrikiWorker::allowSend($token,$at+1);
        BaganrikiWorker::receive($token,'{"valid":"'.$role.'"}',true,$at+2);
    }
    BaganrikiWorker::setTestNow($at+1000);
    $ctl=(new ReflectionClass(TimedProviderController::class))->newInstanceWithoutConstructor();
    $ctl->arrivalUs=$cut+($case==='late'?1:($case==='equal'?0:-1));
    if ($case==='truncated') {
        $ctl->response['raw']='{"horses":[';
        $ctl->response['complete']=false;
    } elseif ($case==='provider-error') {
        $ctl->response=['ok'=>false,'code'=>'CONNECTION','reason'=>'test timeout','raw'=>'','complete'=>false];
    }
    $ctl->response['budget_hold']='test-hold';
    $ctl->response['budget_worst_usd']=0.5;
    $ctl->response['model']='claude-haiku-4-5';
    $ctl->response['usage']=['input_tokens'=>100,'output_tokens'=>20];
    DB::$receiptDeadlocks=$case==='retry-db'?2:($case==='exhaust-db'?3:0);
    $knownAt=null;
    DB::$beforeUsage=static function() use ($cut,$snap,$ctl,$readSent,&$knownAt) {
        // The periodic sweep performs this cleanup once the reply cutoff has passed.
        BaganrikiWorker::setTestNow($cut+100000);
        BaganrikiWorker::resume(1,$cut+100000);
        $stored=DB::table('baganriki_ai_attempts')->where('role','1st')->where('attempt_no',1)->first();
        if ($stored->status===BaganrikiWorker::RECEIVED) {
            $knownAt=BaganrikiWorker::dbUs($readSent->invoke($ctl,$stored,1,$snap->race_id,'1st',1));
        }
    };
    try { $result=$ctl->sendCorrectionRequest(1,'1st',[])['code']; }
    catch (SimulatedDeadlock $e) { $result='DB_'.$e->getCode(); }
    $expected=['late'=>'DEADLINE_PASSED','exhaust-db'=>'DB_40001','provider-error'=>'CONNECTION'][$case]??'OK';
    check($result,$expected,'normal correction during concurrent cleanup '.$case);
    $fix=DB::table('baganriki_ai_attempts')->where('role','1st')->where('attempt_no',1)->first();
    if ($expected==='OK') {
        check([$fix->raw_response,$fix->complete,$fix->received_at],[$ctl->response['raw'],$case==='truncated'?0:1,BaganrikiWorker::toDb($ctl->arrivalUs)],'stored correction survives concurrent cleanup '.$case);
        check($knownAt!==null && $knownAt >= $at+1000 && $knownAt <= $cut,true,'another inspection sees the SDK send time before usage '.$case);
        $effective=BaganrikiWorker::usable(1,'1st');
        check($effective['attempt_no'],$case==='truncated'?0:1,'incomplete correction preserves initial '.$case);
    }
    $entries=DB::table('baganriki_audit_events')->where('kind','R122_USAGE')->get();
    check([count($entries),$ctl->callCount],[1,1],'exactly one call and usage record '.$case);
    $charges=DB::table('baganriki_audit_events')->where('kind','R122_BUDGET_SETTLE')->get();
    check([count($charges),$charges[0]->related_id??null],[1,'test-hold'],'one settlement for the actual call '.$case);
    $other=BaganrikiWorker::usable(1,'2nd');
    check([$other['attempt_no'],$other['raw']],[0,'{"valid":"2nd"}'],'independent other response preserved '.$case);
}
[$snap]=resetRace();
$at=micros('14:56:00'); BaganrikiWorker::setTestNow($at);
$token=BaganrikiWorker::reserve(1,'2nd',0,$at)['token'];
BaganrikiWorker::allowSend($token,$at+1);
BaganrikiWorker::receive($token,'{}',true,$at+3,$at+2);
$stored=DB::table('baganriki_ai_attempts')->where('token',$token)->first();
$events=DB::$rows['baganriki_audit_events'];
$last=array_key_last($events);
$entry=$events[$last];
$meta=json_decode($entry['diagnostics'],true);
$inspect=static function() use($ctl,$readSent,$stored,$snap) {
    try { return BaganrikiWorker::dbUs($readSent->invoke($ctl,$stored,1,$snap->race_id,'2nd',0)); }
    catch(InvalidArgumentException $e) { return $e->getMessage(); }
};
foreach (['hash','role','slot','arrival','other-snapshot','duplicate','old-format'] as $case) {
    DB::$rows['baganriki_audit_events']=$events;
    $row=&DB::$rows['baganriki_audit_events'][$last];
    if ($case==='arrival') $row['happened_at']=BaganrikiWorker::toDb($at+4);
    elseif ($case==='other-snapshot') $row['snapshot_id']=2;
    elseif ($case==='duplicate') DB::$rows['baganriki_audit_events'][]=$entry;
    else {
        $changed=$meta;
        if ($case==='hash') $changed['response_hash']=hash('sha256','other bytes');
        if ($case==='role') $changed['role']='1st';
        if ($case==='slot') $changed['attempt_no']=1;
        if ($case==='old-format') unset($changed['sent_at']);
        $row['diagnostics']=json_encode($changed);
    }
    unset($row);
    check($inspect(),in_array($case,['other-snapshot','old-format'],true)?'SEND_TIME_MISSING':'SEND_TIME_AMBIGUOUS','unverified send time from receipt '.$case);
}
DB::table('baganriki_audit_events')->insert(['snapshot_id'=>1,'race_id'=>$snap->race_id,'kind'=>'R122_USAGE','related_id'=>'2nd#0',
    'diagnostics'=>json_encode(['role'=>'2nd','attempt_no'=>0,'sent_at'=>BaganrikiTime::toJst($at+2)])]);
check($inspect(),$at+2,'legacy usage supplies send time when an old receipt has no timestamp');
// A normal token lookup can open a repeatable-read view before the live-row lock.
// Apply a genuine withdrawal in that interval and check the current state and its audit together.
$common=file_get_contents(__DIR__.'/fixtures/r24_frozen14.json');
$input=json_decode($common,true,512,JSON_THROW_ON_ERROR);
$horses=array_column($input['runners'],'horse_no');
$clock=$input['time_contract']; $post=new DateTimeImmutable($clock['anchor_at']);
[, $meeting,$venue,$day,$race]=explode('-',$input['race_id']);
$resetW2 = static function() use ($input,$common,$horses,$clock,$post,$meeting,$venue,$day,$race) {
    resetRace();
    DB::$rows['baganriki_snapshots']=[['id'=>1,'race_id'=>$input['race_id'],'release_version'=>$input['prompt_version'],
        'snapshot_hash'=>hash('sha256',$common),'common_json'=>$common,'frozen_nums'=>json_encode($horses),
        'sales_close_at'=>BaganrikiWorker::toDb(BaganrikiTime::us($clock['sales_close_at']))]];
    DB::$rows['t_horse_odds_finder_races']=[['date'=>$post->format('Y-m-d'),'kaisuu'=>(int)$meeting,
        'basho'=>$venue,'day'=>(int)$day,'race'=>(int)$race,'start_time'=>$post->format('H:i:s')]];
    DB::table('baganriki_live_states')->where('snapshot_id',1)->update(['active_count'=>count($horses)]);
};
foreach (['first','correction','authorize','peer-pending','peer-reserved','all-withdrawn','missing-audit','late'] as $scenario) {
    $resetW2();
    $cut=BaganrikiTime::us($clock['reply_deadline']);
    $at=$cut-10000000;
    BaganrikiWorker::setTestNow($at);
    $peer=BaganrikiWorker::reserve(1,'2nd',0,$at)['token'];
    if ($scenario!=='peer-reserved') BaganrikiWorker::allowSend($peer,$at+1);
    if (!in_array($scenario,['peer-pending','peer-reserved'],true)) {
        BaganrikiWorker::receive($peer,'{"peer":true}',true,$at+2);
    }
    $slot=$scenario==='first'?0:1;
    if ($slot===1) {
        $initial=BaganrikiWorker::reserve(1,'1st',0,$at)['token'];
        BaganrikiWorker::allowSend($initial,$at+1);
        BaganrikiWorker::receive($initial,'{"first":true}',true,$at+2);
    }
    $token=BaganrikiWorker::reserve(1,'1st',$slot,$at+3)['token'];
    if ($scenario!=='authorize') BaganrikiWorker::allowSend($token,$at+4);
    $before=DB::$rows['baganriki_audit_events'];
    DB::$afterTokenSnapshotRead=static function() use($before,$scenario,$horses,$cut) {
        BaganrikiWorker::setTestNow($scenario==='authorize'?$cut-1000:$cut+100);
        $withdrawal=app(AiController::class)->applyLiveChange(1,['cancellations'=>$scenario==='all-withdrawn'?$horses:[$horses[0]]]);
        check($withdrawal['code'],'APPLIED','concurrent official withdrawal committed '.$scenario);
        if ($scenario==='missing-audit') array_pop(DB::$rows['baganriki_audit_events']);
        DB::$repeatableAuditView=$before;
    };
    if ($scenario==='authorize') $result=BaganrikiWorker::allowSend($token,$at+4);
    else $result=BaganrikiWorker::receive($token,'{"reply":true}',true,$scenario==='late'?$cut+1:$cut);
    $want=['all-withdrawn'=>'ALL_CANCELLED','missing-audit'=>'LIVE_STATE_UNAVAILABLE','late'=>'DEADLINE_PASSED'][$scenario]??'OK';
    check($result['code'],$want,'locked state and concurrent withdrawal journal agree '.$scenario);
    DB::$repeatableAuditView=null;
    $recovered=BaganrikiWorker::resume(1,$cut+1000);
    $other=BaganrikiWorker::usable(1,'2nd');
    if (in_array($scenario,['peer-pending','peer-reserved'],true)) {
        $label=['2nd#0'];
        check([$recovered['unknown'],$recovered['reserved_kept'],$other['code']],
            [$scenario==='peer-pending'?$label:[],$scenario==='peer-reserved'?$label:[],'NONE'],'recovery changes only the pending peer '.$scenario);
        check(BaganrikiWorker::usable(1,'1st')['attempt_no'],$slot,'verified correction survives peer recovery '.$scenario);
    } else {
        check([$other['raw'],$other['attempt_no']],['{"peer":true}',0],'peer survives recovery after withdrawal '.$scenario);
    }
    if ($scenario==='first' || $scenario==='correction') {
        check([$recovered['unknown'],BaganrikiWorker::usable(1,'1st')['attempt_no']],[[],$slot],'accepted receipt survives recovery '.$scenario);
    }
}
// A wall-clock step during response parsing does not change when the exact SDK bytes arrived.
foreach ([-1,0,1] as $offset) {
    resetRace();
    $cut=micros('14:58:30'); $start=$cut-60000000;
    BaganrikiWorker::setTestNow($start);
    $first=BaganrikiWorker::reserve(1,'1st',0,$start)['token'];
    BaganrikiWorker::allowSend($first,$start+1);
    BaganrikiWorker::receive($first,'{}',true,$start+2);
    BaganrikiWorker::setTestNow($start+1000);
    $controller=(new ReflectionClass(TimedProviderController::class))->newInstanceWithoutConstructor();
    $controller->arrivalUs=$cut+$offset;
    $controller->afterParsingUs=$cut-500000;
    $answer=$controller->sendCorrectionRequest(1,'1st',[]);
    check($answer['code'],$offset<=0?'OK':'DEADLINE_PASSED','legacy correction against verified arrival at offset '.$offset);
    $fix=DB::table('baganriki_ai_attempts')->where('attempt_no',1)->first();
    check([$fix->received_at,$fix->raw_response],$offset<=0?
        [BaganrikiWorker::toDb($cut+$offset),$controller->response['raw']]:[null,null],'legacy bytes and immutable arrival '.$offset);
    check([count(DB::table('baganriki_audit_events')->where('kind','R122_USAGE')->get()),$controller->callCount],[1,1],'legacy usage after clock adjustment '.$offset);
}
$store=new ReflectionMethod(AiController::class,'storeReturnedCall');
$mark=new ReflectionMethod(AiController::class,'markArrived');
if (PHP_VERSION_ID<80100) { $store->setAccessible(true); $mark->setAccessible(true); }
foreach ([-1,0,1] as $offset) {
    $resetW2();
    $snap=DB::table('baganriki_snapshots')->first();
    $live=DB::table('baganriki_live_states')->first();
    $cut=BaganrikiTime::us($clock['reply_deadline'])-60000000;
    $start=$cut-20000000; BaganrikiWorker::setTestNow($start);
    $token=BaganrikiWorker::reserve(1,'2nd',0,$start)['token'];
    BaganrikiWorker::allowSend($token,$start+1);
    // A real official-clock check observed the advance; the asynchronous live overlay is still empty.
    $schedule=DB::table('t_horse_odds_finder_races')->where('race',(int)$race);
    $schedule->update(['start_time'=>$post->modify('-1 minute')->format('H:i:s')]);
    BaganrikiWorker::setTestNow($cut-200000);
    check(BaganrikiWorker::deadlines($snap,$live)['reply'],$cut,'W2 directly confirms shortened reply limit');
    $schedule->update(['start_time'=>$post->format('H:i:s')]);
    $bytes=" \n{\"horses\":[";
    $call=['ok'=>true,'code'=>'OK','complete'=>false,'raw'=>$bytes,'sent_at_us'=>$start+2,'sent_at'=>BaganrikiTime::toJst($start+2)];
    $args=[&$call,new DeadlineReply($bytes),'2nd',$cut+$offset];
    $mark->invokeArgs(null,$args);
    // The later clock adjustment moves even the prior official observation ahead of the handling clock.
    BaganrikiWorker::setTestNow($cut-2000000);
    $saved=$store->invoke($controller,1,'2nd',0,$token,$call);
    check($saved['code'],$offset<=0?'OK':'DEADLINE_PASSED','W2 uses clock known at arrival '.$offset);
    $slot=DB::table('baganriki_ai_attempts')->where('token',$token)->first();
    check([$slot->received_at,$slot->raw_response,$slot->response_hash],$offset<=0?
        [BaganrikiWorker::toDb($cut+$offset),$bytes,hash('sha256',$bytes)]:[null,null,null],'exact interrupted W2 bytes and timestamp '.$offset);
    $cleanup=BaganrikiWorker::resume(1,$cut+1000);
    check($cleanup['unknown'],$offset<=0?[]:['2nd#0'],'W2 cleanup respects the original arrival '.$offset);
    check(count(DB::table('baganriki_audit_events')->where('kind','R122_USAGE')->get()),1,'W2 records usage on both sides of the boundary '.$offset);
}
// Store both slots, restart with the audit records in either order, and recover each slot's own SDK timestamps.
foreach ([false,true] as $reverse) {
    [$snap]=resetRace(); $start=micros('14:54:00'); $raceId=$snap->race_id;
    BaganrikiWorker::setTestNow($start);
    foreach ([0,1] as $i) {
        $arrival=$start+10+10*$i; $sent=$arrival-1;
        if ($i===1) {
            check(BaganrikiWorker::reserve(1,'2nd',1,$start+9)['code'],'CLOCK_BACKWARD','correction cannot precede first receipt even if its date column is null');
        }
        $reserved=BaganrikiWorker::reserve(1,'2nd',$i,$sent-1);
        check($reserved['code'],'OK','verified initial arrival permits reservation '.$i);
        $token=$reserved['token'];
        BaganrikiWorker::allowSend($token,$sent);
        $call=['ok'=>true,'code'=>'OK','raw'=>'response '.$i,'complete'=>true,'sent_at_us'=>$sent];
        $args=[&$call,new DeadlineReply($call['raw']),'2nd',$arrival];
        $mark->invokeArgs(null,$args);
        check($store->invoke($controller,1,'2nd',$i,$token,$call)['code'],'OK','numeric SDK time only for slot '.$i);
        DB::table('baganriki_ai_attempts')->where('token',$token)->update(['received_at'=>null]);
    }
    if ($reverse) DB::$rows['baganriki_audit_events']=array_reverse(DB::$rows['baganriki_audit_events']);
    $resume=BaganrikiWorker::resume(1,micros('14:58:31'));
    check($resume['unknown'],[],'restart preserves both completed attempts with missing timestamp columns');
    foreach ($reverse?[1,0]:[0,1] as $i) {
        $row=DB::table('baganriki_ai_attempts')->where('role','2nd')->where('attempt_no',$i)->first();
        $sent=$readSent->invoke($controller,$row,1,$raceId,'2nd',$i);
        check([BaganrikiWorker::dbUs($sent),BaganrikiWorker::recordedArrival($row,$raceId)],
            [$start+9+10*$i,$start+10+10*$i],'missing dates recover from same role and slot '.$i);
        $repeat=BaganrikiWorker::receive($row->token,'response '.$i,true,micros('14:58:31'));
        check($repeat['code'],'IDEMPOTENT','same completed receipt is idempotent after restart '.$i);
    }
    $originalEvents=DB::$rows['baganriki_audit_events'];
    foreach (['hash','complete','role','slot','race','snapshot','duplicate','duplicate-key','invalid-time','conflicting-column'] as $case) {
        DB::$rows['baganriki_audit_events']=$originalEvents;
        $row=DB::table('baganriki_ai_attempts')->where('role','2nd')->where('attempt_no',1)->first();
        foreach (DB::$rows['baganriki_audit_events'] as $index=>$e) {
            if ($e['kind']!=='QUEUE_RECEIVED' || $e['related_id']!=='2nd#1') continue;
            $d=json_decode($e['diagnostics'],true);
            if ($case==='duplicate') DB::$rows['baganriki_audit_events'][]=$e;
            if ($case==='hash') $d['response_hash']=hash('sha256','response 0');
            if ($case==='complete') $d['complete']=false;
            if ($case==='role') $d['role']='1st';
            if ($case==='slot') $d['attempt_no']=0;
            if ($case==='race') $e['race_id']='another race';
            if ($case==='snapshot') $e['snapshot_id']=2;
            if ($case==='invalid-time') $e['happened_at']=null;
            if ($case==='conflicting-column') $row->received_at='invalid';
            $e['diagnostics']=json_encode($d);
            if ($case==='duplicate-key') $e['diagnostics']='{"role":"1st",'.substr($e['diagnostics'],1);
            DB::$rows['baganriki_audit_events'][$index]=$e;
            break;
        }
        check(BaganrikiWorker::recordedArrival($row,$raceId),null,'unverified receipt time stays unknown '.$case);
    }
}
echo "PASS earliest official deadline ($checks checks)\n";

// All four attempts receive identical bytes. Role, slot, completion and original time stay independent.
$before = $checks;
$scenarios = 0;
$payload = " {\n\"horses\":[]}\n";
$roles = ['1st','2nd'];
$start = micros('14:54:00');
$cut = micros('14:58:30');
foreach (range(0,3) as $completeMask) {
    [$snap] = resetRace();
    $attempts = [];
    foreach ([0,1] as $slot) {
        foreach ($roles as $roleIndex=>$role) {
            $arrival = ($slot === 0 ? $start+3 : $cut-1) + $roleIndex;
            $complete = $slot === 0 || ($completeMask & (1 << $roleIndex)) !== 0;
            BaganrikiWorker::setTestNow($arrival-3);
            $token = BaganrikiWorker::reserve(1,$role,$slot,$arrival-3)['token'];
            check(BaganrikiWorker::allowSend($token,$arrival-2)['ok'],true,"authorize $role#$slot");
            BaganrikiWorker::setTestNow($arrival);
            check(BaganrikiWorker::receive($token,$payload,$complete,$arrival,$arrival-1)['code'],'OK',"receive $role#$slot");
            $attempts[] = [$role,$slot,$token,$arrival,$complete];
        }
    }
    $stored = DB::$rows;
    foreach (range(0,15) as $missingMask) {
        foreach ([false,true] as $reverse) {
            ++$scenarios;
            $case = "complete=$completeMask missing=$missingMask reverse=".(int)$reverse;
            DB::$rows = $stored;
            foreach ($attempts as $index=>[$role,$slot,$token]) {
                if ($missingMask & (1 << $index)) DB::table('baganriki_ai_attempts')->where('token',$token)->update(['received_at'=>null]);
            }
            if ($reverse) DB::$rows['baganriki_audit_events'] = array_reverse(DB::$rows['baganriki_audit_events']);
            $beforeReplay = DB::$rows;
            foreach ($reverse ? array_reverse($attempts) : $attempts as [$role,$slot,$token,$arrival,$complete]) {
                $label = "$case $role#$slot";
                foreach ([$arrival-1,$cut+1] as $repeatAt) {
                    check(BaganrikiWorker::receive($token,$payload,$complete,$repeatAt)['code'],'IDEMPOTENT',"repeat $label");
                }
                check(BaganrikiWorker::receive($token,$payload,!$complete,$cut+2)['code'],'RESPONSE_MISMATCH',"changed completion $label");
                check(BaganrikiWorker::receive($token,$payload.'!',$complete,$cut+2)['code'],'RESPONSE_MISMATCH',"changed bytes $label");
                $row = DB::table('baganriki_ai_attempts')->where('token',$token)->first();
                check(BaganrikiWorker::recordedArrival($row,$snap->race_id),$arrival,"recovered arrival $label");
                $sent = $readSent->invoke($controller,$row,1,$snap->race_id,$role,$slot);
                check(BaganrikiWorker::dbUs($sent),$arrival-1,"recovered send $label");
            }
            check(DB::$rows,$beforeReplay,"unchanged rows after replay $case");
            check(BaganrikiWorker::resume(1,$cut+3)['unknown'],[],"restart $case");
            foreach ($roles as $index=>$role) {
                $usableSlot = ($completeMask & (1 << $index)) !== 0 ? 1 : 0;
                check(BaganrikiWorker::usable(1,$role)['attempt_no'],$usableSlot,"usable $role $case");
            }
            check(count(DB::table('baganriki_audit_events')->where('kind','QUEUE_RECEIVED')->get()),4,"four receipts $case");
            check((int)DB::table('baganriki_live_states')->first()->response_revision,8,"four reservations and four receipts $case");
        }
    }
}
echo "PASS $scenarios byte-identical receipt scenarios (".($checks-$before)." checks)\n";
}
