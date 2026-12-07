<?php
// Frozen 14-horse MIXED roster from Kyoto 4R, 2026-11-08, with three synthetic evaluations.
// Exercise eligibility, cancellation, merge, commit and replay after the verification readout.
require __DIR__.'/fixtures/publisher_harness.php';

$common = file_get_contents(__DIR__.'/fixtures/r24_frozen14.json');
$quotas = ['1st'=>['A'=>3, 'B'=>2, 'D'=>1], '2nd'=>['A'=>2, 'B'=>2, 'D'=>1]];
$frozen = json_decode($common, true, 512, JSON_THROW_ON_ERROR);
expect([$frozen['N'], $frozen['mode'], $frozen['target_count'], $frozen['quota']],
       [14, 'MIXED', 6, $quotas['1st']], 'R24 frozen roster and quota');
$onlyFour = ['1st'=>['eligible'=>[4]]];

function scratchFour(TestPublisher $publisher, object $live): void {
    $change = $publisher->applyLiveChange(1,['cancellations'=>[4]]);
    expect($change['ok'] ?? false, true, 'official withdrawal committed');
    expect([(int)$live->active_count, (int)$live->live_target_count, json_decode($live->live_quota,true)],
           [13, 5, ['A'=>3, 'B'=>2, 'D'=>0]], 'live field and quota after withdrawal');
}
function committedHorses(string $publicationId): array {
    $pub = DB::table('baganriki_publications')->where('publication_id', $publicationId)->first();
    if ($pub === null) { throw new RuntimeException('Missing committed publication'); }
    return array_column(json_decode($pub->candidates, true, 512, JSON_THROW_ON_ERROR), 'horse_no');
}

// Control: #4 is eligible and active at commit. Withdrawing later preserves that publication.
[$publisher, $live] = initPublisher($common, $quotas);
$positive = publishOnce($onlyFour);
resultCode($positive, 'PUBLISHED');
expect(array_column($positive['candidates'],'horse_no'), [4], 'one first-role candidate');
expect(count(diagnoses()), 0, 'no zero diagnosis');
scratchFour($publisher, $live);
expect(committedHorses($positive['publication_id']), [4], 'withdrawal after publication preserves original #4');

// Independent state: #4 is already scratched at the first commit; 13 runners remain.
[$publisher, $live] = initPublisher($common, $quotas);
scratchFour($publisher, $live);
$gone = publishOnce($onlyFour);
resultCode($gone, 'PUBLISHED');
expect($gone['candidates'], [], 'no active eligible horse');
$why = diagnoses();
expect(count($why), 1, 'one zero diagnosis');
expect($why[0]['category'], 'ALL_ELIGIBLE_WITHDRAWN_BEFORE_PUBLICATION', 'reason for empty first publication');
$e = $gone['zero_candidate_evidence'];
expect($e['eligible_by_role'], ['1st'=>[4]], '2nd unavailable');
expect([$e['eligible_nos'], $e['withdrawn_eligible_nos'], $e['active_eligible_nos']],
       [[4],[4],[]], 'eligible before and after withdrawal');
expect([$e['eligible_count'],$e['withdrawn_eligible_count'],$e['active_eligible_count']], [1,1,0], 'counts');
expect($why[0]['publication_id'], $gone['publication_id'], 'audit refers to its committed result');
expect(committedHorses($gone['publication_id']), [], 'committed roster');
$retry = $publisher->publishWhenReady(1);
resultCode($retry,'ALREADY');
expect([$retry['publication_id'], $retry['zero_candidate_evidence'], count(diagnoses())],
       [$gone['publication_id'], $e, 1], 'retry preserves zero reason and identity');

// Same frozen race and same live withdrawal, but the accepted 1st role found no eligible horse.
[$publisher, $live] = initPublisher($common, $quotas);
scratchFour($publisher, $live);
$empty = publishOnce(['1st'=>[]]);
resultCode($empty, 'PUBLISHED');
expect($empty['candidates'], [], 'published empty first-role result');
expect(diagnoses()[0]['category'], 'EVALUATED_NO_ELIGIBLE', 'no initially eligible horse');
$e = $empty['zero_candidate_evidence'];
expect([$e['eligible_by_role'],$e['eligible_count'],$e['withdrawn_eligible_count'],$e['active_eligible_count']],
       [['1st'=>[]],0,0,0], 'distinguish initial zero from a scratched selection');

// The saved normalized writer can prove a missing score from the adopted role and original state.
[$base,$live] = initPublisher($common,$quotas);
$publisher = new class extends TestPublisher {
    public function __construct() {}
    public function markResponseUsed(int $snapshotId,string $role,array $accepted):array {
        $used = parent::markResponseUsed($snapshotId,$role,$accepted);
        $used['rank_source'] = array_map(static fn($list)=>$list ? 'RESPONSE' : 'NONE', $used['band_ranks']);
        return $used;
    }
};
$publisher->runners = $base->runners;
$result = publishOnce(['1st'=>['eligible'=>[2,4]]]);
resultCode($result,'PUBLISHED');
$pub = DB::$rows['baganriki_publications'][0];
$snap = DB::$rows['baganriki_snapshots'][0];
$savedRows = json_decode($pub->candidates,true);
expect(array_column($savedRows,'score','horse_no'),[2=>100,4=>75],'score baseline from the actual historical writer');
$rows = $savedRows;
unset($rows[1]['score']);
$pub->candidates = json_encode($rows,JSON_PRESERVE_ZERO_FRACTION);
$readScore = static function () use ($snap,$pub,$publisher) {
    $render = new ReflectionMethod(\App\Http\Controllers\Api\AiController::class,'predictionPublishedAnswer');
    $render->setAccessible(true);
    $out = $render->invoke($publisher,$snap,$pub,[],'2026-11-08',5,'08',2,4)['second'];
    return [array_column($out['merged_horses'],null,'num'), $out['analysis_text']];
};
[$restored] = $readScore();
expect([$restored[4]['score'],$restored[4]['score_1st'],$restored[4]['score_2nd']],[75,75,75],'replay restores all three compatibility fields');
expect(json_decode($pub->candidates,true),$rows,'display preserves the source publication');
$originalCandidates = $pub->candidates;
foreach ([['100',75],['100.0',75],['1e2',75],['"100.0"',75],['"1.00e2"',75],['" +001.00E+02 "',75],['"100."',75],
          ['99.6',null],['104.9',null],['99.999999999999999999999',null],['"+099.999999999999999999999"',null]] as [$token,$expectedScore]) {
    $pub->candidates = str_replace('"score":100','"score":'.$token,$originalCandidates);
    [$compared] = $readScore();
    expect($compared[2]['score'],100,'archived display rounding remains unchanged for '.$token);
    expect($compared[4]['score'],$expectedScore,'only an equal raw score confirms the missing candidate score: '.$token);
}
$otherMissing = $savedRows;
unset($otherMissing[0]['score']); $otherMissing[1]['score']=74.6;
$pub->candidates=json_encode($otherMissing,JSON_PRESERVE_ZERO_FRACTION);
[$midRange] = $readScore();
expect([$midRange[4]['score'],$midRange[2]['score']],[75,null],'a mid-range display tie is not proof of the other horse score');
$pub->candidates = $originalCandidates;
$originalEvidence = $pub->evidence;
$sameSources = json_decode($originalEvidence,true);
$sameSources['rank_source']['1st'] = array_reverse($sameSources['rank_source']['1st'],true);
$pub->evidence = json_encode($sameSources);
[$permuted] = $readScore();
expect($permuted[4]['score'],75,'rank-source object key order cannot change the recovered score');
$sameSources['rank_source']['1st']['D']='PREVIOUS';
$pub->evidence = json_encode($sameSources);
[$wrongSource] = $readScore();
expect($wrongSource[4]['score'],null,'a changed rank source is not equivalent to reordered keys');
$incomplete = json_decode($originalEvidence,true); unset($incomplete['role_issues']['2nd']);
$pub->evidence = json_encode($incomplete);
[$uncertain] = $readScore();
expect($uncertain[4]['score'],null,'missing admission records cannot establish which roles supplied the best rank');
$pub->evidence = $originalEvidence;
$intent = DB::$rows['baganriki_publication_intents'][0];
$originalHash = $intent->intent_hash; $intent->intent_hash = str_repeat('0',64);
[$uncertain] = $readScore();
expect($uncertain[4]['score'],null,'a different committed digest cannot authenticate a reconstruction');
$intent->intent_hash = $originalHash;
++ $live->response_revision;
[$uncertain,$text] = $readScore();
expect([$uncertain[4]['score'],$uncertain[4]['score_1st'],$uncertain[4]['score_2nd']],[null,null,null],'later responses cannot reconstruct a score');
expect(str_contains($text,'おすすめ度: 未確認'),true,'the historical explanation distinguishes a missing score from zero');
expect(array_column(array_filter($uncertain,static fn($row)=>!empty($row['fill_slot'])),'score'),[0,0,0,0],'all references retain their existing zero display score');
$rows[0]['score']=0; $pub->candidates=json_encode($rows,JSON_PRESERVE_ZERO_FRACTION);
[$withZero] = $readScore();
expect([$withZero[2]['score'],$withZero[4]['score']],[0,null],'a recorded zero remains a real zero alongside a missing score');
expect(array_keys(array_filter($withZero,static fn($row)=>empty($row['fill_slot']))),[2,4],'a known zero is distinct from unrankable rows');
unset($rows[0]['score']); $pub->candidates=json_encode($rows,JSON_PRESERVE_ZERO_FRACTION);
[$noScores] = $readScore();
expect(array_keys(array_filter($noScores,static fn($row)=>empty($row['fill_slot']))),[2,4],'when neither score is known preserve the official order, even if popularity is reversed');

// B-band runners #3 and #8 occupy both nomination slots. Examine the actual committed bonus in history.
$raceRead = new ReflectionMethod(\App\Http\Controllers\Api\AiController::class, 'predictionAnswerForRace');
if (PHP_VERSION_ID < 80100) { $raceRead->setAccessible(true); }
\App\Http\Controllers\Api\AiController::$answerTestGeneration = 0;
foreach ([false, true] as $distinct) {
    [$base, $live] = initPublisher($common, $quotas);
    $publisher = new class($distinct) extends TestPublisher {
        public function __construct(private bool $distinct) {}
        public function markResponseUsed(int $snapshotId, string $role, array $accepted): array {
            $rank = parent::markResponseUsed($snapshotId, $role, $accepted);
            foreach ($rank['band_ranks'] as &$numbers) { sort($numbers, SORT_NUMERIC); }
            unset($numbers);
            $rank['public_candidates'] = array_merge(...array_values($rank['band_ranks']));
            $rank['rank_source'] = array_map(static fn($list) => $list ? 'RESPONSE' : 'NONE', $rank['band_ranks']);
            $rank['public_proof_hash'] = hash('sha256', $this->distinct ? $role.($this->roles[$role]['edit'] ?? '') : 'one reply');
            $rank['proof'] = array_fill_keys($rank['public_candidates'], $rank['public_proof_hash']);
            return $rank;
        }
    };
    $publisher->runners = $base->runners;
    $result = publishOnce(['1st'=>['eligible'=>[3,6,8]], '2nd'=>['eligible'=>[3,8]]]);
    resultCode($result, 'PUBLISHED');
    $snap = DB::$rows['baganriki_snapshots'][0];
    $snap->input_invalid_code = null;
    $race = DB::$rows['t_horse_odds_finder_races'][0];
    $read = static fn() => $raceRead->invoke($publisher, $snap->race_id, $race, $race->date,
        $race->kaisuu, $race->basho, $race->day, $race->race)['second'];
    $view = $read();
    $official = array_filter($view['merged_horses'], static fn($h) => empty($h['fill_slot']));
    expect([$view['prediction']['publication_id'], $view['prediction']['published_candidate_nos'], array_column($official, 'score', 'num')],
        [$result['publication_id'], [6,3,8], [6=>100, 3=>100, 8=>$distinct ? 80 : 75]],
        'an agreement bonus at the 100-point cap preserves the display tie; the second B horse changes by five points');
    if (!$distinct) { continue; }
    $pub = DB::$rows['baganriki_publications'][0];
    $original = json_decode($pub->candidates, true);
    $proofs = json_decode($pub->public_proof_hash, true);
    $eight = array_search(8, array_column($original, 'horse_no'), true);
    foreach (['missing', 'copied', 'copied without row copy', 'swapped roles', 'reordered keys', 'distinct without row copy'] as $case) {
        $c = $original; $p = $proofs;
        if ($case === 'missing') { unset($c[$eight]['public_proof_hash']['2nd'], $p[8]['2nd']); }
        if (str_starts_with($case, 'copied')) { $c[$eight]['public_proof_hash']['2nd'] = $p[8]['2nd'] = $p[8]['1st']; }
        if ($case === 'swapped roles') { $c[$eight]['public_proof_hash'] = $p[8] = ['1st'=>$p[3]['2nd'], '2nd'=>$p[3]['1st']]; }
        if ($case === 'reordered keys') { $c[$eight]['public_proof_hash'] = $p[8] = array_reverse($p[8], true); }
        if (str_ends_with($case, 'without row copy')) { unset($c[$eight]['public_proof_hash']); }
        $pub->candidates = json_encode($c);
        $pub->public_proof_hash = json_encode($p);
        $view = $read();
        $valid = in_array($case, ['reordered keys', 'distinct without row copy'], true);
        expect([$view['prediction_state'], array_column($view['merged_horses'] ?? [], 'score', 'num')[8] ?? null],
            [$valid ? 'PUBLISHED' : 'PUBLICATION_DATA_INVALID', $valid ? 80 : null], 'agreement history: '.$case);
    }
    $firstCandidates = $original;
    unset($original[$eight]['score'], $publisher->roles['2nd']);
    $pub->candidates = json_encode($original);
    $pub->public_proof_hash = json_encode($proofs);
    $publisher->applyLiveChange(1, ['cancellations'=>[3]]);
    $view = $read();
    $official = array_values(array_filter($view['merged_horses'], static fn($h) => empty($h['fill_slot'])));
    expect([$view['prediction']['published_candidate_nos'], $view['prediction']['active_candidate_nos'],
        array_column($official, 'num'), array_column($official, 'score')], [[6,3,8], [6,8], [6,8], [100,null]],
        'a later withdrawal and unavailable role leave the surviving official candidate and its unverified score distinct');

    $pub->candidates = json_encode($firstCandidates);
    $correction = publishOnce(['1st'=>['eligible'=>[6], 'edit'=>'-fix'], '2nd'=>['eligible'=>[6], 'edit'=>'-fix']]);
    resultCode($correction, 'PUBLISHED');
    $view = $read();
    $newEight = array_column($view['merged_horses'], null, 'num')[8];
    expect([$view['prediction']['publication_id'], $view['prediction']['published_candidate_nos'], $newEight['fill_slot'], $newEight['score']],
        [$correction['publication_id'], [6], true, 0], 'the corrected publication displays former nominee #8 only as a reference');
    $firstIntent = DB::$rows['baganriki_publication_intents'][0];
    $replayFirst = static fn() => \App\Http\Controllers\Api\BaganrikiPublishedRead::replay(
        $snap, $live, $firstIntent, $firstIntent->intent_hash, ['state'=>0,'response'=>1]);
    $old = $replayFirst();
    expect([array_column($old['candidates'], 'horse_no'), array_column($old['candidates'], 'score', 'horse_no')[8]],
        [[6,3,8], 80], 'retrying the first publication keeps #8 official with its original score');
    $laterProofs = json_decode(DB::$rows['baganriki_publications'][1]->public_proof_hash, true);
    $firstCandidates[$eight]['public_proof_hash']['1st'] = $proofs[8]['1st'] = $laterProofs[6]['1st'];
    $pub->candidates = json_encode($firstCandidates);
    $pub->public_proof_hash = json_encode($proofs);
    $issue = null;
    try { $replayFirst(); } catch (InvalidArgumentException $error) { $issue = $error->getMessage(); }
    expect($issue, 'PUBLICATION_DATA_INVALID', 'the later original cannot substantiate only #8 in the first publication');
    expect($read()['prediction']['publication_id'], $correction['publication_id'], 'the valid corrected head remains available');
}

echo "PASS R24 roles: partial eligibility, withdrawals, score recovery and independent agreement proofs\n";
