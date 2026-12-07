<?php
// Compare frozen allocation, live cancellation and persisted-publication readout with
// independent expectations for every field size, confirmed mode, and single withdrawal.
namespace App\Http\Controllers { class Controller {} }
namespace App\Http\Controllers\Api {
    class BaganrikiExpectedFiles {
        public static function path(string $name): string { return dirname(__DIR__).'/work/'.basename($name); }
    }
}
namespace {
use App\Http\Controllers\Api\{BaganrikiAllocation, BaganrikiPublishedRead, BaganrikiRanking};

spl_autoload_register(static function (string $class): void {
    $file = dirname(__DIR__).'/work/'.basename(str_replace('\\','/',$class)).'.php';
    if (is_file($file)) { require_once $file; }
});

function checkAllocation(mixed $actual, mixed $want, string $case): void {
    if ($actual !== $want) {
        throw new RuntimeException($case.': expected '.json_encode($want).', got '.json_encode($actual));
    }
}

function expectedAllocation(string $mode, array $bands): array {
    // Number of remaining horses 0..18, independent of their frozen popularity bands.
    $targets = [0,1,2,3,4,4,4,4,4,5,5,5,5,5,6,6,7,7,7];
    $target = $targets[count($bands)];
    if ($target === 0) { return [0,null]; }
    $table = [
        'FIRM'     => [4=>[3,1,0],5=>[4,1,0],6=>[4,2,0],7=>[5,2,0]],
        'MIXED'    => [4=>[2,2,0],5=>[3,2,0],6=>[3,2,1],7=>[3,3,1]],
        'VOLATILE' => [4=>[2,1,1],5=>[2,2,1],6=>[3,2,1],7=>[3,3,1]],
    ];
    [$a,$b,$d] = $table[$mode][$target] ?? [$target,0,0];
    $cap = array_count_values($bands) + ['A'=>0,'B'=>0,'D'=>0];
    // With at most one scratch, A has enough capacity for the original A slots plus
    // the seats left after B/D have first used each other's spare capacity.
    $activeB = min($cap['B'], $b + max(0,$d-$cap['D']));
    $activeD = min($cap['D'], $d + max(0,$b-$cap['B']));
    $activeA = $target-$activeB-$activeD;
    if ($activeA < $a || $activeA > $cap['A']) { throw new LogicException('A capacity assumption'); }
    return [$target, ['A'=>$activeA,'B'=>$activeB,'D'=>$activeD]];
}

$cases = 0;
foreach (range(1,18) as $n) {
    $roster = $runners = $byHorse = [];
    foreach (range(1,$n) as $rank) {
        $horse = 19-$rank; // Deliberately distinct from popularity, with gaps for smaller fields.
        $band = $rank<=6 ? 'A' : ($rank<=10 ? 'B' : 'D');
        $roster[] = $horse;
        $runners[] = ['horse_no'=>$horse, 'win_rank'=>$rank, 'band'=>$band];
        $byHorse[$horse] = $band;
    }
    foreach (['FIRM','MIXED','VOLATILE'] as $mode) {
        [$target,$quota] = expectedAllocation($mode,$byHorse);
        $freeze = BaganrikiAllocation::v04Allocation($n,['allocation_mode'=>$mode]);
        $quota2 = $quota;
        $quota2['A'] -= max(0,$target-5);
        checkAllocation([$freeze['target_count'],$freeze['quota'],$freeze['quota_2nd']], [$target,$quota,$quota2], "Frozen {$n} {$mode}");
        checkAllocation([array_sum($quota),array_sum($quota2)], [min(7,$target),min(5,$target)], 'Frozen role caps');
        $frozen = ['N'=>$n, 'runners'=>$runners, 'allocation_mode'=>$mode, 'selection_enabled'=>true,
                   'target_count'=>$target, 'quota'=>$quota];
        foreach (array_merge([null],$roster) as $scratched) {
            $withdrawn = $scratched === null ? [] : [$scratched];
            $survivors = array_diff_key($byHorse,array_flip($withdrawn));
            [$liveTarget,$liveQuota] = expectedAllocation($mode,$survivors);
            $case = "Field {$n}, mode {$mode}, scratch ".json_encode($withdrawn);
            $computed = BaganrikiRanking::afterCancellation($byHorse,$withdrawn,$quota,$mode);
            checkAllocation([$computed['active_count'],$computed['target_count'],$computed['live_quota']], [count($survivors),$liveTarget,$liveQuota], $case.' writer');
            $stored = BaganrikiPublishedRead::allocation($frozen,$roster,$withdrawn);
            checkAllocation([$stored['active_count'],$stored['target_count'],$stored['quota'],$stored['prediction_target'],$stored['prediction_quota']],
                            [count($survivors),$liveTarget,$liveQuota,$target,$quota], $case.' reader');
            $cases++;
        }
    }
}
checkAllocation($cases,567,'Full matrix');
echo "PASS allocation: 567 field/mode/withdrawal combinations, role caps, live and frozen publication quotas\n";
}
