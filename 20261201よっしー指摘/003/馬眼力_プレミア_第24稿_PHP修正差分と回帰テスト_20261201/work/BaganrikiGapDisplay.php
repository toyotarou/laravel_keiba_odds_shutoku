<?php
namespace App\Http\Controllers\Api;

/** Recheck the cited, frozen gap before describing it as a reason for this horse. */
final class BaganrikiGapDisplay
{
    private const PREMIUM_SCHEMA = 'baganriki-v041-r12-2-w2-score7-yellow-v2';
    private const PREMIUM_VERSION = 'baganriki-v041-r12-2-w2-score7-yellow-v2-20261201-r24';

    public static function roleUsed(mixed $publication, string $role, string $band): bool
    {
        if (!is_array($publication)) { return false; }
        if (isset($publication['rank_source'])) {
            return in_array($publication['rank_source'][$role][$band] ?? null,
                ['RESPONSE', 'PREVIOUS', 'PREVIOUS_KEPT', 'EVIDENCE_RANK', 'EXPLICIT_FALLBACK'], true);
        }
        $proved = $publication['proof_roles'] ?? [];
        return is_array($proved) && in_array($role, $proved, true);
    }

    public static function supports(array $input, array $horse, array $review): bool
    {
        $schema = $input['schema_version'] ?? null;
        $version = $input['prompt_version'] ?? null;
        $historic = $schema === BaganrikiCandidateSelection::SCHEMA && $version === BaganrikiCandidateSelection::VERSION;
        $premium = $schema === self::PREMIUM_SCHEMA && $version === self::PREMIUM_VERSION;
        $no = $horse['horse_no'] ?? null;
        if ((!$historic && !$premium) || !is_int($no) || ($review['status'] ?? null) !== 'SUPPORTED') {
            return false;
        }
        $ranks = BaganrikiAnswer::displayRanks($input);
        if (!isset($ranks[$no]) || !is_string($input['race_id'] ?? null) || $input['race_id'] === '') {
            return false;
        }
        foreach ($horse['evidence'] ?? [] as $item) {
            if (($item['family'] ?? null) !== 'gap' || !is_string($item['evidence_id'] ?? null)
                || !in_array($item['evidence_id'], $review['evidence_ids'] ?? [], true)) {
                continue;
            }
            foreach ($item['facts'] ?? [] as $fact) {
                $ref = $fact['source_ref'] ?? null;
                if (!is_string($ref) || !in_array($ref, $item['source_refs'] ?? [], true)
                    || !in_array($ref, $review['source_refs'] ?? [], true)) {
                    continue;
                }
                $pair = $input['source_registry'][$ref] ?? [];
                $owners = $pair['horse_nos'] ?? [];
                if (($pair['source_ref'] ?? null) !== $ref || !is_array($owners) || count($owners) !== 2
                    || ($owners[0] ?? null) !== $no || !is_int($owners[1] ?? null)
                    || ($ranks[$owners[1]] ?? null) !== $ranks[$no] + 1) {
                    continue;
                }
                if (!self::qualifies($input, $pair, $fact['value'] ?? null, $premium)
                    || self::disclaims($item['interpretation'] ?? '', $pair, $no)) { continue; }
                foreach ([$item['observation'] ?? null, $review['reason'] ?? null] as $text) {
                    if (is_string($text) && trim($text) !== '' && self::disclaims($text, $pair, $no)) {
                        continue 2;
                    }
                }
                return true;
            }
        }
        return false;
    }

    /** An explicitly adverse interpretation cannot be cited as support, even if its numerical pair is real. */
    private static function disclaims(mixed $interpretation, array $pair, int $no): bool
    {
        if (!is_string($interpretation) || trim($interpretation) === '') { return true; }
        $interpretation = mb_convert_kana($interpretation, 'n', 'UTF-8');
        $interpretation = preg_replace_callback('/([①-⑱])番?/u', static fn($m) => (mb_ord($m[1]) - mb_ord('①') + 1) . '番', $interpretation);
        $self = '(?:当馬|自馬|本人|自身|(?<![0-9])' . $no . '番(?!人気)(?:馬)?)';
        $other = '(?:相手(?:馬)?|次位(?:馬)?|(?<![0-9])' . $pair['horse_nos'][1] . '番(?!人気)(?:馬)?)';
        foreach (preg_split('/[。、；;，,]|だが|一方/u', $interpretation) as $clause) {
            $clause = trim($clause);
            // A comment about the other market does not contradict an otherwise verified ratio.
            $win = str_contains($clause, '単勝');
            $place = str_contains($clause, '複勝');
            if (($win && !$place && $pair['field'] === 'fixed_gap_place_ratio')
                || ($place && !$win && $pair['field'] === 'fixed_gap_win_ratio')) { continue; }
            if (preg_match_all('/([0-9]+)分/u', $clause, $times)
                && !in_array((string) $pair['slot_offset'], $times[1], true)) { continue; }
            $opponentBelow = preg_match('/' . $other . '(?:が|は|の位置は)?(?:断層の)?下側/u', $clause);
            if (preg_match('/断層(?:は|が|を)?(?:ほぼ|ほとんど)?(?:なし|無し|ない|無い|なかった|認められ(?:ない|なかった)|確認でき(?:ない|なかった)|不成立)(?:です|と判断)?[！!\s]*$/u', $clause)
                || preg_match('/' . $self . '(?:が|は|の位置は)?(?:断層の)?(?:下側(?:です|にいる|に位置(?:する|した|し|している)?|となる)?(?:[！!\s]*$|ため|ので|と判断)|上側(?:で(?:は)?(?:ない|なかった|なく)|にい(?:ない|なかった)))/u', $clause)
                || preg_match('/(?:^|' . $self . 'の)(?:支持材料|支持根拠|選出理由|肯定材料)(?:には|とは|に|と)?なら(?:ない|なかった)|' . $self . 'を支持し(?:ない|なかった)/u', $clause)
                || (!$opponentBelow && preg_match('/(?:断層の|断層で|に対し劣後する)下側[。！!\s]*$/u', $clause))) {
                return true;
            }
        }
        return false;
    }

    private static function qualifies(array $input, array $pair, mixed $fact, bool $premium): bool
    {
        $fields = ['fixed_gap_win_ratio' => 'win_odds', 'fixed_gap_place_ratio' => 'place_min'];
        $field = $fields[$pair['field'] ?? ''] ?? null;
        $slot = $pair['slot_offset'] ?? null;
        $refs = $pair['parents'] ?? [];
        if ($field === null || ($pair['scope'] ?? null) !== 'PAIR' || ($pair['unit'] ?? null) !== 'ratio'
            || ($pair['race_id'] ?? null) !== $input['race_id'] || ($pair['formula_id'] ?? null) !== 'ratio_12dp'
            || ($pair['formula_version'] ?? null) !== '1' || ($pair['source_kind'] ?? null) !== 'DERIVED'
            || !in_array($slot, $premium ? [6] : [21, 18, 15, 12, 9, 6], true)
            || !is_array($refs) || count($refs) !== 2) {
            return false;
        }
        $time = static fn($value) => is_string($value) ? BaganrikiTime::us($value) : null;
        $audit = $input['collection_audit'][$slot] ?? [];
        $seen = $time($pair['observed_at'] ?? null);
        $available = $time($pair['available_at'] ?? null);
        $computed = $time($pair['computed_at'] ?? null);
        $freeze = $time($input['input_freeze_at'] ?? null);
        if (($audit['status'] ?? null) !== 'ADOPTED' || $seen === null || $available === null || $computed === null
            || $freeze === null || $seen > $available || $available > $computed || $computed > $freeze
            || $seen !== $time($audit['response_received_at'] ?? null) || $available !== $time($audit['available_at'] ?? null)) {
            return false;
        }
        $ratio = self::decimal($pair['value'] ?? null);
        if ($ratio === null || self::decimal($fact) !== $ratio || BaganrikiOutputSchema::decimals($ratio, '2') < 0) {
            return false;
        }
        $parents = [];
        foreach ($pair['horse_nos'] as $i => $owner) {
            $ref = $refs[$i] ?? null;
            $row = is_string($ref) ? ($input['source_registry'][$ref] ?? []) : [];
            if (($row['source_ref'] ?? null) !== $ref || ($row['race_id'] ?? null) !== $input['race_id']
                || ($row['scope'] ?? null) !== 'HORSE' || ($row['horse_nos'] ?? null) !== [$owner]
                || ($row['source_kind'] ?? null) !== 'OBSERVED' || ($row['unit'] ?? null) !== 'odds'
                || ($row['field'] ?? null) !== $field || ($row['slot_offset'] ?? null) !== $slot
                || $time($row['observed_at'] ?? null) !== $seen || $time($row['available_at'] ?? null) !== $available) {
                return false;
            }
            $decimal = self::decimal($row['value'] ?? null);
            if ($decimal === null || BaganrikiOutputSchema::decimals($decimal, '1') < 0) { return false; }
            $parents[] = ['number', $decimal];
        }
        if (!BaganrikiDerivedValue::matches('ratio_12dp', $parents, ['number', $ratio])) { return false; }
        // The submitted generation compared its registered 12-place ratio at the cited slot.
        // R24 uses the original odds at six minutes, including when a value below two rounds up.
        if (!$premium || $ratio !== '2') { return true; }
        [$whole, $fraction] = array_pad(explode('.', $parents[0][1]), 2, '');
        $twice = BaganrikiDerivedValue::multiply('2', $whole . $fraction);
        if ($fraction !== '') {
            $twice = str_pad($twice, strlen($fraction) + 1, '0', STR_PAD_LEFT);
            $twice = substr($twice, 0, -strlen($fraction)) . '.' . substr($twice, -strlen($fraction));
        }
        return BaganrikiOutputSchema::decimals($parents[1][1], $twice) >= 0;
    }

    private static function decimal(mixed $value): ?string
    {
        if (!is_int($value) && !is_float($value) && !($value instanceof BaganrikiDecimal)) { return null; }
        $parts = BaganrikiExpectedPacket::oddsParts($value);
        if ($parts === null) { return null; }
        [$places, $digits] = $parts;
        $digits = rtrim($digits, '0');
        if ($places <= 0) { return '0.' . str_repeat('0', -$places) . $digits; }
        if ($places >= strlen($digits)) { return str_pad($digits, $places, '0'); }
        return substr($digits, 0, $places) . '.' . substr($digits, $places);
    }
}
