<?php
use App\Http\Controllers\Api\{AiController, BaganrikiJson, BaganrikiWorker};
require __DIR__.'/w2_fixture.php';
$cases = require __DIR__.'/cases.php';
$roleVersion = getenv('RECEIPT_LEGACY_W1') === '1' ? 'W1' : 'W2';

foreach ($cases as $label => [$token,$price,$code]) {
    // An invalid earliest candidate also needs a specific reason when there is no replacement or saved snapshot.
    foreach ($code === null ? [true] : [true,false] as $hasLater) {
        prepareField();
        $first = DB::$rows['baganriki_acquisition_batches'][0];
        $next = clone $first;
        $next->batch_id = 'later';
        $next->available_at = RACE_DATE.' 09:54:03.000000';
        if ($hasLater) DB::$rows['baganriki_acquisition_batches'][] = $next;
        $rows = json_decode($first->raw_payload,true,512,JSON_THROW_ON_ERROR);
        $rows[0]['fuku_min'] = 'TOKEN_SLOT';
        $first->raw_payload = str_replace('"TOKEN_SLOT"',$token,json_encode($rows,JSON_FLAGS));
        $first->payload_hash = hash('sha256',$first->raw_payload);
        $raw = $first->raw_payload;
        BaganrikiWorker::setTestNow(timeUs('09:55:05'));
        $r = app(AiController::class)->freezePredictionInput(RACE_DATE,5,'05',7,1,[],'PRODUCTION',false);
        $snapshots = DB::$rows['baganriki_snapshots'];
        if (!$hasLater) {
            if ($r['ok'] || $snapshots || !str_contains($r['reason'],$code) || !str_contains($r['reason'],$first->batch_id)) {
                throw new RuntimeException("$roleVersion $label no-replacement diagnostic ".json_encode($r,JSON_FLAGS));
            }
        } else {
            if (!$r['ok'] || count($snapshots)!==1) throw new RuntimeException("$roleVersion $label expected saved snapshot");
            $chosen = $code === null ? $first : $next;
            $ref = 'h1_place_min_6';
            $path = BaganrikiJson::pathKey(['source_registry',$ref,'value']);
            foreach (['common_json','input_json_1st','input_json_2nd'] as $column) {
                $d = BaganrikiJson::decode($snapshots[0]->$column);
                $a = $d['value']['collection_audit'][6];
                $n = $d['map']['num'][$path]['decimal'] ?? null;
                if (!$d['ok'] || $a['batch_id']!==$chosen->batch_id || $a['payload_hash']!==$chosen->payload_hash ||
                    $n!==$price || isset($d['value']['source_registry'][$ref])!==($price!==null)) {
                    throw new RuntimeException("$roleVersion $label $column price, type or selected candidate");
                }
            }
            $audits = [];
            foreach (DB::$rows['baganriki_audit_events'] as $event) {
                if ($event->kind === 'ACQUISITION_BATCH_REJECTED') {
                    foreach (json_decode($event->diagnostics,true,512,JSON_THROW_ON_ERROR)['rejected'] as $b) {
                        $audits[] = [$b['slot'],$b['batch_id'],$b['code']];
                    }
                }
            }
            if ($audits !== ($code === null ? [] : [[6,$first->batch_id,$code]])) {
                throw new RuntimeException("$roleVersion $label expected rejection ".json_encode($code).', got '.json_encode($audits));
            }
        }
        if ($first->raw_payload!==$raw || $first->payload_hash!==hash('sha256',$raw)) throw new RuntimeException('Input mutated');
        echo "PASS $roleVersion $label ".($hasLater ? 'with reserve' : 'without reserve')."\n";
    }
}
