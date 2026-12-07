<?php

namespace App\Http\Controllers\Api;

/** Resolve display metadata for one saved publication, independently of later withdrawals. */
final class BaganrikiHistoryQuota
{
    public static function resolve(object $snap, object $pub, ?bool &$cacheable = null): array
    {
        $unknown = ['quota' => null, 'target' => null];
        if (!isset($snap->id, $pub->snapshot_id, $pub->publication_id)
            || (string) $snap->id !== (string) $pub->snapshot_id || (string) $pub->publication_id === '') {
            return $unknown;
        }
        $target = self::countValue($pub->publication_target_count ?? null);
        $quota = self::bands(self::decoded($pub->publication_quota ?? null));
        $owners = self::owners($pub->candidates ?? null);
        if ($owners === null) { return $unknown; }

        $total = $quota === null ? null : array_sum($quota);
        $targetAbsent = !isset($pub->publication_target_count);
        $capacityKnown = isset($pub->active_count);
        $capacity = $capacityKnown ? self::countValue($pub->active_count, 18) : null;
        $consistent = $quota !== null && $total >= count($owners) && (!$capacityKnown || ($capacity !== null && $capacity >= $total))
            && ($target === $total || $targetAbsent)
            && self::matchesEvidence($pub, $quota, $owners);
        if ($consistent && !isset($pub->intent_id)) {
            return ['quota' => $quota, 'target' => $total];
        }

        // A registered writer can prove the original allocation even if its SQL display columns were lost.
        // Older contracts may have recorded a post-eligibility quota. Do not apply another version's rules.
        if (isset($pub->intent_id)) {
            try {
                $full = \DB::table('t_horse_odds_finder_snapshots')->where('id', $snap->id)->first();
                $intent = \DB::table('t_horse_odds_finder_publication_intents')->where('snapshot_id', $snap->id)
                    ->where('id', $pub->intent_id)->where('publication_id', $pub->publication_id)
                    ->where('state', 'COMMITTED')->first();
                if ($full !== null && $intent !== null && isset($full->release_version)
                    && $full->release_version === ($snap->release_version ?? null)) {
                    if ($consistent && self::matchesNormalizedIntent($full, $pub, $intent, $quota)) {
                        return ['quota' => $quota, 'target' => $total];
                    }
                }
                if ($full !== null && $intent !== null && BaganrikiWorker::isExpectedSnapshot($snap)
                    && BaganrikiWorker::isExpectedSnapshot($full)) {
                    $live = \DB::table('t_horse_odds_finder_live_states')->where('snapshot_id', $snap->id)->first();
                    $verified = BaganrikiPublishedRead::load($full, $live, $intent, true);
                    if (self::owners($verified['pub']->candidates) === $owners) {
                        // A normalized historical writer could commit a smaller, post-eligibility allocation.
                        $verifiedQuota = self::bands(self::decoded($verified['pub']->publication_quota));
                        if ($verifiedQuota !== null) {
                            return ['quota' => $verifiedQuota, 'target' => array_sum($verifiedQuota)];
                        }
                    }
                }
            } catch (\RuntimeException $error) {
                $cacheable = false;
            } catch (\InvalidArgumentException | \JsonException $error) {
                // The confirmed publication target, if available, is still useful without a band allocation.
            }
        }
        if ($target !== null && ($target < count($owners) || ($total !== null && $target !== $total)
            || ($capacityKnown && ($capacity === null || $target > $capacity)))) {
            $target = null;
        }
        return ['quota' => null, 'target' => $target];
    }

    /** Authenticate an old post-eligibility allocation, including when the display columns were lost. */
    public static function signedLegacyQuota(object $snap, object $pub, object $intent, int $limit): ?array
    {
        if (!BaganrikiWorker::isExpectedSnapshot($snap)) { return null; }
        $evidence = self::decoded($pub->evidence ?? null, 'obj');
        if ((isset($pub->evidence) && $evidence === null)
            || (is_array($evidence) && (array_key_exists('actual_quota', $evidence) || array_key_exists('fill', $evidence)))) {
            return null;
        }
        $owners = self::owners($pub->candidates ?? null);
        if ($owners === null) { return null; }
        $data = self::normalizedIntentData($snap, $pub, $intent);
        if ($data === null) { return null; }
        $saved = self::bands(self::decoded($pub->publication_quota ?? null));
        $occupied = array_replace(['A'=>0, 'B'=>0, 'D'=>0], array_count_values($owners));
        // Counts alone are not authoritative. Each possible preimage must match the full committed SHA-256.
        foreach ([$saved, $occupied] as $quota) {
            if ($quota !== null && array_sum($quota) >= count($owners)
                && array_sum($quota) <= $limit && self::quotaMatchesHash($intent->intent_hash, $data, $quota)) {
                return $quota;
            }
        }
        // Shortfalls and transfers can make physical band counts differ from the original allocation.
        // With at most seven slots, the historical writer's entire set of valid allocations has at most 120 elements.
        for ($n = count($owners); $n <= min(7, $limit); ++$n) {
            for ($a = 0; $a <= $n; ++$a) {
                for ($b = 0; $b <= $n - $a; ++$b) {
                    $quota = ['A'=>$a, 'B'=>$b, 'D'=>$n-$a-$b];
                    if (self::quotaMatchesHash($intent->intent_hash, $data, $quota)) { return $quota; }
                }
            }
        }
        return null;
    }

    /** The submitted normalized writer hashes the actual band vector, not just its sum. */
    public static function matchesNormalizedIntent(object $snap, object $pub, object $intent, array $quota): bool
    {
        $data = self::normalizedIntentData($snap, $pub, $intent);
        return $data !== null && self::quotaMatchesHash($intent->intent_hash, $data, $quota);
    }

    private static function quotaMatchesHash(string $hash, array $data, array $quota): bool
    {
        $data['quota'] = $quota;
        $canonical = BaganrikiPrompt::canonical($data);
        return $canonical !== null && hash_equals($hash, hash('sha256', $canonical));
    }

    private static function normalizedIntentData(object $snap, object $pub, object $intent): ?array
    {
        $hash = $intent->intent_hash ?? null;
        $frozenHash = $snap->snapshot_hash ?? null;
        if (!is_string($hash) || !preg_match('/^[0-9a-f]{64}$/D', $hash)
            || !is_string($frozenHash) || !preg_match('/^[0-9a-f]{64}$/D', $frozenHash)
            || !isset($snap->race_id, $snap->generation)
            || (string)$pub->publication_id !== 'pub-'.$snap->race_id.'-'.$snap->generation.'-'.substr($hash,0,12)
            || isset($pub->selection_json) || isset($intent->selection_json)) { return null; }
        $revisions = [];
        foreach (['state','response'] as $key) {
            $used = BaganrikiAttemptWindow::revision($pub->{'used_'.$key.'_revision'} ?? null);
            if ($used !== BaganrikiAttemptWindow::revision($intent->{'read_'.$key.'_revision'} ?? null)
                || (string)(int)$used !== $used) { return null; }
            $revisions[$key] = (int)$used;
        }
        $identity = [];
        foreach (self::decoded($pub->candidates, 'arr') as $row) {
            if (!array_key_exists('bonus', $row)) { return null; }
            $identity[] = ['horse_no'=>(int)$row['horse_no'], 'band'=>$row['band'], 'bonus'=>$row['bonus']];
        }
        $data = ['snapshot_hash'=>$frozenHash, 'candidates'=>$identity, 'revisions'=>$revisions];
        $evidence = self::decoded($pub->evidence ?? null);
        if (is_array($evidence) && array_key_exists('race_metrics', $evidence)) { $data['race_metrics']=$evidence['race_metrics']; }
        return $data;
    }

    private static function countValue($value, int $limit = 7): ?int
    {
        if (is_string($value) && preg_match('/^(?:0|[1-9][0-9]?)$/D', $value)) { $value = (int) $value; }
        return is_int($value) && $value >= 0 && $value <= $limit ? $value : null;
    }

    /** Charge each surviving formal horse to the slot it occupied in this publication. */
    public static function referencePlan(object $snap, object $pub, array $quota, array $input = [], ?array $verifiedMove = null): ?array
    {
        $owners = self::owners($pub->candidates ?? null);
        if ($owners === null) { return null; }
        $counts = array_count_values($owners);
        $overflow = false;
        foreach ($quota as $band => $limit) {
            if (($counts[$band] ?? 0) > $limit) { $overflow = true; break; }
        }
        if (!$overflow) { return ['quota' => $quota, 'occupied' => $owners]; }
        // Without the applicable allocation rule, a physical band does not identify the vacancy it filled.
        if (!BaganrikiWorker::isExpectedSnapshot($snap)) { return null; }
        $evidence = self::decoded($pub->evidence ?? null, 'obj');
        if (!is_array($evidence['fill'] ?? null) || !self::matchesEvidence($pub, $quota, $owners)) { return null; }
        $metrics = $evidence['metrics_selection'] ?? null;
        if (($metrics['status'] ?? null) === 'APPLIED') {
            if ($verifiedMove !== null && $verifiedMove === $metrics) {
                --$quota[$metrics['source_band']];
                ++$quota[$metrics['target_band']];
                return ['quota' => $quota, 'occupied' => $owners];
            }
            // If adjustments were available, the unverified note cannot distinguish a transfer from a changed quota.
            if (($input['prompt_version'] ?? null) !== BaganrikiCandidateSelection::VERSION
                || in_array($input['prompt_text_revision'] ?? null, BaganrikiMetricsSelection::TEXT_REVISIONS, true)) {
                return null;
            }
        }
        // Under the ordinary allocation rule, a transferred horse follows its band's direct picks.
        $transfers = BaganrikiPublishedRead::orderedTransfers($quota, $owners);
        if (($metrics['status'] ?? null) === 'APPLIED') {
            try {
                BaganrikiPublishedRead::checkFilled($quota, $owners, $transfers, $evidence['shortfalls'] ?? []);
            } catch (\InvalidArgumentException $error) { return null; }
        }
        foreach ($transfers as $move) {
            $owners[$move['horse_no']] = $move['requested'];
        }
        return ['quota' => $quota, 'occupied' => $owners];
    }

    private static function decoded($raw, ?string $kind = null): ?array
    {
        if (is_array($raw)) { return $raw; }
        if (!is_string($raw)) { return null; }
        $parsed = BaganrikiJson::decode($raw);
        if (!$parsed['ok'] || ($kind !== null && ($parsed['map']['kind']['[]'] ?? null) !== $kind)) {
            return null;
        }
        $value = json_decode($raw, true);
        return is_array($value) ? $value : null;
    }

    private static function bands($raw): ?array
    {
        if (!is_array($raw) || count($raw) !== 3) { return null; }
        if (array_keys($raw) === [0, 1, 2]) { $raw = array_combine(['A', 'B', 'D'], $raw); }
        $quota = [];
        foreach (['A', 'B', 'D'] as $band) {
            $value = $raw[$band] ?? null;
            if (!is_int($value) || $value < 0 || $value > 7) { return null; }
            $quota[$band] = $value;
        }
        return array_sum($quota) <= 7 ? $quota : null;
    }

    public static function owners($raw): ?array
    {
        $rows = self::decoded($raw, 'arr');
        if ($rows === null || !BaganrikiExpectedPacket::isList($rows) || count($rows) > 7) { return null; }
        $owners = [];
        foreach ($rows as $row) {
            $no = $row['horse_no'] ?? null;
            if (is_string($no) && preg_match('/^(?:[1-9]|1[0-8])$/D', $no)) { $no = (int) $no; }
            $band = $row['band'] ?? null;
            if (!is_int($no) || $no < 1 || $no > 18 || isset($owners[$no])
                || !in_array($band, ['A','B','D'], true)) { return null; }
            $owners[$no] = $band;
        }
        return $owners;
    }

    private static function matchesEvidence(object $pub, array $quota, array $owners): bool
    {
        $evidence = self::decoded($pub->evidence ?? null, 'obj');
        if ($evidence === null) { return !isset($pub->evidence); }
        if (array_key_exists('actual_quota', $evidence)) {
            $actual = array_count_values($owners) + ['A' => 0, 'B' => 0, 'D' => 0];
            if (self::bands($evidence['actual_quota'] ?? null) != $actual) { return false; }
        }
        if (!array_key_exists('fill', $evidence)) { return !array_key_exists('actual_quota', $evidence); }
        $moves = $evidence['fill'];
        $shortfalls = isset($pub->shortfalls) ? self::decoded($pub->shortfalls, 'arr') : ($evidence['shortfalls'] ?? null);
        if (!is_array($moves) || !BaganrikiExpectedPacket::isList($moves) || !is_array($shortfalls)
            || !BaganrikiExpectedPacket::isList($shortfalls)
            || (array_key_exists('shortfalls', $evidence) && $evidence['shortfalls'] != $shortfalls)) {
            return false;
        }
        try {
            BaganrikiPublishedRead::checkFilled($quota, $owners, $moves, $shortfalls, $evidence['metrics_selection'] ?? null);
            return true;
        } catch (\InvalidArgumentException $error) {
            return false;
        }
    }
}
