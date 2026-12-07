<?php
use App\Http\Controllers\Api\{AiController, BaganrikiRaceState, BaganrikiTime, BaganrikiWorker};

require __DIR__.'/fixture.php';
require __DIR__.'/role_reply.php';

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
function watchBatch(bool $withdraw): array {
    $watch = clone DB::$rows['baganriki_acquisition_batches'][0];
    $quotes = json_decode($watch->raw_payload, true, 512, JSON_THROW_ON_ERROR);
    if ($withdraw) $quotes[3] = ['num'=>'4','tan'=>'取消'];
    $watch->slot = 3;
    $watch->batch_id = 'restored-three';
    $watch->validation_result = 'ADOPTED';
    $watch->slot_scheduled_at = BaganrikiWorker::toDb(timeUs('09:57:00'));
    $watch->request_started_at = BaganrikiWorker::toDb(timeUs('09:56:31'));
    $watch->response_received_at = BaganrikiWorker::toDb(timeUs('09:56:31.100000'));
    $watch->available_at = BaganrikiWorker::toDb(timeUs('09:56:31.200000'));
    $watch->raw_payload = json_encode($quotes, JSON_FLAGS);
    $watch->payload_hash = hash('sha256',$watch->raw_payload);
    DB::$rows['baganriki_acquisition_batches'][] = $watch;
    return $quotes;
}

// name, old notification, witness for intervening schedule, current confirmation, post-freeze withdrawal
$cases = [
    ['no-withdrawal', false, 'other-horse', 'quotes', 0],
    ['old-only', true, 'other-horse', 'quotes', 0],
    ['fresh-only', false, 'other-horse', 'full', 0],
    ['old-and-fresh', true, 'other-horse', 'full', 0],
    ['identical-redelivery', true, 'other-horse', 'same-bytes', 0],
    ['different-schedule-no-withdrawal', true, 'quote-only', 'quotes', 0],
    ['official-time-update-only', true, 'time-update', 'quotes', 0],
    ['adopted-watch-without-delivery', true, 'other-horse', 'watch-only', 0],
    ['old-mutable-marker', true, 'other-horse', 'old-marker', 0],
    ['old-before-input-cutoff', true, 'other-horse', 'quotes', 0],
    ['old-watch-without-notification', false, 'after-watch', 'old-marker', 0],
    ['reconfirmed-watch-without-notification', false, 'after-watch', 'watch-only', 0],
    ['duplicate-four-after-freeze', false, 'other-horse', 'quotes', 4],
    ['duplicate-eight-after-freeze', false, 'other-horse', 'quotes', 8],
];
if (($argv[1] ?? null) === '--list') { echo json_encode(array_column($cases,0),JSON_FLAGS),PHP_EOL; exit; }
foreach ($cases as [$case, $old, $middle, $current, $postNo]) {
    if (isset($argv[1]) && $argv[1] !== $case) continue;
    $race = prepareField();
    foreach (['baganriki_ai_attempts','baganriki_publications','baganriki_publication_intents','baganriki_validation_results'] as $table) {
        DB::$rows[$table] = [];
    }
    $four = [['num'=>'4','tan'=>'取消']];
    tick($case === 'old-before-input-cutoff' ? '09:54:10' : '09:55:05');
    if ($old) notice($race,$four);
    if ($middle === 'after-watch') {
        notice($race,[['num'=>'7','tan'=>'3.1']]);
        watchBatch(true); // Committed under the first 10:00 reservation; the live import callback was lost.
        tick('09:56:32');
    } else tick('09:55:15');
    $race->start_time = '09:59:00';
    if ($middle === 'time-update') AiController::syncLiveStartTimeForRace(RACE_DATE,'05',1);
    else notice($race,$middle === 'quote-only' ? [['num'=>'8','tan'=>'3.5']] : [['num'=>'8','tan'=>'取消']]);
    tick($middle === 'after-watch' ? '09:56:33' : '09:55:25');
    $race->start_time = '10:00:00';
    if ($current === 'same-bytes') {
        notice($race,$four);
        tick('09:55:26');
        notice($race,$four);
        $matching = array_filter(BaganrikiRaceState::pendingWithdrawalEvents(RACE_ID),
            static fn(array $e): bool => $e['source_id'] === hash('sha256',json_encode($four,JSON_FLAGS)));
        checkWithdrawal(count($matching),2,$case);
    }
    if ($current === 'old-marker') {
        DB::$rows['t_horse_odds_finder_odds'][] = (object)((array)$race +
            ['num'=>4,'minutes_before_start'=>3,'odds'=>'取消','fuku_min'=>null,'fuku_max'=>null]);
    }
    tick($middle === 'after-watch' ? '09:56:35' : '09:56:32');
    $quotes = watchBatch(in_array($current,['full','watch-only'],true));
    if ($middle === 'after-watch') {
        $batch = DB::$rows['baganriki_acquisition_batches'][array_key_last(DB::$rows['baganriki_acquisition_batches'])];
        $batch->batch_id = 'current-three';
        $batch->request_started_at = BaganrikiWorker::toDb(timeUs('09:56:34'));
        $batch->response_received_at = BaganrikiWorker::toDb(timeUs('09:56:34.100000'));
        $batch->available_at = BaganrikiWorker::toDb(timeUs('09:56:34.200000'));
    }
    if ($current !== 'watch-only') notice($race,$quotes);
    tick($middle === 'after-watch' ? '09:56:35' : '09:56:33');
    $ctrl = app(WithdrawalTestController::class);
    $freeze = $ctrl->freezePredictionInput(RACE_DATE,5,'05',7,1,[],'PRODUCTION',false);
    checkWithdrawal($freeze['ok'],true,$case.' freeze '.json_encode($freeze));
    $snap = DB::$rows['baganriki_snapshots'][0];
    checkWithdrawal(json_decode($snap->frozen_nums,true),range(1,14),$case.' frozen field');
    $duplicateCodes = [];
    if ($postNo) {
        $row = [['num'=>(string)$postNo,'tan'=>'取消']];
        tick('09:56:34');
        $duplicateCodes[] = notice($race,$row)['code'];
        tick('09:56:35');
        $duplicateCodes[] = notice($race,$row)['code'];
        checkWithdrawal($duplicateCodes,['APPLIED','NO_CHANGE'],$case);
    }
    tick('09:56:36');
    $sweep = $ctrl->sweepPendingPredictions();
    $expectedGone = $postNo ? [$postNo] : (in_array($current,['full','watch-only','same-bytes'],true) ? [4] : []);
    $expectedPublished = in_array(4,$expectedGone,true) ? [] : [4];
    $live = DB::$rows['baganriki_live_states'][0];
    $pubs = DB::$rows['baganriki_publications'];
    $official = array_map(static fn($p) => array_column(json_decode($p->candidates,true),'horse_no'),$pubs);
    $liveCancel = json_decode($live->cancellations,true);
    $outcomes = [$sweep['first_codes'],$liveCancel,$live->active_count,$live->live_target_count,$official];
    checkWithdrawal($outcomes,[['1st:OK','2nd:OK'],$expectedGone,14-count($expectedGone),$expectedGone ? 5 : 6,[$expectedPublished]],$case);
    echo json_encode(['case'=>$case,'frozen'=>count(json_decode($snap->frozen_nums,true)), 'roles'=>$sweep['first_codes'],
        'withdrawn'=>$liveCancel, 'active'=>$live->active_count, 'target'=>$live->live_target_count,
        'quota'=>json_decode($live->live_quota,true), 'official'=>$official, 'redelivery'=>$duplicateCodes],JSON_FLAGS),PHP_EOL;
}
