<?php
// W2 Kyoto 2R, 2026-11-08. Exercise the public/history read after race authorization,
// including the original frozen inputs, stored receipts, response validation and committed intent.
require __DIR__.'/fixtures/publisher_harness.php';

use App\Http\Controllers\Api\{AiController, BaganrikiJson, BaganrikiPrompt, BaganrikiWorker};

class Cache {
    public static bool $enabled = false;
    public static array $values = [];
    public static function get($key) { return self::$values[$key] ?? null; }
    public static function put($key, $value, $ttl) { if (self::$enabled) self::$values[$key] = $value; }
}

$fixture = __DIR__.'/fixtures/';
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
$baselineRows = DB::$rows;
DB::$rows = unserialize(serialize($baselineRows));
foreach ($receipts['roles'] as $role=>$receipt) {
    $query = DB::table('baganriki_ai_attempts')->where('snapshot_id',$snapshot->id)->where('role',$role)->where('attempt_no',0);
    $at = BaganrikiWorker::dbUs($receipt['attempt']['received_at']);
    $sent = \App\Http\Controllers\Api\BaganrikiTime::us($receipt['sent_at']);
    $token = 'archive-replay-'.$role;
    $query->update(['status'=>'SENT','token'=>$token,'received_at'=>null]);
    $result = BaganrikiWorker::receive($token,$receipt['raw'],true,$at,$sent);
    expect($result['code'],'OK','store archived bytes through receipt path '.$role);
    $usage = DB::table('baganriki_audit_events')->where('kind','R122_USAGE')->where('related_id',$role.'#0');
    foreach (['intact','missing-send','missing-both','missing-arrival'] as $case) {
        $usage->update(['diagnostics'=>json_encode(['role'=>$role,'attempt_no'=>0,
            'sent_at'=>in_array($case,['intact','missing-arrival'],true)?$receipt['sent_at']:null])]);
        $query->update(['received_at'=>in_array($case,['intact','missing-send'],true)?BaganrikiWorker::toDb($at):null]);
        $inspection = $controller->inspectAiResponse($snapshot->id,$role,0);
        expect([$inspection['ok'],$inspection['code'],count($inspection['normal'])],
            [true,'REPAIRABLE',$role==='1st'?2:13],'verified archive normal horses '.$role.' '.$case);
    }
}
DB::$rows = $baselineRows;
expect(str_contains($original,'能力と適性、オッズの断層（2系統）'), true, 'historical positive proof for #1');
$race->start_time = 'XXX';
BaganrikiWorker::setTestNow(BaganrikiWorker::dbUs('2026-11-08 10:36:00'));
expect(reason1068(), $original, 'post-start history should retain both verified reasons');
expect(count(DB::$rows['baganriki_validation_results'] ?? []), 0, 'reading history does not replace original verification');
$live->response_revision++;
$later = reason1068();
foreach (['能力と適性','オッズの断層'] as $label) {
    expect(str_contains($later,$label), false, 'later answer revision cannot supply '.$label);
}
$live->response_revision--;
$attempts['2nd']->received_at = '2026-11-08 10:31:02.153466'; // Still within the frozen response budget; one microsecond after publication.
expect(str_contains(reason1068(),'オッズの断層'), false, 'post-publication receipt not used');
expect($controller->inspectAiResponse($snapshot->id, '2nd')['code'], 'RACE_STARTED', 'normal inspection still uses current clock');
$attempts['2nd']->received_at = $receipts['roles']['2nd']['attempt']['received_at'];
unset(DB::$rows['baganriki_validation_results']);
Cache::$enabled = true;
foreach ([[$attempts['1st']], []] as $remaining) {
    Cache::$values = [];
    DB::$rows['baganriki_ai_attempts'] = $remaining;
    $partial = reason1068();
    expect(str_contains($partial, 'オッズの断層'), false, 'missing 2nd proof never attributed to 1st');
    if ($remaining) {
        expect(str_contains($partial, '能力と適性（1系統）'), true, 'independent original 1st proof remains');
    }
    expect(Cache::$values, [], 'unreadable adopted receipt is not cached');
    DB::$rows['baganriki_ai_attempts'] = array_values($attempts);
    expect(reason1068(), $original, 'restored original receipt refreshes the same publication and revision');
}
// Simulate receipt of a correction just after the commit. The complete original remains the evidence for this publication.
Cache::$values = [];
$fix = clone $attempts['2nd'];
$fix->id++;
$fix->attempt_no = BaganrikiWorker::FIX;
$fix->received_at = '2026-11-08 10:31:02.153466';
DB::$rows['baganriki_ai_attempts'][] = $fix;
expect(reason1068(), $original, 'unusable correction preserves initial role evidence after start');
expect(Cache::$values, [], 'unverified correction readout does not become durable public evidence');
expect(count(DB::$rows['baganriki_validation_results'] ?? []), 0, 'history cache recovery is read-only');
echo "PASS W2 Kyoto 2R 1068 historical reasons before/after start, later revision, receipt after commit, ongoing-work deadline\n";
