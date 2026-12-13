<?php
declare(strict_types=1);
use App\Support\Baganriki\Bands621;
require_once __DIR__ . '/Bands621.php';

// verify_all.py が作成した試験専用のデータを1行ずつ照合する。
if (PHP_SAPI !== 'cli') exit(1);
$merge = ($argv[1] ?? null) === '--merge';
$count = 0;
while (($line = fgets(STDIN)) !== false) {
    $case = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
    if ($merge) {
        [$runners, $active, $result, $mode] = $case;
        Bands621::checkMerge($runners, $active, $result);
        Bands621::checkMerge($runners, $active, $result, $mode);
    } else {
        [$input, $normal, $recovery] = $case;
        Bands621::checkReply($input, $normal);
        Bands621::checkRecovery($input, $recovery);
    }
    ++$count;
}
echo $count, PHP_EOL;
