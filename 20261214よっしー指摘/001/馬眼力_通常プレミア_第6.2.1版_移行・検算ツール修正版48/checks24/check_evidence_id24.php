<?php
declare(strict_types=1);
// php checks24/check_evidence_id24.php 展開先
// verifyTier11 は通常・訂正用と復旧用の両方でエラーコードと原本保持を照合する。
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks/check_tier11.php';
ob_end_clean();

$invalid = [
    '', ' ', "\f", "\t\r\n", "\0", "\u{0085}", "\u{00A0}", "\u{1680}", "\u{2007}",
    "\u{2028}", "\u{2029}", "\u{202F}", "\u{205F}", "\u{3000}", "\u{200B}", "\u{200C}",
    "\u{200D}", "\u{2060}", "\u{FEFF}", "\u{034F}", "\u{FE0F}", "\u{E0100}",
    "\u{115F}", "\u{1160}", "\u{2800}", "\u{3164}", "\u{FFA0}", " \t　\u{FEFF}\u{200B}\f",
    null, false, true, 0, 1.5, ['a'],
];
$valid = ['0', '001', 'e-1', '根拠①', '※', "か\u{3099}", "　e-1\u{200B}", "\u{1F40E}"];
$counts = ['valid'=>0, 'invalid'=>0, 'distinct'=>0, 'duplicate'=>0, 'wrong_rank_id'=>0];
foreach (['1st','2nd'] as $role) {
    foreach ([true,false] as $enabled) {
        [$frozen,$base] = fixture($role,$enabled);
        foreach ([0,6,12,16,17] as $index) {
            $ref = $index >= 16;
            $label = "$role 選出".(int)$enabled." 人気".($index+1);
            foreach (['valid'=>$valid, 'invalid'=>$invalid] as $kind=>$values) {
                foreach ($values as $i=>$value) {
                    $reply = $base;
                    $reply['horses'][$index]['evidence'][0]['evidence_id'] = $value;
                    if (!$ref) $reply['horses'][$index]['evidence_rank_evidence_ids'] = [$value];
                    verifyTier11($frozen, $reply, $kind==='valid' ? null : 'BANDS621_EVIDENCE_ID',
                                 "$label $kind $i");
                    ++$counts[$kind];
                }
            }
            // 表記を揃えたり、PHPの数値変換によって同じIDと見なしたりしないこと。
            foreach ([['1','01'], ['a', ' a'], ['が', "か\u{3099}"]] as [$first,$second]) {
                $reply = $base;
                $reply['horses'][$index]['evidence'] = [
                    ['evidence_id'=>$first, 'family'=>'ability'],
                    ['evidence_id'=>$second, 'family'=>'market'],
                ];
                if (!$ref) $reply['horses'][$index]['evidence_rank_evidence_ids'] = [$first];
                verifyTier11($frozen,$reply,null,"$label 異なる文字列");
                ++$counts['distinct'];
                $reply['horses'][$index]['evidence'][1]['evidence_id'] = $first;
                verifyTier11($frozen,$reply,'BANDS621_EVIDENCE_ID',"$label 重複");
                ++$counts['duplicate'];
                if (!$ref) {
                    array_pop($reply['horses'][$index]['evidence']);
                    $reply['horses'][$index]['evidence_rank_evidence_ids'] = [$second];
                    verifyTier11($frozen,$reply,'BANDS621_RANK_ID',"$label 順位用IDの不一致");
                    ++$counts['wrong_rank_id'];
                }
            }
        }
    }
}
if (array_values($counts) !== [160,680,60,60,36]) throw new RuntimeException('試験数不一致');
echo '根拠IDの文字・型・完全一致を通常・訂正用と復旧用で照合　合格 ',
     json_encode($counts, JSON_THROW_ON_ERROR), PHP_EOL;
