<?php
use App\Http\Controllers\Api\{AiController,BaganrikiCandidateSelection,BaganrikiPrompt};
require __DIR__.'/helpers.php';
setupCase('2.10');
$r=checkFreeze('09:55:05');
$w2=AiController::expectedEnabled();
$row=DB::$rows['baganriki_race_runs'][0];
if ($r['ok']===$w2 || $row->release_version!==($w2?BaganrikiCandidateSelection::VERSION:BaganrikiPrompt::PROMPT_VERSION)
    || ($w2 && ($row->invalid_code!=='EXPECTED_INPUT_INVALID' || !str_contains($row->invalid_reason,'EXPECTED_SYSTEM_VERSION')))) {
    throw new RuntimeException('failed release does not correspond to the requested contract');
}
echo "PASS #14 wrong W2 contract, ".($w2?'W2':'W1')."\n";
