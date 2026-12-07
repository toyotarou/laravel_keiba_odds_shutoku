<?php
use App\Http\Controllers\Api\{AiController, BaganrikiJson, BaganrikiWorker};
require __DIR__.'/w2_fixture.php';

$release = getenv('RECEIPT_LEGACY_W1') === '1' ? 'W1' : 'W2';
$cases = [
    ['129-digit integer',str_repeat('7',129),'later','1.2'],
    ['129 fractional digits','2.'.str_repeat('1',129),'later','1.2'],
    ['positive below supported scale','0.'.str_repeat('0',128).'1','later','1.2'],
    ['129 significant digits','2.'.str_repeat('1',128),'later','1.2'],
    ['padding at both ends',str_repeat('0',185).'1.30'.str_repeat('0',195),'ordinary-six','1.3'],
    ['128 normalized digits',str_repeat('0',185).'1.'.str_repeat('2',127).str_repeat('0',135),'ordinary-six','1.'.str_repeat('2',127)],
    ['optional missing',null,'ordinary-six',null],
    ['optional unrelated','---','ordinary-six',null],
    ['optional withdrawal marker','取消','ordinary-six',null],
    ['optional exclusion marker','除外','ordinary-six',null],
    ['optional boolean',false,'ordinary-six',null],
    ['optional all-zero decimal','000.000','ordinary-six',null],
    ['legacy positive below one',str_repeat('0',190).'.90'.str_repeat('0',180),'ordinary-six','0.9'],
];
foreach ($cases as [$label,$rawValue,$expectedBatch,$expectedQuote]) {
    prepareField();
    $first = DB::$rows['baganriki_acquisition_batches'][0];
    $next = clone $first;
    $next->batch_id = 'later';
    $next->available_at = RACE_DATE.' 09:54:03.000000';
    DB::$rows['baganriki_acquisition_batches'][] = $next;
    $quotes = json_decode($first->raw_payload,true,512,JSON_THROW_ON_ERROR);
    $quotes[0]['fuku_min'] = $rawValue;
    $first->raw_payload = json_encode($quotes,JSON_FLAGS);
    $first->payload_hash = hash('sha256',$first->raw_payload);
    BaganrikiWorker::setTestNow(timeUs('09:55:05'));
    $r = app(AiController::class)->freezePredictionInput(RACE_DATE,5,'05',7,1,[],'PRODUCTION',false);
    if (!$r['ok'] || count(DB::$rows['baganriki_snapshots'])!==1) throw new RuntimeException("$release $label ".json_encode($r));
    $snap = DB::$rows['baganriki_snapshots'][0];
    if (hash('sha256',$snap->common_json)!==$snap->snapshot_hash) throw new RuntimeException("$release $label hash");
    foreach (['common_json','input_json_1st','input_json_2nd'] as $column) {
        $d = BaganrikiJson::decode($snap->$column);
        $priceId = 'h1_place_min_6';
        $path = BaganrikiJson::pathKey(['source_registry',$priceId,'value']);
        $number = $d['map']['num'][$path]['decimal'] ?? null;
        $audit = $d['value']['collection_audit'][6];
        if ($audit['batch_id'] !== $expectedBatch || $number !== $expectedQuote ||
            isset($d['value']['source_registry'][$priceId]) !== ($expectedQuote !== null) ||
            $audit['payload_hash'] !== ($expectedBatch==='later' ? $next : $first)->payload_hash) {
            throw new RuntimeException("$release $label $column wrong source");
        }
    }
    $codes = [];
    foreach (DB::$rows['baganriki_audit_events'] as $event) {
        if ($event->kind !== 'ACQUISITION_BATCH_REJECTED') continue;
        $codes = array_column(json_decode($event->diagnostics,true,512,JSON_THROW_ON_ERROR)['rejected'],'code');
    }
    if ($codes !== ($expectedBatch==='later' ? ['ODDS_PRECISION_EXCEEDED'] : [])) throw new RuntimeException("$release $label rejection audit");
    echo "PASS $release $label\n";
}
