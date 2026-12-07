<?php
// Every withdrawal subset in the same 14-runner field, after the publication is committed.
use App\Http\Controllers\Api\BaganrikiAnswer;

require_once dirname(__DIR__) . '/work/BaganrikiAnswer.php';

$quota = ['A'=>3, 'B'=>2, 'D'=>1];
$original = [1, 2, 3, 7, 8, 11];
$field = [];
foreach (range(1, 14) as $no) {
    $field[$no] = ['horse_no'=>$no, 'band'=>$no <= 6 ? 'A' : ($no <= 10 ? 'B' : 'D'), 'win_rank'=>$no];
}
$input = ['runners'=>array_reverse(array_values($field))];
$cases = 1 << count($field);
for ($mask = 0; $mask < $cases; ++$mask) {
    $withdrawn = $formal = $unselected = [];
    $available = $ownFormal = $ownFill = array_fill_keys(array_keys($quota), 0);
    foreach ($field as $no => $row) {
        if ($mask & (1 << ($no - 1))) {
            $withdrawn[] = $no;
            continue;
        }
        $band = $row['band'];
        ++$available[$band];
        if (in_array($no, $original, true)) {
            $formal[] = ['num'=>$no, 'band'=>$band];
            ++$ownFormal[$band];
        } else {
            $unselected[$no] = $band;
        }
    }
    $fill = BaganrikiAnswer::predictionFillRows($input, $quota, $formal, $withdrawn, [], true);
    foreach ($fill as $row) {
        $no = $row['num'];
        $band = $row['band'];
        $requested = $row['requested_band'];
        if (($unselected[$no] ?? null) !== $band || !isset($quota[$requested])) {
            throw new RuntimeException("Invalid, duplicate, formal or withdrawn reference in subset $mask");
        }
        unset($unselected[$no]);
        if ($requested === $band) {
            ++$ownFill[$band];
        }
    }
    foreach ($quota as $band => $slots) {
        if ($ownFormal[$band] + $ownFill[$band] !== min($slots, $available[$band])) {
            throw new RuntimeException("An available $band runner lost its own slot in subset $mask");
        }
    }
    // B and D may lend to each other or A. A runners can fill only A slots.
    $possible = min(array_sum($quota), min($available['A'], $quota['A']) + $available['B'] + $available['D']);
    if (count($fill) + count($formal) !== $possible) {
        throw new RuntimeException("Wrong total after transfers in subset $mask");
    }
}
echo "PASS: $cases withdrawal subsets, own-band priority, unique active references and attainable totals\n";
