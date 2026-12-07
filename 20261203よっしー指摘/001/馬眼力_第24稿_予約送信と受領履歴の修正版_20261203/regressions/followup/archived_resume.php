<?php
use App\Http\Controllers\Api\{AiController,BaganrikiJson,BaganrikiPrompt};
require $argv[1].'/regressions/main/isolation/fixture.php';
$dirs = glob($argv[2].'/*', GLOB_ONLYDIR);
if (count($dirs)!==15) { throw new RuntimeException('Expected 15 original race pairs'); }
$controller = app(AiController::class);
$counts = [];
foreach ($dirs as $index=>$dir) {
    $first = file_get_contents($dir.'/00_frozen_input_1st.json');
    $second = file_get_contents($dir.'/00_frozen_input_2nd.json');
    $other = file_get_contents($dirs[($index+1)%count($dirs)].'/00_frozen_input_2nd.json');
    $parsed = BaganrikiJson::decode($first);
    if (!$parsed['ok']) { throw new RuntimeException('Cannot decode archive'); }
    $wire = $parsed['value'];
    $raceId = basename($dir);
    if ($wire['race_id']!==$raceId) { throw new RuntimeException('Archive name/ID mismatch'); }
    $snap = (object)['id'=>1, 'generation'=>0, 'race_id'=>$raceId, 'release_version'=>$wire['prompt_version'],
        'snapshot_hash'=>$wire['snapshot_hash'], 'input_json_1st'=>$first, 'input_json_2nd'=>$second];
    foreach (BaganrikiPrompt::HASH_EXCLUDE as $key) { unset($wire[$key]); }
    $snap->common_json = BaganrikiJson::encode($wire,$parsed['map']);
    if (hash('sha256',$snap->common_json)!==$snap->snapshot_hash) { throw new RuntimeException('Archive seal mismatch'); }
    [$date,$meeting,$venue,$day,$number] = explode('-',$raceId);
    $ymd=substr($date,0,4).'-'.substr($date,4,2).'-'.substr($date,6,2);
    foreach (['original','adjacent-race','opposite-role','changed-common','restored'] as $case) {
        $row = clone $snap;
        if ($case==='adjacent-race') { $row->input_json_2nd = $other; }
        if ($case==='opposite-role') { $row->input_json_2nd = $first; }
        if ($case==='changed-common') { $row->common_json .= ' '; }
        DB::$rows = ['baganriki_snapshots'=>[$row]];
        $before = serialize(DB::$rows);
        $result = $controller->resumePredictionFreeze($ymd,$meeting,$venue,$day,$number);
        $valid = in_array($case,['original','restored'],true);
        if ($result['ran'] || $result['code']!==($valid?'ALREADY':'INVALID_SAVED_INPUT')
            || $result['snapshot_hash']!==($valid?$snap->snapshot_hash:null) || $before!==serialize(DB::$rows)) {
            throw new RuntimeException("$raceId $case ".json_encode($result,JSON_UNESCAPED_UNICODE));
        }
        $counts[$case] = ($counts[$case] ?? 0)+1;
    }
}
echo json_encode($counts),PHP_EOL;
echo 'PASS 15 original race pairs, 75 resume decisions, all stored inputs preserved',PHP_EOL;
