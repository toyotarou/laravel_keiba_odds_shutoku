<?php
use App\Http\Controllers\Api\{AiController,BaganrikiTime,BaganrikiWorker};
require __DIR__.'/worker_fixture.php';
class_alias(\App\Jobs\LocalRunRoleJob::class,\App\Jobs\PredictionRunRoleJob::class);

$slot = static fn(string $role, int $n) => DB::table('baganriki_ai_attempts')
    ->where('snapshot_id',$snap->id)->where('role',$role)->where('attempt_no',$n);
$path = DB::table('baganriki_audit_events')->where('snapshot_id',$snap->id)->where('kind',AiController::PATH_FIXED_AUDIT_KIND);
$baselineAt = BaganrikiTime::us('2026-11-28T09:55:10+09:00');
$pubs = DB::table('baganriki_publications')->where('snapshot_id',$snap->id);
$raw = repairableReply($originalSecond);
$report = in_array('--report',$argv,true);
$checks = 0; $failures = 0;
function testCase(string $name,$actual,$expected): void {
    global $checks,$report,$failures;
    ++$checks;
    if ($report) echo json_encode(['case'=>$name,'actual'=>$actual,'expected'=>$expected],JSON_UNESCAPED_UNICODE),PHP_EOL;
    if ($actual !== $expected) {
        ++$failures;
        if (!$report) fwrite(STDERR,$name.': '.json_encode($actual).' expected '.json_encode($expected).PHP_EOL);
    }
}
DB::$rows=unserialize($freshFrozenDb);
$missing=$capture->sendCorrectionRequest($snap->id,'2nd',[]);
testCase('no response to correct cannot claim an idle race',
    [$missing['ok'],AiController::processingPathOf($snap->id),$slot('2nd',1)->count()], [false,null,0]);
foreach (['SYNC','JOB'] as $owner) {
    DB::$rows=unserialize($freshFrozenDb);
    $sendSettings['BAGANRIKI_PREDICTION_JOBS']=$owner==='JOB'?'1':'0';
    BaganrikiWorker::setTestNow($baselineAt);
    $capture->captured=[];
    $beginRoles($raw);
    check(AiController::processingPathOf($snap->id),$owner,'the sender records the correct path');
    $insp=$capture->inspectAiResponse($snap->id,'2nd');
    check([$insp['needs_fix'],$insp['complete']], [true,true],'real receipt needs a correction');
    $receivedDb=serialize(DB::$rows);
    foreach (['own','other','invalid'] as $reader) {
        foreach (['fix','reserved-fix','callback','compat-reserve','initial'] as $entry) {
            DB::$rows=unserialize($receivedDb);
            $capture->captured=[];
            $sendSettings['BAGANRIKI_PREDICTION_JOBS']=(($reader==='other') !== ($owner==='JOB'))?'1':'0';
            if ($reader==='invalid') $path->update(['diagnostics'=>'{"path":"invalid"}']);
            if ($entry==='reserved-fix') {
                check(BaganrikiWorker::reserve($snap->id,'2nd',1,BaganrikiWorker::nowUs())['code'],'OK','existing unused correction');
            }
            if ($entry==='compat-reserve' || $entry==='initial') {
                DB::$rows['baganriki_ai_attempts']=array_values(array_filter(DB::$rows['baganriki_ai_attempts'],static fn($r)=>$r->role!=='1st'));
            }
            $actual=$slot('2nd',0)->first();
            $existing=[$actual->raw_response,$actual->response_hash,$actual->received_at];
            $r=match($entry) {
                'fix','reserved-fix' => $capture->sendCorrectionRequest($snap->id,'2nd',$insp),
                'callback' => $capture->afterAiResponseReceived('2026-11-28',5,'05',7,1,'2nd',['skip'=>false,'ok'=>true,'snapshot_id'=>$snap->id]),
                'initial' => $capture->sendInitialAiRequest($snap->id,'1st'),
                'compat-reserve' => $capture->reserveAiSlot('2026-11-28',5,'05',7,1,'1st',['snapshot_hash'=>$snap->snapshot_hash]),
            };
            $target=$entry==='compat-reserve'||$entry==='initial' ? $slot('1st',0) : $slot('2nd',1);
            $slotState=$target->first()->status??null;
            $first=$slot('2nd',0)->first();
            $allowed=$reader==='own'; $correction=$entry==='callback';
            $code=$correction ? ($r['code']??$r['fix']['code']??null) : $r['code'];
            $wantedCode=$allowed ? ($entry==='compat-reserve'?'OK':'CAPTURED') : ($reader==='invalid'?'PATH_RECORD_INVALID':'PATH_OWNED_BY_OTHER');
            testCase("$owner/$reader/$entry",[$code,count($capture->captured),$slotState,
                [$first->raw_response,$first->response_hash,$first->received_at]===$existing,$path->count(),$pubs->count()],
                [$wantedCode,$allowed&&$entry!=='compat-reserve'?1:0,
                 $allowed?'SENT':($entry==='reserved-fix'?'RESERVED':null),true,1,0]);
        }
    }
}
DB::$rows=unserialize($freshFrozenDb);
$sendSettings['BAGANRIKI_PREDICTION_JOBS']='0';
$beginRoles($whole);
$sendSettings['BAGANRIKI_PREDICTION_JOBS']='1';
$capture->captured=[];
$d=$capture->afterAiResponseReceived('2026-11-28',5,'05',7,1,'2nd',['skip'=>false,'ok'=>true,'snapshot_id'=>$snap->id]);
$s=$capture->sweepPendingPredictions(['role'=>'2nd']);
$again=$capture->sweepPendingPredictions(['role'=>'2nd']);
testCase('stored healthy receipt still publishes once on its read-only patrol',[$d['code']??null,$s['published'],$again['published'],
    array_column(json_decode($pubs->first()->candidates??'[]',true),'horse_no'),count($capture->captured)],
    ['PATH_OWNED_BY_OTHER',1,0,[1],0]);
if ($failures) { fwrite(STDERR,"$failures of $checks failed\n"); exit(1); }
echo "PASS $checks W1 dispatch, callback, reservation and recovery cases\n";
