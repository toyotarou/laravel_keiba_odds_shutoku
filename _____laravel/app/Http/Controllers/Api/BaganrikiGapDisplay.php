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
                // @ANCHOR-20261211-RANK-SERVER-ADJUST  SERVER_ADJUSTED（サーバー補正）を足した
                ['RESPONSE', 'PREVIOUS', 'PREVIOUS_KEPT', 'EVIDENCE_RANK', 'EXPLICIT_FALLBACK', 'SERVER_ADJUSTED'], true);
        }
        $proved = $publication['proof_roles'] ?? [];
        return is_array($proved) && in_array($role, $proved, true);
    }

    public static function supports(array $input, array $horse, array $review): bool
    {
        $schema = $input['schema_version'] ?? null;
        $version = $input['prompt_version'] ?? null;
        // $historic = $schema === BaganrikiCandidateSelection::SCHEMA && $version === BaganrikiCandidateSelection::VERSION;   // なるさん 12/1 の差分のまま
        // @ANCHOR-20261201-MERGE-R24-PATCH  今の本番の版（E5専用版・11/28〜）の公開でも、断層の理由を確かめて出せるようにする（差分のままだと E5専用版は対象外になり、断層の理由が出なくなる）
        $historic = BaganrikiCandidateSelection::versionPair($version, $schema);
        // $premium = $schema === self::PREMIUM_SCHEMA && $version === self::PREMIUM_VERSION;   // 旧（〜20261214）
        // @ANCHOR-20261214-BANDS621  第6.2.1版も、第24稿と同じ断層の決まり（6分前だけ）で確かめる
        $premium = ($schema === self::PREMIUM_SCHEMA && $version === self::PREMIUM_VERSION)
            || ($schema === BaganrikiCandidateSelection::SCHEMA_BANDS621 && $version === BaganrikiCandidateSelection::VERSION_BANDS621);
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
            if (self::contradictsPosition($clause, $self, $other)
                || preg_match('/断層(?:は|が|を)?(?:ほぼ|ほとんど)?(?:なし|無し|ない|無い|なかった|認められ(?:ない|なかった)|確認でき(?:ない|なかった)|不成立)(?:です|と判断)?[！!\s]*$/u', $clause)) {
                return true;
            }
            // Whose selection does the clause reject? An adverse comment about the opponent is compatible.
            $reason = '(?:選出|採用|推薦|支持|肯定)(?:材料|根拠|理由|要因)';
            $reject = '(?:(?:に|と)(?:は|も)?(?:なら|なり|し|でき)|として(?:は)?(?:使え|扱え)|で(?:は|も)?(?:あり)?)(?:ない|なかった|ません)';
            if (preg_match('/(?:^|' . $self . 'の)' . $reason . $reject . '|'
                . $self . '(?:を|の選出を)支持し(?:ない|なかった|ません)/u', $clause)) {
                return true;
            }
        }
        return false;
    }

    /** Compare the subject's asserted side against the ordered pair, including an explicitly negated position. */
    private static function contradictsPosition(string $clause, string $upperHorse, string $lowerHorse): bool
    {
        $subject = '(?:(?<upper>' . $upperHorse . ')|(?<lower>' . $lowerHorse . '))';
        $position = '(?:が|は|の位置は)?(?:断層の?)?(?<side>上側|下側)';
        if (!preg_match_all('/' . $subject . $position . '/u', $clause, $claims, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            // Older responses also use an implicit subject in complete statements such as 「断層で下側」.
            return (bool)preg_match('/(?:断層の|断層で|に対し劣後する)下側[！!\s]*$/u', $clause);
        }
        foreach ($claims as $claim) {
            [$side, $offset] = $claim['side'];
            $predicate = substr($clause, $offset + strlen($side));
            // A relational noun (e.g. 「下側との差」) does not assert that this horse is on that side.
            if (!preg_match('/^(?:$|です|でした|で(?:は|も|ある|あり|ない|なく|なかった|優位|劣位)|だ|とな|と判断|のため|なので|に(?:は|も)?(?:いる|いま|いな|おり|位置|立つ|あたる|該当)|[！!\s])/u', $predicate)) {
                continue;
            }
            $denied = (bool)preg_match('/^(?:で(?:は|も)?(?:ない|なく|なかった|ありません)|に(?:は|も)?(?:い(?:ない|なかった|ません)|(?:位置|該当)し(?:てい)?(?:ない|なかった|ません)))/u', $predicate);
            $expectedUpper = ($claim['upper'][0] ?? '') !== '';
            $claimedUpper = $denied ? $side === '下側' : $side === '上側';
            if ($claimedUpper !== $expectedUpper) { return true; }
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
