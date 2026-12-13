<?php
declare(strict_types=1);

use App\Support\Baganriki\Bands621;

if (PHP_SAPI !== 'cli' || $argc !== 2) exit(1);
require $argv[1] . '/php/Bands621.php';

// 保存人気と verify_all.py の trial と同じ合成採点を使う。黄色の数値検査は別試験。
function originalFixture10(array $popular, string $role, array $quota, string $swaps): array
{
    $own = $quota;
    if ($role === '2nd') $own['A'] = 5 - $own['B'] - $own['D'];
    $meta = ['ai_role'=>$role, 'selection_enabled'=>true, 'allocation_mode'=>'MIXED',
             'target_count'=>array_sum($quota), 'role_cap'=>array_sum($own),
             'quota'=>$quota, 'role_quota'=>$own];
    $f = $meta + ['N'=>count($popular), 'runners'=>[]];
    $r = $meta + ['horses'=>[], 'public_candidates'=>[], 'shortfalls'=>[], 'validation_issues'=>[]];
    $groups = ['A'=>[], 'B'=>[], 'D'=>[], 'REF'=>[]];
    foreach ($popular as $i=>$h) {
        $b = $i < 6 ? 'A' : ($i < 12 ? 'B' : ($i < 16 ? 'D' : 'REF'));
        $f['runners'][] = ['horse_no'=>$h, 'win_rank'=>$i+1, 'band'=>$b];
        $groups[$b][] = $h;
    }
    foreach ($groups as $b=>$list) {
        if ($role === '2nd') $list = array_reverse($list);
        $ref = $b === 'REF';
        $q = $own[$b] ?? 0;
        if (!$ref) {
            $r['band_ranks'][$b] = $r['evidence_band_ranks'][$b] = $list;
            $swap = str_contains($swaps, $b);
            $r['yellow_reviews'][$b] = ['decision'=>!$q ? 'NO_BOUNDARY' : ($swap ? 'SWAP' : 'KEEP'),
                'incumbent'=>$q ? $list[$q-1] : null, 'challenger'=>$q ? $list[$q] : null];
            if ($swap) [$list[$q-1], $list[$q]] = [$list[$q], $list[$q-1]];
            $r['selection_ranks'][$b] = $list;
            array_push($r['public_candidates'], ...array_slice($list, 0, $q));
        }
        foreach ($ref ? $list : $r['band_ranks'][$b] as $i=>$h) {
            $selected = in_array($h, $r['public_candidates'], true);
            $r['horses'][] = ['horse_no'=>$h, 'band'=>$b, 'tier'=>'B', 'eligibility'=>'ELIGIBLE',
                'evidence'=>[['evidence_id'=>'e1']], 'evidence_rank_evidence_ids'=>$ref ? [] : ['e1'],
                'rank_basis'=>$ref ? 'NOT_RANKED' : 'SCORE', 'score_status'=>'complete',
                'scores'=>['H1'=>21-$i,'H2'=>10,'H3'=>0,'H4'=>6,'H5'=>3,'V2'=>5,'V5'=>2],
                'observed_sum'=>47-$i, 'observed_cap'=>86, 'total_score'=>47-$i,
                'public_candidate'=>$selected, 'nonselect_reason'=>$selected ? null :
                    ['code'=>$ref ? 'REFERENCE_ONLY' : 'BAND_QUOTA']];
        }
    }
    return [$f, $r];
}

// JSONにして退避し、検査で元の配列と一緒に変化しない比較対象を用意する。
function originalCase10(string $wire, string $swaps, string $kind, ?string $error, string $label): void
{
    [$f, $r] = json_decode($wire, true, 64, JSON_THROW_ON_ERROR);
    $tail = substr($swaps, -1);
    if ($kind === 'foreach' || $kind === 'released') {
        foreach ($r['band_ranks'][$tail] as &$no) {
            if (!is_int($no)) throw new RuntimeException($label);
        }
        if ($kind === 'released') unset($no);
    }
    // 末席、次点、その両方。複数帯の同時入替と、レビュー欄との参照共有も確認する。
    $held = [];
    foreach (str_split($swaps) as $b) {
        $q = $r['role_quota'][$b];
        foreach (['incumbent'=>$q-1, 'challenger'=>$q] as $key=>$i) {
            if ($kind === $key || $kind === 'both') $held[$b][$key] =& $r['band_ranks'][$b][$i];
            if ($kind === 'shared') $r['yellow_reviews'][$b][$key] =& $r['band_ranks'][$b][$i];
        }
    }
    foreach (['初回', '再検査', 'JSON読戻し'] as $step) {
        if ($step === 'JSON読戻し') [$f, $r] = json_decode($saved, true, 64, JSON_THROW_ON_ERROR);
        if (json_encode([$f,$r], JSON_THROW_ON_ERROR) !== $wire) {
            throw new RuntimeException("$label $step 検査前の原本に差異");
        }
        $actual = null;
        try {
            Bands621::checkReply($f, $r);
        } catch (InvalidArgumentException $e) {
            $actual = $e->getMessage();
        }
        $saved = json_encode([$f,$r], JSON_THROW_ON_ERROR);
        if ($saved !== $wire) throw new RuntimeException("$label $step 検査後に原本が変化");
        if ($actual !== $error) throw new RuntimeException("$label $step 期待と異なる検査結果 " . ($actual ?? '受理'));
    }
}

$orders = array_column(json_decode(file_get_contents($argv[1].'/odds_15.json'), true, 64, JSON_THROW_ON_ERROR),
                       'rank_order', 'race_id');
$cases = [
    ['20261108-5-08-2-1', '1st', [3,2,1], 'D'],    // D末尾 [10,14]
    ['20261108-5-08-2-4', '2nd', [3,2,1], 'ABD'],  // D末尾 [5,14] とA・Bの途中
    ['20261108-5-08-2-8', '2nd', [3,2,0], 'AB'],   // B末尾 [3,4,5]
    ['20261108-5-05-2-11','1st', [3,3,1], 'B'],
    ['20261108-5-05-2-11','2nd', [3,3,1], 'D'],
];
$valid = $invalid = 0;
foreach ($cases as [$race,$role,$q,$swaps]) {
    [$f,$normal] = originalFixture10($orders[$race], $role, array_combine(['A','B','D'],$q), $swaps);
    $b = substr($swaps, -1);
    foreach ([null, 'BANDS621_REVIEW_'.$b, 'BANDS621_PUBLIC'] as $why) {
        $r = $normal;
        if ($why === 'BANDS621_PUBLIC') $r['public_candidates'] = array_reverse($r['public_candidates']);
        elseif ($why !== null) $r['selection_ranks'][$b] = $r['band_ranks'][$b];
        $wire = json_encode([$f,$r], JSON_THROW_ON_ERROR);
        foreach (['plain','released','foreach','incumbent','challenger','both','shared'] as $kind) {
            originalCase10($wire, $swaps, $kind, $why, "$race $role $kind $why");
            if ($why === null) ++$valid;
            else ++$invalid;
        }
    }
}
if ($valid !== 35 || $invalid !== 70) throw new RuntimeException('原本保持の試験数不一致');
echo "SWAP時の原本保持　正常{$valid}件を受理、異常{$invalid}件を拒否。各件で初回・再検査・JSON読戻しを確認　合格", PHP_EOL;
