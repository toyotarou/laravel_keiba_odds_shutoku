<?php
declare(strict_types=1);

use App\Support\Baganriki\Bands621;

if (PHP_SAPI !== 'cli') exit(1);
require_once ($argv[1] ?? dirname(__DIR__)) . '/php/Bands621.php';

// 1頭なら3モードともA1・B0・D0。枠の違いに頼らず配分モード自体を検査する。
function modeFixture9(string $role, bool $on): array
{
    $quota = $on ? ['A'=>1, 'B'=>0, 'D'=>0] : null;
    $common = [
        'ai_role'=>$role, 'selection_enabled'=>$on, 'mode'=>'UNKNOWN',
        'mode_status'=>$on ? 'PROVISIONAL' : 'UNRESOLVED',
        'target_count'=>1, 'role_cap'=>$on ? 1 : 0, 'quota'=>$quota, 'role_quota'=>$quota,
    ];
    $frozen = $common + ['N'=>1, 'runners'=>[['horse_no'=>8, 'win_rank'=>1, 'band'=>'A']]];
    $horse = [
        'horse_no'=>8, 'band'=>'A', 'tier'=>'B', 'eligibility'=>'ELIGIBLE',
        'evidence'=>[['evidence_id'=>'a']], 'evidence_rank_evidence_ids'=>['a'],
        'scores'=>['H1'=>20, 'H2'=>11, 'H3'=>0, 'H4'=>6, 'H5'=>3, 'V2'=>5, 'V5'=>2],
        'observed_sum'=>47, 'observed_cap'=>86, 'total_score'=>47, 'score_status'=>'complete',
        'rank_basis'=>'SCORE', 'public_candidate'=>$on,
        'nonselect_reason'=>$on ? null : ['code'=>'SELECTION_DISABLED'],
    ];
    $ranks = ['A'=>[8], 'B'=>[], 'D'=>[]];
    $review = ['incumbent'=>null, 'challenger'=>null, 'decision'=>$on ? 'NO_BOUNDARY' : 'SELECTION_DISABLED'];
    $reply = $common + [
        'horses'=>[$horse], 'public_candidates'=>$on ? [8] : [], 'shortfalls'=>[], 'validation_issues'=>[],
        'band_ranks'=>$ranks, 'evidence_band_ranks'=>$ranks, 'selection_ranks'=>$ranks,
        'yellow_reviews'=>array_fill_keys(['A','B','D'], $review),
    ];
    return [$frozen, $reply];
}

$accepted = $rejected = 0;
function checkMode9(array $frozen, array $reply, bool $valid): void
{
    global $accepted, $rejected;
    try {
        Bands621::checkReply($frozen, $reply);
    } catch (InvalidArgumentException $e) {
        if ($valid || $e->getMessage() !== 'BANDS621_ALLOCATION_MODE') throw $e;
        ++$rejected;
        return;
    }
    if (!$valid) {
        $pair = [array_intersect_key($frozen, ['allocation_mode'=>1]), array_intersect_key($reply, ['allocation_mode'=>1])];
        throw new RuntimeException('配分モードを誤受理 ' . json_encode([$frozen['ai_role'], $frozen['selection_enabled'], $pair]));
    }
    ++$accepted;
}

// 両側の省略は抜粋試験用。明示したnullとは分け、片側だけの省略も検出する。
$cases = [[], ['allocation_mode'=>null], ['allocation_mode'=>'FIRM'],
          ['allocation_mode'=>'MIXED'], ['allocation_mode'=>'VOLATILE']];
foreach (['1st','2nd'] as $role) {
    foreach ([false, true] as $on) {
        [$frozen, $reply] = modeFixture9($role, $on);
        foreach ($cases as $left) {
            foreach ($cases as $right) {
                $valid = $left === $right && (!$on || $left !== ['allocation_mode'=>null]);
                checkMode9($frozen + $left, $reply + $right, $valid);
            }
        }
        // 同じ壊れた値を転記しても受理しない。UNKNOWNは正式modeの値。
        foreach ([false, true, 0, 123, 1.5, [], ['FIRM'], '', 'INVALID', 'UNKNOWN', 'mixed', 'MIXED '] as $bad) {
            $both = ['allocation_mode'=>$bad];
            checkMode9($frozen + $both, $reply + $both, false);
        }
    }
}
if ($accepted !== 18 || $rejected !== 130) throw new RuntimeException('配分モード試験の件数不一致');
echo "配分モード・両役の選出時と停止時　正常{$accepted}件を受理、異常{$rejected}件を拒否　合格", PHP_EOL;
