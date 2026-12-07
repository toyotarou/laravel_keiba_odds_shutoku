<?php
use App\Http\Controllers\Api\{BaganrikiAcquisition, BaganrikiCandidateSelection, BaganrikiDispatch, BaganrikiWorker};
$release=realpath($argv[1]);
require $release.'/regressions/main/helpers.php';
setupCase('2.10');
$r24=BaganrikiAcquisition::STRICT_MARKET_VERSION;
$revision='SCORE7_YELLOW_V2_20261201_24';
$active = BaganrikiDispatch::activeRevision();
$messages = [];
foreach (['1st','2nd'] as $role) {
    $normal = BaganrikiDispatch::system($role,'FULL',$active);
    try {
        BaganrikiDispatch::system($role,'FULL',$revision);
        $r24State='RESOLVED';
    } catch (InvalidArgumentException $e) { $r24State=$e->getMessage(); }
    $messages[$role]=['current_bytes'=>strlen($normal),'r24_revision'=>$r24State];
}
$result=checkFreeze('09:55:05');
if (!$result['ok']) { throw new RuntimeException(json_encode($result, JSON_FLAGS)); }
$snapshot=DB::$rows['baganriki_snapshots'][0];
$roles=[];
foreach (['1st','2nd'] as $role) {
    $stored=json_decode($snapshot->{'input_json_'.$role},true,flags: JSON_THROW_ON_ERROR);
    $roles[$role]=['release'=>$stored['prompt_version'],'schema'=>$stored['schema_version'],
        'expected_v01'=>array_key_exists('expected_v01',$stored),'yellow_expected_v2'=>array_key_exists('yellow_expected_v2',$stored)];
}
$cfg=json_decode(file_get_contents($release.'/project/storage/app/baganriki/prompts/expected/config/contract.json'),true,flags:JSON_THROW_ON_ERROR);
$schemas=[];
foreach (['input','output','recovery'] as $kind) {
    $schema=json_decode(file_get_contents($release.'/project/storage/app/baganriki/prompts/expected/schemas/'.$kind.'_schema.json'),true,flags:JSON_THROW_ON_ERROR);
    $schemas[$kind]=$schema['properties']['prompt_version']['const'];
}
echo json_encode(['flag'=>getenv('RECHECK_FORCE_VERSION'),'snapshot_version'=>$snapshot->release_version,'roles'=>$roles,
    'configured_prompt_version'=>$cfg['prompt_version'],'schema_prompt_versions'=>$schemas,'active_text_revision'=>$active,'archived_text_revision_count'=>count($cfg['archived_text_revisions']),
    'r24_is_active_or_archived'=>($active===$revision || isset($cfg['archived_text_revisions'][$revision])),
    'r24_recognized_by_worker'=>BaganrikiWorker::isExpectedSnapshot((object)['release_version'=>$r24]),'system_resolution'=>$messages],JSON_FLAGS),PHP_EOL;
