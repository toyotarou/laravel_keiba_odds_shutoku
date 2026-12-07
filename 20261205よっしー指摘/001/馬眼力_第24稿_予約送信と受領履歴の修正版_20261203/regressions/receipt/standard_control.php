<?php
namespace App\Http\Controllers\Api {
    function gettimeofday(): array { return ['sec'=>1_800_000_000,'usec'=>0]; }
}
namespace {
    use App\Http\Controllers\Api\{AiController, BaganrikiWorker};
    require __DIR__.'/w2_fixture.php';
    prepareField();
    BaganrikiWorker::setTestNow(timeUs('09:55:05'));
    $result = app(AiController::class)->freezePredictionInput(RACE_DATE,5,'05',7,1,[],'PRODUCTION',false);
    if (!$result['ok']) throw new \RuntimeException(json_encode($result, JSON_FLAGS));
    $snap = DB::$rows['baganriki_snapshots'][0];
    echo json_encode([$snap->snapshot_hash,hash('sha256',$snap->input_json_1st),hash('sha256',$snap->input_json_2nd)])."\n";
}
