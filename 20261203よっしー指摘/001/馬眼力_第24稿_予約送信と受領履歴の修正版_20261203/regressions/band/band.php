<?php
require __DIR__ . '/publish_case.php';

foreach (['later-only','rejected-committed','rejected-uncommitted','adopted','rejected-bad-hash','padded-and-rejected'] as $case) {
    prepareField();
    $rows = &DB::$rows['baganriki_acquisition_batches'];
    $first = $rows[0];
    $later = clone $first;
    $later->batch_id = 'later-valid-at-five';
    $later->available_at = RACE_DATE . ' 09:54:03.000000';
    $later->validation_result = 'ADOPTED';
    if ($case==='padded-and-rejected') {
        $values=json_decode($later->raw_payload,true);
        $values[3]['tan']='05.0000';
        $later->raw_payload=json_encode($values,JSON_FLAGS);
        $later->payload_hash=hash('sha256',$later->raw_payload);
    }
    $rows[] = $later;
    $quotes = json_decode($first->raw_payload, true);
    $quotes[3]['tan'] = '50.0';
    $first->raw_payload = json_encode($quotes, JSON_FLAGS);
    $first->payload_hash = $case === 'rejected-bad-hash' ? str_repeat('0',64) : hash('sha256', $first->raw_payload);
    $first->batch_id = 'earlier-at-fifty';
    $first->validation_result = $case === 'adopted' ? 'ADOPTED' : 'REJECTED';
    $first->rejection_reason = $case === 'adopted' ? null : 'Rejected at acquisition';
    $first->committed = $case === 'rejected-uncommitted' ? 0 : 1;
    if ($case === 'later-only') array_shift($rows);
    unset($rows);
    publishForCase($case);
}
