<?php
require __DIR__.'/fixtures/publisher_harness.php';
$common = file_get_contents(__DIR__.'/fixtures/zero_common.json');
$quota = ['A'=>3, 'B'=>2, 'D'=>0];
[$publisher, $live] = initPublisher($common, ['1st'=>$quota, '2nd'=>$quota]);
$failed = publishOnce([]);
resultCode($failed,'NO_RESPONSE');
expect(diagnoses()[0]['category'], 'AI_EVALUATION_UNCONFIRMED', 'both roles unavailable');

$none = publishOnce(['1st'=>[]]);
resultCode($none,'PUBLISHED');
expect($none['candidates'], [], 'confirmed empty result');
expect($none['zero_candidate_evidence']['eligible_by_role'], ['1st'=>[]], 'only accepted role counted');
expect(diagnoses()[1]['category'], 'EVALUATED_NO_ELIGIBLE', 'zero even without cancellations');
expect(diagnoses()[1]['publication_id'], $none['publication_id'], 'first commit');
$positive = publishOnce(['1st'=>['eligible'=>[4]], '2nd'=>['eligible'=>[4]]]);
resultCode($positive,'PUBLISHED');
expect(array_column($positive['candidates'],'horse_no'), [4], 'eligible before cancellation');
expect(count(diagnoses()),2,'positive publication does not record a zero');

$change = $publisher->applyLiveChange(1,['cancellations'=>[4]]);
if (!($change['ok'] ?? false)) { throw new RuntimeException('official withdrawal '.json_encode($change)); }
$gone = $publisher->publishWhenReady(1);
resultCode($gone,'PUBLISHED');
$evidence = $gone['zero_candidate_evidence'];
expect($gone['candidates'], [], 'empty after official cancellation');
expect($evidence['eligible_by_role'], ['1st'=>[4], '2nd'=>[4]], 'both accepted roles');
expect([$evidence['eligible_nos'],$evidence['withdrawn_eligible_nos'],$evidence['active_eligible_nos']], [[4],[4],[]], 'sets');
expect([$evidence['eligible_count'],$evidence['withdrawn_eligible_count'],$evidence['active_eligible_count']], [1,1,0], 'unique counts');
expect(diagnoses()[2]['category'], 'ALL_ELIGIBLE_WITHDRAWN_BEFORE_PUBLICATION', 'withdrawn eligible reason');
foreach (['1st','2nd'] as $role) {
    expect(diagnoses()[2]['roles'][$role], ['eligible_nos'=>[4], 'eligible_count'=>1,
        'withdrawn_eligible_count'=>1, 'active_eligible_count'=>0], 'frozen role totals');
}
expect(diagnoses()[2]['publication_id'], $gone['publication_id'], 'correct publication stored');
$pub = DB::table('baganriki_publications')->where('publication_id',$gone['publication_id'])->first();
expect(json_decode($pub->evidence,true)['zero_candidate_evidence'], $evidence, 'persisted commit evidence');
$replay = $publisher->publishWhenReady(1);
resultCode($replay,'ALREADY');
expect($replay['publication_id'], $gone['publication_id'], 'replay references same publication');
expect($replay['zero_candidate_evidence'], $evidence, 'immutable evidence');
expect(count(diagnoses()),3,'retry does not create duplicate history');

$missing = publishOnce(['1st'=>['missing'=>[2]]]);
resultCode($missing,'PUBLISHED');
expect($missing['zero_candidate_evidence']['complete'], false, 'isolated row');
expect($missing['zero_candidate_evidence']['eligible_count'], null, 'unknown is not a known count of zero');
expect(diagnoses()[3]['category'],'ZERO_CANDIDATE_REASON_UNCONFIRMED','incomplete accepted roster');
$old = DB::table('baganriki_publications')->where('publication_id',$missing['publication_id']);
$oldEvidence = json_decode($old->first()->evidence, true);
unset($oldEvidence['zero_candidate_evidence']);
$old->update(['evidence'=>json_encode($oldEvidence)]);
// Simulate a pre-upgrade committed row with no per-publication zero event at all.
DB::$rows['baganriki_audit_events'] = array_values(array_filter(DB::$rows['baganriki_audit_events'],
    static fn ($event) => $event->kind !== 'PREDICTION_NOT_PUBLISHED'
        || (json_decode($event->diagnostics,true)['publication_id'] ?? null) !== $missing['publication_id']));
$historical = $publisher->publishWhenReady(1);
resultCode($historical,'ALREADY');
expect($historical['zero_candidate_evidence'],null,'legacy replay must not attach newly calculated counts');
expect(count(diagnoses()),3,'legacy replay cannot invent an audit from missing evidence');
expect(diagnoses()[2]['publication_id'], $gone['publication_id'], 'history from earlier publication survives');
echo "PASS zero-candidate history: distinct publications, absent roles, real cancel, unique union, partial data, immutable replay\n";
