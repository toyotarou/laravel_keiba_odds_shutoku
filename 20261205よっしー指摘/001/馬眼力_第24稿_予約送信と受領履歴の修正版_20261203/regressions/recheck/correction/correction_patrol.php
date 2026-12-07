<?php
namespace App\Http\Controllers\Api {
    // Freeze simulated elapsed time. Only the explicitly ordered steps advance the test clock.
    function gettimeofday(bool $asFloat=false) { return ['sec'=>1700000000,'usec'=>0]; }
}
namespace {
use App\Http\Controllers\Api\{AiController,BaganrikiTime,BaganrikiWorker};
require __DIR__.'/worker_fixture.php';
class_alias(\App\Jobs\LocalRunRoleJob::class,\App\Jobs\PredictionRunRoleJob::class);

class CorrectionReply extends CaptureFreezeSend {
    public int $sends=0;
    public Closure $onReply;
    public function callPredictionAi(string $role,string $system,string $user,int $timeout,?int $snapshotId=null): array {
        ++$this->sends;
        return ($this->onReply)();
    }
}
$start=BaganrikiTime::us('2026-11-28T09:55:10+09:00');
$cut=BaganrikiTime::us('2026-11-28T09:57:30+09:00');
$sendSettings['BAGANRIKI_PREDICTION_PUBLIC']='1';
$initial=eligibilityReply($originalSecond,[1],2);
$answer=eligibilityReply($originalSecond,[1,2]);
$observed=static function () use($capture,$snap) {
    $dto=$capture->getBaganrikiPublishedPrediction(RACE);
    $live=DB::table('baganriki_live_states')->where('snapshot_id',$snap->id)->first();
    $rows=DB::table('baganriki_publications')->where('snapshot_id',$snap->id)->orderBy('id')->get();
    $past=[];
    foreach ($rows as $row) $past[$row->publication_id]=array_column(json_decode($row->candidates,true),'horse_no');
    $id=$dto['publication']['publication_id']??null;
    if ($id!==null) check([$id,$past[$id]],[$live->latest_publication_id,array_column($dto['publication']['candidates'],'horse_no')],'public API matches the head');
    return ['id'=>$id,'revision'=>(int)$live->publication_revision,'candidates'=>$past[$id]??[],'earlier'=>$past,
        'diagnostics'=>array_column($dto['diagnostics']??[],'code')];
};
$run=static function(int $t) use($capture) {
    check($t>=BaganrikiWorker::nowUs(),true,'monotonic patrol');
    BaganrikiWorker::setTestNow($t);
    return $capture->sweepPendingPredictions(['role'=>'2nd']);
};
foreach (['receipt-first','receipt-at-cutoff','patrol-at-cutoff','cleanup-first','actually-late','no-response','after-publication-cutoff'] as $case) {
    DB::$rows=unserialize($freshFrozenDb);
    BaganrikiWorker::setTestNow($start);
    $sendSettings['BAGANRIKI_PREDICTION_JOBS']='0';
    $capture->captured=[];
    $beginRoles($initial);
    $insp=$capture->inspectAiResponse($snap->id,'2nd');
    check([$insp['needs_fix'],$insp['complete']],[true,true],'correction actually needed');
    $sendSettings['BAGANRIKI_PREDICTION_JOBS']='1';
    $run($start+40_000_000);
    check([count($capture->captured),DB::table('baganriki_ai_attempts')->where('attempt_no',1)->count()],[1,0],'standby cannot send a correction');
    $sendSettings['BAGANRIKI_PREDICTION_JOBS']='0';
    BaganrikiWorker::setTestNow($start+50_000_000);
    $provider=app(CorrectionReply::class);
    $prior=null;
    $provider->onReply=static function() use($case,$cut,$answer,$run,$observed,&$prior) {
        $sent=BaganrikiWorker::nowUs();
        $arrived=$cut + match($case) {'actually-late'=>1,'receipt-at-cutoff'=>0,default=>-1};
        BaganrikiWorker::setTestNow($arrived);
        $packet=['ok'=>true,'code'=>'OK','raw'=>$answer,'complete'=>true,'sent_at_us'=>$sent,
            'sent_at'=>BaganrikiTime::toJst($sent),'arrived'=>['us'=>$arrived,'sha256'=>hash('sha256',$answer)]];
        if (in_array($case,['patrol-at-cutoff','cleanup-first','no-response','after-publication-cutoff'],true)) {
            $run($cut+($case==='cleanup-first'?1:0));
            $prior=$observed();
            if ($case==='no-response') {
                $run($cut+3_000_000);
                return ['ok'=>false,'code'=>'CONNECTION','reason'=>'transport ended without a response','sent_at_us'=>$sent];
            }
            if ($case==='after-publication-cutoff') BaganrikiWorker::setTestNow($cut+30_000_001);
        }
        return $packet;
    };
    $r=$provider->sendCorrectionRequest($snap->id,'2nd',$insp);
    $t=max(BaganrikiWorker::nowUs(),$cut+3_000_000);
    $run($t); $final=$observed();
    $run($t+1000); $repeat=$observed();
    $slot=DB::table('baganriki_ai_attempts')->where('role','2nd')->where('attempt_no',1)->first();
    $allowed=in_array($case,['receipt-first','receipt-at-cutoff','patrol-at-cutoff'],true);
    $expected=match($case){'cleanup-first'=>'TERMINAL','actually-late'=>'DEADLINE_PASSED','no-response'=>'CONNECTION',default=>'OK'};
    check($r['code'],$expected,"$case correction result");
    check($final['candidates'],$allowed?[1,2]:[1],"$case formal candidates");
    check($final['id']!==null,true,"$case formal head");
    check([$repeat['id'],$repeat['revision'],$provider->sends,count($capture->captured)],[$final['id'],$final['revision'],1,1],"$case idempotent publication and sends");
    if ($prior!==null && $prior['id']!==null) check($final['earlier'][$prior['id']],$prior['candidates'],"$case original publication");
    check($slot->status,in_array($case,['cleanup-first','actually-late','no-response'],true)?'UNKNOWN_RESULT':'RECEIVED',"$case final slot");
    echo json_encode(['case'=>$case,'receipt'=>$r['code'],'slot'=>$slot->status,'first_sends'=>1,'correction_sends'=>$provider->sends,
        'earlier'=>$prior['candidates']??[],'latest'=>$final['candidates'],'revision'=>$final['revision'],'diagnostics'=>$final['diagnostics']]),PHP_EOL;
}
echo "PASS 7 monotonic W1 correction-recovery cases through the formal API; one initial and one correction each\n";
}
