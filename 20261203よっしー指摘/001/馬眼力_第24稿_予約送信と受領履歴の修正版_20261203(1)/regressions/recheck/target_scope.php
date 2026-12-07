<?php
// Replay the switch from one configured race to a wildcard after an input was already frozen.
use App\Http\Controllers\Api\{AiController, BaganrikiTime, BaganrikiWorker};
$kit = $argv[1];
require $kit . '/regressions/main/isolation/fixture.php';
require $kit . '/regressions/main/role_reply.php';

class VenueScopeController extends AiController
{
    public array $sent = [];
    public function callPredictionAi(string $role, string $system, string $user, int $timeout, ?int $snapshotId=null): array
    {
        $this->sent[] = $role;
        $sentAt = BaganrikiWorker::nowUs();
        $snap = DB::table('baganriki_snapshots')->where('id', $snapshotId)->first();
        $raw = proofOnlyFour($snap->{'input_json_'.$role});
        $arrival = $sentAt + 1_000_000;
        BaganrikiWorker::setTestNow($arrival);
        return ['ok'=>true, 'code'=>'OK', 'raw'=>$raw, 'complete'=>true, 'sent_at_us'=>$sentAt,
            'sent_at'=>BaganrikiTime::toJst($sentAt), 'arrived'=>['us'=>$arrival, 'sha256'=>hash('sha256',$raw)]];
    }
}

putenv('AUDIT_DAILY_BUDGET=1000');
$failed = 0;
foreach ([['01','ALL',true],['10','ALL',true],['00','ALL',false],['11','ALL',false],['88','ALL',false],
          ['89','ALL',false],['90','ALL',false],['99','ALL',false],['90','ALL,TEST',true],
          ['11','EXPLICIT',true],['11','ALL,EXPLICIT',true]] as [$venue,$setting,$allowed]) {
    $ctrl = app(VenueScopeController::class);
    $id = "20261128-5-$venue-7-1";
    putenv('AUDIT_RACES='.$id);
    prepareField();
    foreach (['t_horse_odds_finder_races','t_horse_odds_finder_horses'] as $table) {
        foreach (DB::$rows[$table] as $row) { $row->basho = $venue; }
    }
    foreach (DB::$rows['baganriki_acquisition_batches'] as $row) { $row->race_id = $id; }
    foreach (['baganriki_publications','baganriki_ai_attempts','baganriki_validation_results','baganriki_publication_intents'] as $table) {
        DB::$rows[$table] = [];
    }
    BaganrikiWorker::setTestNow(timeUs('09:56:00'));
    $freeze = $ctrl->freezePredictionInput(RACE_DATE,5,$venue,7,1);
    if (!($freeze['ok'] ?? false) || count(DB::$rows['baganriki_snapshots']) !== 1) {
        throw new RuntimeException("Failed to seed $id ".json_encode($freeze, JSON_FLAGS));
    }
    putenv('AUDIT_RACES='.str_replace('EXPLICIT',$id,$setting));
    $matched = AiController::checkPredictionTarget($id)['ok'];
    foreach (['09:56:05','09:56:40'] as $when) {
        BaganrikiWorker::setTestNow(timeUs($when));
        $sweep = $ctrl->sweepPendingPredictions();
    }
    $publications = array_map(static fn($p)=>array_column(json_decode($p->candidates,true),'horse_no'),DB::$rows['baganriki_publications']);
    $ok = $matched === $allowed && $ctrl->sent === ($allowed ? ['1st','2nd'] : [])
        && $publications === ($allowed ? [[4]] : []);
    echo json_encode(['venue'=>$venue,'setting'=>$setting,'matched'=>$matched,'sent'=>$ctrl->sent,
        'publication'=>$publications,'pass'=>$ok]),PHP_EOL;
    if (!$ok) { $failed++; }
}
if ($failed) { exit(1); }
echo "PASS 11 pre-frozen venue and configuration controls",PHP_EOL;
