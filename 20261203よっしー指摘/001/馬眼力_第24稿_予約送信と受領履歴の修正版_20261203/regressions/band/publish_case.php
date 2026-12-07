<?php
use App\Http\Controllers\Api\{AiController, BaganrikiTime, BaganrikiWorker};

require_once __DIR__ . '/../receipt/w2_fixture.php';
require_once __DIR__ . '/role_reply.php';

function checkResult(array $result): void
{
    if (!($result['ok'] ?? false)) throw new RuntimeException(json_encode($result, JSON_FLAGS));
}

function publishForCase(string $case): void
{
    BaganrikiWorker::setTestNow(timeUs('09:55:05'));
    $controller = app(AiController::class);
    checkResult($controller->freezePredictionInput(RACE_DATE, 5, '05', 7, 1, [], 'PRODUCTION', false));
    $snapshot = DB::$rows['baganriki_snapshots'][0];
    $live = DB::$rows['baganriki_live_states'][0];
    $input = json_decode($snapshot->input_json_1st, false, 512, JSON_THROW_ON_ERROR);

    foreach (['baganriki_publications', 'baganriki_publication_intents', 'baganriki_ai_attempts', 'baganriki_validation_results'] as $table) {
        DB::$rows[$table] = [];
    }
    $verified = [];
    foreach (['1st','2nd'] as $role) {
        $started = timeUs($role === '1st' ? '09:57:08' : '09:57:13');
        BaganrikiWorker::setTestNow($started);
        $field = 'input_json_' . $role;
        $answer = bandTestReply($snapshot->{$field});
        $reserved = BaganrikiWorker::reserve($snapshot->id, $role, 0, $started);
        checkResult($reserved);
        checkResult(BaganrikiWorker::allowSend($reserved['token'], $started + 1_000));
        BaganrikiWorker::setTestNow(timeUs($role === '1st' ? '09:57:12' : '09:57:17'));
        checkResult(BaganrikiWorker::receive($reserved['token'], $answer, true, BaganrikiWorker::nowUs(), $started + 1_100));

        $validation = $controller->acceptedHorsesOf($snapshot->id, $role);
        $eligible = array_column(array_filter($validation['merged'], static fn ($r) => $r['eligibility'] === 'ELIGIBLE'), 'horse_no');
        sort($eligible, SORT_NUMERIC);
        $expected = $role === '1st' ? [4,7,8,11] : [1,2,9,12];
        if (!$validation['ok'] || $validation['needs_fix'] || count($validation['merged']) !== 14 || $eligible !== $expected) {
            throw new RuntimeException(json_encode([$role,$validation['code'],$validation['needs_fix'],$eligible,$validation['reason']??null],JSON_UNESCAPED_UNICODE));
        }
        $verified[$role] = [$validation['code'],count($validation['merged']),$eligible];
    }
    BaganrikiWorker::setTestNow(BaganrikiTime::us($input->time_contract->reply_deadline) + 5_000_000);
    $published = $controller->publishWhenReady($snapshot->id);
    $saved = DB::$rows['baganriki_publications'][0] ?? null;
    $byNumber = array_column($input->runners, null, 'horse_no');
    $candidates = $saved ? array_column(json_decode($saved->candidates, true), 'horse_no') : null;
    $early=$case === 'adopted';
    $expectedNumbers=$early ? [1,7,2,8,9,11] : [1,4,2,7,9,11];
    if ($candidates!==$expectedNumbers || count(DB::$rows['baganriki_publications'])!==1
        || $byNumber[4]->win_rank!==($early?14:4) || $byNumber[4]->band!==($early?'D':'A')
        || ((array)$input->collection_audit)[6]->batch_id!==($early?'earlier-at-fifty':'later-valid-at-five')) {
        throw new RuntimeException($case.' unexpected formal horses '.json_encode($candidates));
    }
    echo json_encode([
        'case' => $case, 'batch' => ((array)$input->collection_audit)[6]->batch_id, 'odds4' => $input->source_registry->h4_win_odds_6->value,
        'rank4' => $byNumber[4]->win_rank, 'band4' => $byNumber[4]->band, 'snapshot' => $snapshot->id, 'race_id' => $snapshot->race_id,
        'version' => $snapshot->release_version, 'mode' => $input->allocation_mode, 'frozen_target' => $snapshot->target_count,
        'checks_by_role' => $verified, 'role_check' => $validation['code'], 'normal_rows' => count($validation['merged']), 'eligible' => $eligible,
        'status4' => $input->expected_v01->rows[3]->reason ?? null,
        'live_cancel' => json_decode($live->cancellations, true), 'live_count' => $live->active_count,
        'live_target' => $live->live_target_count, 'live_quota' => json_decode($live->live_quota, true),
        'publish' => $published['code'] ?? null, 'reason' => $published['reason'] ?? null,
        'zero_reason' => $published['zero_candidate_evidence']['category'] ?? null,
        'db_candidate' => $saved ? array_column(json_decode($saved->candidates, true), 'horse_no') : null,
    ], JSON_FLAGS) . "\n";
}
