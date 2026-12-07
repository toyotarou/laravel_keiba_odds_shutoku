<?php

use App\Http\Controllers\Api\BaganrikiPublishedRead;

spl_autoload_register(static function (string $class): void {
    $file = dirname(__DIR__).'/work/'.basename(str_replace('\\', '/', $class)).'.php';
    if (is_file($file)) { require_once $file; }
});

$read = new ReflectionMethod(BaganrikiPublishedRead::class, 'publicationSummary');
if (PHP_VERSION_ID < 80100) {
    $read->setAccessible(true);
}
$quota = ['A'=>3, 'B'=>2, 'D'=>1];
$owners = [6=>'A', 1=>'A', 4=>'A', 9=>'B', 18=>'D', 16=>'D'];
$allocation = ['prediction_quota'=>$quota, 'quota'=>$quota, 'active_count'=>14,
               'prediction_target'=>6, 'target_count'=>6];
$run = static function (int $horse, bool $display) use ($read, $quota, $allocation, $owners): array {
    $evidence = ['fill'=>[['horse_no'=>$horse, 'requested'=>'B', 'actual'=>'D']],
                 'shortfalls'=>[], 'actual_quota'=>['A'=>3, 'B'=>1, 'D'=>2]];
    $pub = (object)['publication_quota'=>json_encode($quota), 'evidence'=>json_encode($evidence)];
    $read->invoke(null, $pub, $allocation, [], $owners, null, $display);
    return json_decode($pub->evidence, true, 512, JSON_THROW_ON_ERROR);
};
foreach ([false,true] as $display) {
    $data = $run(16, $display);
    if (isset($data['fill_source']) || $data['fill'][0]['horse_no'] !== 16) {
        throw new RuntimeException('Valid annotation changed');
    }
}
$fixed = $run(18, true);
if ($fixed['fill'][0]['horse_no'] !== 16 || !isset($fixed['fill_source'])) {
    throw new RuntimeException('Incorrect transfer label on history read');
}
try {
    $run(18, false);
    throw new RuntimeException('Incorrect transfer accepted as verified source');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() !== 'PUBLICATION_DATA_INVALID') { throw $error; }
}
echo "PASS: direct and transferred horses verified in publication order\n";
