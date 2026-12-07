<?php
use App\Http\Controllers\Api\{AiController,BaganrikiTime,BaganrikiWorker};
require __DIR__.'/worker_fixture.php';
class_alias(\App\Jobs\LocalRunRoleJob::class,\App\Jobs\PredictionRunRoleJob::class);
$capture->afterResolution=null;
$baseline=serialize(DB::$rows);
$racePath=DB::table('baganriki_audit_events')->where('snapshot_id',$snap->id)->where('kind',AiController::PATH_FIXED_AUDIT_KIND);
$events=static fn()=>DB::table('baganriki_audit_events')->where('snapshot_id',$snap->id)->where('kind','R122_ROLE_SETTLED')->count();
$published=DB::table('baganriki_publications')->where('snapshot_id',$snap->id);
foreach ([
    'invalid value'=>['{"path":"UNKNOWN"}','SYNC'],
    'columns disagree'=>['{"path":"JOB"}','SYNC'],
    'duplicate diagnostic keys'=>['{"path":"JOB","path":"SYNC"}','SYNC'],
    'malformed JSON'=>['{"path":','SYNC'],
    'unreadable'=>[null,null],
    'two owners'=>['{"path":"SYNC"}','SYNC'],
] as $test=>[$diagnostics,$related]) {
    DB::$rows=unserialize($baseline);
    $racePath->update(['diagnostics'=>$diagnostics,'related_id'=>$related]);
    if ($test==='two owners') {
        $other=(array)$racePath->first(); unset($other['id']);
        $other['diagnostics']='{"path":"JOB"}'; $other['related_id']='JOB'; $racePath->insert($other);
    }
    $before=$racePath->count();
    foreach (['JOB','SYNC','JOB'] as $owner) {
        $r=AiController::fixProcessingPath($snap->id,$owner);
        check([$r['code'],$r['path'],$r['fixed'],$r['already']],['PATH_RECORD_INVALID',null,false,false],$test);
    }
    $sw=$capture->sweepPendingPredictions(['role'=>'2nd']);
    check([$racePath->count(),$events(),$published->count(),$sw['rows'],$sw['dispatched'],
        $capture->resumeReceivedRole($snap->id,'2nd')['code'],$dispatch()['code']],
        [$before,0,0,[RACE.':PATH_RECORD_INVALID'],0,'PATH_RECORD_INVALID','PATH_RECORD_INVALID'],$test.' patrol');
}
foreach ([
    [null,'SYNC'],['{}','SYNC'],['{"path":"SYNC"}',null],['{"path":"SYNC"}','SYNC']
] as [$diagnostics,$related]) {
    DB::$rows=unserialize($baseline);
    $racePath->update(['diagnostics'=>$diagnostics,'related_id'=>$related]);
    check(AiController::fixProcessingPath($snap->id,'JOB'),['path'=>'SYNC','fixed'=>false,'already'=>true],'legacy valid owner');
}
DB::$rows=unserialize($baseline);
$copy=(array)$racePath->first(); unset($copy['id']); $racePath->insert($copy);
check(AiController::fixProcessingPath($snap->id,'JOB')['path'],'SYNC','agreeing rows');
check($racePath->count(),2,'no new record for observations agreeing on owner');
DB::$rows=unserialize($baseline);
$r=$capture->sweepPendingPredictions(['role'=>'2nd']);
$pub=$published->first();
check([$r['published'],$events(),$racePath->count(),array_column(json_decode($pub->candidates,true),'horse_no'),$r['dispatched']],
    [1,1,1,[1],0],'fresh complete response reviewed without waiting for a sender');
check($capture->sweepPendingPredictions(['role'=>'2nd'])['published'],0,'no duplicate publication');
// A correction requested by policy belongs to the original sender. The patrol cannot mark it
// settled while it can still be sent or is already in flight.
foreach (['absent','reserved','sent','received'] as $state) {
    DB::$rows=unserialize($baseline);
    $first=DB::table('baganriki_ai_attempts')->where('snapshot_id',$snap->id)->where('role','2nd')->where('attempt_no',0);
    $raw=repairableReply($originalSecond); $first->update(['raw_response'=>$raw,'response_hash'=>hash('sha256',$raw)]);
    $slots=DB::table('baganriki_ai_attempts')->where('snapshot_id',$snap->id)->where('role','2nd')->where('attempt_no',1);
    if ($state!=='absent') {
        $new=BaganrikiWorker::reserve($snap->id,'2nd',1,BaganrikiWorker::nowUs());
        check($new['code'],'OK','prepare stored correction');
        if ($state!=='reserved') {
            check(BaganrikiWorker::allowSend($new['token'],BaganrikiWorker::nowUs())['code'],'OK','existing authorized correction');
            if ($state==='received') check(BaganrikiWorker::receive($new['token'],$whole,true,BaganrikiWorker::nowUs())['code'],'OK','store correction bytes');
        }
    }
    $before=$slots->count(); $s=$capture->sweepPendingPredictions(['role'=>'2nd']);
    check([$slots->count(),$s['first_sent'],$s['dispatched'],count($capture->captured)],[$before,0,0,1],$state.' no new send');
    if ($state==='received') {
        check([$events(),$published->count()],[1,1],$state.' review existing correction');
    } else {
        check([$events(),$published->count()],[0,0],$state.' defer pending fix');
    }
}
echo "PASS owner records, both patrols, fresh receipt, pending and stored corrections\n";
