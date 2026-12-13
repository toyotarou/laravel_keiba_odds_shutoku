<?php
declare(strict_types=1);
// php checks38/acceleration_extra.php 展開先
// 修正版33・35の18頭例を使い、3指標と3時点を個別に差し替える。
use App\Support\Baganriki\Bands621 as Accel38;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks33/check_input33.php';
ob_end_clean();
require_once $argv[1].'/checks35/fixture35.php';

$counts38 = $errors38 = [];
function checkAccel38(array $base, array $sources, array $series, string $metric,
                      string $label, bool $expect, bool $other=false, bool $defaults=false): void {
    global $counts38, $errors38;
    [$f, $a, $r] = addClaim33($base, 7, 'market', $series);
    $ev = &$a['horses'][6]['evidence'][1];
    $ev['market_claim']['metric'] = $metric;
    if ($other) {
        $ev['market_claim'] = ['kind'=>'OTHER','metric'=>null];
        $ev['observation'] = '市場比較（支持加速を根拠にしない）';
    }
    unset($ev);
    $a['horses'][6]['score_evidence']['H2']['source_refs'] = array_keys($series);
    $r['horses'][6] = array_diff_key($a['horses'][6], ['public_candidate'=>1,'nonselect_reason'=>1]);
    $wire = ['race_id'=>$f['race_id']];
    if ($defaults) {
        // 対象馬の3行だけに既定値を適用し、他の馬の通常比較はそのままにする。
        $wire['field_defaults']['custom_'.$metric] = ['source_kind'=>'DERIVED'];
        $series = array_map(fn($s)=>['f'=>'custom_'.$metric,'unit'=>'odds']+$s, $series);
    }
    $data = $series + $sources;
    if ($f['ai_role'] === '1st') {
        $f['source_dict'] = $wire + ['entries'=>$data];
    } else {
        $cols = ['field','value','horse_nos','slot_offset','parents','scope','dependency_role','unit'];
        if (!$defaults) $cols[] = 'source_kind';
        $wire['columns'] = ['source_ref', ...$cols];
        foreach (registry35($data) as $ref=>$s) {
            $record = [$ref];
            foreach ($cols as $name) $record[] = $s[$name] ?? ($name==='parents' ? [] : null);
            $wire['rows'][] = $record;
        }
        $f['source_table'] = $wire;
    }
    foreach (['checkReply'=>$a, 'checkRecovery'=>$r] as $method=>$answer) {
        $error = '';
        try { Accel38::$method($f, $answer, true); }
        catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
        $key = $expect ? 'accept' : 'reject';
        $counts38[$key] = 1 + ($counts38[$key] ?? 0);
        if ($error !== ($expect ? '' : 'BANDS621_MARKET_TIMES'))
            $errors38[] = [$f['ai_role'], $method, $metric, $label, $error ?: '受理'];
    }
}

foreach (['1st','2nd'] as $role38) {
    $src38 = $records;
    $base38 = packet35($role38, $src38);
    foreach (['win_odds'=>12, 'place_min'=>2, 'place_max'=>3] as $metric38=>$end38) {
        $rows38 = [];
        foreach ([9=>16, 6=>$end38, 12=>20] as $slot38=>$value38)
            $rows38['m'.$slot38] = ['source_kind'=>'RAW','p'=>[]] + source33([7], $value38, $metric38, $slot38);
        $probe38 = static function (array $series, string $tag, bool $ok, bool $other=false, bool $defaults=false)
                use ($base38,$src38,$metric38): void {
            checkAccel38($base38,$src38,$series,$metric38,$tag,$ok,$other,$defaults);
        };
        $probe38($rows38, '実測', true);
        $probe38(array_diff_key($rows38, ['m12'=>1]), '通常の2時点', true, true);
        $probe38($rows38 + ['aux'=>['source_kind'=>'DERIVED','p'=>['m9']]+$rows38['m12']], '補助出典', true);
        $probe38(array_map(fn($s)=>['f'=>'custom_'.$metric38,'unit'=>'odds']+$s, $rows38), '同じ独自名', true);
        $probe38(array_map(fn($s)=>array_diff_key($s, ['source_kind'=>1]), $rows38), '項目既定が派生', false, false, true);
        foreach ($rows38 as $ref38=>$s38) {
            $parent38 = $ref38 === 'm9' ? 'm6' : 'm9';
            foreach (['派生'=>['source_kind'=>'DERIVED','p'=>[$parent38]],
                      '親なしの派生'=>['source_kind'=>'DERIVED'],
                      'RAWだが親あり'=>['p'=>[$parent38]],
                      '別馬'=>['h'=>[8]],
                      '別指標'=>['f'=>$metric38 === 'place_min' ? 'place_max' : 'place_min'],
                      '独自名の混在'=>['f'=>'custom_value','unit'=>'odds']] as $kind38=>$change38) {
                $probe38([$ref38=>$change38+$s38]+$rows38, $ref38.' '.$kind38, false);
            }
        }
    }
}
echo '支持加速の元オッズ ',json_encode($counts38),' 合計 ',array_sum($counts38),' 不一致 ',count($errors38),PHP_EOL;
if ($errors38 || array_sum($counts38)!==276) {
    echo json_encode($errors38,JSON_UNESCAPED_UNICODE),PHP_EOL;
    exit(1);
}
