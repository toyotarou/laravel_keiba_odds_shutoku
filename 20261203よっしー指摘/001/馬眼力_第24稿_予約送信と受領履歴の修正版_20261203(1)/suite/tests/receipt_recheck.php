<?php
namespace App\Http\Controllers\Api {
    // Simulated time changes only when the test advances it, on any PHP runtime.
    function gettimeofday(bool $asFloat = false) { return ['sec'=>1700000000,'usec'=>0]; }
}
namespace {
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
$id = $snapshot->id;
$clock = BaganrikiWorker::dbUs($pub->published_at);
$at = BaganrikiWorker::dbUs($attempt->received_at);
$published = serialize(DB::$rows['baganriki_publications']);
$diag = ['role'=>$role,'attempt_no'=>0,'response_hash'=>$attempt->response_hash,'complete'=>true,'sent_at'=>$receipts['roles'][$role]['sent_at']];
$matching = (object)['snapshot_id'=>$id,'race_id'=>$snapshot->race_id,'kind'=>'QUEUE_RECEIVED',
    'related_id'=>'2nd#0','diagnostics'=>json_encode($diag),'happened_at'=>BaganrikiWorker::toDb($at)];
$sourceRow = clone $attempt;
$rowsBefore = serialize(DB::$rows);
$markers = DB::table('baganriki_audit_events')->where('kind','R122_ROLE_SETTLED')->where('related_id',$role);
function traceReceipt($label) {
    global $controller,$id,$role,$markers,$published;
    $i=$controller->inspectAiResponse($id,$role,0);
    $settled=\App\Http\Controllers\Api\BaganrikiRaceState::roleSettled($id,$role,$usable);
    $out=['phase'=>$label,'code'=>$i['code'],'normal'=>count($i['normal']),'settled'=>$settled['settled'],'usable'=>$usable,
        'needs_work'=>AiController::roleNeedsWork($id,$role),'marks'=>count($markers->get()),
        'publications'=>count(DB::$rows['baganriki_publications']),'original_unchanged'=>serialize(DB::$rows['baganriki_publications'])===$published];
    echo json_encode($out, JSON_THROW_ON_ERROR),PHP_EOL;
    $expected = [
        'matching receipt confirmed'=>['REPAIRABLE',13,true,true,false,1],
        'audit conflicts by a microsecond after positive mark'=>['RECEIVE_TIME_INVALID',0,false,null,true,1],
        'audit restored'=>['REPAIRABLE',13,true,true,false,1],
        'late audit only'=>['REPLY_DEADLINE_EXCEEDED',0,true,false,false,1],
        'same hash now timely via repaired audit'=>['REPAIRABLE',13,false,null,true,1],
        'manual notification after repaired audit'=>['REPAIRABLE',13,true,true,false,2],
    ];
    expect([$out['code'],$out['normal'],$out['settled'],$out['usable'],$out['needs_work'],$out['marks']],$expected[$label],$label);
    expect([$out['publications'],$out['original_unchanged']],[1,true],$label.' archived publication identity and entire stored row');
    return $out;
}
DB::$rows['baganriki_audit_events'][]=$matching;
$controller->resumeReceivedRole($id,$role);
traceReceipt('matching receipt confirmed');
$version=AiController::roleResponseVersion($id,$role);
$matching->happened_at=BaganrikiWorker::toDb($at+1);
$changed=AiController::markRoleSettled($id,$role,['resolve_ok'=>true,'merged'=>13],null,$version);
expect([$changed['code'],$changed['marked']],['STATE_CHANGED',false],'receipt changed between evaluation and settlement');
traceReceipt('audit conflicts by a microsecond after positive mark');
$matching->happened_at=BaganrikiWorker::toDb($at);
$controller->resumeReceivedRole($id,$role);
traceReceipt('audit restored');
DB::$rows=unserialize($rowsBefore);
$q=DB::table('baganriki_ai_attempts')->where('id',$sourceRow->id);
$q->update(['received_at'=>null]);
$matching->happened_at='2026-11-08 10:32:30.000001';
DB::$rows['baganriki_audit_events'][]=$matching;
BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-08 10:32:35.000000'));
$controller->resumeReceivedRole($id,$role);
traceReceipt('late audit only');
$matching->happened_at=BaganrikiWorker::toDb($at);
traceReceipt('same hash now timely via repaired audit');
$controller->resumeReceivedRole($id,$role);
traceReceipt('manual notification after repaired audit');
DB::$rows=unserialize($rowsBefore);
$liveRow=DB::$rows['baganriki_live_states'][0];
$liveRow->publication_revision=0; $liveRow->latest_publication_id=null;
DB::$rows['baganriki_publications']=DB::$rows['baganriki_publication_intents']=[];
$matching->happened_at=BaganrikiWorker::toDb($at);
DB::$rows['baganriki_audit_events'][]=$matching;
foreach (['clean', 'unchanged', 'one-microsecond-conflict', 'repaired'] as $label) {
    $matching->happened_at=BaganrikiWorker::toDb($at+($label==='one-microsecond-conflict'?1:0));
    $pb=$controller->publishWhenReady($id);
    if ($label==='clean') $firstId = $liveRow->latest_publication_id;
    $records = DB::$rows['baganriki_publications'];
    expect([$pb['code'],$pb['publication_id'],$liveRow->latest_publication_id,$liveRow->state_revision,$liveRow->response_revision,
        count($records), array_column($pb['candidates'],'horse_no'),array_column(json_decode($records[0]->candidates,true),'horse_no')],
        [$label==='clean'?'PUBLISHED':'ALREADY',$firstId,$firstId,0,4,1,[1,4,7],[1,4,7]],$label.' canonical head and selection');
    echo json_encode(['phase'=>'fresh '.$label,'publish'=>$pb['code'],'head'=>$liveRow->latest_publication_id,
        'state_rev'=>$liveRow->state_revision,'response_rev'=>$liveRow->response_revision,
        'rows'=>array_map(static fn($p)=>[$p->publication_id,array_column(json_decode($p->candidates,true),'horse_no')],DB::$rows['baganriki_publications'])]),PHP_EOL;
}
$clock = BaganrikiWorker::dbUs('2026-11-08 10:31:15.000000');
BaganrikiWorker::setTestNow($clock);
$token = 'receipt-recheck-correction';
$correction = clone $sourceRow;
$correction->id = 30;
$correction->role = $role;
$correction->attempt_no = 1;
$correction->status = 'SENT';
$correction->token = $token;
$correction->received_at = null;
$correction->reserved_at = BaganrikiWorker::toDb($clock-1000000);
DB::$rows['baganriki_ai_attempts'][]=$correction;
$rv=BaganrikiWorker::receive($token,'{"partial"',false,$clock,$clock-100000);
BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-08 10:32:35.000000'));
$pub2=$controller->publishWhenReady($id);
$pub2again=$controller->publishWhenReady($id);
echo json_encode(['phase'=>'new genuine receipt revision','recv'=>$rv['code'],'pub'=>$pub2['code'],'again'=>$pub2again['code'],
    'response_rev'=>$liveRow->response_revision,'number'=>count(DB::$rows['baganriki_publications']),'head'=>$liveRow->latest_publication_id,
    'nos'=>array_column(json_decode(end(DB::$rows['baganriki_publications'])->candidates,true),'horse_no')]),PHP_EOL;
expect([$rv['code'],$pub2['code'],$pub2again['code'],$pub2['publication_id']===$pub2again['publication_id'],
    $liveRow->response_revision,count(DB::$rows['baganriki_publications']),$firstId!==$liveRow->latest_publication_id],
    ['OK','PUBLISHED','ALREADY',true,5,2,true],'new actual receipt may publish a new revision once');

foreach (['legacy-column-only','matching-audit-only','different-role','different-slot','different-snapshot','different-race',
          'wrong-role-in-body','wrong-slot-in-body','duplicate-source'] as $case) {
    DB::$rows=unserialize($rowsBefore);
    $q->update(['received_at'=>$case==='legacy-column-only'?BaganrikiWorker::toDb($at):null]);
    $baseVersion=AiController::roleResponseVersion($id,$role);
    $entry=clone $matching;
    $d=$diag;
    if ($case==='different-role') { $entry->related_id='1st#0'; $d['role']='1st'; }
    if ($case==='different-slot') { $entry->related_id='2nd#1'; $d['attempt_no']=1; }
    if ($case==='different-snapshot') $entry->snapshot_id=$id+1;
    if ($case==='different-race') $entry->race_id='20261108-5-08-2-3';
    if ($case==='wrong-role-in-body') $d['role']='1st';
    if ($case==='wrong-slot-in-body') $d['attempt_no']=1;
    $entry->diagnostics=json_encode($d,JSON_THROW_ON_ERROR);
    if ($case!=='legacy-column-only') DB::$rows['baganriki_audit_events'][]=$entry;
    if ($case==='duplicate-source') DB::$rows['baganriki_audit_events'][]=clone $entry;
    $inspection=$controller->inspectAiResponse($id,$role,0);
    $untouched=$baseVersion===AiController::roleResponseVersion($id,$role);
    $accepted=in_array($case,['legacy-column-only','matching-audit-only'],true);
    $unrelated=$case==='legacy-column-only' || str_starts_with($case,'different-');
    expect([$inspection['code'],count($inspection['normal']),$untouched],
        [$accepted?'REPAIRABLE':'RECEIVE_TIME_INVALID',$accepted?13:0,$unrelated],$case);
    echo json_encode(['phase'=>$case,'inspection'=>$inspection['code'],'normal'=>count($inspection['normal']),'version_unchanged'=>$untouched]),PHP_EOL;
}
DB::$rows=unserialize($rowsBefore);
$attempt=DB::table('baganriki_ai_attempts')->where('id',$sourceRow->id)->get()[0];
$canonical='2026-11-08 10:30:57.700000';
$attempt->received_at=$canonical;
$matching=clone $matching;
$matching->happened_at=$canonical;
DB::$rows['baganriki_audit_events'][]=$matching;
BaganrikiWorker::setTestNow($clock=BaganrikiWorker::dbUs($pub->published_at));
$first=$controller->resumeReceivedRole($id,$role);
expect([$first['inspect']['normal'],count($markers->get())],[13,1],'canonical timestamp settles 13 rows once');
$evaluated=AiController::roleResponseVersion($id,$role);
foreach ([
    ['attempt alternate','2026-11-08T10:30:57.7',$canonical,true],
    ['audit alternate',$canonical,'2026-11-08T10:30:57.700',true],
    ['both alternate',' 2026-11-08 10:30:57.70 ','2026-11-08T10:30:57.7',true],
    ['one microsecond later',$canonical,'2026-11-08T10:30:57.700001',false],
] as [$label,$columnTime,$eventTime,$sameInstant]) {
    $attempt->received_at=$columnTime;
    $matching->happened_at=$eventTime;
    $verified=BaganrikiWorker::recordedArrival($attempt,$snapshot->race_id);
    $settled=\App\Http\Controllers\Api\BaganrikiRaceState::roleSettled($id,$role,$usable);
    $recheck=AiController::markRoleSettled($id,$role,['resolve_ok'=>true,'merged'=>13],null,$evaluated);
    $beforeResume=count($markers->get());
    $resumed=$controller->resumeReceivedRole($id,$role);
    $count=count($markers->get());
    $ids=array_column(DB::$rows['baganriki_publications'],'publication_id');
    $actual=[$verified,$settled['settled'],$usable,$recheck['already'],$recheck['code']??null,
        $resumed['inspect']['code'],$resumed['inspect']['normal'],$beforeResume,$count,$ids];
    echo json_encode(['timestamp_case'=>$label,'observed'=>$actual]),PHP_EOL;
    expect($actual,[$sameInstant?BaganrikiWorker::dbUs($canonical):null,$sameInstant,
        $sameInstant?true:null,$sameInstant,$sameInstant?null:'STATE_CHANGED',$sameInstant?'REPAIRABLE':'RECEIVE_TIME_INVALID',
        $sameInstant?13:0,1,1,[$pub->publication_id]],'settlement and committed publication: '.$label);
}
$attempt->received_at='2026-11-08T10:30:57.70';
$matching->happened_at='2026-11-08T10:30:57.7';
$eventsBefore=DB::$rows['baganriki_audit_events'];
DB::$rows['baganriki_audit_events']=array_values(array_filter($eventsBefore,static fn($e)=>$e->kind!=='R122_ROLE_SETTLED'));
$legacyParts=implode("\x1f",['0','RECEIVED',$attempt->response_hash,'1']);
$legacyHead=hash('sha256',$id."\x1e".$role."\x1e".$legacyParts);
$oldSpellingVersion=hash('sha256',$legacyHead."\x1e".json_encode([[0,$attempt->received_at]],JSON_THROW_ON_ERROR));
$oldSpellingVersion=hash('sha256',$oldSpellingVersion."\x1e".json_encode([[0,$matching->happened_at,$matching->diagnostics]],JSON_THROW_ON_ERROR));
BaganrikiWorker::event($snapshot->race_id,$id,'R122_ROLE_SETTLED',null,4,
    ['role'=>$role,'version'=>$oldSpellingVersion,'resolve_ok'=>true,'resolve_code'=>'REPAIRABLE','inspect_code'=>'REPAIRABLE','merged'=>13],$role,$clock);
$restored=$controller->resumeReceivedRole($id,$role);
expect([$restored['settled']['already'],count($markers->get()),count(DB::$rows['baganriki_publications'])],[true,1,1],
    'previous release mark for a preserved alternate spelling remains usable');
echo json_encode(['timestamp_case'=>'legacy mark with original alternate spelling','already'=>$restored['settled']['already'],
    'marks'=>count($markers->get()),'pubs'=>count(DB::$rows['baganriki_publications'])]),PHP_EOL;
DB::$rows=unserialize($rowsBefore);
$attempt=DB::table('baganriki_ai_attempts')->where('id',$sourceRow->id)->get()[0];
$matching=clone $matching;
$canonical=BaganrikiWorker::toDb($at);
$matching->happened_at=$canonical;
DB::$rows['baganriki_audit_events'][]=$matching;
BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs($pub->published_at));
$first=$controller->resumeReceivedRole($id,$role);
expect([$first['inspect']['normal'],count($markers->get())],[13,1],'arrival corroborated by attempt and journal');
$evaluated=AiController::roleResponseVersion($id,$role);
$originalHash=$attempt->response_hash;
$originalRaw=$attempt->raw_response;
foreach (['duplicate notice','missing column','both missing','journal restored','bad bytes','column restored'] as $case) {
    $attempt->received_at=in_array($case,['duplicate notice','column restored'],true)?$canonical:null;
    $attempt->raw_response=$case==='bad bytes'?'wrong stored response bytes':$originalRaw;
    DB::$rows['baganriki_audit_events']=array_values(array_filter(DB::$rows['baganriki_audit_events'],
        static fn($e)=>$e->kind!=='QUEUE_RECEIVED'));
    if ($case!=='both missing') DB::$rows['baganriki_audit_events'][]=$matching;
    $effective=BaganrikiWorker::recordedArrival($attempt,$snapshot->race_id);
    $same=$evaluated===AiController::roleResponseVersion($id,$role);
    $mark=AiController::markRoleSettled($id,$role,['resolve_ok'=>true,'merged'=>13],null,$evaluated);
    $r=$controller->resumeReceivedRole($id,$role);
    $state=\App\Http\Controllers\Api\BaganrikiRaceState::roleSettled($id,$role,$usable);
    $observed=[$effective,$same,$mark['already'],$mark['code']??null,$r['inspect']['code'],$r['inspect']['normal'],
        $state['settled'],$usable,count($markers->get()),array_column(DB::$rows['baganriki_publications'],'publication_id')];
    echo json_encode(['arrival_sources'=>$case,'observed'=>$observed]),PHP_EOL;
    $valid=!in_array($case,['both missing','bad bytes'],true);
    $code=$case==='both missing'?'RECEIVE_TIME_INVALID':($case==='bad bytes'?'RESPONSE_HASH_MISMATCH':'REPAIRABLE');
    expect($observed,[$valid?$at:null,$valid,$valid,$valid?null:'STATE_CHANGED',$code,
        $valid?13:0,$valid,$valid?true:null,1,[$pub->publication_id]],'arrival corroboration and settlement: '.$case);
}
foreach ([true,false] as $useJournal) {
    DB::$rows=unserialize($rowsBefore);
    $attempt=DB::table('baganriki_ai_attempts')->where('id',$sourceRow->id)->get()[0];
    $matching->happened_at=BaganrikiWorker::toDb($at);
    if ($useJournal) DB::$rows['baganriki_audit_events'][]=$matching;
    $controller->resumeReceivedRole($id,$role);
    $initialVersion=AiController::roleResponseVersion($id,$role);
    if (!$useJournal) {
        $prior=\App\Http\Controllers\Api\BaganrikiRaceState::roleResponseVersion($id,$role,$ignored,$old);
        $existing=$markers->get()[0];
        $info=json_decode($existing->diagnostics,true,512,JSON_THROW_ON_ERROR);
        $info['version']=$old;
        $existing->diagnostics=json_encode($info,JSON_THROW_ON_ERROR);
    }
    foreach (['wrong','absent','restored'] as $phase) {
        $attempt->raw_response=['wrong'=>'altered stored bytes','absent'=>null,'restored'=>$originalRaw][$phase];
        $inspection=$controller->inspectAiResponse($id,$role);
        $status=\App\Http\Controllers\Api\BaganrikiRaceState::roleSettled($id,$role,$usable);
        $observed=[$inspection['code'],count($inspection['normal']),$status['settled'],$usable,count($markers->get()),
            array_column(DB::$rows['baganriki_publications'],'publication_id')];
        echo json_encode(['source_bytes'=>[$useJournal?'both':'column-only',$phase],'observed'=>$observed]),PHP_EOL;
        $ok=$phase==='restored';
        expect($observed,[$ok?'REPAIRABLE':'RESPONSE_HASH_MISMATCH',$ok?13:0,$ok,$ok?true:null,1,[$pub->publication_id]],
            'damaged and restored original bytes, journal='.(int)$useJournal.' '.$phase);
    }
}
DB::$rows=unserialize($rowsBefore);
$attempt=DB::table('baganriki_ai_attempts')->where('id',$sourceRow->id)->get()[0];
$matching->happened_at=BaganrikiWorker::toDb($at);
DB::$rows['baganriki_audit_events'][]=$matching;
$legacyHead=hash('sha256',$id."\x1e".$role."\x1e".implode("\x1f",['0','RECEIVED',$attempt->response_hash,'1']));
$oldNullVersion=hash('sha256',$legacyHead."\x1e".json_encode([[0,null]],JSON_THROW_ON_ERROR));
$oldNullVersion=hash('sha256',$oldNullVersion."\x1e".json_encode([[0,$matching->happened_at,$matching->diagnostics]],JSON_THROW_ON_ERROR));
BaganrikiWorker::event($snapshot->race_id,$id,'R122_ROLE_SETTLED',null,4,
    ['role'=>$role,'version'=>$oldNullVersion,'resolve_ok'=>true,'resolve_code'=>'REPAIRABLE','inspect_code'=>'REPAIRABLE','merged'=>13],$role,$clock);
foreach (['repopulated','damaged','repaired'] as $phase) {
    $attempt->raw_response=$phase==='damaged'?'broken bytes':$originalRaw;
    $r=$controller->resumeReceivedRole($id,$role);
    $state=\App\Http\Controllers\Api\BaganrikiRaceState::roleSettled($id,$role,$usable);
    $valid=$phase!=='damaged';
    $seen=[$state['settled'],$usable,$r['inspect']['normal'],count($markers->get()),array_column(DB::$rows['baganriki_publications'],'publication_id')];
    expect($seen,[$valid,$valid?true:null,$valid?13:0,1,[$pub->publication_id]],'previous journal-only mark after arrival-column restoration: '.$phase);
    echo json_encode(['old_journal_mark'=>$phase,'observed'=>$seen]),PHP_EOL;
}
}
