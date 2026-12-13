<?php
declare(strict_types=1);
// php checks26/check_php26.php 展開先
// 空白・不可視文字だけの出典と正式判定を拒否し、正常な値は原文のまま保つ。
use App\Support\Baganriki\Bands621 as Check26;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks/check_mode_copy15.php';
ob_end_clean();

$counts26 = ['valid'=>0, 'source_ref'=>0, 'field'=>0, 'mode'=>0, 'mode_status'=>0];
$failed26 = [];
function probe26(string $key, callable $call, ?string $error = null): void {
    global $counts26, $failed26;
    $got = null;
    try { $call(); }
    catch (InvalidArgumentException $e) { $got = $e->getMessage(); }
    if ($got !== $error) $failed26[$key] = ($failed26[$key] ?? 0) + 1;
    else ++$counts26[$key];
}
function source26(string $ref, string $field, bool $explicit, string $category): void {
    $entry = ['s'=>6, 'v'=>'3.2'];
    if ($explicit) $entry['f'] = $field;
    $dict = ['entries'=>[$ref=>$entry]];
    $fields = [$ref=>$field];
    $before = serialize([$dict,$fields]);
    probe26($category, function () use ($ref, $field, $dict, $fields, $category) {
        $out = Check26::prepareSourceDict($dict, $fields);
        if ($category === 'valid') {
            $expected = $dict;
            $expected['entries'][$ref]['f'] = $field;
            if ($out !== $expected || Check26::prepareSourceDict($out, $fields) !== $expected) {
                throw new RuntimeException('出典名または元値を変更');
            }
        }
    }, $category === 'valid' ? null : 'BANDS621_SOURCE_FIELD');
    if ($before !== serialize([$dict,$fields])) throw new RuntimeException('出典原本を変更');
}

$blanks26 = ['', ' ', "\t\r\n", "\f", "\u{3000}", "\u{00A0}", "\u{200B}", "\u{FEFF}",
             "\u{2060}", "\u{2800}", "\u{3099}", "\u{3164}", " \u{00AD}\u{3000}\u{FE0F}"];
foreach ([true,false] as $explicit) {
    foreach ($blanks26 as $bad) {
        source26($bad, 'win', $explicit, 'source_ref');
        source26('h1_win_6', $bad, $explicit, 'field');
    }
    // 原本が明示した有効な名前は記号、前後の空白、結合文字も含めて保持。
    foreach (['0', '能力', "か\u{3099}", " \u{200B}勝率\u{3000}", 'odds_gap_pct_21_6'] as $field) {
        source26("h1_出典_6", $field, $explicit, 'valid');
    }
    source26(" \u{200B}参照\u{3000}", 'win', $explicit, 'valid');
}
foreach (['1st','2nd'] as $role) foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $status) {
    [$f,$r] = modeFixture15($role, $status);
    probe26('valid', fn()=>Check26::checkReply($f, $r));
    foreach (['mode','mode_status'] as $key) foreach ($blanks26 as $bad) {
        $f2 = array_replace($f, [$key=>$bad]);
        $r2 = array_replace($r, [$key=>$bad]);
        $before = serialize([$f2,$r2]);
        probe26($key, fn()=>Check26::checkReply($f2, $r2), 'BANDS621_'.strtoupper($key));
        if ($before !== serialize([$f2,$r2])) throw new RuntimeException('凍結入力・回答を変更');
    }
}
echo '期待どおり ',json_encode($counts26),PHP_EOL;
if ($failed26) {
    echo '判定不一致 ',json_encode($failed26),PHP_EOL;
    exit(1);
}
echo '1st出典・両役の正式判定と状態　合格',PHP_EOL;
