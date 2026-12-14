<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use DB;
use App\Constants\Constants;
use App\Services\AnthropicService;

/** Read the committed publication and official live overlay in the caller's read transaction. */
final class BaganrikiPublishedRead
{
    private static function need(bool $ok, string $code): void
    {
        if (!$ok) { throw new \InvalidArgumentException($code); }
    }

    /** Works for the full unsigned database revision range, including decimal strings from PDO. */
    public static function immediatelyBefore(string $old, string $now): bool
    {
        $head = rtrim($old, '9');
        $prefix = $head === '' ? '1' : substr($head, 0, -1) . ((int) substr($head, -1) + 1);
        return $prefix . str_repeat('0', strlen($old) - strlen($head)) === $now;
    }

    /** Match the transition and its recorded facts, independently of the time on each copy. */
    public static function sameLiveTransition(object $first, object $copy): bool
    {
        if ((string)($first->new_revision ?? '') !== (string)($copy->new_revision ?? '')
            || (string)($first->old_revision ?? '') !== (string)($copy->old_revision ?? '')) { return false; }
        try {
            $old = BaganrikiAttemptWindow::revision($first->old_revision ?? null);
            $next = BaganrikiAttemptWindow::revision($first->new_revision ?? null);
        } catch (\InvalidArgumentException $invalid) { return false; }
        if (!self::immediatelyBefore($old,$next)) { return false; }
        $a = $first->diagnostics ?? null; $b = $copy->diagnostics ?? null;
        return is_string($a) && is_string($b) && BaganrikiJson::decode($a)['ok']
            && ($a === $b || (BaganrikiJson::decode($b)['ok'] && self::sameFacts(json_decode($a,true),json_decode($b,true))));
    }

    /** Validate the current W1 row against withdrawals that already committed, even with an undated audit row. */
    public static function legacyWriteRoster(object $snap, ?object $live, bool $lock = false): ?array
    {
        $pub = null;
        if (isset($live->latest_publication_id) && \Schema::hasTable('t_horse_odds_finder_publications')) {
            $query = \DB::table('t_horse_odds_finder_publications')->where('snapshot_id',$snap->id)
                ->where('publication_id',$live->latest_publication_id);
            if ($lock) { $query->lockForUpdate(); }
            $pub = $query->first();
        }
        return self::legacyReadRoster($snap,$live,$pub,null,$lock);
    }

    /** A time-only W1 publication belongs to its race date in Japan. Keep its original display precision. */
    public static function legacyPublicationUs(object $snap, ?object $pub): ?int
    {
        $stamp = $pub->published_at ?? null;
        if ($stamp instanceof \DateTimeInterface) { return BaganrikiWorker::dbUs($stamp); }
        if (!is_string($stamp)) { return null; }
        $absolute = BaganrikiWorker::dbUs($stamp) ?? BaganrikiTime::us($stamp);
        if ($absolute !== null) { return $absolute; }
        if (!preg_match('/^(?:[01]?[0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9](?:\.[0-9]{1,6})?)?\z/', $stamp)
            || !preg_match('/^(\d{4})(\d{2})(\d{2})-/', (string)($snap->race_id ?? ''), $date)) { return null; }
        [$hour, $rest] = explode(':', $stamp, 2);
        if (!str_contains($rest, ':')) { $rest .= ':00'; }
        return BaganrikiTime::us($date[1].'-'.$date[2].'-'.$date[3].'T'.str_pad($hour, 2, '0', STR_PAD_LEFT).':'.$rest.'+09:00');
    }

    /** Earliest possible W1 commit, using only records that identify this particular publication. */
    public static function legacyPublicationBound(object $snap, ?object $pub, ?object $intent, ?int &$audited = null): ?int
    {
        $audited = null;
        if ($pub === null) { return null; }
        $stored = self::legacyPublicationUs($snap,$pub);
        $intentAt = BaganrikiWorker::dbUs($intent->created_at ?? null);
        if (\Schema::hasTable('t_horse_odds_finder_audit_events')) {
            $events = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id',$snap->id)
                ->where('race_id',$snap->race_id)->where('kind','PUBLISHED')->get();
            foreach ($events as $event) {
                if (($event->related_id ?? null) !== $pub->publication_id) { continue; }
                $raw = $event->diagnostics ?? null;
                if (!is_string($raw) || !BaganrikiJson::decode($raw)['ok']) { continue; }
                $data = json_decode($raw);
                if (($data->publication_id ?? null) !== $pub->publication_id || !is_string($data->committed_at ?? null)
                    || (isset($intent->intent_hash,$data->intent_hash) && $intent->intent_hash !== $data->intent_hash)) { continue; }
                $at = BaganrikiTime::us($data->committed_at);
                if ($at === null) { continue; }
                self::need($audited === null || $audited === $at,'PUBLICATION_REFERENCE_MISMATCH');
                $audited = $at;
            }
        }
        // The older intent may precede the commit. Only the explicitly recorded commit time is exact.
        if ($audited !== null) {
            self::need(($intentAt === null || $intentAt <= $audited) && ($stored === null || $stored <= $audited),
                'PUBLICATION_REFERENCE_MISMATCH');
        }
        $witness = $audited ?? $intentAt;
        if ($stored === null) { return $witness; }
        if ($witness === null || $witness <= $stored) { return $stored; }

        // A W1 clock can retain only a minute, second or a prefix of the fractional seconds.
        $stamp = $pub->published_at;
        $precision = 1;
        if (is_string($stamp)) {
            if (preg_match('/^\d{1,2}:\d{2}\z/', $stamp)) { $precision = 60000000; }
            elseif (preg_match('/\.(\d{1,6})/', $stamp, $fraction)) { $precision = 10 ** (6 - strlen($fraction[1])); }
            else { $precision = 1000000; }
        }
        self::need($witness - $stored < $precision,'PUBLICATION_REFERENCE_MISMATCH');
        return $witness;
    }

    /** W1 may lack a complete ledger. An observed cumulative withdrawal can still disprove a restored live list. */
    public static function legacyReadRoster(object $snap, ?object $live, ?object $pub, ?int $readAt, bool $lock = false): ?array
    {
        $roster = BaganrikiWorker::verifiedLiveRoster($snap, $live, false);
        if ($roster === null) { return null; }
        $frozen = $roster['roster'];
        $visible = $roster['withdrawn'];
        $visibleClose = BaganrikiWorker::dbUs($live->live_close ?? null);
        try { $revision = BaganrikiAttemptWindow::revision($live->state_revision ?? null); }
        catch (\InvalidArgumentException $invalid) { $revision = null; }
        $confirmed = []; $confirmedRevision = '0'; $rewound = false; $closeKnown = true; $undatedClock = false;
        $publishedAt = self::legacyPublicationUs($snap, $pub);
        if ($pub !== null && (string)$pub->snapshot_id === (string)$snap->id && ($readAt === null || $publishedAt === null || $publishedAt <= $readAt)) {
            $raw = $pub->evidence ?? null;
            $proof = is_string($raw) ? json_decode($raw) : null;
            if (!empty($proof->cancelled) && is_array($proof->cancelled) && BaganrikiJson::decode($raw)['ok']) {
                try { $confirmed = BaganrikiAttemptWindow::horseSet($proof->cancelled, $frozen); }
                catch (\InvalidArgumentException $invalid) { $confirmed = []; }
                if (array_diff($confirmed, $visible)) { return null; }
            }
            if (isset($pub->used_state_revision) && $publishedAt !== null) {
                try { $confirmedRevision = BaganrikiAttemptWindow::revision($pub->used_state_revision); }
                catch (\InvalidArgumentException $invalid) { /* Older publications may have no usable revision. */ }
            }
        }
        try {
            if (!\Schema::hasTable('t_horse_odds_finder_audit_events')) { return $roster; }
            $query = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $snap->id)
                ->where('race_id', $snap->race_id)->where('kind', 'R122_LIVE_APPLIED')->orderByDesc('new_revision');
            if ($lock) { $query->lockForUpdate(); }
            $changes = $query->get(['old_revision','new_revision','happened_at','diagnostics']);
        } catch (\Exception $error) { return null; }
        foreach ($changes as $change) {
            $when = BaganrikiWorker::dbUs($change->happened_at ?? null);
            try {
                $prior = BaganrikiAttemptWindow::revision($change->old_revision ?? null);
                $next = BaganrikiAttemptWindow::revision($change->new_revision ?? null);
                if (!self::immediatelyBefore($prior,$next)) { continue; }
            } catch (\InvalidArgumentException $invalid) { continue; }
            $inLive = $revision !== null && BaganrikiOutputSchema::decimals($next,$revision) <= 0;
            if ($readAt === null && $revision !== null && !$inLive) { return null; }
            if ($readAt !== null && $when === null && !$inLive) { continue; }
            $undated = $readAt !== null && $when === null && BaganrikiOutputSchema::decimals($next,$confirmedRevision) > 0;
            $futureInLive = $readAt !== null && $when !== null && $when > $readAt && $inLive;
            $before = $after = null;
            try {
                $raw = $change->diagnostics ?? null;
                self::need(is_string($raw) && BaganrikiJson::decode($raw)['ok'],'LIVE_STATE_UNAVAILABLE');
                $data = json_decode($raw);
                self::need(is_object($data) && (property_exists($data,'cancellations') || property_exists($data,'live_close')),
                    'LIVE_STATE_UNAVAILABLE');
                if (property_exists($data,'cancellations')) {
                    $delta = $data->cancellations;
                    self::need(is_array($delta->{'前'} ?? null) && is_array($delta->{'後'} ?? null),'LIVE_STATE_UNAVAILABLE');
                    $before = BaganrikiAttemptWindow::horseSet($delta->{'前'}, $frozen);
                    $after = BaganrikiAttemptWindow::horseSet($delta->{'後'}, $frozen);
                    self::need(count($after) > count($before) && !array_diff($before,$after),'LIVE_STATE_UNAVAILABLE');
                }
            } catch (\InvalidArgumentException $invalid) {
                // This later revision is already in the live row: its unreadable delta might include a withdrawal.
                if ($futureInLive || $undated) { return null; }
                continue;
            }
            if ($undated) {
                if ($before !== null || !is_object($data->live_close ?? null)
                    || !property_exists($data->live_close,'前') || !property_exists($data->live_close,'後')) { return null; }
                // This revision changes no horses. Walk to its predecessor to examine earlier withdrawals.
                // Until a dated predecessor also lies after the read, the exact clock revision stays unknown.
                $undatedClock = true;
            } elseif ($readAt === null || $when === null || $when <= $readAt) {
                if ($after !== null && array_diff($after,$visible)) { return null; }
                if (BaganrikiOutputSchema::decimals($next,$confirmedRevision) > 0) { $confirmedRevision = $next; }
                continue;
            }
            if ($revision === null || BaganrikiOutputSchema::decimals($next,$revision) > 0) {
                // An event outside the observed live revision cannot authorize removal of a horse at this read.
                if ($after !== null && array_intersect(array_diff($after,$before),$visible)) { return null; }
                continue;
            }
            // Undo the contiguous, dated suffix that was still in the future at the requested time.
            if ($next !== $revision || ($after !== null && $visible !== $after && $visible !== $before)) { return null; }
            if (!$undated) { $undatedClock = false; }
            if ($before !== null) { $visible = $before; }
            if (property_exists($data,'live_close')) {
                $delta = $data->live_close;
                $valid = is_object($delta) && property_exists($delta,'前') && property_exists($delta,'後');
                $previous = $delta->{'前'} ?? null; $shorter = $delta->{'後'} ?? null;
                foreach ([$shorter,$previous] as $value) {
                    if ($value !== null && ((!is_int($value) && !is_string($value)) || (string)(int)$value !== (string)$value || (int)$value <= 0)) { $valid = false; }
                }
                $valid = $valid && $shorter !== null && ($previous === null || (int)$shorter < (int)$previous)
                    && (!$closeKnown || $visibleClose === (int)$shorter || $visibleClose === ($previous === null ? null : (int)$previous));
                if (!$valid && $before === null && !$undated) { return null; }
                // A separate, verified cumulative withdrawal pair still identifies the horses at the earlier revision.
                $closeKnown = $closeKnown && $valid;
                $visibleClose = $closeKnown && $previous !== null ? (int)$previous : null;
            }
            $revision = $prior; $rewound = $rewound || !$undated;
        }
        if ($rewound) {
            if ($revision !== $confirmedRevision || array_diff($confirmed,$visible)) { return null; }
            $roster['withdrawn'] = $visible;
            $roster['state_at'] = ['revision'=>is_int($live->state_revision) ? (int)$revision : $revision,'close'=>$visibleClose];
        }
        if ($undatedClock) { $roster['state_at'] = ['revision'=>null,'close'=>null]; }
        return $roster;
    }

    /** Read the immutable clock and compare the denormalized SQL column in integer microseconds. */
    public static function frozenSales(object $snap, ?array &$input = null): int
    {
        $raw = $snap->common_json ?? null;
        $hash = $snap->snapshot_hash ?? null;
        self::need(is_string($raw) && is_string($hash) && hash_equals(hash('sha256',$raw),$hash), 'TIME_UNCOMPUTABLE');
        $input = BaganrikiFrozenInput::decodeForInspection($raw);
        self::need(is_array($input) && ($input['race_id'] ?? null) === ($snap->race_id ?? null)
            && is_string($snap->race_id ?? null) && BaganrikiCandidateSelection::isExpected($input['prompt_version'] ?? null),
            'TIME_UNCOMPUTABLE');
        $time = $input['time_contract']['sales_close_at'] ?? null;
        $cutoff = is_string($time) ? BaganrikiTime::us($time) : null;
        self::need($cutoff !== null && $cutoff === BaganrikiWorker::dbUs($snap->sales_close_at ?? null), 'TIME_UNCOMPUTABLE');
        return $cutoff;
    }

    /** The submitted writer records each state revision and both cumulative withdrawal sets in the same transaction. */
    public static function checkHistory(object $snap, object $live, array $roster, ?string $asOf = null, ?array &$atWithdrawn = null, ?array &$timeline = null, ?int $throughUs = null, ?array &$stateAt = null, bool $lockHistory = false, ?string $readRosterFrom = null): array
    {
        $sales = self::frozenSales($snap,$frozen);
        $stateRev = BaganrikiAttemptWindow::revision($live->state_revision ?? null);
        $query = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id',$snap->id)
            ->where('kind','R122_LIVE_APPLIED')->orderBy('new_revision');
        if ($lockHistory) $query->lockForUpdate();
        $events = $query->get(['race_id','old_revision','new_revision','happened_at','diagnostics']);
        $revision = '0'; $withdrawn = []; $close = null;
        if ($timeline !== null) { $timeline['0']=[]; }
        $pastCutoff = false; $undatedClock = false; $previousEvent = null;
        if ($throughUs !== null) { $stateAt = ['revision'=>'0','withdrawn'=>[], 'close'=>null]; }
        foreach ($events as $event) {
            if (($asOf !== null || $throughUs !== null) && $previousEvent !== null && (string)($event->new_revision ?? '') === $revision) {
                // The audit table has no unique state-revision key. A tied row at the signed boundary cannot be chosen by SQL order.
                self::need($event->race_id === $previousEvent->race_id && self::sameLiveTransition($previousEvent,$event),'LIVE_STATE_UNAVAILABLE');
                if ($throughUs !== null) {
                    $firstAt = BaganrikiWorker::dbUs($previousEvent->happened_at ?? null);
                    $otherAt = BaganrikiWorker::dbUs($event->happened_at ?? null);
                    self::need($firstAt === $otherAt || ($firstAt !== null && $otherAt !== null
                        && ($firstAt <= $throughUs) === ($otherAt <= $throughUs)), 'LIVE_STATE_UNAVAILABLE');
                }
                continue;
            }
            if ($asOf !== null && $revision === $asOf) { break; }
            $next = BaganrikiAttemptWindow::revision($event->new_revision ?? null);
            self::need($event->race_id === $snap->race_id && BaganrikiAttemptWindow::revision($event->old_revision ?? null) === $revision
                && self::immediatelyBefore($revision,$next), 'LIVE_STATE_UNAVAILABLE');
            $revision = $next;
            $raw = $event->diagnostics ?? null;
            self::need(is_string($raw) && BaganrikiJson::decode($raw)['ok'], 'LIVE_STATE_UNAVAILABLE');
            $data = json_decode($raw);
            self::need(is_object($data) && (property_exists($data,'cancellations') || property_exists($data,'live_close')), 'LIVE_STATE_UNAVAILABLE');
            $previousEvent = $event;
            if (property_exists($data,'cancellations')) {
                $delta = $data->cancellations;
                self::need(is_array($delta->{'前'} ?? null) && is_array($delta->{'後'} ?? null), 'LIVE_STATE_UNAVAILABLE');
                try {
                    $before = BaganrikiAttemptWindow::horseSet($delta->{'前'},$roster['roster']);
                    $after = BaganrikiAttemptWindow::horseSet($delta->{'後'},$roster['roster']);
                } catch (\InvalidArgumentException $e) { throw new \InvalidArgumentException('LIVE_STATE_UNAVAILABLE',0,$e); }
                self::need($before === $withdrawn && count($after) > count($before) && !array_diff($before,$after), 'LIVE_STATE_UNAVAILABLE');
                $withdrawn = $after;
            }
            if ($readRosterFrom === null && property_exists($data,'live_close')) {
                $delta = $data->live_close;
                self::need(is_object($delta) && property_exists($delta,'前') && property_exists($delta,'後'), 'TIME_UNCOMPUTABLE');
                $before = $delta->{'前'}; $after = $delta->{'後'};
                self::need(($close === null ? $before === null : (is_int($before) || is_string($before)) && (string)$before === (string)$close)
                    && (is_int($after) || is_string($after)) && (string)(int)$after === (string)$after
                    && (int)$after > 0 && (int)$after < $sales && ($close === null || (int)$after < $close), 'TIME_UNCOMPUTABLE');
                $close = (int)$after;
            }
            if ($timeline !== null) { $timeline[$revision]=$withdrawn; }
            if ($throughUs !== null) {
                $when = BaganrikiWorker::dbUs($event->happened_at ?? null);
                if ($when === null && $readRosterFrom !== null && !property_exists($data,'cancellations')) {
                    // The signed publication bounds the prefix. A later undated clock-only change cannot withdraw a horse.
                    if (BaganrikiOutputSchema::decimals($revision,$readRosterFrom) > 0) {
                        if (!$pastCutoff) $undatedClock = true;
                        continue;
                    }
                } else {
                    self::need($when !== null, 'LIVE_STATE_UNAVAILABLE');
                }
                if ($when !== null && $when > $throughUs) {
                    $pastCutoff = true;
                } else {
                    // The visible changes must form a revision prefix. Clock order within that prefix makes no difference.
                    self::need(!$pastCutoff, 'LIVE_STATE_UNAVAILABLE');
                    $stateAt = ['revision'=>$revision, 'withdrawn'=>$withdrawn, 'close'=>$close];
                    $undatedClock = false;
                }
            }
        }
        if ($asOf !== null) {
            self::need($revision === $asOf && BaganrikiOutputSchema::decimals($asOf,$stateRev) <= 0, 'LIVE_STATE_UNAVAILABLE');
            $atWithdrawn = $withdrawn;
            return $frozen;
        }
        self::need($revision === $stateRev && $withdrawn === $roster['withdrawn'], 'LIVE_STATE_UNAVAILABLE');
        if ($readRosterFrom !== null) {
            if ($undatedClock) { $stateAt['minimum_revision'] = $stateAt['revision']; $stateAt['revision'] = null; }
            return $frozen;
        }
        $stored = $live->live_close ?? null;
        $current = BaganrikiWorker::dbUs($stored);
        self::need(($stored === null || $current !== null) && $current === $close, 'TIME_UNCOMPUTABLE');
        return $frozen;
    }

    private static function rows(mixed $raw): array
    {
        self::need(is_string($raw), 'PUBLICATION_DATA_INVALID');
        $parsed = BaganrikiJson::decode($raw);
        self::need($parsed['ok'] && ($parsed['map']['kind']['[]'] ?? null) === 'arr', 'PUBLICATION_DATA_INVALID');
        // Preserve the pre-existing public API's JSON scalar representations after strict structural validation.
        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    /** The sealed selection, or the original normalized record, must support every displayed agreement claim. */
    private static function checkBonuses(array $rows, ?array $bonuses, ?array $proofs): void
    {
        $originalByRole = [];
        foreach ($rows as $row) {
            $n = (int)$row['horse_no'];
            $value = $bonuses === null ? ($row['bonus'] ?? null) : ($bonuses[$n] ?? null);
            // The historical normalized writer encoded integer-valued bonuses as 0.0 and 5.0.
            self::need(in_array($value,[0,5,0.0,5.0],true), 'PUBLICATION_DATA_INVALID');
            $proven = (int)$value === 5;
            if (array_key_exists('bonus',$row)) {
                self::need(in_array($row['bonus'],[0,5,0.0,5.0],true) && (int)$row['bonus'] === (int)$value, 'PUBLICATION_DATA_INVALID');
            }
            self::need(!array_key_exists('bonus_proven',$row) || $row['bonus_proven'] === $proven, 'PUBLICATION_DATA_INVALID');
            if ($proven && array_key_exists('both_public',$row)) {
                self::need($row['both_public'] === true, 'PUBLICATION_DATA_INVALID');
            }
            $hasCopy = array_key_exists('public_proof_hash',$row);
            $copy = $row['public_proof_hash'] ?? null;
            if ($proofs === null) {
                // Compact legacy rows bind the number in the intent; proof claims require an independent stored copy.
                self::need($copy === null && (!$proven || !array_key_exists('bonus_proven',$row)), 'PUBLICATION_DATA_INVALID');
                continue;
            }
            $hashes = $proofs[$n] ?? null;
            if (!$proven) {
                self::need($hashes === null && $copy === null, 'PUBLICATION_DATA_INVALID');
                continue;
            }
            self::need(is_array($hashes) && count($hashes) === 2 && (!$hasCopy || (is_array($copy) && count($copy) === 2)), 'PUBLICATION_DATA_INVALID');
            foreach (['1st','2nd'] as $role) {
                $hash = $hashes[$role] ?? null;
                self::need(is_string($hash) && preg_match('/^[a-f0-9]{64}$/D',$hash) === 1
                    && (!isset($originalByRole[$role]) || $originalByRole[$role] === $hash)
                    && (!$hasCopy || ($copy[$role] ?? null) === $hash), 'PUBLICATION_DATA_INVALID');
                $originalByRole[$role] = $hash;
            }
            self::need($hashes['1st'] !== $hashes['2nd'], 'PUBLICATION_DATA_INVALID');
        }
    }

    /** Only the authenticated race input and its official withdrawals determine the size of the public pool. */
    public static function allocation(array $frozen, array $roster, array $withdrawn): array
    {
        $mode = $frozen['allocation_mode'] ?? null;
        self::need(array_key_exists('allocation_mode',$frozen) && array_key_exists('quota',$frozen)
            && ($mode === null || in_array($mode,['FIRM','MIXED','VOLATILE'],true))
            && ($frozen['selection_enabled'] ?? null) === ($mode !== null)
            && is_array($frozen['runners'] ?? null), 'PUBLICATION_DATA_INVALID');
        $by = []; $ranks = [];
        foreach ($frozen['runners'] as $horse) {
            $n = $horse['horse_no'] ?? null; $rank = $horse['win_rank'] ?? null;
            self::need(is_int($n) && in_array($n,$roster,true) && !isset($by[$n])
                && is_int($rank) && $rank >= 1 && $rank <= count($roster) && !isset($ranks[$rank])
                // && ($horse['band'] ?? null) === ($rank <= 6 ? 'A' : ($rank <= 10 ? 'B' : 'D')), 'PUBLICATION_DATA_INVALID');   // 旧（〜20261214：帯の区切りを直に書いていた）
                // @ANCHOR-20261214-BANDS621  帯の区切りは凍結入力の版で決める（第6.2.1版は B＝7〜12・D＝13〜16・参考＝17・18）
                && ($horse['band'] ?? null) === BaganrikiAllocation::v04Band($rank, $frozen['prompt_version'] ?? null), 'PUBLICATION_DATA_INVALID');
            $by[$n] = $horse['band']; $ranks[$rank] = true;
        }
        self::need(count($by) === count($roster) && ($frozen['N'] ?? null) === count($by), 'PUBLICATION_DATA_INVALID');
        $prediction = BaganrikiCandidateSelection::publicationAllocation($mode,$by);
        self::need(($frozen['target_count'] ?? null) === $prediction['target_count']
            && self::sameQuota($frozen['quota'],$prediction['quota']), 'PUBLICATION_DATA_INVALID');
        $active = array_diff_key($by,array_fill_keys($withdrawn,true));
        $current = $withdrawn ? BaganrikiCandidateSelection::publicationAllocation($mode,$active) : $prediction;
        return $current + ['active_count'=>count($active),'prediction_quota'=>$prediction['quota'],
            'prediction_target'=>$prediction['target_count']];
    }

    private static function sameQuota(mixed $value, ?array $expected): bool
    {
        if ($expected === null) { return $value === null; }
        return is_array($value) && count($value) === 3 && ($value['A'] ?? null) === $expected['A']
            && ($value['B'] ?? null) === $expected['B'] && ($value['D'] ?? null) === $expected['D'];
    }

    /** MySQL PDO may return integers as canonical decimal strings. */
    private static function countColumn(object $pub, string $name, int $expected): void
    {
        $value = $pub->$name ?? null;
        self::need($value === null || ((is_int($value) || is_string($value)) && (string)$value === (string)$expected), 'PUBLICATION_DATA_INVALID');
        $pub->$name = $expected;
    }

    private static function mapColumn(mixed $raw): array
    {
        self::need(is_string($raw), 'PUBLICATION_DATA_INVALID');
        $parsed = BaganrikiJson::decode($raw);
        self::need($parsed['ok'] && ($parsed['map']['kind']['[]'] ?? null) === 'obj', 'PUBLICATION_DATA_INVALID');
        return json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    }

    /** A transfer satisfies its requested band but the horse stays in its real popularity band. */
    public static function checkFilled(array $quota, array $owners, array $moves, array $shortfalls, mixed $metricsMove = null): void
    {
        $filled = array_count_values($owners) + ['A'=>0,'B'=>0,'D'=>0];
        // @ANCHOR-20261116-METRICS-SELECTION  補正があったときは、入れた馬が対象帯にいて外した馬が公開に無いこと、補充・不足が無いことを確かめ、
        //   帯の数を基本配分へ戻してから今までどおり照合する（補正の無い公開は今までと同じ）
        if (is_array($metricsMove) && ($metricsMove['status'] ?? null) === 'APPLIED') {
            $add = $metricsMove['added'] ?? null; $rem = $metricsMove['removed'] ?? null;
            $dst = $metricsMove['target_band'] ?? null; $src = $metricsMove['source_band'] ?? null;
            self::need(($metricsMove['policy'] ?? null) === BaganrikiMetricsSelection::POLICY && is_int($add) && is_int($rem)
                && in_array($dst,['B','D'],true) && in_array($src,['A','B','D'],true) && $src !== $dst
                && ($owners[$add] ?? null) === $dst && !isset($owners[$rem]) && $moves === [] && $shortfalls === [], 'PUBLICATION_DATA_INVALID');
            --$filled[$dst]; ++$filled[$src];
        }
        $from = ['D'=>['B'],'B'=>['D'],'A'=>['B','D']];
        $seen = [];
        foreach ($moves as $move) {
            $n = $move['horse_no'] ?? null; $src = $move['actual'] ?? null; $dst = $move['requested'] ?? null;
            self::need(is_int($n) && !isset($seen[$n]) && is_string($src) && ($owners[$n] ?? null) === $src
                && is_string($dst) && isset($from[$dst]) && in_array($src,$from[$dst],true), 'PUBLICATION_DATA_INVALID');
            $seen[$n]=true; --$filled[$src]; ++$filled[$dst];
        }
        $expected = [];
        foreach (['A','B','D'] as $b) {
            $missing = $quota[$b]-$filled[$b];
            self::need($filled[$b]>=0 && $missing>=0, 'PUBLICATION_DATA_INVALID');
            if ($missing>0) { $expected[]=['band'=>$b,'requested'=>$quota[$b],'filled'=>$filled[$b],'missing'=>$missing]; }
        }
        self::need(self::sameFacts($shortfalls,$expected), 'PUBLICATION_DATA_INVALID');
    }

    /** Compare JSON values strictly, ignoring object key order but retaining the order of every list. */
    private static function sameFacts(mixed $left, mixed $right): bool
    {
        if (!is_array($left) || !is_array($right)) { return $left === $right; }
        if (count($left)!==count($right) || BaganrikiExpectedPacket::isList($left)!==BaganrikiExpectedPacket::isList($right)) { return false; }
        foreach ($right as $key=>$value) {
            if (!array_key_exists($key,$left) || !self::sameFacts($left[$key],$value)) { return false; }
        }
        return true;
    }

    /** The merger appends transfers after the direct picks in each donor band. */
    public static function orderedTransfers(array $quota, array $owners): array
    {
        $numbers = ['A'=>[], 'B'=>[], 'D'=>[]];
        foreach ($owners as $horse => $band) {
            $numbers[$band][] = $horse;
        }
        $extras = [];
        foreach ($numbers as $band => $horses) {
            $extras[$band] = array_slice($horses, $quota[$band]);
        }
        $moves = [];
        foreach (['D'=>['B'], 'B'=>['D'], 'A'=>['B','D']] as $vacancy => $donors) {
            $needed = max(0, $quota[$vacancy] - count($numbers[$vacancy]));
            foreach ($donors as $donor) {
                $taken = array_splice($extras[$donor], 0, $needed);
                foreach ($taken as $horse) {
                    $moves[] = ['horse_no'=>$horse, 'requested'=>$vacancy, 'actual'=>$donor];
                }
                $needed -= count($taken);
            }
        }
        return $moves;
    }

    private static function publicationSummary(object $pub, array $allocation, array $withdrawn, array $owners, ?array $selection, bool $display = false): void
    {
        self::need(is_array($allocation['prediction_quota']) && is_array($allocation['quota'])
            && !array_intersect(array_keys($owners),$withdrawn), 'PUBLICATION_DATA_INVALID');
        $evidence = isset($pub->evidence) ? self::mapColumn($pub->evidence) : [];
        $public = isset($pub->publication_quota) ? self::mapColumn($pub->publication_quota) : null;
        if ($public === null && $selection !== null) {
            $public = $allocation['quota']; $pub->publication_quota = json_encode($public,JSON_THROW_ON_ERROR);
        }
        self::need(is_array($public) && count($public)===3, 'PUBLICATION_DATA_INVALID');
        foreach (['A','B','D'] as $b) {
            self::need(is_int($public[$b] ?? null) && $public[$b]>=0 && $public[$b]<=7, 'PUBLICATION_DATA_INVALID');
        }
        $modern = $selection !== null || array_key_exists('actual_quota',$evidence) || array_key_exists('fill',$evidence);
        // Pre-R15.12 normalized records can bind a post-eligibility allocation in their intent.
        self::need($modern ? self::sameQuota($public,$allocation['quota']) : array_sum($public)<=$allocation['target_count'], 'PUBLICATION_DATA_INVALID');
        if (isset($pub->prediction_quota)) {
            self::need(self::sameQuota(self::mapColumn($pub->prediction_quota),$allocation['prediction_quota']), 'PUBLICATION_DATA_INVALID');
        } else {
            $pub->prediction_quota = json_encode($allocation['prediction_quota'],JSON_THROW_ON_ERROR);
        }
        self::countColumn($pub,'active_count',$allocation['active_count']);
        self::countColumn($pub,'prediction_target_count',$allocation['prediction_target']);
        self::countColumn($pub,'publication_target_count',array_sum($public));
        $actual = array_count_values($owners) + ['A'=>0,'B'=>0,'D'=>0];
        if (array_key_exists('cancelled',$evidence)) {
            self::need(is_array($evidence['cancelled']) && BaganrikiExpectedPacket::isList($evidence['cancelled'])
                && BaganrikiAttemptWindow::horseSet($evidence['cancelled'],$withdrawn)===$withdrawn, 'PUBLICATION_DATA_INVALID');
        }
        if (array_key_exists('actual_quota',$evidence)) {
            self::need(self::sameQuota($evidence['actual_quota'],$actual), 'PUBLICATION_DATA_INVALID');
        }
        $short = isset($pub->shortfalls) ? self::rows($pub->shortfalls) : ($selection['shortfalls'] ?? $evidence['shortfalls'] ?? []);
        self::need(is_array($short) && BaganrikiExpectedPacket::isList($short)
            && (!array_key_exists('shortfalls',$evidence) || self::sameFacts($evidence['shortfalls'],$short)), 'PUBLICATION_DATA_INVALID');
        if ($selection !== null) {
            self::need(self::sameQuota($selection['actual_quota'] ?? null,$actual)
                && self::sameFacts($selection['shortfalls'] ?? null,$short)
                && (!array_key_exists('fill',$evidence) || self::sameFacts($evidence['fill'],$selection['fill'] ?? null)), 'PUBLICATION_DATA_INVALID');
        }
        if ($modern) {
            $moves = $selection['fill'] ?? $evidence['fill'] ?? null;
            self::need(is_array($moves) && BaganrikiExpectedPacket::isList($moves), 'PUBLICATION_DATA_INVALID');
            // self::checkFilled($public,$owners,$moves,$short);   // 旧
            // @ANCHOR-20261116-METRICS-SELECTION  3指標の補正で1枠動かしたときは、その1対1の入替を確かめてから枠と照合する
            $metricsMove = $selection['metrics_selection'] ?? $evidence['metrics_selection'] ?? null;
            self::checkFilled($public,$owners,$moves,$short,$metricsMove);
            if (($metricsMove['status'] ?? null) !== 'APPLIED') {
                $expected = self::orderedTransfers($public, $owners);
                if (!self::sameFacts($moves, $expected)) {
                    // Only the unsealed historical annotation may be rebuilt for display.
                    // The candidate order and quota have already been checked against the intent.
                    self::need($display && $selection === null, 'PUBLICATION_DATA_INVALID');
                    self::checkFilled($public, $owners, $expected, $short);
                    $evidence['fill'] = $expected;
                    $evidence['fill_source'] = 'RECONSTRUCTED_FROM_PUBLICATION_ORDER';
                    $pub->evidence = json_encode($evidence, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
                }
            }
        }
        if (!isset($pub->shortfalls)) { $pub->shortfalls=json_encode($short,JSON_THROW_ON_ERROR); }
    }

    public static function hasCommittedIntent(object $snap): bool
    {
        return \Schema::hasTable('t_horse_odds_finder_publication_intents')
            && \DB::table('t_horse_odds_finder_publication_intents')->where('snapshot_id',$snap->id)->where('state','COMMITTED')->exists();
    }

    /** A new write may advance only a consistent prior publication, including the initial empty state. */
    public static function checkPrevious(object $snap, object $live): void
    {
        if (($live->latest_publication_id ?? null) === null && BaganrikiAttemptWindow::revision($live->publication_revision ?? null) === '0') {
            foreach (['t_horse_odds_finder_publications','t_horse_odds_finder_publication_intents'] as $table) {
                self::need(!\DB::table($table)->where('snapshot_id',$snap->id)->exists(), 'PUBLICATION_REFERENCE_MISMATCH');
            }
            return;
        }
        self::need(self::load($snap,$live)['pub'] !== null, 'PUBLICATION_REFERENCE_MISMATCH');
    }

    /** A completed retry returns the original saved result while the writer holds the live row and intent locks. */
    public static function replay(object $snap, object $live, object $intent, string $hash, array $read): array
    {
        self::need(($intent->intent_hash ?? null) === $hash && ($intent->state ?? null) === 'COMMITTED'
            && ($intent->publication_id ?? null) !== null
            && BaganrikiAttemptWindow::revision($intent->read_state_revision ?? null) === (string)$read['state']
            && BaganrikiAttemptWindow::revision($intent->read_response_revision ?? null) === (string)$read['response'],
            'PUBLICATION_REFERENCE_MISMATCH');
        if ((string)$intent->publication_id !== (string)($live->latest_publication_id ?? '')) {
            $head = $live->latest_publication_id ?? null;
            self::need($head !== null, 'PUBLICATION_REFERENCE_MISMATCH');
            $latestIntent = \DB::table('t_horse_odds_finder_publication_intents')->where('snapshot_id',$snap->id)
                ->where('publication_id',$head)->where('state','COMMITTED')->first();
            self::need($latestIntent !== null, 'PUBLICATION_REFERENCE_MISMATCH');
            self::load($snap,$live,$latestIntent);
        }
        $saved = self::load($snap,$live,$intent);
        $pub = $saved['pub'];
        $proof = [];
        if (($pub->evidence ?? null) !== null) {
            self::need(is_string($pub->evidence), 'PUBLICATION_DATA_INVALID');
            $parsed = BaganrikiJson::decode($pub->evidence);
            self::need($parsed['ok'] && ($parsed['map']['kind']['[]'] ?? null) === 'obj', 'PUBLICATION_DATA_INVALID');
            $proof = json_decode($pub->evidence,true);
        }
        $quota = json_decode((string)($pub->publication_quota ?? ''),true);
        $predicted = json_decode((string)($pub->prediction_quota ?? ''),true);
        self::need(is_array($quota) && is_array($predicted), 'PUBLICATION_DATA_INVALID');
        $actual = ['A'=>0,'B'=>0,'D'=>0];
        foreach ($saved['candidates'] as $horse) { ++$actual[$horse['band']]; }
        $replayed = ['candidates'=>$saved['candidates'],'quota'=>$quota,'prediction_quota'=>$predicted,
            'shortfalls'=>isset($pub->shortfalls) ? self::rows($pub->shortfalls) : [],
            'actual_quota'=>$actual,'proof'=>$proof['proof_roles'] ?? [],
            'used'=>['state'=>$read['state'],'response'=>$read['response'],'publication'=>(int)$intent->read_publication_revision]];
        foreach (['fill','role_issues','rank_source','rank_fallback','rank_notes'] as $field) {
            $replayed[$field] = $proof[$field] ?? [];
        }
        if (array_key_exists('race_metrics',$proof)) $replayed['race_metrics']=$proof['race_metrics'];
        if ($saved['candidates'] === []) {
            $zero = $proof['zero_candidate_evidence'] ?? null;
            if (is_array($zero)) { $zero['category'] = BaganrikiAnswer::zeroPublicationCategory($proof); }
            $replayed['zero_candidate_evidence'] = is_array($zero) ? $zero : null;
        }
        if (array_key_exists('metrics_selection',$proof)) $replayed['metrics_selection']=$proof['metrics_selection'];   // @ANCHOR-20261116-METRICS-SELECTION
        return $replayed;
    }

    /** Render the head observed by the caller's read transaction and verify the overlay at that read time.
     * For a past screen, supply its observed head and corresponding read state. The writer's published_at precedes SQL commit.
     */
    public static function forPublic(object $snap, ?object $live, int $asOfUs): array
    {
        self::need($live !== null && (string)($live->snapshot_id ?? '') === (string)$snap->id, 'LIVE_STATE_UNAVAILABLE');
        $clock = BaganrikiWorker::readClock($snap, $live, $asOfUs);
        $clock['read_at_us'] = $asOfUs;
        $head = $live->latest_publication_id ?? null;
        if ($head === null) {
            // With no committed head, keep the ordinary empty-state and revision checks.
            return self::load($snap, $live, null, false, $clock);
        }

        self::need(\Schema::hasTable('t_horse_odds_finder_publication_intents'), 'PUBLICATION_REFERENCE_MISMATCH');
        $intent = \DB::table('t_horse_odds_finder_publication_intents')->where('snapshot_id', $snap->id)
            ->where('publication_id', $head)->where('state','COMMITTED')->first();
        self::need($intent !== null, 'PUBLICATION_REFERENCE_MISMATCH');
        try {
            $view = self::load($snap, $live, $intent, false, $clock);
        } catch (\InvalidArgumentException $e) {
            if ($e->getMessage() !== 'PUBLICATION_DATA_INVALID') { throw $e; }
            // The original head, intent, candidates and digest still have to pass the historical allocation check.
            $view = self::load($snap, $live, $intent, true, $clock);
        }
        $at = BaganrikiWorker::dbUs($view['pub']->published_at ?? null);
        self::need($at !== null && $at <= $asOfUs, 'PUBLICATION_REFERENCE_MISMATCH');
        if (isset($intent->created_at)) {
            $intentAt = BaganrikiWorker::dbUs($intent->created_at);
            self::need($intentAt !== null && $intentAt <= $at, 'PUBLICATION_REFERENCE_MISMATCH');
        }
        // The signed state revision disambiguates changes recorded in the same microsecond as publication.
        $used = BaganrikiAttemptWindow::revision($intent->read_state_revision);
        $changes = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id',$snap->id)
            ->where('race_id',$snap->race_id)->where('kind','R122_LIVE_APPLIED')->orderBy('new_revision')
            ->get(['old_revision','new_revision','happened_at']);
        foreach ($changes as $change) {
            $old = $change->old_revision ?? null;
            $new = $change->new_revision ?? null;
            if ((!is_int($old) && !is_string($old)) || (!is_int($new) && !is_string($new))
                || !self::immediatelyBefore((string)$old, (string)$new)) { continue; }
            $when = BaganrikiWorker::dbUs($change->happened_at ?? null);
            if ($when === null) { continue; }
            if (BaganrikiOutputSchema::decimals((string)$new,$used) <= 0) {
                self::need($when <= $at, 'PUBLICATION_REFERENCE_MISMATCH');
            } elseif ((string)$old === $used) {
                // Later entries cannot undo or replace this first transition out of the authenticated publication state.
                self::need($at <= $when, 'PUBLICATION_REFERENCE_MISMATCH');
            }
        }
        $committedClock = BaganrikiWorker::deadlines($snap, $live, false, false, $at, $used);
        self::need($committedClock['ok'] && $at <= $committedClock['publish'], 'PUBLICATION_CLOCK_UNAVAILABLE');
        // A receipt used by this publication must predate both its commit and its effective reply cutoff.
        $view['answer_cutoff'] = min($at, $committedClock['reply']);
        $view['clock'] = $clock;
        $view['live_issue'] = null;
        try {
            $current = BaganrikiWorker::verifiedLiveRoster($snap, $live, false);
            self::need($current !== null, 'LIVE_STATE_UNAVAILABLE');
            try {
                $frozen = self::checkHistory($snap, $live, $current, null, $unused, $timeline, $asOfUs, $state);
            } catch (\InvalidArgumentException $invalid) {
                // A timing fault cannot erase a separately verifiable withdrawal history from a public screen.
                $frozen = self::checkHistory($snap, $live, $current, null, $unused, $timeline, $asOfUs, $state, false, $used);
            }
            self::need(BaganrikiOutputSchema::decimals($used,$state['minimum_revision'] ?? $state['revision']) <= 0,
                'PUBLICATION_REFERENCE_MISMATCH');
            unset($state['minimum_revision']);
            $current['withdrawn'] = $state['withdrawn'];
            $view['state_at'] = $state;
            $view['allocation'] = self::allocation($frozen, $current['roster'], $current['withdrawn']);
            $view['roster'] = $current;
            $remaining = [];
            $quota = ['A'=>0, 'B'=>0, 'D'=>0];
            foreach ($view['candidates'] as $row) {
                $no = (int)$row['horse_no'];
                if (!in_array($no, $current['withdrawn'], true)) {
                    $remaining[] = $no;
                    ++$quota[$row['band']];
                }
            }
            $view['uncancelled'] = $remaining;
            $view['quota'] = $quota;
        } catch (\InvalidArgumentException $e) {
            // The historical publication was verified through its own revision. A later gap affects the live figures only.
            if ($e->getMessage() === 'PUBLICATION_REFERENCE_MISMATCH') { throw $e; }
            $view['state_at'] = ['revision'=>null, 'close'=>null];
            $view['roster']['withdrawn'] = null;
            $view['allocation'] = ['active_count'=>null, 'target_count'=>null, 'quota'=>null];
            $view['uncancelled'] = null;
            $view['quota'] = null;
            $view['live_issue'] = $e->getMessage();
        }
        $view['available'] = self::saleableAt($clock,$asOfUs,$view['uncancelled']);
        return $view;
    }

    /** Original candidates may still be displayed after sale closes or its status becomes unknown. */
    public static function saleableAt(array $clock, int $asOfUs, ?array $remaining): ?array
    {
        if (($clock['race_started'] ?? null) === true
            || ($clock['ok'] && $asOfUs >= min($clock['sales'], $clock['live_close'] ?? $clock['sales']))) { return []; }
        return $clock['ok'] && ($clock['race_started'] ?? null) === false ? $remaining : null;
    }

    public static function load(object $snap, ?object $live, ?object $completed = null, bool $recoverHistoryQuota = false,
                                ?array $readClock = null): array
    {
        self::need($live !== null && \Schema::hasTable('t_horse_odds_finder_audit_events'), 'LIVE_STATE_UNAVAILABLE');
        if ($completed === null) {
            $roster = BaganrikiWorker::verifiedLiveRoster($snap,$live,false);
            self::need($roster !== null, 'LIVE_STATE_UNAVAILABLE');
            $timeline = [];
            $frozen = self::checkHistory($snap,$live,$roster,null,$unused,$timeline,$readClock['read_at_us'] ?? null,$state);
            if ($state !== null) { $roster['withdrawn'] = $state['withdrawn']; }
            $clock = $readClock ?? BaganrikiWorker::deadlines($snap,$live);
            if ($readClock === null) {
                self::need($clock['ok'] && $clock['race_started'] !== null, 'PUBLICATION_CLOCK_UNAVAILABLE');
            }
        } else {
            // An already committed ID uses the official withdrawal history at its own revision.
            $raw = $snap->frozen_nums ?? null;
            $nums = is_string($raw) ? json_decode($raw) : $raw;
            self::need(is_array($nums) && BaganrikiExpectedPacket::isList($nums), 'PUBLICATION_DATA_INVALID');
            $roster = ['roster'=>BaganrikiAttemptWindow::horseSet($nums,range(1,18))];
            $asOf = BaganrikiAttemptWindow::revision($completed->read_state_revision ?? null);
            $frozen = self::checkHistory($snap,$live,$roster,$asOf,$atWithdrawn);
            $roster['withdrawn'] = $atWithdrawn;
            $clock = null;
        }
        self::need(is_array($frozen['runners'] ?? null), 'PUBLICATION_DATA_INVALID');
        // common_json omits the self-hash; frozenSales has already verified its exact bytes.
        $frozen['snapshot_hash']=(string)$snap->snapshot_hash;
        $bands = array_column($frozen['runners'],'band','horse_no');
        $numbers = array_keys($bands); sort($numbers,SORT_NUMERIC);
        self::need($numbers === $roster['roster'] && count($numbers) === count($frozen['runners']), 'PUBLICATION_DATA_INVALID');
        $revision = BaganrikiAttemptWindow::revision($live->publication_revision ?? null);
        $stateRev = BaganrikiAttemptWindow::revision($live->state_revision ?? null);
        $responseRev = BaganrikiAttemptWindow::revision($live->response_revision ?? null);
        $liveAllocation = self::allocation($frozen,$roster['roster'],$roster['withdrawn']);
        $out = ['allocation'=>$liveAllocation,'pub'=>null, 'candidates'=>null, 'available'=>null, 'quota'=>null,
                'roster'=>$roster, 'clock'=>$clock, 'state_at'=>$state ?? null, 'race_metrics'=>null];
        self::need(\Schema::hasTable('t_horse_odds_finder_publications'), 'PUBLICATION_REFERENCE_MISMATCH');
        $pubs = \DB::table('t_horse_odds_finder_publications')->where('snapshot_id', $snap->id);
        $head = $live->latest_publication_id ?? null;
        $id = $completed === null ? $head : ($completed->publication_id ?? null);
        if ($completed !== null) {
            self::need($id !== null && $head !== null && ($completed->state ?? null) === 'COMMITTED'
                && (string)($completed->snapshot_id ?? '') === (string)$snap->id, 'PUBLICATION_REFERENCE_MISMATCH');
        }
        if ($id === null) {
            self::need($revision === '0' && !$pubs->exists() && !self::hasCommittedIntent($snap), 'PUBLICATION_REFERENCE_MISMATCH');
            return $out;
        }

        self::need((is_int($id) && $id > 0) || (is_string($id) && $id !== '' && trim($id) === $id), 'PUBLICATION_REFERENCE_MISMATCH');
        $pub = $pubs->where('publication_id', $id)->first();
        self::need($pub !== null && (string) $pub->publication_id === (string) $id
            && \Schema::hasTable('t_horse_odds_finder_publication_intents'), 'PUBLICATION_REFERENCE_MISMATCH');
        $intent = \DB::table('t_horse_odds_finder_publication_intents')->where('snapshot_id', $snap->id)
            ->where('id', $pub->intent_id)->where('publication_id', $id)->where('state', 'COMMITTED')->first();
        self::need($intent !== null && (string) $intent->publication_id === (string) $id && $intent->state === 'COMMITTED',
            'PUBLICATION_REFERENCE_MISMATCH');
        $previous = BaganrikiAttemptWindow::revision($intent->read_publication_revision ?? null);
        $latest = (string)$id === (string)$head;
        self::need(BaganrikiOutputSchema::decimals($previous,$revision) < 0 && self::immediatelyBefore($previous,$revision) === $latest,
            'PUBLICATION_REFERENCE_MISMATCH');
        if ($completed !== null) {
            self::need((string)$intent->id === (string)($completed->id ?? '')
                && $intent->intent_hash === ($completed->intent_hash ?? null), 'PUBLICATION_REFERENCE_MISMATCH');
        }
        if ($recoverHistoryQuota) {
            // The completed-intent path replayed the withdrawal ledger at this publication's read revision.
            self::need($completed !== null && is_array($liveAllocation['quota']), 'PUBLICATION_DATA_INVALID');
            $pub = clone $pub;
            $atCommit = BaganrikiHistoryQuota::signedLegacyQuota($snap, $pub, $intent, $liveAllocation['target_count'])
                ?? $liveAllocation['quota'];
            $pub->publication_quota = json_encode($atCommit, JSON_THROW_ON_ERROR);
            $pub->publication_target_count = array_sum($atCommit);
            // Only return this reconstruction if the intent/selection and publication summary below also verify.
        }
        $usedState = BaganrikiAttemptWindow::revision($pub->used_state_revision ?? null);
        $usedResponse = BaganrikiAttemptWindow::revision($pub->used_response_revision ?? null);
        self::need($usedState === BaganrikiAttemptWindow::revision($intent->read_state_revision ?? null)
            && $usedResponse === BaganrikiAttemptWindow::revision($intent->read_response_revision ?? null)
            && BaganrikiOutputSchema::decimals($usedState,$stateRev) <= 0 && BaganrikiOutputSchema::decimals($usedResponse,$responseRev) <= 0, 'PUBLICATION_REFERENCE_MISMATCH');

        $rows = self::rows($pub->candidates ?? null);
        $numbers=[]; $seen=[]; $identity=[]; $available=[];
        $quota=['A'=>0,'B'=>0,'D'=>0];
        self::need(count($rows) <= 7, 'PUBLICATION_DATA_INVALID');
        foreach ($rows as $row) {
            $n=$row['horse_no'] ?? null; $band=$row['band'] ?? null;
            if (is_string($n) && preg_match('/^(?:[1-9]|1[0-8])$/D',$n) === 1) { $n=(int) $n; }
            self::need(is_array($row) && is_int($n) && in_array($n,$roster['roster'],true) && !isset($seen[$n])
                && is_string($band) && isset($quota[$band]) && $bands[$n] === $band, 'PUBLICATION_DATA_INVALID');
            $seen[$n]=true; $numbers[]=$n;
            $identity[]=['horse_no'=>$n,'band'=>$band,'bonus'=>$row['bonus'] ?? null];
            if (!in_array($n,$roster['withdrawn'],true)) { $available[]=$n; ++$quota[$band]; }
        }
        if ($completed !== null) {
            self::need(!array_intersect($numbers,$roster['withdrawn']), 'PUBLICATION_DATA_INVALID');
        }
        $hash=$intent->intent_hash ?? null;
        self::need(is_string($hash) && preg_match('/^[a-f0-9]{64}$/D',$hash) === 1, 'PUBLICATION_REFERENCE_MISMATCH');
        // Some deployments store the W9 fields on the linked intent. Both copies must agree when present.
        $seal=[];
        foreach (['selection_json','payload_sha256','publication_sha256'] as $key) {
            $a=$pub->$key ?? null; $b=$intent->$key ?? null;
            self::need($a===null || $b===null || $a===$b, 'PUBLICATION_DATA_INVALID');
            if ($a!==null || $b!==null) { $seal[$key]=$a ?? $b; }
        }
        $selection = null;
        if ($seal) {
            $saved=$seal+['race_id'=>$snap->race_id,'snapshot_hash'=>$snap->snapshot_hash,'intent_hash'=>$hash,'publication_id'=>$id];
            try { $selection=BaganrikiAttemptWindow::savedPublication($snap->race_id,$snap->snapshot_hash,$hash,$saved)['selection']; }
            catch (\InvalidArgumentException $e) { throw new \InvalidArgumentException('PUBLICATION_DATA_INVALID',0,$e); }
            self::need(($selection['public_candidates'] ?? null)===$numbers, 'PUBLICATION_DATA_INVALID');
            self::checkBonuses($rows,$selection['agreement_bonus'] ?? [],$selection['public_proof_hashes'] ?? []);
            if (BaganrikiRaceMetrics::enabled($frozen)) $out['race_metrics']=BaganrikiRaceMetrics::publicValues($frozen,$selection['race_metrics']??null);
            $guard = $selection['publication_guard'];
            self::need(($guard['revisions']['publication_revision'] ?? null) === (string)$intent->read_publication_revision
                && ($guard['revisions']['state_revision'] ?? null) === $usedState
                && ($guard['revisions']['response_revision'] ?? null) === $usedResponse
                && is_array($guard['active_horse_nos'] ?? null)
                && !array_diff(array_diff($roster['roster'],$roster['withdrawn']),$guard['active_horse_nos'])
                && ($completed === null || array_values(array_diff($roster['roster'],$roster['withdrawn'])) === $guard['active_horse_nos']),
                'PUBLICATION_REFERENCE_MISMATCH');
        } else {
            // The submitted publisher's original row format binds the display order, bands and bonus to the intent.
            $storedProofs = null;
            if (($pub->public_proof_hash ?? null) !== null) {
                self::need(is_string($pub->public_proof_hash), 'PUBLICATION_DATA_INVALID');
                $decoded = BaganrikiJson::decode($pub->public_proof_hash);
                self::need($decoded['ok'] && is_array($decoded['value'])
                    && (($decoded['map']['kind']['[]'] ?? null) === 'obj' || $decoded['value'] === []), 'PUBLICATION_DATA_INVALID');
                $storedProofs = $decoded['value'];
            }
            self::checkBonuses($rows,null,$storedProofs);
            $savedQuota=json_decode((string) ($pub->publication_quota ?? ''),true);
            self::need(is_array($savedQuota) && count($savedQuota)===3 && isset($savedQuota['A'],$savedQuota['B'],$savedQuota['D']),
                'PUBLICATION_DATA_INVALID');
            self::need((string)$id === 'pub-'.$snap->race_id.'-'.$snap->generation.'-'.substr($hash,0,12), 'PUBLICATION_REFERENCE_MISMATCH');
            $intentData=['snapshot_hash'=>(string)$snap->snapshot_hash,'quota'=>$savedQuota,'candidates'=>$identity,
                'revisions'=>['state'=>(int)$usedState,'response'=>(int)$usedResponse]];
            if (BaganrikiRaceMetrics::enabled($frozen)) {
                $evidenceRaw=$pub->evidence??null;
                self::need(is_string($evidenceRaw),'PUBLICATION_DATA_INVALID');
                $decoded=BaganrikiJson::decode($evidenceRaw);
                self::need($decoded['ok'] && ($decoded['map']['kind']['[]']??null)==='obj','PUBLICATION_DATA_INVALID');
                $savedEvidence=json_decode($evidenceRaw,true,512,JSON_THROW_ON_ERROR);
                self::need(array_key_exists('race_metrics',$savedEvidence),'PUBLICATION_DATA_INVALID');
                $intentData['race_metrics']=$savedEvidence['race_metrics'];
                $out['race_metrics']=BaganrikiRaceMetrics::publicValues($frozen,$savedEvidence['race_metrics']);
            }
            $canon=BaganrikiPrompt::canonical($intentData);
            self::need((string)(int)$usedState===$usedState && (string)(int)$usedResponse===$usedResponse
                && $canon !== null && hash_equals($hash,hash('sha256',$canon)), 'PUBLICATION_DATA_INVALID');
        }
        $atPublication = $completed !== null ? $roster['withdrawn'] : ($timeline[$usedState] ?? null);
        self::need(is_array($atPublication), 'PUBLICATION_REFERENCE_MISMATCH');
        if ($selection !== null) {
            self::need(array_values(array_diff($roster['roster'],$atPublication)) === $selection['publication_guard']['active_horse_nos'], 'PUBLICATION_REFERENCE_MISMATCH');
        }
        $allocation = $atPublication === $roster['withdrawn'] ? $liveAllocation : self::allocation($frozen,$roster['roster'],$atPublication);
        $orderedOwners = [];
        foreach ($numbers as $horse) { $orderedOwners[$horse] = $bands[$horse]; }
        self::publicationSummary($pub,$allocation,$atPublication,$orderedOwners,$selection,$readClock !== null);
        $out['pub']=$pub; $out['candidates']=$rows; $out['available']=$available; $out['quota']=$quota;
        return $out;
    }
}
