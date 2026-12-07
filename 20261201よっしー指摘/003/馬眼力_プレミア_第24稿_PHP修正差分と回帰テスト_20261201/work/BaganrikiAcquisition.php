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
 * @ANCHOR-20261020-PREDICTION-ACQ  取得バッチの採用（SLOT_FIRST_VALID_COMMITTED_V1）
 * ═══════════════════════════════════════════════════════════════════════════
 * 根拠：server_contract_r12.2.txt 8章／詳細設計書 4.2・4.3
 *
 *   ・採用できるバッチを available_at → response_received_at → batch_id の
 *     昇順に並べ、最初の1件を採用します。batch_id は固定のバイト順で比べます。
 *   ・6分前だけは「同じバッチの中に全活動馬の有効な単勝がある」ことが追加条件です。
 *     別のバッチの馬を混ぜて揃えません。揃わなければ計算不能にします。
 *   ・それ以外の時点の部分欠損は欠損のまま信号へ伝えます。
 *     「全スロット完備」という新しい足切りを足しません。
 *   ・未確定の監査行は採用しません。available_at を予定時刻で埋めません。
 */
final class BaganrikiAcquisition
{
    public const STRICT_MARKET_VERSION = 'baganriki-v041-r12-2-w2-score7-yellow-v2-20261201-r24';

    /** Reconfirm a horse flagged on a different schedule from an adopted 3-minute or final watch.
     * These batches are only for the live roster. They never supply frozen odds. */
    public static function reconfirmedWatchWithdrawals(string $raceId, int $anchorUs, int $asOfUs, array $receipts): array
    {
        $otherHorses = []; $lastOtherSchedule = null;
        foreach ($receipts as $receipt) {
            if ($receipt['anchor_us'] === $anchorUs || $receipt['confirmed_us'] > $asOfUs) { continue; }
            $lastOtherSchedule = max($lastOtherSchedule ?? $receipt['confirmed_us'], $receipt['confirmed_us']);
            foreach ($receipt['horse_nos'] as $no) { $otherHorses[$no] = true; }
        }
        if (!$otherHorses || !\Schema::hasTable('baganriki_acquisition_batches')) { return []; }
        $confirmed = [];
        $batches = \DB::table('baganriki_acquisition_batches')->where('race_id',$raceId)
            ->whereIn('slot',BaganrikiTime::WATCH_SLOTS)->where('committed',1)->where('validation_result','ADOPTED')->get();
        foreach ($batches as $batch) {
            $slot = (int)$batch->slot;
            $scheduled = BaganrikiWorker::dbUs($batch->slot_scheduled_at ?? null);
            $request = BaganrikiWorker::dbUs($batch->request_started_at ?? null);
            $received = BaganrikiWorker::dbUs($batch->response_received_at ?? null);
            $available = BaganrikiWorker::dbUs($batch->available_at ?? null);
            $updated = BaganrikiWorker::dbUs($batch->source_updated_at ?? null);
            $raw = $batch->raw_payload ?? null;
            // ImportKeibaOdds rounds the remaining whole seconds to the nearest minute before requesting.
            // A watch may start 29 seconds early. At 30 seconds early the writer selects a different slot.
            if ($scheduled !== BaganrikiTime::slotScheduled($anchorUs,$slot) || $request === null || $request < $scheduled - 29_000_000
                || $request <= $lastOtherSchedule
                || $received === null || $request > $received || $available === null || $received > $available || $available > $asOfUs
                || (($batch->source_updated_at ?? null) !== null && ($updated === null || $updated > $received))
                || !is_string($batch->batch_id ?? null) || $batch->batch_id === '' || !is_string($raw)
                || hash('sha256',$raw) !== ($batch->payload_hash ?? null)) { continue; }
            foreach (BaganrikiRaceState::withdrawalsFromPayload($raw) as $no) {
                if (isset($otherHorses[$no])) { $confirmed[$no] = true; }
            }
        }
        return array_keys($confirmed);
    }

    /** Comparison of complete observations only. The raw SHA-256 stays the receipt's audit identity. */
    public static function withdrawalPayloadKey(string $raw): ?string
    {
        $parsed = BaganrikiJson::decode($raw);
        if (!$parsed['ok'] || ($parsed['map']['kind'][BaganrikiJson::pathKey([])] ?? null) !== 'arr') { return null; }
        $rowKeys = [];
        foreach ($parsed['value'] as $i => $row) {
            if (($parsed['map']['kind'][BaganrikiJson::pathKey([$i])] ?? null) !== 'obj') { return null; }
            $rowKeys[] = hash('sha256', serialize(self::observationValue($row, $parsed['map'], [$i])));
        }
        sort($rowKeys, SORT_STRING);
        return hash('sha256', implode('', $rowKeys));
    }

    private static function observationValue(mixed $value, array $map, array $path): array
    {
        [$kind, $scalar] = BaganrikiOutputSchema::scalar($value, $map, $path);
        if (count($path) === 2 && ($kind === 'string' || $kind === 'number')) {
            $field = $path[1];
            if ($field === 'num' && (is_string($value) || is_int($value))
                && preg_match('/^0*(?:[1-9]|1[0-8])$/D', trim((string) $scalar))) {
                return ['horse_no', (int) $scalar];
            }
            if (in_array($field, ['tan', 'fuku_min', 'fuku_max'], true)) {
                $decimal = BaganrikiSnapshot::decOrNull($scalar);
                if ($decimal !== null) { return ['odds', $decimal]; }
                if ($kind === 'string' && in_array(trim($scalar), ['取消', '除外'], true)) {
                    return ['withdrawal', trim($scalar)];
                }
            }
        }
        if ($kind !== 'array' && $kind !== 'object') { return [$kind, $scalar]; }
        $children = [];
        foreach ($value as $key => $child) {
            // The acquisition reader treats an omitted or null quote as the same missing observation.
            if ($kind === 'object' && count($path) === 1 && $child === null
                && in_array($key, ['tan', 'fuku_min', 'fuku_max'], true)) { continue; }
            $children[$key] = self::observationValue($child, $map, [...$path, $kind === 'object' ? (string) $key : $key]);
        }
        if ($kind === 'object') { ksort($children, SORT_STRING); }
        return [$kind, $children];
    }

    /**
     * スロット1つぶんの採用バッチを選びます。
     *
     * @param int        $slot      スロット分数（21/18/15/12/9/6）
     * @param array      $batches   監査行の配列。各要素に batch_id・各実時刻・
     *                              values[馬番]=['win'=>文字列|null,'place_min'=>…] を持つ
     * @param array      $activeNums 活動馬の馬番（6分前の全頭確認に使う）
     * @param int|null   $anchorUs  発走時刻（予定時刻が無い行のため）
     * @param array $priorWithdrawals 確定取消の馬番別出典（batch_id、available_us）
     * @return array ['status'=>'ADOPTED'|'UNAVAILABLE', 'batch'=>array|null,
     *                'reason'=>string|null, 'code'=>string|null, 'rejected'=>array]
     */
    public static function pick(int $slot, array $batches, array $activeNums,
                                ?int $anchorUs = null, array $priorWithdrawals = [], bool $strictMarket = false): array
    {
        $ok = []; $rejected = [];
        foreach ($batches as $b) {
            if (($b['committed'] ?? true) !== true) {
                $rejected[] = ['batch_id' => $b['batch_id'] ?? null,
                               'code' => 'NOT_COMMITTED',
                               'reason' => '監査行が未確定（保存commit前）'];
                continue;
            }
            $r = BaganrikiTime::acceptBatch($slot, $b, $anchorUs);
            if (!$r['ok']) {
                $rejected[] = ['batch_id' => $b['batch_id'] ?? null,
                               'code' => $r['code'], 'reason' => $r['reason']];
                continue;
            }
            $known = [];
            $conflicts = [];
            $candidateTime = BaganrikiTime::us($b['available_at']);
            foreach ($priorWithdrawals as $no => $record) {
                if ($record['available_us'] > $candidateTime) { continue; }
                $known[] = $no;
                if (isset($b['cancel_with_quote'][$no])) {
                    $conflicts[$no] = $record['batch_id'];
                    continue;
                }
                $values = $b['values'][$no] ?? [];
                foreach (['win', 'place_min', 'place_max'] as $field) {
                    if (self::usableDecimal($values[$field] ?? null)) {
                        $conflicts[$no] = $record['batch_id'];
                        break;
                    }
                }
            }
            if ($conflicts) {
                $rejected[] = ['batch_id' => $b['batch_id'], 'code' => 'CANCEL_CONFLICT',
                    'reason' => '先行採用バッチで取消・除外が確定した馬に数値あり（馬番 '
                        . implode('・', array_keys($conflicts)) . '）', 'withdrawal_batches' => $conflicts];
                continue;
            }
            if (!empty($b['cancel_with_quote'])) {
                $numbers = array_keys($b['cancel_with_quote']);
                $rejected[] = ['batch_id' => $b['batch_id'], 'code' => 'CANCEL_CONFLICT',
                    'reason' => '同じ馬の取消・除外と数値のオッズが同じバッチ内で矛盾（馬番 '
                        . implode('・', $numbers) . '）', 'withdrawal_batches' => array_fill_keys($numbers, $b['batch_id'])];
                continue;
            }
            if ($slot === 6) {
                $selfCancel = array_map('intval', (array) ($b['cancelled'] ?? []));
                $activeForB = array_values(array_diff($activeNums, $selfCancel, $known));
                $missing = self::missingWin($b, $activeForB, $strictMarket);
                if (!empty($missing)) {
                    $rejected[] = ['batch_id' => $b['batch_id'] ?? null,
                                   'code' => 'FREEZE_ODDS_MISSING',
                                   'reason' => '6分前の単勝が同じバッチに揃っていない（馬番 '
                                             . implode('・', $missing) . '）'];
                    continue;
                }
            }
            $ok[] = $b;
        }
        if (empty($ok)) {
            return ['status' => 'UNAVAILABLE', 'batch' => null, 'rejected' => $rejected,
                    'code' => ($slot === 6) ? 'FREEZE_ODDS_MISSING' : 'ACQUISITION_DEADLINE_EXCEEDED',
                    'reason' => '採用できるバッチがありません'];
        }
        usort($ok, static function (array $x, array $y): int {
            $a = BaganrikiTime::us($x['available_at']);
            $b = BaganrikiTime::us($y['available_at']);
            if ($a !== $b) { return $a <=> $b; }
            $a = BaganrikiTime::us($x['response_received_at']);
            $b = BaganrikiTime::us($y['response_received_at']);
            if ($a !== $b) { return $a <=> $b; }
            // batch_id は固定のバイト順
            return strcmp((string) ($x['batch_id'] ?? ''), (string) ($y['batch_id'] ?? ''));
        });
        return ['status' => 'ADOPTED', 'batch' => $ok[0], 'rejected' => $rejected,
                'code' => null, 'reason' => null];
    }

    /** 6分前に単勝が無い活動馬の馬番 */
    private static function missingWin(array $b, array $activeNums, bool $strictMarket): array
    {
        $vals = $b['values'] ?? [];
        $miss = [];
        foreach ($activeNums as $n) {
            $w = $vals[$n]['win'] ?? null;
            $valid = $strictMarket ? self::marketOdd($w) !== null : self::usableDecimal($w);
            if (!$valid) { $miss[] = (int) $n; }
        }
        sort($miss);
        return $miss;
    }

    /** 使える十進数の文字列か（0・負・空・「取消」は不可） */
    public static function usableDecimal($v): bool
    {
        // @ANCHOR-20261023-NARU-RAWEXACT  文字列・整数・小数だけを検査します（bool・配列・object は不正値）
        if (!is_string($v) && !is_int($v) && !is_float($v)) { return false; }
        if (is_float($v) && (is_nan($v) || is_infinite($v))) { return false; }
        $s = self::decimalText($v);
        if ($s === '' || $s === '取消' || $s === '除外') { return false; }
        // ══════════════════════════════════════════════════════════════
        // @ANCHOR-20261020-PREDICTION-DIGITS
        // ══════════════════════════════════════════════════════════════
        //   小数4桁までしか受け取らず、5桁以上を黙って欠損にしていました。
        //   契約9章は「整数・小数は最大128桁」です。
        //   【旧】'/^\d+(?:\.\d{1,4})?$/'
        if (!preg_match('/^\d{1,128}(?:\.\d{1,128})?$/', $s)) { return false; }
        return (ltrim($s, '0.') !== '');   // 0 や 0.0000 は不可
    }

    /** Market odds have a floor of 1.0. Compare the decimal digits before any display rounding. */
    public static function marketOdd(mixed $value): ?string
    {
        $decimal = BaganrikiSnapshot::decOrNull(self::decimalText($value));
        return $decimal !== null && BaganrikiOutputSchema::decimals($decimal, '1') >= 0 ? $decimal : null;
    }

    /**
     * @ANCHOR-20261023-NARU-RAWEXACT  数値を十進数の文字列にします（指数表記にしない）
     *   厳密な読み取りで丸まる数値はすでに文字列です。ここに float で来るのは
     *   PHP の float で正確に表せる値だけなので、指数表記を避けて十進で書き出します。
     */
    public static function decimalText($v): string
    {
        if (is_string($v)) { return trim($v); }
        if (is_int($v))    { return (string) $v; }
        if (is_float($v)) {
            // @ANCHOR-20261023-NARU-AUDIT10  【旧】sprintf('%.20F') は小数20桁で切るので、1e-25 が 0 になりました
            //   （011再精査10版の追加139項目「small exponent」で見つかりました）。
            //   【いま】元へ戻せる最短の表記（json_encode）を、文字の操作だけで十進へ直します。
            $t = BaganrikiPrompt::numToDecimalString($v);
            return $t === '' ? '0' : $t;
        }
        return '';
    }

    /**
     * collection_audit を組み立てます（入力JSONの最上位に入る項目）。
     * 採用時は ADOPTED と各時刻、欠損時は UNAVAILABLE と空でない理由。
     * 時刻を作り話で埋めません。
     */
    public static function buildAudit(array $picked): array
    {
        $out = [];
        foreach (BaganrikiTime::INPUT_SLOTS as $slot) {
            $p = $picked[$slot] ?? null;
            if ($p === null || ($p['status'] ?? '') !== 'ADOPTED') {
                $out[(string) $slot] = [
                    'status' => 'UNAVAILABLE',
                    'reason' => ($p['reason'] ?? null) ?: 'このスロットの採用バッチがありません',
                ];
                continue;
            }
            $b = $p['batch'];
            $out[(string) $slot] = [
                'status'               => 'ADOPTED',
                'batch_id'             => $b['batch_id'] ?? null,
                'payload_hash'         => $b['payload_hash'] ?? null,
                'slot_scheduled_at'    => $b['slot_scheduled_at'] ?? null,
                'source_updated_at'    => $b['source_updated_at'] ?? null,
                'request_started_at'   => $b['request_started_at'] ?? null,
                'response_received_at' => $b['response_received_at'] ?? null,
                'available_at'         => $b['available_at'] ?? null,
            ];
        }
        return $out;
    }
}
