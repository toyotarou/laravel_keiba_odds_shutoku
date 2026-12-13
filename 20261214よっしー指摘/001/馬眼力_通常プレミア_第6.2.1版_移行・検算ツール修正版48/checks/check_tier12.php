<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(1);
// 修正版11の対照例も先に実行。verifyTier11 は通常・訂正用と復旧用の両方で
// エラーコードと入力・回答の原本保持を確認する。以下の集計に旧試験を含めない。
ob_start();
require __DIR__.'/check_tier11.php';
ob_end_clean();

function familyCases12(string $tier): Generator
{
    $names = ['ability', 'market', 'gap', 'win_place', 'similar_value'];
    $ids = $full = [];
    foreach ($names as $i => $name) {
        $ids[] = ['evidence_id'=>chr(97 + $i)];
        $full[] = $ids[$i] + ['family'=>$name];
    }
    $sixth = ['evidence_id'=>'f'];
    $typeError = 'TIER_'.$tier.'_FAMILY';
    // Tier B でも、複数の異なる系統が元信号を共有する場合がある。
    yield ['最少件数', array_slice($full, 0, $tier === 'A' ? 2 : 1), null];
    yield ['全5系統・逆順', array_reverse($full), null];
    yield ['IDのみの上限', $ids, null];
    yield ['能力・能力・市場', [$full[0], $ids[1]+['family'=>'ability'], $ids[2]+['family'=>'market']], 'EVIDENCE_FAMILY_DUPLICATE'];
    yield ['1系統を2回', [$full[0], $ids[1]+['family'=>'ability']], $tier === 'A' ? 'TIER_A_SUPPORT' : 'EVIDENCE_FAMILY_DUPLICATE'];
    foreach ($names as $i => $name) {
        $repeated = $full;
        $repeated[($i+2)%5]['family'] = $name;
        yield ["5件中の重複 $name", $repeated, 'EVIDENCE_FAMILY_DUPLICATE'];
    }
    yield ['6件', [...$full, $sixth+['family'=>'market']], 'EVIDENCE_LIMIT'];
    yield ['IDのみ6件', [...$ids, $sixth], 'EVIDENCE_LIMIT'];
    yield ['ID重複', [$full[0], $full[0]], 'EVIDENCE_ID'];
    yield ['一部の系統名が欠落', [$full[0], $ids[1]], $typeError];
    yield ['系統名なし・ID以外あり', [$ids[0], $ids[1]+['source_refs'=>['x']]], $typeError];
    yield ['系統名なし・レビューあり', $ids, $typeError, true];
    foreach (['other', 'ABILITY', '', 'market ', null, true, 1, 1.0, ['market']] as $i => $bad) {
        yield ["不正な系統名 $i", [$full[0], $ids[1]+['family'=>$bad]], $typeError];
    }
    if ($tier === 'B') yield ['単一根拠の系統名が不明', [$ids[0]+['family'=>'other']], $typeError];
}

$valid = $invalid = 0;
foreach (['1st','2nd'] as $role) {
    foreach ([true,false] as $enabled) {
        [$frozen,$base] = fixture($role,$enabled);
        foreach ([$role === '1st' ? 2 : 0, 8, 12, 16, 17] as $index) {
            foreach (['A','B'] as $tier) {
                foreach (familyCases12($tier) as $case) {
                    [$label,$evidence,$error] = $case;
                    $answer = $base;
                    $band = $answer['horses'][$index]['band'];
                    $answer['horses'][$index]['tier'] = $tier;
                    $answer['horses'][$index]['evidence'] = $evidence;
                    if ($case[3] ?? false) $answer['horses'][$index]['family_review'] = [];
                    if ($enabled && $band !== 'REF' && $tier === 'A') {
                        $answer['yellow_reviews'][$band]['decision'] = 'TIER_MISMATCH';
                    }
                    verifyTier11($frozen,$answer,$error === null ? null : 'BANDS621_'.$error,
                                 "$role 選出".(int)$enabled." $index Tier $tier $label");
                    if ($error === null) ++$valid;
                    else ++$invalid;
                }
            }
        }
    }
}
if ($valid !== 120 || $invalid !== 900) throw new RuntimeException("試験数不一致 正常$valid 異常$invalid");
echo "Tier A/Bの根拠系統・件数・型　両役、選出可と停止、各帯と参考馬で正常{$valid}組を受理、異常{$invalid}組を拒否。各組で通常・訂正用と復旧用を照合　合格", PHP_EOL;
