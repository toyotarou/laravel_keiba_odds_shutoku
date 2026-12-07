<?php
use App\Http\Controllers\Api\{AiController,BaganrikiWorker};
require __DIR__.'/w2_fixture.php';
class CapturedReservedSend extends AiController {
    public int $calls=0;
    public function callPredictionAi(string $role,string $system,string $user,int $timeout,?int $snapshotId=null): array {
        ++$this->calls;
        return ['ok'=>true,'code'=>'CAPTURED','skip_attempt_update'=>true];
    }
}
$provider=app(CapturedReservedSend::class);
prepareField();
BaganrikiWorker::setTestNow(timeUs('09:55:10'));
$r=$provider->freezePredictionInput(RACE_DATE,5,'05',7,1,[],'PRODUCTION',false);
if (!$r['ok']) throw new RuntimeException('W2 freeze failed: '.$r['reason']);
$snap=DB::$rows['baganriki_snapshots'][0];
foreach (['baganriki_ai_attempts','baganriki_publications','baganriki_publication_intents','baganriki_validation_results'] as $table) DB::$rows[$table]=[];
$state=serialize(DB::$rows);
$failures=0;
$prepare=new ReflectionMethod(AiController::class,'expectedPrepare');
$prepare->setAccessible(true);
foreach (['1st','2nd'] as $role) {
    $packet=$prepare->invoke(null,$snap,$role,null);
    if (!$packet['ok']) throw new RuntimeException($packet['reason']);
    foreach (['unclaimed','owner','other','invalid'] as $case) {
        DB::$rows=unserialize($state);
        if ($case!=='unclaimed') AiController::fixProcessingPath($snap->id,$case==='other'?'JOB':'SYNC');
        BaganrikiWorker::setTestNow(timeUs('09:55:10'));
        $slot=BaganrikiWorker::reserve($snap->id,$role,0,BaganrikiWorker::nowUs());
        if (!$slot['ok']) throw new RuntimeException($slot['reason']);
        if ($case==='invalid') DB::table('baganriki_audit_events')->where('kind',AiController::PATH_FIXED_AUDIT_KIND)->update(['diagnostics'=>'{"path":false}']);
        $provider->calls=0;
        $send=fn()=>$provider->sendReservedExpectedRequest($snap->id,$role,0,$slot['token'],$packet['frozen'],$packet['prepared'],30);
        $r=$send();
        $again=$send();
        $actual=DB::table('baganriki_ai_attempts')->where('token',$slot['token'])->first();
        $allowed=in_array($case,['owner','unclaimed'],true);
        $expectedCode=$allowed?'CAPTURED':($case==='other'?'PATH_OWNED_BY_OTHER':'PATH_RECORD_INVALID');
        $seen=[$r['code'],$again['code'],$provider->calls,$actual->status,isset($actual->send_proof),isset($actual->sent_request)];
        $expected=[$expectedCode,$allowed?'OUTBOUND_MISMATCH':$expectedCode,$allowed?1:0,$allowed?'SENT':'RESERVED',$allowed,$allowed];
        if ($seen!==$expected) ++$failures;
        echo json_encode(['role'=>$role,'case'=>$case,'result'=>$seen,'expected'=>$expected]),PHP_EOL;
    }
}
if ($failures) { fwrite(STDERR,"$failures W2 cases failed\n"); exit(1); }
echo "PASS both W2 roles, eight prepared-slot controls\n";
