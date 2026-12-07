<?php
use App\Http\Controllers\Api\{AiController,BaganrikiWorker};
require __DIR__.'/fixture.php';
function setupCase($value) {
    prepareField();
    foreach(['baganriki_ai_attempts','baganriki_publications','baganriki_publication_intents','baganriki_validation_results'] as $name) DB::$rows[$name]=[];
    setQuote($value);
}
function setQuote($value) {
    $row=DB::$rows['baganriki_acquisition_batches'][0];
    $q=json_decode($row->raw_payload,true);
    $q[0]['tan']=$value;
    $row->validation_result='ADOPTED';
    $row->raw_payload=json_encode($q,JSON_FLAGS);
    $row->payload_hash=hash('sha256',$row->raw_payload);
}
function checkFreeze($time) {
    BaganrikiWorker::setTestNow(timeUs($time));
    return app(AiController::class)->freezePredictionInput(RACE_DATE,5,'05',7,1,[],'PRODUCTION',false);
}
