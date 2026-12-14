<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use DB;
use App\Constants\Constants;
use App\Services\AnthropicService;

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * BaganrikiAnswer  新しい予想を画面の形にするときの部品（補充・理由文・状態）
 * ═══════════════════════════════════════════════════════════════════════════
 */
final class BaganrikiAnswer
{
    /**
     * @ANCHOR-20261108-PREDICTION-EARLYFILL  1st・2nd とも、使える馬を返せないまま終わったか
     *   終わった＝送信中・予約中の試行が無い。使えない＝失敗・結果不明、または受け取ったが採否確定で使える馬が0頭。
     *   どちらか一方でも使える馬があれば false（その場合は公開を待つ）。読めないときも false（今までどおり待つ）。
     */
    public static function predictionBothRolesFailed(int $snapshotId): bool
    {
        try {
            return \DB::transaction(static function () use ($snapshotId) {
                foreach (['1st', '2nd'] as $role) {
                    $attempts = \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $snapshotId)
                        ->where('role', $role)->get(['status']);
                    if (count($attempts) === 0) { return false; }
                    $received = false;
                    foreach ($attempts as $attempt) {
                        if (!in_array($attempt->status ?? null, BaganrikiWorker::TERMINAL, true)) { return false; }
                        if ($attempt->status === BaganrikiWorker::RECEIVED) { $received = true; }
                    }
                    if ($received) {
                        $hasUsableAnswer = null;
                        BaganrikiRaceState::roleSettled($snapshotId, $role, $hasUsableAnswer);
                        if ($hasUsableAnswer !== false) { return false; }
                    }
                }
                return true;
            });
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 発走時刻（日本時間）をマイクロ秒で。読めなければ null */
    public static function predictionAnchorUs(string $date, string $st): ?int
    {
        $st = trim($st);
        if (!preg_match('/^\d{1,2}:\d{2}(?::\d{2})?$/', $st)) { return null; }
        if (strlen($st) <= 5) { $st .= ':00'; }
        if (strlen($st) === 7) { $st = '0' . $st; }
        return BaganrikiTime::us($date . 'T' . $st . '+09:00');
    }

    /**
     * 新しい予想を出せないレース。旧方式の保存済みがあれば、それを旧方式の保存済みの返し方で見せます。
     *   'first' / 'second' が null の側は、呼び出し側が旧方式の処理へ進みます（保存済みを返すだけ）。
     *   保存済みが無い側は undetermined で返し、旧方式のAIは呼びません
     *   （2nd は統合結果まで保存済みのときだけ旧方式へ。1stだけ保存済みで2ndへ進むと DeepSeek を呼ぶため）。
     */
    public static function predictionLegacySavedOrUndetermined($date, $kaisuu, $basho, $day, $race, string $reason): array
    {
        $und = AiController::predictionUndetermined($date, $kaisuu, $basho, $day, $race, $reason);
        $has1 = \DB::table('t_horse_odds_finder_ai_analysis')
                  ->where('date', $date)->where('kaisuu', $kaisuu)->where('basho_code', $basho)
                  ->where('day', $day)->where('race', $race)->exists();
        if (!$has1) { return $und; }
        $hasMerge = \DB::table('t_horse_odds_finder_ai_analysis2')
                      ->where('date', $date)->where('kaisuu', $kaisuu)->where('basho_code', $basho)
                      ->where('day', $day)->where('race', $race)->exists()
                 && \DB::table('t_horse_odds_finder_ai_merge_result')
                      ->where('date', $date)->where('kaisuu', (int) $kaisuu)->where('basho_code', $basho)
                      ->where('day', (int) $day)->where('race', (int) $race)->exists();
        return ['state' => 'LEGACY_SAVED', 'first' => null, 'second' => $hasMerge ? null : $und['second']];
    }

    public static function predictionNotReady($date, $kaisuu, $basho, $day, $race, string $why): array
    {
        $base = ['date' => $date, 'kaisuu' => $kaisuu, 'basho_code' => $basho, 'day' => $day,
                 'race' => $race, 'analysis_text' => '', 'not_ready' => true,
                 'prediction_method' => 'new', 'prediction_state' => $why];
        return ['state' => $why, 'first' => $base, 'second' => $base];
    }

    public static function predictionUndetermined($date, $kaisuu, $basho, $day, $race, string $reason): array
    {
        $base = ['date' => $date, 'kaisuu' => $kaisuu, 'basho_code' => $basho, 'day' => $day,
                 'race' => $race, 'analysis_text' => '',
                 'prediction_method' => 'new', 'prediction_state' => 'UNAVAILABLE'];
        return ['state' => 'UNAVAILABLE', 'first' => $base,
                'second' => $base + ['merged_horses' => [], 'upset_race' => null, 'upset_race_status' => '不明',
                                     'status' => 'undetermined', 'status_reason' => $reason]];
    }

    /** 枠（A・B・D の頭数）を読みます。読めなければ全部0 */
    public static function predictionQuotaOf($pubQuota, $snapQuota): array
    {
        foreach ([$pubQuota, $snapQuota] as $raw) {
            $q = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
            if (!is_array($q)) { continue; }
            if (isset($q[0])) { return ['A' => (int) $q[0], 'B' => (int) ($q[1] ?? 0), 'D' => (int) ($q[2] ?? 0)]; }
            if (array_key_exists('A', $q) || array_key_exists('B', $q) || array_key_exists('D', $q)) {
                return ['A' => (int) ($q['A'] ?? 0), 'B' => (int) ($q['B'] ?? 0), 'D' => (int) ($q['D'] ?? 0)];
            }
        }
        return ['A' => 0, 'B' => 0, 'D' => 0];
    }

    /**
     * 足りない頭数を、凍結した出走馬から人気順で選びます。
     * @param array $have すでに出す馬（'num','band' を持つ行）
     * @return array [['num' => 馬番, 'band' => 帯], …]
     */
    public static function predictionFillRows(array $in, array $quota, array $have, array $cancelled,
                                              array $aiPos = [], bool $detail = false): array
    {
        $pool = ['A' => [], 'B' => [], 'D' => []];
        $taken = [];
        foreach ($have as $h) { $taken[(int) $h['num']] = true; }
        foreach ((array) ($in['runners'] ?? []) as $r) {
            $no = (int) ($r['horse_no'] ?? 0);
            $b = (string) ($r['band'] ?? '');
            if ($no <= 0 || !isset($pool[$b]) || isset($taken[$no]) || in_array($no, $cancelled, true)) { continue; }
            $pool[$b][] = ['no' => $no, 'rank' => is_numeric($r['win_rank'] ?? null) ? (int) $r['win_rank'] : 99,
                           'ai' => $aiPos[$no] ?? 999];
        }
        foreach ($pool as $b => $list) {
            usort($list, static fn($x, $y) => ($x['ai'] <=> $y['ai']) ?: ($x['rank'] <=> $y['rank']) ?: ($x['no'] <=> $y['no']));
            $pool[$b] = $list;
        }
        $haveN = ['A' => 0, 'B' => 0, 'D' => 0];
        foreach ($have as $h) { $b = (string) ($h['band'] ?? ''); if (isset($haveN[$b])) { $haveN[$b]++; } }
        $out = ['A'=>[], 'B'=>[], 'D'=>[]];
        // @ANCHOR-20261115-PREDICTION-REFILL  合計は枠の合計（頭数）を超えない
        //   11/15 京都12R：公開のときに D の不足を A の根拠のある馬で埋めていたため、帯ごとに数えると D が1頭足りず、
        //   補充で1頭足して 8頭（頭数7）になっていました。帯ごとの不足に加えて、全体の残りの数でも止めます。
        $room = max(0, array_sum(array_map('intval', $quota)) - count($have));
        $takeFrom = static function (string $requested, string $b, int $n) use (&$pool, &$out, &$room, $detail): int {
            $got = 0;
            while ($got < $n && $room > 0 && $pool[$b] !== []) {
                $room--;
                $x = array_shift($pool[$b]);
                $row = ['num' => $x['no'], 'band' => $b];
                if ($detail) {
                    $row['requested_band'] = $requested;
                    $row['order_source'] = $x['ai'] !== 999 ? 'BAND_RANK' : ($x['rank'] !== 99 ? 'POPULARITY' : null);
                }
                $out[$requested][] = $row;
                $got++;
            }
            return $n - $got;   // まだ足りない数
        };
        // Reserve each band's own references before lending any remaining horse to another band.
        $missing = [];
        foreach (['A', 'B', 'D'] as $b) {
            $need = max(0, (int) ($quota[$b] ?? 0) - $haveN[$b]);
            $missing[$b] = $takeFrom($b, $b, $need);
        }
        foreach (['D'=>['B'], 'B'=>['D'], 'A'=>['B','D']] as $b => $donors) {
            foreach ($donors as $from) {
                if ($missing[$b] === 0) { break; }
                $missing[$b] = $takeFrom($b, $from, $missing[$b]);
            }
        }
        return array_merge($out['A'], $out['B'], $out['D']);
    }

    public static function displayScore(mixed $value): ?int
    {
        if (!is_numeric($value) || !is_finite((float)$value)) { return null; }
        return (int)min(100, max(0, round((float)$value)));
    }

    /** Replay the normalized historical writer only with the admitted roles and original publication state. */
    public static function recoveredScores(object $snapshot, object $pub, array $input, array $evidence, array $accepted, array $ranks): array
    {
        $admitted = $evidence['rank_source'] ?? null;
        $cancelled = $evidence['cancelled'] ?? null;
        if (!isset($snapshot->id, $pub->snapshot_id, $pub->intent_id, $pub->used_response_revision)
            || (string)$snapshot->id !== (string)$pub->snapshot_id || isset($pub->selection_json)
            || !BaganrikiWorker::isExpectedSnapshot($snapshot) || !is_array($admitted) || !$admitted
            || !is_array($cancelled) || !BaganrikiExpectedPacket::isList($cancelled)) { return []; }
        foreach (['1st','2nd'] as $role) {
            if (!array_key_exists($role,$admitted) && !self::roleRejected($evidence,$role)) { return []; }
        }
        foreach ($admitted as $role => $sources) {
            if (!in_array($role,['1st','2nd'],true) || ($accepted[$role]['complete'] ?? null) !== true
                || !is_array($sources) || !$sources
                || BaganrikiPrompt::sortDeep($ranks[$role]['rank_source'] ?? null) !== BaganrikiPrompt::sortDeep($sources)) { return []; }
        }
        $quota = json_decode((string)$pub->publication_quota,true);
        $intent = \DB::table('t_horse_odds_finder_publication_intents')->where('snapshot_id',$snapshot->id)
            ->where('id',$pub->intent_id)->where('publication_id',$pub->publication_id)->where('state','COMMITTED')->first();
        if (!is_array($quota) || $intent === null || !BaganrikiHistoryQuota::matchesNormalizedIntent($snapshot,$pub,$intent,$quota)) { return []; }
        $active = array_values(array_diff(array_keys(self::displayRanks($input)), $cancelled));
        $read = static fn($role) => isset($admitted[$role]) ? [$accepted[$role],$ranks[$role]] : [[],null];
        $replay = BaganrikiCandidateSelection::submittedPublication($snapshot, $active, $read);
        $savedJson = BaganrikiJson::decode((string)$pub->candidates);
        $saved = $savedJson['value'];
        if (!$savedJson['ok'] || $replay['rank_source'] != $admitted || $replay['quota'] != $quota
            || !is_array($saved) || count($saved) !== count($replay['candidates'])) { return []; }
        $scores = [];
        $proofs = json_decode((string)($pub->public_proof_hash ?? ''),true);
        foreach ($replay['candidates'] as $i => $row) {
            $old = $saved[$i];
            $score = self::displayScore($row['score']);
            $bonus = $old['bonus'] ?? null;
            if ((int)($old['horse_no'] ?? 0) !== $row['horse_no'] || ($old['band'] ?? null) !== $row['band']
                || !in_array($bonus,[0,0.0,5,5.0],true) || (int)$bonus !== $row['bonus']) { return []; }
            // A rounded or capped display tie cannot authenticate the original integrated scores.
            if (self::displayScore($old['score'] ?? null) !== null) {
                $key = BaganrikiJson::pathKey([$i,'score']);
                $decimal = $savedJson['map']['num'][$key]['decimal'] ?? null;
                if ($decimal === null && is_string($old['score'])
                    && preg_match('/^([+-]?)(\d*)(?:\.(\d*))?([eE][+-]?\d+)?$/D', trim($old['score']), $parts)) {
                    // Older numeric strings can carry a leading plus, padding or a bare decimal point.
                    $integer = ltrim($parts[2], '0');
                    $fraction = $parts[3] ?? '';
                    $literal = ($parts[1] === '-' ? '-' : '') . ($integer === '' ? '0' : $integer)
                        . ($fraction === '' ? '' : '.' . $fraction) . ($parts[4] ?? '');
                    $numeric = BaganrikiJson::decode($literal);
                    $decimal = $numeric['map']['num']['[]']['decimal'] ?? null;
                }
                if ($decimal !== BaganrikiPrompt::numToDecimalString($row['score'])) { return []; }
            }
            if ($row['bonus'] === 5) {
                foreach (['1st','2nd'] as $role) {
                    $stored = $proofs[$row['horse_no']][$role] ?? null;
                    if (!is_string($stored) || $stored !== ($row['public_proof_hash'][$role] ?? null)) { return []; }
                }
            }
            $scores[$row['horse_no']] = $score;
        }
        return $scores;
    }

    public static function roleRejected(?array $evidence, string $role): bool
    {
        return in_array($evidence['role_issues'][$role] ?? null, ['EXPECTED_ROLE_NOT_VERIFIED', 'EXPECTED_ROLE_MISSING',
            'EXPECTED_NO_ADMISSIBLE_RECEIPT', 'EXPECTED_NO_APPROVED_ORIGINAL'], true);
    }

    /** A published empty list can have several causes. Only the recorded eligible sets support a specific one. */
    public static function zeroPublicationCategory(?array $evidence): string
    {
        $unknown = 'ZERO_CANDIDATE_REASON_UNCONFIRMED';
        $proof = $evidence['zero_candidate_evidence'] ?? null;
        $byRole = $proof['eligible_by_role'] ?? null;
        if (($proof['complete'] ?? null) !== true || !is_array($byRole) || !$byRole
            || array_diff(array_keys($byRole), ['1st','2nd'])) { return $unknown; }
        // The submitted writer records one rank-source entry per admitted role, even with no ranked horses.
        if (array_key_exists('rank_source', $evidence)) {
            $sources = $evidence['rank_source'];
            if (!is_array($sources) || array_diff_key($byRole, $sources) || array_diff_key($sources, $byRole)) {
                return $unknown;
            }
            foreach ($sources as $role => $byBand) {
                if (!is_array($byBand)) { return $unknown; }
                $ranked = false;
                foreach ($byBand as $band => $source) {
                    if (!in_array($band, ['A','B','D'], true)) { return $unknown; }
                    if ($source === 'NONE') { continue; }
                    // @ANCHOR-20261211-RANK-SERVER-ADJUST  SERVER_ADJUSTED（サーバー補正）を足した
                    if (!in_array($source, ['RESPONSE','PREVIOUS','PREVIOUS_KEPT','EVIDENCE_RANK','EXPLICIT_FALLBACK','SERVER_ADJUSTED'], true)) {
                        return $unknown;
                    }
                    $ranked = true;
                }
                // A recorded rank requires an eligible horse. All three explicit NONE bands rule every horse out.
                if (($ranked && $byRole[$role] === []) || (!$ranked && count($byBand) === 3 && $byRole[$role] !== [])) {
                    return $unknown;
                }
            }
        }
        if (array_key_exists('role_issues', $evidence)) {
            $issues = $evidence['role_issues'];
            if (!is_array($issues)) { return $unknown; }
            foreach ($byRole as $role => $_) { if (self::roleRejected($evidence, $role)) { return $unknown; } }
        }
        $set = static function ($list): ?array {
            if (!is_array($list) || !BaganrikiExpectedPacket::isList($list)) { return null; }
            $seen = [];
            foreach ($list as $no) {
                if (!is_int($no) || $no < 1 || $no > 18 || isset($seen[$no])) { return null; }
                $seen[$no] = true;
            }
            sort($list, SORT_NUMERIC);
            return $list;
        };
        $eligible = [];
        foreach ($byRole as $list) {
            $nos = $set($list);
            if ($nos === null) { return $unknown; }
            foreach ($nos as $no) { $eligible[$no] = true; }
        }
        $nos = array_keys($eligible);
        sort($nos, SORT_NUMERIC);
        $cancelled = $set($evidence['cancelled'] ?? null);
        if ($cancelled === null || array_diff($nos, $cancelled)
            || $set($proof['eligible_nos'] ?? null) !== $nos || ($proof['eligible_count'] ?? null) !== count($nos)
            || $set($proof['withdrawn_eligible_nos'] ?? null) !== $nos || ($proof['withdrawn_eligible_count'] ?? null) !== count($nos)
            || ($proof['active_eligible_nos'] ?? null) !== [] || ($proof['active_eligible_count'] ?? null) !== 0) {
            return $unknown;
        }
        $category = $nos ? 'ALL_ELIGIBLE_WITHDRAWN_BEFORE_PUBLICATION' : 'EVALUATED_NO_ELIGIBLE';
        return ($proof['category'] ?? null) === $category ? $category : $unknown;
    }

    public static function noRegularReason(object $snap, ?object $pub, ?array $evidence, array $cancelled, ?bool &$cacheable = null): string
    {
        if ($pub === null) {
            return ($snap->mode_status ?? null) === 'UNRESOLVED' && ($snap->allocation_mode ?? null) === null
                ? '市場分類が確定せず、選出を停止しました。' : '正式公開はありません。';
        }
        if (!isset($pub->publication_id, $pub->snapshot_id, $snap->id) || (string) $pub->publication_id === ''
            || (string) $pub->snapshot_id !== (string) $snap->id) { return '正式候補の記録を確認できません。'; }
        $published = json_decode((string) ($pub->candidates ?? ''));
        if (!is_array($published)) { return '正式候補の記録を確認できません。'; }
        if ($published === []) {
            $category = self::zeroPublicationCategory($evidence);
            if ($category === 'ALL_ELIGIBLE_WITHDRAWN_BEFORE_PUBLICATION'
                && !self::confirmsPublicationWithdrawals($snap, $pub, $evidence, $cancelled, $cacheable)) {
                $category = 'ZERO_CANDIDATE_REASON_UNCONFIRMED';
            }
            return match ($category) {
                'EVALUATED_NO_ELIGIBLE' => '評価済み・正式候補0頭です。',
                'ALL_ELIGIBLE_WITHDRAWN_BEFORE_PUBLICATION' => '評価時の適格馬が公開前にすべて取消・除外となり、正式候補は0頭でした。',
                default => '公開時の正式候補は0頭です。理由は未確認です。',
            };
        }
        $nos = [];
        foreach ($published as $row) {
            $no = $row->horse_no ?? null;
            if (is_string($no) && preg_match('/^(?:[1-9]|1[0-8])$/D', $no)) { $no = (int) $no; }
            if (!is_int($no) || $no < 1 || $no > 18 || isset($nos[$no]) || !in_array($no,$cancelled,true)) {
                return '現在の正式候補を確認できません。';
            }
            $nos[$no] = true;
        }
        return '公開候補は全馬取消・除外となりました（元の馬番 ' . implode('・',array_keys($nos)) . '）。';
    }

    /** A later withdrawal is not evidence of one at the committed publication's revision. */
    private static function confirmsPublicationWithdrawals(object $snap, object $pub, array $evidence, array $current, ?bool &$cacheable): bool
    {
        if (!BaganrikiWorker::isExpectedSnapshot($snap) || !isset($pub->intent_id, $pub->used_state_revision)
            || (string)$pub->used_state_revision === '0' || array_diff($evidence['cancelled'], $current)) {
            return false;
        }
        try {
            $intent = \DB::table('t_horse_odds_finder_publication_intents')->where('snapshot_id', $snap->id)
                ->where('id', $pub->intent_id)->where('publication_id', $pub->publication_id)->where('state', 'COMMITTED')->first();
            if ($intent === null || (string)$pub->used_state_revision !== (string)$intent->read_state_revision) { return false; }
            $full = \DB::table('t_horse_odds_finder_snapshots')->where('id', $snap->id)->first();
            $live = \DB::table('t_horse_odds_finder_live_states')->where('snapshot_id', $snap->id)->first();
            if ($full === null || !BaganrikiWorker::isExpectedSnapshot($full)) { return false; }
            $read = BaganrikiPublishedRead::load($full, $live, $intent, true);
            $claimed = $evidence['cancelled'];
            sort($claimed, SORT_NUMERIC);
            return $read['candidates'] === [] && $read['roster']['withdrawn'] === $claimed;
        } catch (\RuntimeException $error) {
            $cacheable = false;
            return false;
        } catch (\InvalidArgumentException | \JsonException $error) {
            return false;
        }
    }

    /** 当該レースの凍結時と同じハッシュを検証できた市場だけを表示に使う。 */
    public static function displayInput(object $snapshot, string $raceId): array
    {
        $hash = $snapshot->snapshot_hash ?? null;
        $version = $snapshot->release_version ?? null;
        if (!is_string($hash) || !is_string($version) || $version === '' || $raceId === ''
            || ($snapshot->race_id ?? null) !== $raceId) {
            return [];
        }
        $common = $snapshot->common_json ?? null;
        if (is_string($common) && $common !== '' && hash_equals($hash, hash('sha256', $common))) {
            $decoded = BaganrikiJson::decode($common);
            if (!$decoded['ok'] || !is_array($decoded['value'])) return [];
            $in = BaganrikiFrozenInput::typedValues($decoded);
            return ($in['race_id'] ?? null) === $raceId && ($in['prompt_version'] ?? null) === $version ? $in : [];
        }
        // 旧保存データで共通原文がない場合も、役割欄を外すと同じ共通ハッシュになるものだけ。
        foreach (['1st', '2nd'] as $role) {
            $raw = $snapshot->{'input_json_' . $role} ?? null;
            if (!is_string($raw) || $raw === '') continue;
            $decoded = BaganrikiJson::decode($raw);
            if (!$decoded['ok'] || !is_array($decoded['value'])) continue;
            $in = $decoded['value'];
            if (($in['ai_role'] ?? null) !== $role || ($in['race_id'] ?? null) !== $raceId
                || ($in['prompt_version'] ?? null) !== $version || ($in['snapshot_hash'] ?? null) !== $hash
                || ($in['snapshot_hash_version'] ?? null) !== BaganrikiPrompt::HASH_VERSION) continue;
            foreach (BaganrikiPrompt::HASH_EXCLUDE as $key) unset($in[$key]);
            $canonical = BaganrikiJson::encode(BaganrikiPrompt::sortDeep($in), $decoded['map']);
            if (hash_equals($hash, hash('sha256', $canonical))) {
                $typed = BaganrikiFrozenInput::typedValues($decoded);
                foreach (BaganrikiPrompt::HASH_EXCLUDE as $key) unset($typed[$key]);
                return $typed;
            }
        }
        return [];
    }

    public static function displayRanks(array $in): array
    {
        $ranks = $seenRank = [];
        $size = $in['N'] ?? null;
        $runners = $in['runners'] ?? null;
        if (!is_int($size) || $size < 1 || $size > 18 || !is_array($runners)
            || !BaganrikiExpectedPacket::isList($runners) || count($runners) !== $size) return [];
        foreach ($runners as $row) {
            $no = $row['horse_no'] ?? null;
            $rank = $row['win_rank'] ?? null;
            if (!is_int($no) || $no < 1 || $no > 18 || isset($ranks[$no])
                || !is_int($rank) || $rank < 1 || $rank > $size || isset($seenRank[$rank])
                // || ($row['band'] ?? null) !== BaganrikiAllocation::v04Band($rank)) return [];   // 旧（〜20261214）
                || ($row['band'] ?? null) !== BaganrikiAllocation::v04Band($rank, $in['prompt_version'] ?? null)) return [];   // @ANCHOR-20261214-BANDS621  帯の区切りは凍結入力の版で
            $ranks[$no] = $rank;
            $seenRank[$rank] = true;
        }
        return $ranks;
    }

    /** Resolve an observation for exactly one horse, field and slot at or before the input freeze. */
    private static function displaySource(array $in, int $no, string $field, ?int $slot, string $unit): ?array
    {
        $key = 'horse/' . $no . '/' . $field . '/' . ($slot ?? 'None');
        $refs = array_key_exists('input_indices', $in) ? ($in['input_indices'][$key] ?? null)
            : ['h' . $no . '_' . $field . ($slot === null ? '' : '_' . $slot)];
        if (!is_array($refs) || array_keys($refs) !== [0] || !is_string($refs[0])) return null;
        $ref = $refs[0];
        $e = $in['source_registry'][$ref] ?? null;
        if (!is_array($e) || ($e['source_ref'] ?? null) !== $ref || !is_string($in['race_id'] ?? null)
            || ($e['race_id'] ?? null) !== $in['race_id'] || ($e['scope'] ?? null) !== 'HORSE'
            || ($e['horse_nos'] ?? null) !== [$no] || ($e['field'] ?? null) !== $field
            || !array_key_exists('slot_offset', $e) || $e['slot_offset'] !== $slot
            || ($e['unit'] ?? null) !== $unit || ($e['source_kind'] ?? null) !== 'OBSERVED') return null;
        $time = static fn($v) => is_string($v) ? BaganrikiTime::us($v) : null;
        $seen = $time($e['observed_at'] ?? null);
        $at = $time($e['available_at'] ?? null);
        $freeze = $time($in['input_freeze_at'] ?? null);
        if ($seen === null || $at === null || $freeze === null || $seen > $at || $at > $freeze) return null;
        if ($slot !== null) {
            $audit = $in['collection_audit'][$slot] ?? null;
            if (($audit['status'] ?? null) !== 'ADOPTED' || $time($audit['response_received_at'] ?? null) !== $seen
                || $time($audit['available_at'] ?? null) !== $at) return null;
        }
        return $e;
    }

    /** 画面と理由文で同じ馬・券種・観測時点の値を使う。 */
    public static function displayOdds(array $in, int $no): array
    {
        $odds = $place = [];
        foreach ([['win_odds', 6], ['win_odds', 21], ['place_min', 6], ['place_max', 6]] as [$field, $slot]) {
            $key = $field . '_' . $slot;
            $odds[$key] = null;
            $e = self::displaySource($in, $no, $field, $slot, 'odds');
            $v = $e['value'] ?? null;
            // Legacy writers intentionally preserve long source decimals as strings.
            $parts = BaganrikiExpectedPacket::oddsParts($v);
            if ($parts === null || $parts[0] < 1) continue;
            $value = (float) $parts[2];
            if (!is_finite($value)) continue;
            $odds[$key] = $value;
            if ($field !== 'win_odds') $place[$field] = $parts;
        }
        // Compare saved decimal digits before rounding either endpoint for the screen.
        if (isset($place['place_min'], $place['place_max'])
            && (($place['place_min'][0] <=> $place['place_max'][0]) ?: strcmp($place['place_min'][1], $place['place_max'][1])) > 0) {
            $odds['place_min_6'] = $odds['place_max_6'] = null;
        }
        return $odds;
    }

    /** 出典一覧の数値（無い・数値でなければ null） */
    public static function predictionRegNum(array $reg, string $ref): ?float
    {
        $v = $reg[$ref]['value'] ?? null;
        return is_numeric($v) ? (float) $v : null;
    }

    /** 選出理由（凍結した入力の値と、確かめた根拠の系統だけで作る決まった形の文） */
    public static function predictionReason(array $reg, int $no, array $families, ?array $displayOdds = null, ?array $input = null): string
    {
        $parts = [];
        $labels = [];
        foreach (array_keys(AiController::PREDICTION_FAMILY_LABEL) as $f) {
            if (in_array($f, $families, true)) { $labels[] = AiController::PREDICTION_FAMILY_LABEL[$f]; }
        }
        if ($labels !== []) {
            // @ANCHOR-20261108-PREDICTION-NOLABEL  「確かめた根拠：」の文字は出さない（11/7 豊田さんの指示）
            $parts[] = implode('、', $labels) . '（' . count($labels) . '系統）';
        }
        $fmt = static fn(?float $v) => ($v === null) ? null : sprintf('%.1f', $v);
        $price = static fn(string $key) => $displayOdds !== null
            ? ($displayOdds[$key] ?? null) : self::predictionRegNum($reg, 'h' . $no . '_' . $key);
        $w6  = $fmt($price('win_odds_6'));
        $w21 = $fmt($price('win_odds_21'));
        if ($w6 !== null) {
            $parts[] = '6分前の単勝 ' . $w6 . '倍' . ($w21 !== null ? '（21分前 ' . $w21 . '倍）' : '');
        }
        $p1 = $fmt($price('place_min_6'));
        $p2 = $fmt($price('place_max_6'));
        if ($p1 !== null && $p2 !== null) { $parts[] = '複勝 ' . $p1 . '〜' . $p2 . '倍'; }
        $fin = $dates = $records = [];
        $chronological = true;
        for ($i = 1; $i <= 3; $i++) {
            $field = 'past_finish_' . $i;
            $dateField = 'past_date_' . $i;
            $result = $input === null ? ($reg['h' . $no . '_' . $field] ?? null) : self::displaySource($input, $no, $field, null, 'rank');
            $dated = $input === null ? ($reg['h' . $no . '_' . $dateField] ?? null) : self::displaySource($input, $no, $dateField, null, 'date');
            $date = $dated['value'] ?? null;
            if ($date !== null) {
                $records[$i] = true;
                if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m)
                    || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
                    || ($input !== null && str_replace('-', '', $date) >= substr($input['race_id'], 0, 8))) continue;
                if ($dates !== [] && $date >= end($dates)) $chronological = false;
                $dates[$i] = $date;
            }
            $v = $result['value'] ?? null;
            if ((is_int($v) && $v > 0) || (is_string($v) && preg_match('/^[1-9]\d?$/D', $v))) {
                $records[$i] = true;
                $fieldSize = 'past_num_horses_' . $i;
                $sizeRow = $input === null ? ($reg['h' . $no . '_' . $fieldSize] ?? null)
                    : self::displaySource($input, $no, $fieldSize, null, 'horses');
                $size = $sizeRow['value'] ?? null;
                if (((is_int($size) && $size > 0) || (is_string($size) && preg_match('/^[1-9]\d*$/D', $size)))
                    && (int) $v > (int) $size) continue;
                $fin[$i] = (int) $v . '着';
            } elseif (in_array($v, ['取消','出走取消','除外','競走除外','中止','競走中止','失格'], true)) {
                $fin[$i] = $v;
            }
        }
        $recorded = array_keys($records + $fin);
        if ($recorded !== []) {
            $last = max($recorded);
            if ($chronological && count($fin) === $last && count(array_filter($fin, static fn($v) => str_ends_with($v, '着'))) === $last) {
                $parts[] = '近' . $last . '走 ' . implode('・', $fin);
            } else {
                $lines = [];
                for ($i = 1; $i <= $last; $i++) {
                    $lines[] = ($dates[$i] ?? '履歴' . $i . '件目') . ' ' . ($fin[$i] ?? '着順未確認');
                }
                $parts[] = implode('、', $lines);
            }
        }
        return ($parts === []) ? '' : implode('。', $parts) . '。';
    }
}
