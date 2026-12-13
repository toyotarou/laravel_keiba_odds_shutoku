<?php
declare(strict_types=1);
use App\Support\Baganriki\Bands621 as C;
if (PHP_SAPI !== 'cli') exit(1);
require_once ($argv[1] ?? dirname(__DIR__)) . '/php/Bands621.php';
$good = $bad = 0;
function verify8(callable $test, ?string $reason = null): void
{
    global $good, $bad;
    try {
        $test();
    } catch (InvalidArgumentException $ex) {
        if ($reason === null || $ex->getMessage() !== 'BANDS621_'.$reason) throw $ex;
        ++$bad;
        return;
    }
    if ($reason !== null) throw new RuntimeException('検出漏れ '.$reason);
    ++$good;
}
function same8($a, $b): void
{
    if ($a !== $b) throw new RuntimeException('出典の復元または原本の保持に失敗');
}
$fields = [];
$original = ['race_id'=>'test8', 'entries'=>[], 'field_defaults'=>[]];
foreach (range(1,18) as $h) {
    $fields["h{$h}_odds_gap_pct_21_6"] = 'odds_gap_pct_21_6';
    $fields["h{$h}_win_6"] = 'win';
    $fields["h{$h}_odds_gap_pct_21_6_6"] = 'odds_gap_pct_21_6';
    $fields["h{$h}_win_16"] = 'win_16';
}
foreach ($fields as $ref=>$name) {
    $original['entries'][$ref] = ['s'=>6,'v'=>'0.1','p'=>['source']];
}
$original['entries']['h1_no_slot_6'] = ['v'=>10];
$fields['h1_no_slot_6'] = 'no_slot_6';
$original['entries']['pair1'] = ['s'=>6,'f'=>'proper','v'=>null];
$fields['pair1'] = 'proper';
$before = serialize($original);
$prepared = C::prepareSourceDict($original,$fields);
same8($before,serialize($original));
same8($prepared,C::prepareSourceDict($prepared,$fields));
foreach ($fields as $ref=>$field) {
    $expected = $original['entries'][$ref];
    if (preg_match('/^h[0-9]+_odds_gap_pct_21_6$/D', $ref)) $expected['f'] = 'odds_gap_pct_21_6';
    same8($expected,$prepared['entries'][$ref]);
}
$ref='h10_odds_gap_pct_21_6';
foreach ([['s'=>'6','v'=>'0.1'],['s'=>false],['f'=>'odds_gap_pct_21'],['f'=>null]] as $i=>$entry) {
    $copy=$original;
    $copy['entries'][$ref]=$entry;
    verify8(fn()=>C::prepareSourceDict($copy,$fields),$i<2?'SOURCE_SLOT':'SOURCE_FIELD');
}
$incomplete=$fields;
unset($incomplete[$ref]);
verify8(fn()=>C::prepareSourceDict($original,$incomplete),'SOURCE_SET');
$incomplete['other']='odds_gap_pct_21_6';
verify8(fn()=>C::prepareSourceDict($original,$incomplete),'SOURCE_FIELD');
same8($before,serialize($original));
echo "1st圧縮辞書の出典", count($fields), "件、原本保持・再適用・不整合", $bad, "件の拒否　合格", PHP_EOL;

$good = $bad = 0;
$active=range(1,18);
$runners=[];
foreach ($active as $h) $runners[]=['horse_no'=>$h,'win_rank'=>$h,'band'=>C::band($h)];
function merge8(array $row, ?string $err=null): void {
    global $active,$runners;
    $backup = serialize([$runners,$active,$row]);
    verify8(fn()=>C::checkMerge($runners,$active,$row), $err);
    verify8(fn()=>C::checkMerge($runners,$active,$row,'MIXED'), $err);
    same8($backup,serialize([$runners,$active,$row]));
}
// 直接枠 A3/B3/D1。DをBから補い、次にAをBから補う。同じ馬を二度使わない。
$base = ['band_order'=>['A'=>[1,2], 'B'=>[7,8,9,10,11,12], 'D'=>[]],
         'public_candidates'=>[1,2,7,8,9,10,11], 'shortfalls'=>[],
         'fill'=>[['horse_no'=>10,'actual'=>'B','requested'=>'D'],
                  ['horse_no'=>11,'actual'=>'B','requested'=>'A']]];
merge8($base);
$r=$base;
$r['public_candidates']=array_reverse($r['public_candidates']);
merge8($r);
$r=$base;
$r['fill']=array_reverse($r['fill']);
merge8($r,'FILL_PLAN');
$r=$base;
$r['fill'][0]['requested']='A';
$r['fill'][1]['requested']='D';
merge8($r,'FILL_PLAN');
$r=$base;
$r['fill'][0]['horse_no']=9;
merge8($r,'DIRECT_B');
$r=$base;
unset($r['band_order']);
merge8($r,'BAND_ORDER_REQUIRED');
$r=$base;
array_pop($r['public_candidates']);
array_pop($r['fill']);
$r['shortfalls']=[['band'=>'A']];
merge8($r,'UNFILLED_A');
$r['band_order']['B']=[7,8,9,10];
merge8($r);
unset($r['band_order']);
merge8($r,'BAND_ORDER_REQUIRED');
// Aの補充にBとDの両方が必要。先に直接枠、次にB、最後にD。
$r=['public_candidates'=>[1,7,8,9,10,13,14], 'shortfalls'=>[],
    'band_order'=>['A'=>[1],'B'=>[7,8,9,10],'D'=>[13,14,15]],
    'fill'=>[['horse_no'=>10,'actual'=>'B','requested'=>'A'],
             ['horse_no'=>14,'actual'=>'D','requested'=>'A']]];
merge8($r);
$r['fill']=array_reverse($r['fill']);
merge8($r,'FILL_PLAN');
$r=['band_order'=>['A'=>[], 'B'=>[], 'D'=>[]], 'public_candidates'=>[], 'fill'=>[],
    'shortfalls'=>[['band'=>'A'],['band'=>'B'],['band'=>'D']]];
merge8($r);
$r['band_order']['D']=[14];
merge8($r,'DIRECT_D');
$r['shortfalls']=[];
verify8(fn()=>C::checkMerge($runners,$active,$r));
verify8(fn()=>C::checkMerge($runners,$active,$r,'MIXED'),'LIVE_QUOTA_A');
echo "補充先・補充順・欠員・順位表・停止時の正常", $good, "件、異常", $bad, "件の拒否　合格", PHP_EOL;
