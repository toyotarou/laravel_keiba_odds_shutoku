<?php
use App\Http\Controllers\Api\{AiController, BaganrikiDispatch, BaganrikiFrozenInput, BaganrikiJson, BaganrikiWorker};

require __DIR__ . '/w2_fixture.php';

function need(bool $condition, string $reason): void {
    if (!$condition) { throw new RuntimeException($reason); }
}

function saveRace(): object {
    BaganrikiWorker::setTestNow(timeUs('09:55:05'));
    $result = app(AiController::class)->freezePredictionInput(RACE_DATE, 5, '05', 7, 1, [], 'PRODUCTION', false);
    need($result['ok'], json_encode($result, JSON_FLAGS));
    need(count(DB::$rows['baganriki_snapshots']) === 1, 'Unexpected snapshot count');
    $snapshot = DB::$rows['baganriki_snapshots'][0];
    need(hash('sha256', $snapshot->common_json) === $snapshot->snapshot_hash, 'Common hash mismatch');
    return $snapshot;
}

function verifyPrices(string $case, array $expected, object $snapshot, bool $transport): void {
    $proof = json_decode($snapshot->expected_proof, true, 512, JSON_THROW_ON_ERROR);
    $common = BaganrikiJson::decode($snapshot->common_json);
    need($common['ok'], 'Invalid common JSON');
    foreach (['1st', '2nd'] as $role) {
        $frozen = BaganrikiFrozenInput::fromStored($snapshot->common_json, $snapshot->{'input_json_'.$role},
            $snapshot->snapshot_hash, $role, $proof);
        $tree = BaganrikiFrozenInput::checked($frozen);
        foreach ($expected as $ref => $decimal) {
            $path = BaganrikiJson::pathKey(['source_registry', $ref, 'value']);
            need(($common['map']['num'][$path]['decimal'] ?? null) === $decimal, "$case common $ref $decimal");
            need($frozen->sourceValue($ref) === ['number', $decimal], "$case $role $ref $decimal");
        }
        $ranks = array_column($tree['runners'], 'win_rank', 'horse_no');
        if ($case === 'near-tie') { need($ranks[1] === 2 && $ranks[2] === 1, "$case $role ranks"); }
        if ($transport) {
            // inputBody serializes the role's prescribed compressed form, expands its actual bytes and compares to the saved original.
            $body = BaganrikiDispatch::inputBody($frozen, BaganrikiDispatch::wireFormatFor($role));
            need($body !== '' && $body !== $frozen->raw(), "$case $role transport");
        }
    }
}

$fields = ['win_odds' => 'tan', 'place_min' => 'fuku_min', 'place_max' => 'fuku_max'];
foreach (['padded', 'decimal-string', 'json-number', '128-significant', '128-integer', 'near-tie'] as $case) {
    prepareField();
    $expected = [];
    $before = [];
    foreach (DB::$rows['baganriki_acquisition_batches'] as $row) {
        $slot = $row->slot;
        $quotes = json_decode($row->raw_payload, true, 512, JSON_THROW_ON_ERROR);
        $numbers = match ($case) {
            'padded' => ['02.10', '01.30', '02.20'],
            '128-integer' => [str_repeat('9',128), str_repeat('3',128), str_repeat('4',128)],
            '128-significant' => ['2.'.str_repeat('0',126).'1', '1.'.str_repeat('0',126).'2', '2.'.str_repeat('0',126).'3'],
            default => ['2.1000000000000001', '1.3000000000000001', '2.2000000000000001'],
        };
        foreach (array_keys($fields) as $i => $field) {
            $ref = 'h1_'.$field.'_'.$slot;
            $expected[$ref] = $case === 'padded' ? ['2.1','1.3','2.2'][$i] : $numbers[$i];
            $quotes[0][$fields[$field]] = $numbers[$i];
        }
        if ($case === 'near-tie') {
            $quotes[1]['tan'] = '2.1000000000000000';
            $expected['h2_win_odds_'.$slot] = '2.1';
        }
        $row->raw_payload = json_encode($quotes, JSON_FLAGS);
        if ($case === 'json-number') {
            foreach ($numbers as $n) $row->raw_payload = str_replace('"'.$n.'"', $n, $row->raw_payload);
        }
        $row->payload_hash = hash('sha256', $row->raw_payload);
        $before[$slot] = [$row->raw_payload, $row->payload_hash];
    }
    $snap = saveRace();
    verifyPrices($case, $expected, $snap, true);
    foreach (DB::$rows['baganriki_acquisition_batches'] as $row) {
        need([$row->raw_payload,$row->payload_hash] === $before[$row->slot], "$case raw mutation");
    }
    echo "PASS $case (all 6 slots, 3 fields, common, both saved roles and compressed transports)\n";
}

foreach (['rejected-committed', 'rejected-only', 'rejected-uncommitted', 'adopted',
          'legacy-null', 'legacy-absent', 'over-precision'] as $case) {
    prepareField();
    $first = DB::$rows['baganriki_acquisition_batches'][0];
    $next = clone $first;
    $next->validation_result = 'ADOPTED';
    $next->batch_id = 'later';
    $next->available_at = RACE_DATE.' 09:54:03.000000';
    if ($case !== 'rejected-only') DB::$rows['baganriki_acquisition_batches'][] = $next;
    $first->committed = $case === 'rejected-uncommitted' ? 0 : 1;
    if ($case !== 'legacy-absent') {
        $first->validation_result = match ($case) {
            'legacy-null'=>null, 'over-precision','adopted'=>'ADOPTED', default=>'REJECTED'
        };
    }
    $quotes = json_decode($first->raw_payload,true,512,JSON_THROW_ON_ERROR);
    $quotes[0]['tan'] = $case === 'over-precision' ? '2.'.str_repeat('1',128) : '02.10';
    $first->raw_payload = json_encode($quotes,JSON_FLAGS);
    $first->payload_hash = hash('sha256',$first->raw_payload);
    if ($case === 'rejected-only') {
        BaganrikiWorker::setTestNow(timeUs('09:55:05'));
        $r = app(AiController::class)->freezePredictionInput(RACE_DATE,5,'05',7,1,[],'PRODUCTION',false);
        need(!$r['ok'] && !DB::$rows['baganriki_snapshots'] && str_contains($r['reason'], 'ACQUISITION_REJECTED'), $case);
    } else {
        $early = in_array($case,['adopted','legacy-null','legacy-absent'],true);
        $snap = saveRace();
        verifyPrices($case, ['h1_win_odds_6' => $early ? '2.1' : '2'], $snap, false);
        $common = json_decode($snap->common_json,true,512,JSON_THROW_ON_ERROR);
        need($common['collection_audit'][6]['batch_id']===($early ? 'ordinary-six' : 'later'), "$case batch");
        need($common['collection_audit'][6]['payload_hash']===($early ? $first : $next)->payload_hash, "$case hash");
        $denied = array_values(array_filter(DB::$rows['baganriki_audit_events'],
            static fn ($event) => $event->kind === 'ACQUISITION_BATCH_REJECTED'));
        need(count($denied) === ($early ? 0 : 1), "$case audit count");
        if (!$early) {
            $rejected = json_decode($denied[0]->diagnostics, true, 512, JSON_THROW_ON_ERROR)['rejected'][0];
            need($rejected['batch_id'] === $first->batch_id && $rejected['code'] ===
                ($case === 'over-precision' ? 'ODDS_PRECISION_EXCEEDED' : 'ACQUISITION_REJECTED'), "$case audit reason");
        }
    }
    echo "PASS $case\n";
}
