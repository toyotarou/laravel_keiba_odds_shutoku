<?php
declare(strict_types=1);
// 種別を1stの辞書・2ndの表で既定値にした場合と、明示した場合の観測上限を比較する。
use App\Support\Baganriki\Bands621 as Guard44;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/checks38/regression.php';
$checked = $diff = 0;
$failures = [];
function probe44(string $name, string $method, array $args, string $expected): void {
    global $checked, $diff, $failures;
    $args[] = true;
    $before = serialize($args);
    try { Guard44::$method(...$args); $actual = 'OK'; }
    catch (InvalidArgumentException $e) { $actual = $e->getMessage(); }
    if (serialize($args) !== $before) throw new RuntimeException('原本変化 '.$name);
    ++$checked;
    if ($actual !== $expected) {
        ++$diff;
        $failures["$name 期待=$expected 実際=$actual"][] = $method;
    }
}
$cut = '2026-12-13T15:06:00+09:00';
$late = '2026-12-13T06:06:00.000000001Z';
$blocked = 'BANDS621_SOURCE_OBSERVED_AFTER_FREEZE';
foreach (['w7','t7','p7','u7','r7','placeRank'] as $ref) {
    foreach ([
        ['上限直前','2026-12-13T06:05:59.999999999Z',$cut,'OK'],
        ['上限ちょうど','2026-12-13T06:06:00Z',$cut,'OK'],
        ['観測だけ超過',$late,$cut,$blocked],
        ['利用時刻なし',$late,null,$blocked],
        ['利用時刻超過',$cut,$late,'BANDS621_SOURCE_AFTER_FREEZE'],
        ['観測不正','2026-12-13T15:06:60+09:00',$cut,'BANDS621_SOURCE_TIME'],
    ] as [$name,$o,$a,$expected]) {
        [$first,$out1,$rec1] = sample37('1st','complete');
        [$second,$out2,$rec2] = sample37('2nd','complete');
        $d = &$first['source_dict'];
        $t = &$second['source_table'];
        if ($ref === 'placeRank') {
            $d['entries'][$ref] = ['f'=>'place_rank'] + $d['entries']['r7'];
            $line = $t['rows'][array_search('r7',array_column($t['rows'],0),true)];
            $line[0] = $ref; $line[1] = 'place_rank'; $t['rows'][] = $line;
        }
        $d['time_dict'] = $t['time_dict'] = [$o];
        $d['entries'][$ref]['o'] = 0;
        $d['entries'][$ref]['a'] = $a;
        $cols = array_flip($t['columns']);
        $index = array_search($ref,array_column($t['rows'],0),true);
        $t['rows'][$index][$cols['observed_at']] = 0;
        $t['rows'][$index][$cols['available_at']] = $a;
        // 同じ field には同じ種別が割り当てられた合成例。
        foreach ($d['entries'] as $key=>$entry) {
            $d['field_defaults'][$entry['f']]['source_kind'] = $entry['source_kind'];
            unset($d['entries'][$key]['source_kind']);
        }
        $t['field_defaults'] = $d['field_defaults'];
        array_splice($t['columns'],$cols['source_kind'],1);
        foreach (array_keys($t['rows']) as $n) array_splice($t['rows'][$n],$cols['source_kind'],1);
        unset($d,$t);
        foreach ([[$first,$out1,$rec1],[$second,$out2,$rec2]] as [$f,$out,$rec]) {
            $case = "$ref $name ".$f['ai_role'];
            probe44($case,'checkYellowInput',[$f],$expected);
            probe44($case,'checkReply',[$f,$out],$expected);
            probe44($case,'checkRecovery',[$f,$rec],$expected);
        }
        probe44("$ref $name",'checkFrozenPair',[$first,$second],$expected);
    }
}
// 既定値のRAWで行の明示値・nullを置換しない。単独検査と両役照合で確認。
foreach ([null,'DERIVED','RAW'] as $kind) {
    [$x] = sample37('1st','complete');
    [$y] = sample37('2nd','complete');
    $x['source_dict']['field_defaults']['win_odds']['source_kind'] = 'RAW';
    $y['source_table']['field_defaults']['win_odds']['source_kind'] = 'RAW';
    $i = array_search('w7',array_column($y['source_table']['rows'],0),true);
    $cols = array_flip($y['source_table']['columns']);
    $x['source_dict']['entries']['w7']['source_kind'] = $y['source_table']['rows'][$i][$cols['source_kind']] = $kind;
    $x['source_dict']['entries']['w7']['o'] = $y['source_table']['rows'][$i][$cols['observed_at']] = $late;
    $expected = $kind === 'RAW' ? $blocked : 'OK';
    foreach ([$x,$y] as $f) probe44('明示値','checkYellowInput',[$f],$expected);
    probe44('明示値','checkFrozenPair',[$x,$y],$expected);
}
foreach ($failures as $name=>$methods) echo "$name ".implode(',',$methods)."\n";
echo "実測の既定値と凍結時刻 判定 $checked 不一致 $diff\n";
exit((int)($diff !== 0 || $checked !== 261));
