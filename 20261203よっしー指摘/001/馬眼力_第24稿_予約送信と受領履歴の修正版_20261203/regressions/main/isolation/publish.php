<?php
use App\Http\Controllers\Api\{AiController, BaganrikiTime, BaganrikiWorker};
require __DIR__ . '/fixture.php';
require dirname(__DIR__) . '/role_reply.php';
const KYOTO_ID = '20261128-5-08-7-1';
$firstTry = $argv[1] ?? '09:56:05';
$secondTry = $argv[2] ?? '09:56:40';
$type = $argv[3] ?? 'control';
$order = $argv[4] ?? 'normal';
putenv('AUDIT_RACES='.($order==='normal'? RACE_ID.','.KYOTO_ID : KYOTO_ID.','.RACE_ID));
if (isset($argv[5])) {
    $group = $argv[5];
    $explicit = KYOTO_ID;
    putenv('AUDIT_RACES='.($order==='normal' ? $group.','.$explicit : $explicit.','.$group));
    if ($group === 'ALL' && $type !== 'no-budget') putenv('AUDIT_DAILY_BUDGET=1000');
    $GLOBALS['failGroup'] = $type === 'group-failure' ? $group : null;
}
prepareField();
foreach (['t_horse_odds_finder_races','t_horse_odds_finder_horses','baganriki_acquisition_batches'] as $table) {
    foreach (array_values(DB::$rows[$table]) as $row) {
        $copy=clone $row;
        if ($table==='baganriki_acquisition_batches') {
            $copy->race_id=KYOTO_ID;
            $copy->batch_id='kyoto-'.$copy->batch_id;
            foreach (['request_started_at','slot_scheduled_at','response_received_at','available_at'] as $key) {
                $copy->$key = BaganrikiWorker::toDb(BaganrikiWorker::dbUs($copy->$key)+60_000_000);
            }
        } else {
            $copy->basho = '08';
            if ($table==='t_horse_odds_finder_races') $copy->start_time='10:01:00';
        }
        DB::$rows[$table][]=$copy;
    }
}
foreach (['baganriki_publications','baganriki_ai_attempts','baganriki_validation_results','baganriki_publication_intents'] as $table) DB::$rows[$table]=[];
if ($type==='invalid-quote') {
    $b=DB::$rows['baganriki_acquisition_batches'][0];
    $quotes=json_decode($b->raw_payload,true);
    $quotes[0]['tan']='invalid';
    $b->raw_payload=json_encode($quotes,JSON_FLAGS);
    $b->payload_hash=hash('sha256',$b->raw_payload);
}
class TraceSend extends AiController {
    public array $sent=[];
    public function callPredictionAi(string $role,string $system,string $user,int $timeout,?int $snapshotId=null): array {
        $this->sent[]=[$snapshotId,$role];
        $sentAt = BaganrikiWorker::nowUs();
        $snapshot = DB::table('baganriki_snapshots')->where('id', $snapshotId)->first();
        $raw = proofOnlyFour($snapshot->{'input_json_'.$role});
        $arrival = $sentAt + 1_000_000;
        BaganrikiWorker::setTestNow($arrival);
        return ['ok'=>true,'code'=>'OK','raw'=>$raw,'complete'=>true,'sent_at_us'=>$sentAt,
            'sent_at'=>BaganrikiTime::toJst($sentAt),'arrived'=>['us'=>$arrival,'sha256'=>hash('sha256',$raw)]];
    }
}
$ctrl=app(TraceSend::class);
$GLOBALS['inject_failure'] = $type==='db-once';
foreach ([$firstTry,$secondTry,'09:59:10'] as $clock) {
    $ctrl->sent = [];
    $GLOBALS['caught']=[];
    BaganrikiWorker::setTestNow(timeUs($clock));
    $r=$ctrl->sweepPendingPredictions();
    $snapshots=array_column(DB::$rows['baganriki_snapshots'],'race_id','id');
    $sends=array_map(static fn($row)=>[$snapshots[$row[0]],$row[1]],$ctrl->sent);
    echo json_encode(['case'=>$type,'order'=>$order,'clock'=>$clock, 'freeze'=>$r['freeze']??null,'snapshots'=>array_values($snapshots),
        'sends'=>$sends, 'publications'=>array_map(static fn($row)=>[
          'race'=>$snapshots[$row->snapshot_id], 'at'=>$row->published_at,
          'horses'=>array_column(json_decode($row->candidates,true),'horse_no')],DB::$rows['baganriki_publications']),
        'publish_results'=>$r['rows'],'codes'=>$r['first_codes'],'caught'=>$GLOBALS['caught']],JSON_FLAGS),PHP_EOL;
}
