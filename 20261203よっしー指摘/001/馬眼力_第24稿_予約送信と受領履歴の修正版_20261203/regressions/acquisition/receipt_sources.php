<?php
// W2 Kyoto 2R, 2026-11-08. Exercise the public/history read after race authorization,
// including the original frozen inputs, stored receipts, response validation and committed intent.
$package = $argv[1] ?? dirname(__DIR__);
require $package . '/tests/fixtures/publisher_harness.php';
function storage_path(string $path): string { global $package; return $package.'/work/'.basename($path); }

use App\Http\Controllers\Api\{AiController, BaganrikiJson, BaganrikiPrompt, BaganrikiWorker};

class Cache {
    public static bool $enabled = false;
    public static array $values = [];
    public static function get($key) { return self::$values[$key] ?? null; }
    public static function put($key, $value, $ttl) { if (self::$enabled) self::$values[$key] = $value; }
}

$fixture = $package . '/tests/fixtures/';
$record = json_decode(file_get_contents($fixture.'metrics_1068_publication.json'), true, 512, JSON_THROW_ON_ERROR);
$receipts = json_decode(file_get_contents($fixture.'history_1068_receipts.json'), true, 512, JSON_THROW_ON_ERROR);
$first = file_get_contents($fixture.'metrics_1068_1st.json');
$snapshot = (object)$receipts['snapshot'];
$snapshot->id = $record['snapshot_id'];
$snapshot->generation = 900;
$snapshot->input_invalid_code = null;
$common = BaganrikiJson::decode($first);
foreach (BaganrikiPrompt::HASH_EXCLUDE as $field) unset($common['value'][$field]);
$snapshot->common_json = BaganrikiJson::encode($common['value'], $common['map']);
expect(hash('sha256', $snapshot->common_json), $snapshot->snapshot_hash, 'common archive bytes');
$snapshot->frozen_nums = json_encode(array_column($common['value']['runners'], 'horse_no'));
$attempts = [];
$events = [];
foreach ($receipts['roles'] as $role=>$receipt) {
    // Both roles in this race have the same quota and cap. The two byte digests come from the original files.
    $roleInput = str_replace('"ai_role":"1st"', '"ai_role":"'.$role.'"', $first);
    expect(hash('sha256', $roleInput), $receipt['input_hash'], $role.' original input');
    $snapshot->{'input_json_'.$role} = $roleInput;
    $a = (object)$receipt['attempt'];
    $a->id = count($attempts) + 1;
    $a->role = $role;
    $a->snapshot_id = $snapshot->id;
    $a->raw_response = $receipt['raw'];
    expect(hash('sha256', $a->raw_response), $a->response_hash, $role.' original receipt');
    $attempts[$role] = $a;
    $events[] = (object)['snapshot_id'=>$snapshot->id, 'race_id'=>$snapshot->race_id, 'kind'=>'R122_USAGE',
        'related_id'=>$role.'#0', 'diagnostics'=>json_encode(['role'=>$role, 'attempt_no'=>0, 'sent_at'=>$receipt['sent_at']])];
}
$pub = (object)$record;
foreach (['candidates','evidence','shortfalls','prediction_quota','publication_quota','public_proof_hash'] as $field) {
    $pub->$field = json_encode($record[$field], JSON_THROW_ON_ERROR);
}
$identity = array_map(static fn($h)=>array_intersect_key($h, array_flip(['horse_no','band','bonus'])), $record['candidates']);
$intentData = ['snapshot_hash'=>$snapshot->snapshot_hash, 'quota'=>$record['publication_quota'], 'candidates'=>$identity,
    'revisions'=>['state'=>$record['used_state_revision'], 'response'=>$record['used_response_revision']],
    'race_metrics'=>$record['evidence']['race_metrics']];
// The exports omit SQL intent/live rows. Reconstruct the committed projection and check it against the actual publication ID.
$digest = hash('sha256', BaganrikiPrompt::canonical($intentData));
expect('pub-'.$snapshot->race_id.'-900-'.substr($digest,0,12), $pub->publication_id, 'archived intent identity');
$intent = (object)['id'=>$pub->intent_id,'snapshot_id'=>$snapshot->id,'publication_id'=>$pub->publication_id,
    'state'=>'COMMITTED','intent_hash'=>$digest,'read_state_revision'=>0,'read_response_revision'=>4,'read_publication_revision'=>0];
$live = (object)['snapshot_id'=>$snapshot->id,'latest_publication_id'=>$pub->publication_id,'response_revision'=>4,
    'state_revision'=>0,'publication_revision'=>1,'active_count'=>$pub->active_count,'cancellations'=>'[]','live_close'=>null];
$race = (object)['date'=>'2026-11-08','kaisuu'=>5,'basho'=>'08','day'=>2,'race'=>2,'start_time'=>'10:35:00'];
DB::$rows = ['baganriki_snapshots'=>[$snapshot], 'baganriki_live_states'=>[$live], 'baganriki_publications'=>[$pub],
    'baganriki_publication_intents'=>[$intent], 'baganriki_ai_attempts'=>array_values($attempts),
    't_horse_odds_finder_races'=>[$race], 'baganriki_audit_events'=>$events];
$controller = (new ReflectionClass(AiController::class))->newInstanceWithoutConstructor();
AiController::$answerTestGeneration = 900;
$read = new ReflectionMethod(AiController::class, 'predictionAnswerForRace');
if (PHP_VERSION_ID < 80100) $read->setAccessible(true);
function reason1068(): string {
    global $read, $controller, $snapshot, $race, $pub, $record;
    $history = $read->invoke($controller, $snapshot->race_id, $race, $race->date, $race->kaisuu, $race->basho, $race->day, $race->race);
    expect($history['state'], 'PUBLISHED', 'official publication returned');
    $meta = $history['second']['prediction'];
    expect($meta['publication_id'], $pub->publication_id, 'same publication');
    expect($meta['published_candidate_nos'], array_column($record['candidates'], 'horse_no'), 'original candidates');
    foreach ($history['second']['merged_horses'] as $horse) if ($horse['num'] === 1 && empty($horse['fill_slot'])) return $horse['reason'];
    throw new RuntimeException('Missing official candidate #1');
}
BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs($pub->published_at));
$original = reason1068();


$role = '2nd';
$attempt = $attempts[$role];
$arrived = $attempt->received_at;
$attemptId = $attempt->id;
$state = serialize(DB::$rows);
$clock = BaganrikiWorker::dbUs($pub->published_at);
$published = serialize(DB::$rows['baganriki_publications']);
$marker = DB::table('baganriki_audit_events')->where('kind','R122_ROLE_SETTLED')->where('related_id',$role);
$version = \App\Http\Controllers\Api\BaganrikiRaceState::roleResponseVersion($snapshot->id,$role,$correction,$legacyVersion);
expect($legacyVersion,'520577db70a0b4806eb22443e5f9fd5916f0e8ae5df500303430c3281427f4c3','1068 original version');
$legacyGood=['role'=>$role,'version'=>$legacyVersion,'resolve_ok'=>true,'resolve_code'=>'REPAIRABLE',
    'inspect_code'=>'REPAIRABLE','merged'=>13];
BaganrikiWorker::event($snapshot->race_id,$snapshot->id,'R122_ROLE_SETTLED',null,4,$legacyGood,$role,$clock);
expect(\App\Http\Controllers\Api\BaganrikiRaceState::roleSettled($snapshot->id,$role,$oldUsable)['settled'] && $oldUsable,
    true,'a healthy legacy mark stays usable');
array_pop(DB::$rows['baganriki_audit_events']);
$attempt->received_at = null;
$stale = AiController::markRoleSettled($snapshot->id,$role,['resolve_ok'=>true,'merged'=>13],null,$version);
expect([$stale['marked'],$stale['code'],count($marker->get())],[false,'STATE_CHANGED',0],'source changed after inspection and before commit');
$pending = $controller->resumeReceivedRole($snapshot->id,$role);
expect([$pending['code'],$pending['inspect']['normal'],$pending['settled'],count($marker->get())],
    ['RECEIVE_TIME_INVALID',0,null,0],'missing receipt time remains provisional');
// Recreate the exact zero-horse mark made by the prior release before restoration.
BaganrikiWorker::event($snapshot->race_id,$snapshot->id,'R122_ROLE_SETTLED',null,4,
    ['role'=>$role,'version'=>$legacyVersion,'resolve_ok'=>false,'resolve_code'=>'RECEIVE_TIME_INVALID',
     'inspect_code'=>'RECEIVE_TIME_INVALID','merged'=>0],$role,$clock);
$attempt->received_at = $arrived;
expect(AiController::roleNeedsWork($snapshot->id,$role),true,'legacy rejection can be recovered');
$before = serialize(DB::$rows);
$again = $controller->resumeReceivedRole($snapshot->id,$role);
$settled = \App\Http\Controllers\Api\BaganrikiRaceState::roleSettled($snapshot->id,$role,$usable);
expect([$again['inspect']['normal'],$again['resolve']['merged'],$settled['settled'],$usable,count($marker->get())],
    [13,13,true,true,2],'restored rows supersede the old 0-horse mark');
$repeat = $controller->resumeReceivedRole($snapshot->id,$role);
expect([$repeat['settled']['already'],count($marker->get())],[true,2],'duplicate notification is idempotent');
expect(serialize(DB::$rows['baganriki_publications']),$published,'committed publication bytes unchanged');

DB::$rows = unserialize($before);
BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-08 10:33:00.000001'));
$late = $controller->resumeReceivedRole($snapshot->id,$role);
expect([$late['ran'],$late['code'],count($marker->get())],[false,'DEADLINE_PASSED',1],'late restoration cannot add a new decision');
expect(serialize(DB::$rows['baganriki_publications']),$published,'late recovery preserves publication bytes');

DB::$rows = unserialize($state);
BaganrikiWorker::setTestNow($clock);
$query=DB::table('baganriki_ai_attempts')->where('id',$attemptId);
$receipt=$receipts['roles'][$role];
$token='test-same-response';
$at=BaganrikiWorker::dbUs($arrived);
$sent=\App\Http\Controllers\Api\BaganrikiTime::us($receipt['sent_at']);
$query->update(['status'=>'SENT','token'=>$token,'received_at'=>null]);
expect(BaganrikiWorker::receive($token,$receipt['raw'],false,$at,$sent)['code'],'OK','stored incomplete receipt');
expect(BaganrikiWorker::receive($token,$receipt['raw'],false,$at,$sent)['code'],'IDEMPOTENT','identical raw and flag');
expect(BaganrikiWorker::receive($token,$receipt['raw'],true,$at,$sent)['code'],'RESPONSE_MISMATCH','same raw with different completion');
$usage=DB::table('baganriki_audit_events')->where('kind','R122_USAGE')->where('related_id',$role.'#0');
$receiveEvent=DB::table('baganriki_audit_events')->where('kind','QUEUE_RECEIVED')->where('related_id',$role.'#0');
$diag=json_decode($receiveEvent->first()->diagnostics,true,512,JSON_THROW_ON_ERROR);
foreach ([true,false] as $useUsage) {
    $usage->update(['diagnostics'=>json_encode(['role'=>$role,'attempt_no'=>0,'sent_at'=>$useUsage?$receipt['sent_at']:null])]);
    foreach ([false,true] as $eventFlag) {
        $receiveEvent->update(['diagnostics'=>json_encode(array_replace($diag,['complete'=>$eventFlag]))]);
        foreach ([false,true] as $rowFlag) {
            $query->update(['complete'=>(int)$rowFlag]);
            $ins=$controller->inspectAiResponse($snapshot->id,$role,0);
            $accepted=$controller->acceptedHorsesOf($snapshot->id,$role);
            $eligible=array_column(array_filter($accepted['merged']??[],static fn($horse)=>$horse['eligibility']==='ELIGIBLE'),'horse_no');
            $code=$rowFlag===$eventFlag?($rowFlag?'REPAIRABLE':'INCOMPLETE_RESPONSE'):'RECEIVE_TIME_INVALID';
            expect([$ins['code'],count($ins['normal']),$eligible],
                [$code,($rowFlag && $eventFlag)?13:0,($rowFlag && $eventFlag)?[1,4,7]:[]],
                'receipt flags and eligible horses with usage='.(int)$useUsage.' event='.(int)$eventFlag.' row='.(int)$rowFlag);
        }
    }
}
expect(serialize(DB::$rows['baganriki_publications']),$published,'receipt checks preserve committed publication');
echo "PASS receipt sources: 13 restored rows, expired restoration, immutable publication, duplicate notification, 8 receipt/usage combinations\n";
