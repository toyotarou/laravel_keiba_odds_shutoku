<?php
namespace Illuminate\Support\Facades {
// An in-process HTTP stand-in, invoked only by the unmodified prediction transport.
class Http {
    public static int $posts=0;
    public static function timeout($sec) { return new self; }
    public function withHeaders(array $headers) { return $this; }
    public function post($url,array $body) { ++self::$posts; return $this; }
    public function failed() { return true; }
    public function json($key=null) { return $key===null?[]:null; }
    public function status() { return 503; }
    public function body() { return 'offline provider'; }
}
}
namespace {
use App\Http\Controllers\Api\{AiController, BaganrikiFrozenInput, BaganrikiWorker, BaganrikiTime, BaganrikiResponse};
$kit=realpath($argv[1] ?? '');
if (!$kit || !is_file($kit.'/test_reference/ExpectedScoreService.php')) {
    throw new RuntimeException('Pass the distributed kit directory, then optionally the project directory.');
}
$project=$argv[2] ?? (getenv('PREMIUM_AUDIT_BASE') ?: $kit.'/project');
putenv('PREMIUM_AUDIT_BASE='.$project);
if (!getenv('PREMIUM_AUDIT_SCORE')) putenv('PREMIUM_AUDIT_SCORE='.$kit.'/test_reference/ExpectedScoreService.php');
require $kit.'/regressions/main/isolation/fixture.php';
require $kit.'/regressions/main/role_reply.php';

class InterruptedSend extends AiController {
    public bool $pause=true;
    public bool $repair=false;
    public string $afterSend='';
    public ?array $packet=null;
    public int $calls=0;
    public function sendReservedExpectedRequest(int $id,string $role,int $attemptNo,string $token,BaganrikiFrozenInput $frozen,array $prepared,int $timeout): array {
        if ($this->pause) {
            $this->packet=[$id,$role,$attemptNo,$token,$frozen,$prepared,$timeout];
            return ['ok'=>false,'code'=>'PAUSED','reason'=>'offline pause after reserve','skip_attempt_update'=>true];
        }
        return parent::sendReservedExpectedRequest($id,$role,$attemptNo,$token,$frozen,$prepared,$timeout);
    }
    public function callPredictionAi(string $role,string $system,string $user,int $timeout,?int $snapshotId=null): array {
        ++$this->calls;
        $snap=DB::table('baganriki_snapshots')->where('id',$snapshotId)->first();
        $raw=proofOnlyFour($snap->{'input_json_'.$role});
        if ($this->repair) {
            $tree=BaganrikiResponse::extract($raw)['json'];
            array_pop($tree['horses']);
            $raw=BaganrikiResponse::BEGIN."\n".json_encode($tree,JSON_UNESCAPED_UNICODE)."\n".BaganrikiResponse::END;
        }
        if ($this->afterSend!=='') putenv('AUDIT_RACES='.$this->afterSend);
        $at=BaganrikiWorker::nowUs();
        return ['ok'=>true,'code'=>'OK','raw'=>$raw,'complete'=>true,'sent_at_us'=>$at,
            'sent_at'=>BaganrikiTime::toJst($at),'arrived'=>['us'=>$at,'sha256'=>hash('sha256',$raw)]];
    }
}
function startRace(string $venue): array {
    $id="20261128-5-$venue-7-1";
    putenv('AUDIT_RACES='.$id);
    putenv('AUDIT_DAILY_BUDGET=1000');
    prepareField();
    foreach (['t_horse_odds_finder_races','t_horse_odds_finder_horses'] as $table) {
        foreach (DB::$rows[$table] as $row) $row->basho=$venue;
    }
    foreach (DB::$rows['baganriki_acquisition_batches'] as $row) $row->race_id=$id;
    foreach (['baganriki_publications','baganriki_ai_attempts','baganriki_validation_results','baganriki_publication_intents'] as $t) DB::$rows[$t]=[];
    BaganrikiWorker::setTestNow(timeUs('09:55:10'));
    $ctrl=app(InterruptedSend::class);
    $f=$ctrl->freezePredictionInput(RACE_DATE,5,$venue,7,1);
    if (!$f['ok']) throw new RuntimeException($f['reason']);
    return [$id,$ctrl,DB::$rows['baganriki_snapshots'][0]];
}
function prepareSlot(string $venue,string $role,int $attempt): array {
    [$id,$c,$snap]=startRace($venue);
    $c->repair=$attempt===1;
    $first=$c->sendInitialAiRequest($snap->id,$role);
    if ($first['code']!=='PAUSED') throw new RuntimeException('initial: '.$first['code']);
    $insp=null;
    if ($attempt===1) {
        $c->pause=false;
        $sent=$c->sendReservedExpectedRequest(...$c->packet);
        $rc=BaganrikiWorker::receive($c->packet[3],$sent['raw'],$sent['complete'],$sent['arrived']['us'],$sent['sent_at_us']);
        $insp=$c->inspectAiResponse($snap->id,$role);
        if ($rc['code']!=='OK' || !$insp['needs_fix']) throw new RuntimeException('repairable receipt needed');
        $c->repair=false; $c->pause=true;
        $fix=$c->sendCorrectionRequest($snap->id,$role,$insp);
        if ($fix['code']!=='PAUSED') throw new RuntimeException('correction: '.$fix['code']);
    }
    $c->repair=false; $c->pause=false;
    return [$id,$c,$snap,$insp];
}
$checks=0;$failed=0;
function testRow($name,$actual,$expected): void {
    global $checks,$failed;
    ++$checks;
    if ($actual!==$expected) ++$failed;
    echo json_encode(['case'=>$name,'actual'=>$actual,'expected'=>$expected,'pass'=>$actual===$expected],JSON_UNESCAPED_UNICODE),PHP_EOL;
}
foreach ([['11','2nd',0,'ALL',false],['11','1st',0,'ALL',true],['88','2nd',1,'ALL',false],
          ['88','1st',1,'ALL',true],['05','2nd',0,'ALL_NO_BUDGET',false],['05','2nd',1,'ANOTHER_RACE',false]] as [$venue,$role,$attempt,$setting,$staged]) {
    [$id,$c,$snap,$insp]=prepareSlot($venue,$role,$attempt);
    $token=$c->packet[3];
    $rows=DB::table('baganriki_ai_attempts')->where('snapshot_id',$snap->id)->where('role',$role)->where('attempt_no',$attempt);
    $sentRows=DB::table('baganriki_audit_events')->where('kind','QUEUE_SENT')->where('snapshot_id',$snap->id)->where('related_id',"$role#$attempt");
    if ($staged) {
        $stage=AiController::stagePreparedExpectedRequest(...array_slice($c->packet,0,6));
        if (!$stage['ok']) throw new RuntimeException('stage: '.$stage['code']);
    }
    $prior=$rows->first();
    $originalCalls=$c->calls;
    putenv('AUDIT_RACES='.($setting==='ANOTHER_RACE'?'20261128-5-10-7-2':'ALL'));
    if ($setting==='ALL_NO_BUDGET') putenv('AUDIT_DAILY_BUDGET');
    $outer=$attempt===0?$c->sendInitialAiRequest($snap->id,$role):$c->sendCorrectionRequest($snap->id,$role,$insp);
    $denied=$c->sendReservedExpectedRequest(...$c->packet);
    $after=$rows->first();
    $why=$setting==='ALL_NO_BUDGET'?'ALL_NEEDS_BUDGET':'NOT_TARGET';
    $name="$venue:$role#$attempt:$setting:".($staged?'staged':'reserved');
    testRow($name.':deny',[$outer['code'],$denied['code'],$c->calls-$originalCalls,$after->status,$after->token===$token,
        ($after->send_proof??null)===($prior->send_proof??null),($after->sent_request??null)===($prior->sent_request??null),$sentRows->count()],
        [$why,$why,0,'RESERVED',true,true,true,0]);
    putenv('AUDIT_RACES='.$id);
    $c->afterSend='20261128-5-10-7-2';
    $r=$attempt===0?$c->sendInitialAiRequest($snap->id,$role):$c->sendCorrectionRequest($snap->id,$role,$insp);
    $final=$rows->first();
    $receivedEvents=DB::table('baganriki_audit_events')->where('snapshot_id',$snap->id)->where('kind','QUEUE_RECEIVED')->where('related_id',"$role#$attempt");
    $again=$c->sendReservedExpectedRequest(...$c->packet);
    $expectedRaw=proofOnlyFour($snap->{'input_json_'.$role});
    testRow($name.':restore-and-receive',[$r['code'],$c->calls-$originalCalls,$final->status,$final->token===$token,
        $rows->count(),$sentRows->count(),$receivedEvents->count(),($final->raw_response??null)===$expectedRaw,
        ($final->response_hash??null)===hash('sha256',$expectedRaw),$again['code']],
        ['OK',1,'RECEIVED',true,1,1,1,true,true,'OUTBOUND_MISMATCH']);
}
foreach ([['01','ALL'],['10','ALL'],['90','ALL,TEST'],['11','ALL,EXPLICIT']] as [$venue,$setting]) {
    [$id,$c,$snap]=prepareSlot($venue,'2nd',0);
    putenv('AUDIT_RACES='.str_replace('EXPLICIT',$id,$setting));
    $s=$c->sendReservedExpectedRequest(...$c->packet);
    $again=$c->sendReservedExpectedRequest(...$c->packet);
    testRow("$venue:$setting:allowed",[$s['code'],$again['code'],$c->calls],['OK','OUTBOUND_MISMATCH',1]);
}
// Exercise the shared, two-argument send authorization with an already held token.
foreach (['w1','w2'] as $version) {
    putenv('RECHECK_FORCE_VERSION='.$version);
    foreach ([0,1] as $attempt) {
        [$id,$c,$snap]=startRace('11');
        $role='2nd';
        if ($attempt===1) {
            $first=BaganrikiWorker::reserve($snap->id,$role,0,BaganrikiWorker::nowUs());
            $a=BaganrikiWorker::allowSend($first['token'],BaganrikiWorker::nowUs());
            $r=BaganrikiWorker::receive($first['token'],'{}',true,BaganrikiWorker::nowUs());
            if ($a['code']!=='OK'||$r['code']!=='OK') throw new RuntimeException('initialize the received first attempt');
        }
        $slot=BaganrikiWorker::reserve($snap->id,$role,$attempt,BaganrikiWorker::nowUs());
        if (!$slot['ok']) throw new RuntimeException($slot['reason']);
        $event=DB::table('baganriki_audit_events')->where('kind','QUEUE_SENT')->where('snapshot_id',$snap->id)->where('related_id',"$role#$attempt");
        putenv('AUDIT_RACES=ALL');
        $deny=BaganrikiWorker::allowSend($slot['token'],BaganrikiWorker::nowUs());
        $query=DB::table('baganriki_ai_attempts')->where('token',$slot['token']);
        testRow("$version:$attempt:shared-deny",[$deny['code'],$query->first()->status,$event->count()],['NOT_TARGET','RESERVED',0]);
        putenv('AUDIT_RACES='.$id);
        $allow=BaganrikiWorker::allowSend($slot['token'],BaganrikiWorker::nowUs());
        putenv('AUDIT_RACES=ALL');
        $second=BaganrikiWorker::allowSend($slot['token'],BaganrikiWorker::nowUs());
        $raw='{"from_existing_dispatch":true}';
        $receipt=BaganrikiWorker::receive($slot['token'],$raw,true,BaganrikiWorker::nowUs());
        $same=BaganrikiWorker::receive($slot['token'],$raw,true,BaganrikiWorker::nowUs());
        testRow("$version:$attempt:shared-receipt",[$allow['code'],$second['code'],$receipt['code'],$same['code'],$query->first()->raw_response===$raw,$event->count()],
            ['OK','ALREADY_SENT','OK','IDEMPOTENT',true,1]);
    }
}
putenv('RECHECK_FORCE_VERSION');
// A received but incomplete answer remains usable when its follow-up is temporarily outside the targets.
foreach (['resume-in-time','reply-deadline-passed','publication-deadline-passed','remain-excluded'] as $case) {
    [$id,$c,$snap]=startRace('11');
    $c->repair=true; $c->pause=false; $c->afterSend='ALL';
    $initial=$c->sendInitialAiRequest($snap->id,'2nd');
    $first=DB::table('baganriki_ai_attempts')->where('snapshot_id',$snap->id)->where('role','2nd')->where('attempt_no',0);
    $fix=DB::table('baganriki_ai_attempts')->where('snapshot_id',$snap->id)->where('role','2nd')->where('attempt_no',1);
    $row=$first->first();
    $original=$row->raw_response;
    $again=$c->sendInitialAiRequest($snap->id,'2nd');
    testRow("partial:$case:defer",[$initial['code'],$row->status,hash('sha256',$original)===$row->response_hash,$again['code'],
        AiController::roleSettled($snap->id,'2nd')['settled'],$fix->count(),$c->calls],
        ['OK','RECEIVED',true,'NOT_TARGET',false,0,1]);
    $c->afterSend=''; $c->repair=false;
    if ($case!=='remain-excluded') putenv('AUDIT_RACES='.$id);
    BaganrikiWorker::setTestNow(timeUs(match($case){
        'resume-in-time'=>'09:55:55','publication-deadline-passed'=>'09:58:01',default=>'09:57:31',
    }));
    $r=$c->sendInitialAiRequest($snap->id,'2nd');
    $twice=$c->sendInitialAiRequest($snap->id,'2nd');
    $sent=DB::table('baganriki_audit_events')->where('snapshot_id',$snap->id)->where('kind','QUEUE_SENT')->where('related_id','2nd#1')->count();
    $expected=match($case) {
        'resume-in-time'=>['RESUMED_RECEIVED','ALREADY',1,1,2,'RECEIVED',true],
        'reply-deadline-passed'=>['RESUMED_RECEIVED','ALREADY',0,0,1,null,true],
        'publication-deadline-passed'=>['DEADLINE_PASSED','DEADLINE_PASSED',0,0,1,null,true],
        'remain-excluded'=>['NOT_TARGET','NOT_TARGET',0,0,1,null,true],
    };
    testRow("partial:$case:retry",[$r['code'],$twice['code'],$fix->count(),$sent,$c->calls,$fix->first()->status??null,$first->first()->raw_response===$original],$expected);
}
// Exercise the production budget, final body binding and HTTP adapter as well.
// ALL without a budget must block. A named race works without a daily budget.
[$id,$c,$snap]=prepareSlot('11','2nd',0);
putenv('AUDIT_DAILY_BUDGET');
putenv('AUDIT_RACES=ALL');
$real=app(AiController::class);
$deny=$real->sendReservedExpectedRequest(...$c->packet);
testRow('production transport: ALL without required budget',[$deny['code'],\Illuminate\Support\Facades\Http::$posts],
    ['ALL_NEEDS_BUDGET',0]);
putenv('AUDIT_RACES='.$id);
$allow=$real->sendReservedExpectedRequest(...$c->packet);
$again=$real->sendReservedExpectedRequest(...$c->packet);
testRow('production transport: one HTTP post after reenabling',[$allow['code'],$again['code'],\Illuminate\Support\Facades\Http::$posts],
    ['API_ERROR','OUTBOUND_MISMATCH',1]);
if ($failed) { fwrite(STDERR,"$failed of $checks reserved target checks failed\n");exit(1); }
echo "PASS $checks reserved W1/W2 target checks, both slots, retries, receipts and offline HTTP\n";
}
