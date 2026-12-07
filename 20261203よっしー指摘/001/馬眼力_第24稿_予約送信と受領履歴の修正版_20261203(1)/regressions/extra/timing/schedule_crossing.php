<?php
use App\Http\Controllers\Api\{AiController, BaganrikiRaceState, BaganrikiTime, BaganrikiWorker};

require getenv('PREMIUM_AUDIT_FIXTURES').'/fixture.php';
require getenv('PREMIUM_AUDIT_FIXTURES').'/role_reply.php';

// The application still reserves both roles, validates the original replies and commits the publication.
class WithdrawalTestController extends AiController {
    public function callPredictionAi(string $role, string $system, string $user, int $timeout, ?int $snapshotId = null): array {
        $sent = BaganrikiWorker::nowUs();
        $snapshot = DB::table('baganriki_snapshots')->where('id',$snapshotId)->first();
        $raw = proofOnlyFour($snapshot->{'input_json_'.$role});
        $arrival = $sent + 100000;
        BaganrikiWorker::setTestNow($arrival);
        return ['ok'=>true, 'code'=>'OK', 'raw'=>$raw, 'complete'=>true,
            'sent_at_us'=>$sent, 'sent_at'=>BaganrikiTime::toJst($sent),
            'arrived'=>['us'=>$arrival, 'sha256'=>hash('sha256',$raw)]];
    }
}
function checkWithdrawal(mixed $actual, mixed $expected, string $case): void {
    if ($actual !== $expected) throw new RuntimeException($case.' actual='.json_encode($actual).' expected='.json_encode($expected));
}
function tick(string $at): void {
    BaganrikiWorker::setTestNow(timeUs($at));
}
function notice(object $race, array $rows): array {
    return AiController::syncLiveFromAcquisition($race, json_encode($rows, JSON_FLAGS));
}
function recordWatch(string $requestTime, string $replyTime, string $readyTime, string $batchId): string {
    $watch = clone DB::$rows['baganriki_acquisition_batches'][0];
    $quotes = json_decode($watch->raw_payload, true, 512, JSON_THROW_ON_ERROR);
    $quotes[3] = ['num'=>'4','tan'=>'取消'];
    $watch->slot = 3;
    $watch->validation_result = 'ADOPTED';
    $watch->batch_id = $batchId;
    $watch->slot_scheduled_at = BaganrikiWorker::toDb(timeUs('09:57:00'));
    $watch->request_started_at = BaganrikiWorker::toDb(timeUs($requestTime));
    $watch->response_received_at = BaganrikiWorker::toDb(timeUs($replyTime));
    $watch->available_at = BaganrikiWorker::toDb(timeUs($readyTime));
    $watch->raw_payload = json_encode($quotes, JSON_FLAGS);
    $watch->payload_hash = hash('sha256', $watch->raw_payload);
    DB::$rows['baganriki_acquisition_batches'][] = $watch;
    return $watch->raw_payload;
}
function freezeAt(WithdrawalTestController $ctrl, string $clock): void {
    tick($clock);
    $result = $ctrl->freezePredictionInput(RACE_DATE,5,'05',7,1,[],'PRODUCTION',false);
    checkWithdrawal($result['ok'],true,'freeze '.$clock.' '.json_encode($result));
}
function markSchedule(object $race, string $postTime, string $at): void {
    tick($at);
    $race->start_time = $postTime;
    $source = $GLOBALS['scheduleSource'];
    if ($source === 'patrol' && DB::$rows['baganriki_snapshots']) {
        $snap = DB::$rows['baganriki_snapshots'][0];
        AiController::syncLiveStartTime($snap->id,'sweep');
    } elseif ($source === 'import') {
        notice($race,[['num'=>'7','tan'=>'3.1']]);
    } else {
        AiController::syncLiveStartTimeForRace(RACE_DATE,'05',1);
    }
}

[$script,$freezeAt,$requestAt,$changes,$scheduleSource] = $argv;
$race = prepareField();
foreach (['baganriki_ai_attempts','baganriki_publications','baganriki_publication_intents','baganriki_validation_results'] as $table) {
    DB::$rows[$table] = [];
}
$ctrl = app(WithdrawalTestController::class);
markSchedule($race,'10:00:00','09:56:30.000000');
$requestedUnder = clone $race;
if ($freezeAt === 'before-changes') freezeAt($ctrl,'09:56:30.500000');
if ($changes >= 1) {
    markSchedule($race,'10:01:00','09:56:32.000000');
    markSchedule($race,'10:00:00','09:56:33.000000');
}
if ($changes >= 2) {
    markSchedule($race,'10:02:00','09:56:34.000000');
    markSchedule($race,'10:00:00','09:56:35.000000');
}
if ($freezeAt === 'before-callback') freezeAt($ctrl,'09:56:35.750000');
tick('09:56:36.100000');
$raw = recordWatch($requestAt,'09:56:36.000000','09:56:36.100000','real-three');
if ($freezeAt === 'between-commit-and-callback') freezeAt($ctrl,'09:56:36.150000');
tick('09:56:36.200000');
if ($freezeAt === 'legacy-receipt') {
    $anchor = BaganrikiRaceState::withdrawalAnchor($requestedUnder);
    BaganrikiWorker::event(RACE_ID,null,'R122_PRE_FREEZE_WITHDRAWAL',null,null,
        ['race_id'=>RACE_ID,'anchor_us'=>$anchor,'raw_payload'=>$raw],hash('sha256',$raw),BaganrikiWorker::nowUs());
    $notice = ['code'=>'STORED_WITH_PREVIOUS_VERSION'];
} else $notice = AiController::syncLiveFromAcquisition($requestedUnder,$raw);
if (in_array($freezeAt,['after-callback','legacy-receipt'],true)) freezeAt($ctrl,'09:56:36.500000');
tick('09:56:38.000000');
$patrol = $ctrl->sweepPendingPredictions();
$live = DB::$rows['baganriki_live_states'][0];
$snap = DB::$rows['baganriki_snapshots'][0];
$official = array_map(static fn($p)=>array_column(json_decode($p->candidates,true),'horse_no'),DB::$rows['baganriki_publications']);
echo json_encode(['freeze'=>$freezeAt,'request'=>$requestAt,'roundtrips'=>(int)$changes,'schedule_source'=>$scheduleSource,'notice'=>$notice['code'],
    'saved'=>$notice['withdrawal_saved']??null, 'frozen'=>count(json_decode($snap->frozen_nums,true)),
    'roles'=>$patrol['first_codes'], 'withdrawn'=>json_decode($live->cancellations,true),
    'active'=>$live->active_count,'target'=>$live->live_target_count,'publications'=>$official], JSON_FLAGS),PHP_EOL;
