<?php
declare(strict_types=1);

use App\Support\Baganriki\Bands621;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(1);
// 旧試験の凍結データと順位を使用。既存件数は下の集計に含めない。
ob_start();
require $argv[1].'/php/test_bands621.php';
ob_end_clean();

function verifyTier11(array $frozen, array $answer, ?string $error, string $label): void
{
    $rescue = ['horses'=>$answer['horses'], 'base_ranks'=>$answer['band_ranks'],
               'rank_sources'=>array_fill_keys(['A','B','D'], null)];
    foreach ($rescue['horses'] as &$row) unset($row['public_candidate'], $row['nonselect_reason']);
    unset($row);
    $saved = json_encode([$frozen,$answer,$rescue], JSON_THROW_ON_ERROR);
    foreach (['通常・訂正','復旧'] as $kind) {
        $found = null;
        try {
            if ($kind === '復旧') Bands621::checkRecovery($frozen, $rescue);
            else Bands621::checkReply($frozen, $answer);
        } catch (InvalidArgumentException $e) {
            $found = $e->getMessage();
        }
        if ($found !== $error || $saved !== json_encode([$frozen,$answer,$rescue], JSON_THROW_ON_ERROR)) {
            throw new RuntimeException("$label $kind 検査結果または原本不一致 ".($found ?? '受理'));
        }
    }
}

$a = ['evidence_id'=>'a','family'=>'ability'];
$b = ['evidence_id'=>'b','family'=>'market'];
$ids = [['evidence_id'=>'a'],['evidence_id'=>'b']];
$cases = [
    ['独立性の検査前に異なる2系統','A',[$a,$b],null],
    ['IDのみの抜粋','A',$ids,null],
    ['1系統のTier B','B',[$a],null],
    ['1根拠のTier A','A',[$a],'TIER_A_SUPPORT'],
    ['IDが1件の抜粋','A',[$ids[0]],'TIER_A_SUPPORT'],
    ['同系統で異なるID','A',[$a,$ids[1]+['family'=>'ability']],'TIER_A_SUPPORT'],
    ['片方だけ系統なし','A',[$a,$ids[1]],'TIER_A_FAMILY'],
    ['系統不明','A',[$a,$ids[1]+['family'=>'other']],'TIER_A_FAMILY'],
    ['系統の型違い','A',[$a,$ids[1]+['family'=>null]],'TIER_A_FAMILY'],
    ['ID重複','A',[$a,$a],'EVIDENCE_ID'],
    ['全系統名の欠落','A',$ids,'TIER_A_FAMILY'],
];
$ok = $bad = 0;
foreach (['1st','2nd'] as $role) {
    foreach ([true,false] as $on) {
        [$frozen,$base] = fixture($role,$on);
        // 各帯の末席と、根拠を持つ参考馬の2頭。停止時にも全馬を検査する。
        foreach ([$role === '1st' ? 2 : 0, 8, 12, 16, 17] as $index) {
            foreach ($cases as [$name,$tier,$evidence,$error]) {
                $answer = $base;
                $band = $answer['horses'][$index]['band'];
                $answer['horses'][$index]['tier'] = $tier;
                $answer['horses'][$index]['evidence'] = $evidence;
                if ($name === '全系統名の欠落') $answer['horses'][$index]['family_review'] = [];
                // Tier A に合わせてレビューも変えた場合に、根拠不足を見逃さない。
                if ($on && $band !== 'REF' && $tier === 'A') {
                    $answer['yellow_reviews'][$band]['decision'] = 'TIER_MISMATCH';
                }
                verifyTier11($frozen,$answer,$error === null ? null : 'BANDS621_'.$error,
                             "$role $index $name");
                if ($error === null) ++$ok;
                else ++$bad;
            }
        }
    }
}
if ($ok !== 60 || $bad !== 160) throw new RuntimeException('根拠の試験数不一致');
echo "Tier Aの根拠　両役・選出可と停止・各帯と参考馬で正常{$ok}組を受理、異常{$bad}組を拒否。各組で通常・訂正用と復旧用を照合　合格", PHP_EOL;
