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
 * BaganrikiRaceState  レースごとの状態：役割の完了・処理経路・対象レース・実状態（発走時刻・取消）
 * ═══════════════════════════════════════════════════════════════════════════
 */
final class BaganrikiRaceState
{
    public const ALL_VENUES = ['01','02','03','04','05','06','07','08','09','10'];

    /** Include the same DB instant for every accepted spelling. Keep unparseable values distinct from a missing time. */
    private static function receiptVersion(string $base, array $rows, bool $canonical): string
    {
        if ($canonical) {
            foreach ($rows as $i=>$row) {
                if (!is_string($row[1]) && !($row[1] instanceof \DateTimeInterface)) continue;
                $us = BaganrikiWorker::dbUs($row[1]);
                if ($us !== null) $rows[$i][1] = BaganrikiWorker::toDb($us);
            }
        }
        return hash('sha256', $base . "\x1e" . json_encode($rows, JSON_THROW_ON_ERROR));
    }

    /**
     * その role の「応答の版」を作ります。
     *
     *   初回と訂正の行を attempt_no 順に並べ、状態の分かる項目だけを
     *   連結して SHA-256 にします。行が無ければ 'none' を混ぜます。
     *   （raw_response そのものは混ぜません。response_hash で足ります）
     *
     * @return string 64文字
     */
    public static function roleResponseVersion(int $snapshotId, string $role, ?bool &$receivedCorrection = null,
                                               ?string &$legacyVersion = null, ?string &$storedVersion = null,
                                               ?array &$verification = null): string
    {
        $parts = [];
        $received = [];
        $receiptTimes = [];
        $receivedCorrection = false;
        $sourceIssue = null;
        $verification = ['issue'=>null,'versions'=>[]];
        $rows = \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id',$snapshotId)->where('role',$role)
            ->orderBy('attempt_no')->get(['attempt_no','role','status','response_hash','raw_response','complete','received_at']);
        foreach ($rows as $r) {
            $slot = (int)$r->attempt_no;
            if ($r->status === BaganrikiWorker::RECEIVED) {
                if ($slot === BaganrikiWorker::FIX) $receivedCorrection = true;
                $received[$role.'#'.$slot] = $r;
                $receiptTimes[] = [$slot,$r->received_at ?? null];
                if (!AiController::savedResponseHashMatches($r)) $sourceIssue = 'RESPONSE_HASH_MISMATCH';
            }
            $parts[] = implode("\x1f", [(string)$slot,(string)$r->status,(string)($r->response_hash ?? ''),(string)(int)$r->complete]);
        }
        if ($parts === []) $parts[] = 'none';
        $base = hash('sha256',$snapshotId."\x1e".$role."\x1e".implode("\x1e",$parts));
        $legacyVersion = $storedVersion = $base;
        if ($received === []) return $base;

        $eventsBySlot = [];
        if (\Schema::hasTable('t_horse_odds_finder_audit_events')) {
            $snap = \DB::table('t_horse_odds_finder_snapshots')->where('id',$snapshotId)->first(['race_id']);
            if (isset($snap->race_id)) {
                $events = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id',$snapshotId)
                    ->where('race_id',$snap->race_id)->where('kind','QUEUE_RECEIVED')
                    ->orderBy('id')->get(['related_id','happened_at','diagnostics']);
                foreach ($events as $event) {
                    $key = $event->related_id ?? '';
                    if (isset($received[$key])) $eventsBySlot[$key][] = $event;
                }
            }
        }

        $effectiveTimes = [];
        $timeVariants = [$receiptTimes];
        $evidence = [];
        foreach ($received as $key=>$attempt) {
            $slot = (int)$attempt->attempt_no;
            $events = $eventsBySlot[$key] ?? [];
            $arrival = BaganrikiWorker::arrivalFromReceipts($attempt,$events,$receipt);
            if ($receipt !== null && $arrival !== null && in_array($slot,[BaganrikiWorker::FIRST,BaganrikiWorker::FIX],true)) {
                // Either source could have existed alone when an older healthy mark was created.
                // At most two authorized attempts, hence at most four timestamp combinations.
                $other = isset($attempt->received_at) ? null : BaganrikiWorker::toDb($arrival);
                $alternates = [];
                foreach ($timeVariants as $variant) {
                    $variant[count($effectiveTimes)][1] = $other;
                    $alternates[] = $variant;
                }
                $timeVariants = array_merge($timeVariants,$alternates);
            }
            if ($arrival === null && $sourceIssue === null) $sourceIssue = 'RECEIVE_TIME_INVALID';
            $effectiveTimes[] = [$slot,$arrival === null ? null : BaganrikiWorker::toDb($arrival)];
            foreach ($events as $event) {
                $evidence[] = [$slot,$event->happened_at ?? null,(string)($event->diagnostics ?? '')];
            }
        }
        $version = self::receiptVersion($base,$effectiveTimes,false);
        $storedVersion = self::receiptVersion($base,$receiptTimes,false);
        if ($evidence !== []) {
            // Previous journal-only marks used the NULL column, with either normalized or original spelling.
            $legacyVersion = self::receiptVersion(self::receiptVersion($base,$receiptTimes,true),$evidence,true);
            $storedVersion = self::receiptVersion($storedVersion,$evidence,false);
            $version = self::receiptVersion($version,$evidence,true);
            if ($sourceIssue === null) {
                foreach (array_slice($timeVariants,1) as $variant) {
                    foreach ([true,false] as $canonical) {
                        $earlier = self::receiptVersion($base,$variant,$canonical);
                        $verification['versions'][] = self::receiptVersion($earlier,$evidence,$canonical);
                    }
                }
            }
        }
        if ($sourceIssue !== null) {
            $verification['issue'] = $sourceIssue;
            $legacyVersion = $storedVersion = null;
            return hash('sha256',$version."\x1e".$sourceIssue);
        }
        return $version;
    }

    /**
     * 採否が確定した印を付けます（同じ版に二度は付けません）。
     *
     * @param array $info 印に添える内容（resolve の結果など）
     * @return array ['marked','version','already']
     */
    public static function markRoleSettled(int $snapshotId, string $role,
                                               array $info = [],
                                               ?int $nowUs = null, ?string $evaluatedVersion = null): array
    {
        $out = ['marked' => false, 'version' => null, 'already' => false];
        if (!\Schema::hasTable('t_horse_odds_finder_audit_events')) { return $out; }

        return \DB::transaction(function () use ($snapshotId, $role, $info, $nowUs, $evaluatedVersion, $out) {
            // 受領・予約と同じライブ行を先に施錠し、応答版の確認から印の保存までを直列化する。
            $live = \DB::table('t_horse_odds_finder_live_states')->where('snapshot_id', $snapshotId)->lockForUpdate()->first();
            if ($live === null) {
                // ライブ行がない旧データでも、初回・訂正の実在する枠を受領処理と取り合う。
                \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $snapshotId)->where('role', $role)
                    ->orderBy('attempt_no')->lockForUpdate()->get(['id']);
            }
            $cur = self::roleSettled($snapshotId, $role);
            $out['version'] = $cur['version'];
            if ($evaluatedVersion !== null && $evaluatedVersion !== $cur['version']) {
                return $out + ['code'=>'STATE_CHANGED'];
            }
            if (isset($cur['source_issue'])) return $out + ['code'=>$cur['source_issue']];
            if ($cur['settled']) { $out['already'] = true; return $out; }

            $snap = \DB::table('t_horse_odds_finder_snapshots')->where('id', $snapshotId)->first();
            BaganrikiWorker::event(
                (string) ($snap->race_id ?? ''), $snapshotId, 'R122_ROLE_SETTLED', null,
                $live !== null ? (int) $live->response_revision : null,
                ['role' => $role, 'version' => $cur['version']] + $info, $role,
                $nowUs ?? BaganrikiWorker::nowUs()
            );
            $out['marked'] = true;
            return $out;
        }, 3);
    }

    /**
     * その role の採否が確定しているかを見ます。
     *
     *   いまの版と同じ版の印が1つでもあれば確定です。
     *   版が違う印（訂正が後から届いた等）は確定として数えません。
     *
     * @return array ['settled','version','found','stale']
     */
    public static function roleSettled(int $snapshotId, string $role, ?bool &$hasUsableAnswer = null): array
    {
        $hasUsableAnswer = null;
        $out = ['settled' => false, 'version' => null, 'found' => 0, 'stale' => 0,
                'by' => null];
        if (!\Schema::hasTable('t_horse_odds_finder_audit_events')) {
            // 監査表が無い環境では、印で待たせません（従来どおりの数え方）
            $out['settled'] = true;
            return $out;
        }
        $ver = self::roleResponseVersion($snapshotId,$role,$receivedCorrection,$legacyVersion,$storedVersion,$verification);
        $out['version'] = $ver;
        if ($verification['issue'] !== null) return $out + ['source_issue'=>$verification['issue']];
        $versions = array_merge([$ver,$legacyVersion,$storedVersion],$verification['versions']);

        // ══════════════════════════════════════════════════════════════
        // @ANCHOR-20261021-PREDICTION-NOTHINGTOADOPT  採るものが無い role
        // ══════════════════════════════════════════════════════════════
        //   初回が FAILED（明確な失敗）か UNKNOWN_RESULT（結果不明）で、
        //   訂正の枠も無い（または終端）なら、その role には
        //   <b>診断も訂正も採否も、やることが残っていません。</b>
        //   印を待っても永久に付きません（印を付けるのは
        //   afterAiResponseReceived で、それは受領に成功したときだけ動きます）。
        //   ここで待たせると、失敗した役のぶんだけ公開が応答期限まで
        //   遅れます。公開期限は応答期限の30秒後しかありません。
        //   なので「採るものが無い」ことを確定として数えます。
        //   RECEIVED のときは<b>数えません</b>。それが010の2-4です。
        $f = \DB::table('t_horse_odds_finder_ai_attempts')
               ->where('snapshot_id', $snapshotId)->where('role', $role)
               ->where('attempt_no', BaganrikiWorker::FIRST)->first();
        if ($f !== null
            && in_array((string) $f->status,
                        [BaganrikiWorker::FAILED, BaganrikiWorker::UNKNOWN], true)) {
            $x = \DB::table('t_horse_odds_finder_ai_attempts')
                   ->where('snapshot_id', $snapshotId)->where('role', $role)
                   ->where('attempt_no', BaganrikiWorker::FIX)->first();
            if ($x === null
                || in_array((string) $x->status, BaganrikiWorker::TERMINAL, true)) {
                $out['settled'] = true;
                $out['by'] = 'NOTHING_TO_ADOPT';
                $out['first_status'] = (string) $f->status;
                return $out;
            }
        }

        $rows = \DB::table('t_horse_odds_finder_audit_events')
                  ->where('snapshot_id', $snapshotId)
                  ->where('kind', 'R122_ROLE_SETTLED')
                  ->where('related_id', $role)
                  ->orderByDesc('id')
                  ->get(['diagnostics']);
        foreach ($rows as $r) {
            $out['found']++;
            $d = json_decode((string) $r->diagnostics, true);
            if (is_array($d) && is_string($d['version'] ?? null) && in_array($d['version'],$versions,true)
                // An earlier writer could stamp a first-only verdict with the subsequently received correction's version.
                && !($receivedCorrection && in_array($d['resolve_code'] ?? null,['OK','REPAIRABLE'],true))
                && !AiController::inspectionSourceUnavailable($d['inspect_code'] ?? null)) {
                // Only the newest settlement for these exact attempts can explain an early reference display.
                if (!$out['settled'] && ($d['role'] ?? null) === $role && is_bool($d['resolve_ok'] ?? null)
                    && is_int($d['merged'] ?? null) && $d['merged'] >= 0) {
                    $hasUsableAnswer = $d['merged'] > 0;
                }
                $out['settled'] = true;
            } else {
                $out['stale']++;
            }
        }
        return $out;
    }

    /**
     * レースの処理開始時に使う経路を固定します（010の2-5）。
     *
     *   「旧経路を残す場合も、レースの処理開始時に使う経路を固定します。
     *     Job失敗を理由に、送信済み・結果不明の同じ枠を旧経路から
     *     再送してはいけません。」
     *
     *   すでに固定されていれば<b>上書きしません。</b>先に決めたほうが勝ちです。
     *
     * @return array ['path','fixed','already']
     */
    public static function fixProcessingPath(int $snapshotId, string $path): array
    {
        $out = ['path' => null, 'fixed' => false, 'already' => false];
        if ($path !== 'JOB' && $path !== 'SYNC') { return $out; }
        if (!\Schema::hasTable('t_horse_odds_finder_audit_events')) {
            $out['path'] = $path;   // 監査表が無ければ記録できません
            return $out;
        }
        $record = self::processingPathRecord($snapshotId);
        if ($record !== null) { return $record; }
        return \DB::transaction(function () use ($snapshotId,$path,$out) {
            $snap = \DB::table('t_horse_odds_finder_snapshots')->where('id',$snapshotId)->lockForUpdate()->first(['race_id']);
            if ($snap === null) { return $out; }
            $record = self::processingPathRecord($snapshotId, true);
            if ($record !== null) { return $record; }
            BaganrikiWorker::event(
                (string)$snap->race_id, $snapshotId, AiController::PATH_FIXED_AUDIT_KIND,
                null, null, ['path'=>$path], $path, BaganrikiWorker::nowUs()
            );
            return ['path'=>$path, 'fixed'=>true, 'already'=>false];
        },3);
    }

    /**
     * そのレースに固定された経路を返します。
     *   固定されていなければ null（＝まだどちらでもない）です。
     */
    public static function processingPathOf(int $snapshotId, ?bool &$invalid = null): ?string
    {
        $record = \Schema::hasTable('t_horse_odds_finder_audit_events') ? self::processingPathRecord($snapshotId) : null;
        $invalid = isset($record['code']);
        return $record['path'] ?? null;
    }

    /** Null means no claim exists. An unreadable or contradictory claim may never be replaced by a caller. */
    private static function processingPathRecord(int $snapshotId, bool $lock = false): ?array
    {
        $query = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $snapshotId)
            ->where('kind', AiController::PATH_FIXED_AUDIT_KIND);
        if ($lock) { $query->lockForUpdate(); }
        $owner = null;
        $invalid = ['path'=>null, 'fixed'=>false, 'already'=>false, 'code'=>'PATH_RECORD_INVALID'];
        foreach ($query->get(['diagnostics','related_id']) as $row) {
            $raw = $row->diagnostics ?? null;
            $related = $row->related_id ?? null;
            $path = null;
            if ($raw !== null && $raw !== '') {
                if (!is_string($raw)) { return $invalid; }
                $d = BaganrikiJson::decode($raw);
                if (!$d['ok'] || !is_array($d['value'])) { return $invalid; }
                $path = $d['value']['path'] ?? null;
                if ($path === '') { $path = null; }
            }
            $candidate = $path ?? $related;
            if (!in_array($candidate, ['JOB','SYNC'], true)
                || ($related !== null && $related !== '' && $related !== $candidate)
                || ($owner !== null && $owner !== $candidate)) { return $invalid; }
            $owner = $candidate;
        }
        return $owner === null ? null : ['path'=>$owner,'fixed'=>false,'already'=>true];
    }

    public static function predictionTargets(): array
    {
        $raw = (string) env('BAGANRIKI_PREDICTION_TARGETS', '');
        $out = [];
        foreach (explode(',', $raw) as $t) {
            $t = trim($t);
            if ($t === '') { continue; }
            if (preg_match('/^(\d{8})-(\d{2})-(\d{1,2})$/', $t, $m)) {
                $full = AiController::resolveShortTargetId($m[1], $m[2], (int) $m[3]);
                if ($full === null) { continue; }   // 取り込み前：送らない
                $t = $full;
            }
            $out[$t] = true;
        }
        return array_keys($out);
    }

    /** 「日付-場-R」を本来の race_id へ。見つからなければ null */
    public static function resolveShortTargetId(string $ymd, string $basho, int $race): ?string
    {
        $key = $ymd . '-' . $basho . '-' . $race;
        if (isset(AiController::$shortTargetIdCache[$key])) {
            return AiController::$shortTargetIdCache[$key];
        }
        try {
            $d = substr($ymd, 0, 4) . '-' . substr($ymd, 4, 2) . '-' . substr($ymd, 6, 2);
            $r = \DB::table('t_horse_odds_finder_races')
                    ->where('date', $d)->where('basho', $basho)
                    ->where('race', $race)->first(['kaisuu', 'day']);
            if ($r === null) { return null; }
            $full = AiController::buildPredictionRaceId($d, (string) $r->kaisuu, $basho,
                                     (string) $r->day, $race);
            // 見つかったものだけ覚えます（取り込み前の空振りは毎回読み直す）
            AiController::$shortTargetIdCache[$key] = $full;
            return $full;
        } catch (\Throwable $e) {
            \Log::error('[PREDICTION-TARGET] 日付-場-R を読み替えられません',
                ['target' => $key, 'message' => $e->getMessage()]);
            return null;
        }
    }

    /** @ANCHOR-20261023-NARU-TARGETMAX  対象レースの上限（BAGANRIKI_PREDICTION_TARGETS_MAX・既定12） */
    public static function predictionTargetMax(): int
    {
        $v = (int) env('BAGANRIKI_PREDICTION_TARGETS_MAX', 12);
        return $v > 0 ? $v : 12;
    }

    public static function checkPredictionTarget(string $raceId): array
    {
        $t = AiController::predictionTargets();
        $out = ['ok' => false, 'code' => null, 'reason' => null,
                'count' => count($t), 'targets' => $t];

        // 段が下りていれば、この見張りは使いません（いまの経路のまま）
        if (!BaganrikiWorker::targetsEnforced()) {
            $out['ok'] = true;
            $out['code'] = 'NOT_ENFORCED';
            $out['reason'] = '対象レースの限定は効かせていません';
            return $out;
        }
        if ($t === []) {
            $out['code'] = 'NO_TARGETS';
            $out['reason'] = 'BAGANRIKI_PREDICTION_TARGETS が空なので1レースも送りません';
            return $out;
        }
        // @ANCHOR-20261023-NARU-TARGETMAX  対象が上限を超える設定は丸ごと拒否します（なる 10/23 重要1）
        //   課金の上限を「12レース」で見積もっているため。超えたら1レースも送りません。
        $max = AiController::predictionTargetMax();
        if (count($t) > $max) {
            $out['code'] = 'TOO_MANY_TARGETS';
            $out['reason'] = 'BAGANRIKI_PREDICTION_TARGETS が ' . count($t) . '件あり、上限 '
                           . $max . '件を超えているので1レースも送りません';
            return $out;
        }
        // @ANCHOR-20261023-PREDICTION-ALL  TARGETS に「ALL」と書くと、実在の全レースを対象にします
        //   （10/23 ふなっしー「全レース予想するんだぜ？」。本番で全レースへ広げるときの書き方です。
        //     試験用のレース（場 89〜99）は ALL に含めません）
        // @ANCHOR-20261102-PREDICTION-ALL-BUDGET  ALL は1件と数えるので、上の12レースの上限が効きません。
        //   費用の歯止めを残すため、ALL は1日の予算（BAGANRIKI_PREDICTION_BUDGET_USD_DAY）を書いたときだけ効かせます。
        if (in_array('ALL', $t, true) && AiController::budgetUsdDay() === null) {
            $out['code'] = 'ALL_NEEDS_BUDGET';
            $out['reason'] = 'TARGETS=ALL は BAGANRIKI_PREDICTION_BUDGET_USD_DAY を書いたときだけ使えます（書いていないので1レースも送りません）';
            return $out;
        }
        $parts = explode('-', $raceId);
        if (in_array('ALL', $t, true) && count($parts) === 5 && in_array($parts[2], self::ALL_VENUES, true)) {
            $out['ok'] = true;
            $out['code'] = 'TARGET';
            $out['reason'] = $raceId . ' は全レース対象（TARGETS=ALL）に入っています';
            return $out;
        }
        // @ANCHOR-20261023-NARU-FAKEAI  TARGETS に「TEST」と書くと、試験用のレース（場 90〜99）だけを対象にします
        if (in_array('TEST', $t, true) && AiController::isTestRaceId($raceId)) {
            $out['ok'] = true;
            $out['code'] = 'TARGET';
            $out['reason'] = $raceId . ' は試験用のレースです（TARGETS=TEST）';
            return $out;
        }
        if (!in_array($raceId, $t, true)) {
            $out['code'] = 'NOT_TARGET';
            $out['reason'] = $raceId . ' は検証の対象レース（' . count($t)
                           . '件）に入っていません';
            return $out;
        }
        $out['ok'] = true;
        $out['code'] = 'TARGET';
        $out['reason'] = $raceId . ' は検証の対象レースです';
        return $out;
    }

    /**
     * @ANCHOR-20261023-NARU-RESUME  その role にまだ仕事があるか
     *   枠が無い／予約済み・未送信／受領済み・採否未確定 のとき true。
     *   送信済み・結果不明・失敗は送り直さないので false。
     */
    public static function roleNeedsWork(int $snapshotId, string $role): bool
    {
        $f = \DB::table('t_horse_odds_finder_ai_attempts')
               ->where('snapshot_id', $snapshotId)->where('role', $role)
               ->where('attempt_no', BaganrikiWorker::FIRST)->first(['status']);
        if ($f === null) { return true; }
        $st = (string) $f->status;
        if ($st === BaganrikiWorker::RESERVED) { return true; }
        if ($st === BaganrikiWorker::RECEIVED) {
            return !AiController::roleSettled($snapshotId, $role)['settled'];
        }
        return false;
    }

    /**
     * ═══════════════════════════════════════════════════════════════════════
     * @ANCHOR-20261023-NARU-DEADLINE  応答期限での集計を必ず予約します（なる 10/23 重要3）
     * ═══════════════════════════════════════════════════════════════════════
     *   新規の凍結・既存の凍結・回復・実状態の変更（取消・締切の前倒し）の
     *   すべての経路から、この1つの関数を呼びます。
     *   ・その時点の実効応答期限で、期限ちょうどと3秒後の2本を積みます。
     *   ・同じ期限で積んだ記録（監査 DEADLINE_AGG_SCHEDULED）があれば積みません
     *     （際限なく重複させないため）。
     *   ・期限が前倒しになったら、新しい期限でもう一度積みます。
     *   ・Job の段が下りているときは何もしません（巡回が5秒おきに期限を見ます）。
     *
     * @return array ['scheduled'=>bool,'code'=>string,'reply_us'=>?int]
     */
    public static function ensureDeadlineAggregation(int $snapshotId): array
    {
        $out = ['scheduled' => false, 'code' => null, 'reply_us' => null];
        try {
            if (!BaganrikiWorker::jobs()
                || !class_exists(\App\Jobs\PredictionAggregateRaceJob::class)) {
                $out['code'] = 'JOBS_OFF';
                return $out;
            }
            $snap = \DB::table('t_horse_odds_finder_snapshots')->where('id', $snapshotId)->first();
            if ($snap === null) { $out['code'] = 'NO_SNAPSHOT'; return $out; }
            $live = \DB::table('t_horse_odds_finder_live_states')
                      ->where('snapshot_id', $snapshotId)->first();
            $dl = BaganrikiWorker::deadlines($snap, $live);
            if (!$dl['ok'] || $dl['reply'] === null) {
                $out['code'] = 'NO_DEADLINE';
                return $out;
            }
            $reply = (int) $dl['reply'];
            $out['reply_us'] = $reply;
            $done = \DB::table('t_horse_odds_finder_audit_events')
                      ->where('snapshot_id', $snapshotId)
                      ->where('kind', 'DEADLINE_AGG_SCHEDULED')
                      ->where('related_id', (string) $reply)->exists();
            if ($done) { $out['code'] = 'ALREADY'; return $out; }
            $leftSec = (int) floor(($reply - BaganrikiWorker::nowUs()) / 1000000);
            foreach ([0, 3] as $plus) {
                $d = max(0, $leftSec + $plus);
                \App\Jobs\PredictionAggregateRaceJob::dispatch($snapshotId, 'DEADLINE')
                    ->delay(now()->addSeconds($d));
            }
            BaganrikiWorker::event((string) $snap->race_id, $snapshotId,
                'DEADLINE_AGG_SCHEDULED', null, null,
                ['reply_us' => $reply, 'left_sec' => $leftSec],
                (string) $reply, BaganrikiWorker::nowUs());
            $out['scheduled'] = true;
            $out['code'] = 'SCHEDULED';
            return $out;
        } catch (\Throwable $e) {
            \Log::error('[PREDICTION-JOB] 期限での集計を予約できません',
                ['snapshot_id' => $snapshotId, 'message' => $e->getMessage()]);
            $out['code'] = 'EXCEPTION';
            return $out;
        }
    }

    /**
     * ═══════════════════════════════════════════════════════════════════════
     * @ANCHOR-20261023-NARU-STARTTIME  発走時刻の前倒しを実状態へ入れます（オッズ取得から独立）
     * ═══════════════════════════════════════════════════════════════════════
     *   呼ぶところ
     *     ・巡回（sweepPendingPredictions）… 凍結済みの全対象レースを毎回見ます
     *     ・発走時刻の更新処理（keiba:repairStartTime）… 正本の start_time を書き換えた直後
     *     ・オッズ取得（syncLiveFromAcquisition）… これまでどおり
     *   公式の前倒しを受け取った時点で、実状態と時刻変更の監査履歴を同じ取引で確定します。
     *   キュー待ちの間の再延期や通知順の逆転で、確認済みの締切を延ばしません。
     * @return array ['ran','code','live_close_us']
     */
    public static function syncLiveStartTime(int $snapshotId, string $from): array
    {
        $out = ['ran' => false, 'code' => null, 'live_close_us' => null];
        try {
            $snap = \DB::table('t_horse_odds_finder_snapshots')->where('id', $snapshotId)->first();
            if ($snap === null) { $out['code'] = 'NO_SNAPSHOT'; return $out; }
            $live = \DB::table('t_horse_odds_finder_live_states')->where('snapshot_id', $snapshotId)->first();
            if ($live === null) {
                BaganrikiWorker::ensureLive($snapshotId, BaganrikiWorker::nowUs());
                $live = \DB::table('t_horse_odds_finder_live_states')->where('snapshot_id', $snapshotId)->first();
            }
            // First commit the official observation independently of a later overlay/audit failure.
            $clock = BaganrikiWorker::deadlines($snap, $live);
            if (!$clock['ok']) { $out['code'] = $clock['code']; return $out; }
            if (\Schema::hasTable('t_horse_odds_finder_audit_events') && \Schema::hasTable('t_horse_odds_finder_races')) {
                try {
                    self::recordWithdrawalObservation((string)$snap->race_id, null, null, $out);
                } catch (\Throwable $error) {
                    // An independent withdrawal-journal failure must not skip the official closing-time update.
                    \Log::warning('[PREDICTION-LIVE] 取消照合用の日程を記録できません',
                        ['snapshot_id'=>$snapshotId, 'message'=>$error->getMessage()]);
                }
            }
            $close = $clock['live_close'];
            if ($close === null) { $out['code'] = 'NO_CHANGE'; return $out; }
            $cur  = ($live === null) ? null : BaganrikiWorker::dbUs($live->live_close ?? null);
            if ($cur !== null && $close >= $cur) { $out['code'] = 'NO_CHANGE'; return $out; }
            $change = ['cancellations' => [], 'live_close_us' => $close];
            $r = app(AiController::class)->applyLiveChange($snapshotId, $change);
            $out['code'] = (string) ($r['code'] ?? '');
            if (!($r['ok'] ?? false)) { return $out; }
            $out['ran'] = $out['code'] === 'APPLIED';
            $out['live_close_us'] = $r['live_close_us'] ?? null;
            \Log::info('[PREDICTION-LIVE] 発走時刻の前倒しを実状態へ入れました', [
                'race_id' => (string) $snap->race_id, 'from' => $from, 'code' => $out['code'],
                'live_close' => BaganrikiTime::toJst($close),
            ]);
            return $out;
        } catch (\Throwable $e) {
            \Log::error('[PREDICTION-LIVE] 発走時刻の前倒しを入れられません', ['message' => $e->getMessage()]);
            $out['code'] = 'EXCEPTION';
            return $out;
        }
    }

    /**
     * @ANCHOR-20261023-NARU-STARTTIME  keiba:repairStartTime から呼びます（date・basho・race で特定）
     *   repairStartTime はこの3列でレースを特定しているので、同じ3列の凍結済みレースを探します。
     * @return array ['checked','ran','codes']
     */
    public static function syncLiveStartTimeForRace(string $date, string $basho, int $race): array
    {
        $out = ['checked' => 0, 'ran' => 0, 'codes' => []];
        try {
            if (!BaganrikiPrompt::enabled() || !\Schema::hasTable('t_horse_odds_finder_snapshots')) { return $out; }
            $d = str_replace('-', '', substr($date, 0, 10));
            if (\Schema::hasTable('t_horse_odds_finder_audit_events') && \Schema::hasTable('t_horse_odds_finder_races')) {
                foreach (\DB::table('t_horse_odds_finder_races')->where('date', substr($date,0,10))
                            ->where('basho',$basho)->where('race',$race)->get() as $official) {
                    $raceId = self::officialRaceId($official->date, $official->kaisuu, $official->basho, $official->day, $official->race);
                    if ($raceId !== null && !\DB::table('t_horse_odds_finder_snapshots')->where('race_id',$raceId)->where('generation',0)->exists()) {
                        self::recordWithdrawalObservation($raceId, self::withdrawalAnchor($official), null, $out);
                    }
                }
            }
            foreach (\DB::table('t_horse_odds_finder_snapshots')->where('generation', 0)
                        ->where('race_id', 'like', $d . '-%')->get(['id', 'race_id']) as $sn) {
                $p = explode('-', (string) $sn->race_id);
                if (count($p) !== 5 || $p[2] !== (string) $basho || (int) $p[4] !== $race) { continue; }
                $out['checked']++;
                $r = AiController::syncLiveStartTime((int) $sn->id, 'repairStartTime');
                if ($r['ran']) { $out['ran']++; }
                $out['codes'][] = (string) $sn->race_id . ':' . (string) $r['code'];
            }
        } catch (\Throwable $e) {
            \Log::error('[PREDICTION-LIVE] repairStartTime からの連携で例外', ['message' => $e->getMessage()]);
        }
        return $out;
    }

    private const PRE_FREEZE_WITHDRAWAL = 'R122_PRE_FREEZE_WITHDRAWAL';
    private const PRE_FREEZE_SCHEDULE = 'R122_PRE_FREEZE_SCHEDULE';
    private const WITHDRAWAL_SCHEDULE = 'R122_WITHDRAWAL_SCHEDULE';

    /** The ordered race journal distinguishes a return to a former post time from the original schedule. */
    public static function withdrawalSchedulePeriods(array $events, int $anchorUs): array
    {
        $start = count($events);
        while ($start > 0 && $events[$start - 1]['anchor_us'] === $anchorUs) { --$start; }
        return ['previous' => array_slice($events, 0, $start), 'current' => array_slice($events, $start)];
    }

    /** Preserve stored meeting/venue/day tags and the accepted zero-padded race number. */
    public static function officialRaceId($date, $meeting, $venue, $day, $race): ?string
    {
        if ($date instanceof \DateTimeInterface) { $date = $date->format('Y-m-d'); }
        if (!is_string($date)) { return null; }
        $calendar = substr($date,0,10);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$calendar,$d)
            || !checkdate((int)$d[2],(int)$d[3],(int)$d[1])) { return null; }
        if ($date !== $calendar) {
            $stamp = str_replace(' ','T',$date);
            if (!preg_match('/(?:[Zz]|[+-]\d{2}:\d{2})$/D',$stamp)) { $stamp .= '+09:00'; }
            if (BaganrikiTime::us($stamp) === null) { return null; }
        }
        foreach ([$meeting,$venue,$day,$race] as $part) {
            if ((!is_int($part) && !is_string($part)) || !preg_match('/^[0-9]+$/D',(string)$part)) { return null; }
        }
        $number = filter_var(ltrim((string)$race,'0'), FILTER_VALIDATE_INT);
        if ($number === false) { return null; }
        return AiController::buildPredictionRaceId($calendar,$meeting,$venue,$day,$number);
    }

    public static function withdrawalAnchor(object $race): ?int
    {
        $clock = BaganrikiTime::normalizeRaceStartClock(trim((string)($race->start_time ?? '')));
        $date = $race->date ?? null;
        $day = $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : substr((string)$date,0,10);
        return BaganrikiTime::us($day.'T'.$clock.'+09:00');
    }

    /** Serializes the initial freeze and official withdrawal notifications for exactly one race. */
    public static function lockWithdrawalRace(string $raceId): ?object
    {
        $id = explode('-', $raceId);
        if (count($id) !== 5 || !preg_match('/^([0-9]{4})([0-9]{2})([0-9]{2})$/D', $id[0], $d)) { return null; }
        return \DB::table('t_horse_odds_finder_races')->where('date', "$d[1]-$d[2]-$d[3]")
            ->where('kaisuu', $id[1])->where('basho', $id[2])->where('day', $id[3])
            ->where('race', (int)$id[4])->lockForUpdate()->first();
    }

    public static function withdrawalsFromPayload(string $raw): array
    {
        $parsed = BaganrikiJson::strict($raw);
        if (!$parsed['ok'] || !str_starts_with(ltrim($raw), '[') || !is_array($parsed['value'])) { return []; }
        $seen = []; $cancel = [];
        foreach ($parsed['value'] as $row) {
            $number = is_array($row) ? ($row['num'] ?? null) : null;
            if (!is_int($number) && !is_string($number)) { return []; }
            $digits = trim((string)$number);
            if (!preg_match('/^0*(?:[1-9]|1[0-8])$/D', $digits)) { return []; }
            $no = (int)$digits;
            if (isset($seen[$no])) { return []; }
            $seen[$no] = true;
            $status = $row['tan'] ?? null;
            if (is_string($status) && in_array(trim($status), ['取消','除外'], true)) {
                if (BaganrikiAcquisition::usableDecimal($row['fuku_min'] ?? null)
                    || BaganrikiAcquisition::usableDecimal($row['fuku_max'] ?? null)) { return []; }
                $cancel[] = $no;
            }
        }
        sort($cancel, SORT_NUMERIC);
        return $cancel;
    }

    private static function withdrawalJournal(string $raceId)
    {
        return \DB::table('t_horse_odds_finder_audit_events')->where('race_id', $raceId)->where('snapshot_id', null)
            ->whereIn('kind', [self::PRE_FREEZE_WITHDRAWAL, self::PRE_FREEZE_SCHEDULE, self::WITHDRAWAL_SCHEDULE]);
    }

    /** Official schedule observations and withdrawals, ordered by the race lock's journal. */
    public static function pendingWithdrawalEvents(string $raceId, ?int $asOfUs = null): array
    {
        if (!\Schema::hasTable('t_horse_odds_finder_audit_events')) { return []; }
        $rows = self::withdrawalJournal($raceId)->orderBy('id')->get();
        $events = [];
        foreach ($rows as $row) {
            $at = BaganrikiWorker::dbUs($row->happened_at ?? null);
            if ($at === null) { throw new \RuntimeException('WITHDRAWAL_RECEIPT_INVALID'); }
            if ($asOfUs !== null && $at > $asOfUs) { continue; }
            $receipt = json_decode((string)$row->diagnostics, true);
            if (($receipt['race_id'] ?? null) !== $raceId || !is_int($receipt['anchor_us'] ?? null)) {
                throw new \RuntimeException('WITHDRAWAL_RECEIPT_INVALID');
            }
            if ($row->kind !== self::PRE_FREEZE_WITHDRAWAL) {
                $events[] = ['horse_nos'=>[], 'confirmed_us'=>$at, 'anchor_us'=>$receipt['anchor_us'],
                    'source_id'=>null, 'payload_key'=>null];
                continue;
            }
            $raw = $receipt['raw_payload'] ?? null;
            if (!is_string($raw) || !is_string($row->related_id) || !hash_equals(hash('sha256',$raw), $row->related_id)) {
                throw new \RuntimeException('WITHDRAWAL_RECEIPT_INVALID');
            }
            $nos = self::withdrawalsFromPayload($raw);
            if ($nos === []) { continue; }
            // Old receipts can be read after an upgrade. Preserve the official schedule observation
            // even when the underlying request belongs to an older occurrence of that start time.
            if (!self::withdrawalRequestIsCurrent($raceId, $receipt['anchor_us'], $row->related_id, $at, $events)) { $nos = []; }
            $events[] = ['horse_nos'=>$nos, 'confirmed_us'=>$at, 'anchor_us'=>$receipt['anchor_us'], 'source_id'=>$row->related_id,
                'payload_key'=>BaganrikiAcquisition::withdrawalPayloadKey($raw)];
        }
        return $events;
    }

    /** An import callback receives the captured race and original body. The writer commits the batch
     * before notifying us. A request begun before a later different official schedule cannot
     * reconfirm a withdrawal just because the post time returned to its old clock value. */
    public static function withdrawalRequestIsCurrent(string $raceId, int $anchor, string $hash, int $asOfUs, array $events): bool
    {
        $lastDifferent = null;
        foreach ($events as $event) {
            if ($event['anchor_us'] !== $anchor) {
                $lastDifferent = max($lastDifferent ?? $event['confirmed_us'], $event['confirmed_us']);
            }
        }
        if ($lastDifferent === null || !\Schema::hasTable('t_horse_odds_finder_acquisition_batches')) { return true; }
        $matched = false;
        $batches = \DB::table('t_horse_odds_finder_acquisition_batches')->where('race_id',$raceId)
            ->where('committed',1)->where('payload_hash',$hash)->get();
        foreach ($batches as $batch) {
            if (!is_string($batch->raw_payload ?? null) || hash('sha256',$batch->raw_payload) !== $hash) { continue; }
            $request = BaganrikiWorker::dbUs($batch->request_started_at ?? null);
            $received = BaganrikiWorker::dbUs($batch->response_received_at ?? null);
            $available = BaganrikiWorker::dbUs($batch->available_at ?? null);
            if ($request === null || $received === null || $available === null || $request > $received
                || $received > $available || $available > $asOfUs) { continue; }
            $matched = true;
            $slot = filter_var($batch->slot ?? null, FILTER_VALIDATE_INT);
            $scheduled = BaganrikiWorker::dbUs($batch->slot_scheduled_at ?? null);
            $offset = $scheduled === null ? -1 : $anchor - $scheduled;
            if ($request > $lastDifferent && $offset >= 0 && $offset % 60_000_000 === 0
                && intdiv($offset, 60_000_000) === $slot) {
                return true;
            }
        }
        // An independent, official withdrawal can arrive without an acquisition batch.
        return !$matched;
    }

    /** Serialize official schedule observations and withdrawal receipts with the generation-zero freeze. */
    private static function recordWithdrawalObservation(string $raceId, ?int $anchor, ?string $withdrawal, array &$out): ?object
    {
        return \DB::transaction(static function () use ($raceId, $anchor, $withdrawal, &$out) {
            $official = self::lockWithdrawalRace($raceId);
            if ($official === null) { return null; }
            $snap = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', $raceId)->where('generation', 0)->first();
            $currentAnchor = self::withdrawalAnchor($official);
            if ($currentAnchor === null) {
                if ($withdrawal !== null) { $out['code'] = 'WITHDRAWAL_SCHEDULE_UNCONFIRMED'; }
                return $snap;
            }
            $data = ['race_id'=>$raceId, 'anchor_us'=>$currentAnchor];
            $observedAt = BaganrikiWorker::nowUs();
            if ($snap !== null) {
                // The frozen anchor is the starting state. After freeze only schedule transitions
                // are needed here, so ordinary patrols need not re-read any raw withdrawal bodies.
                $previousAnchor = BaganrikiWorker::dbUs($snap->anchor_at ?? null);
                $transitions = \DB::table('t_horse_odds_finder_audit_events')->where('race_id',$raceId)
                    ->where('snapshot_id',null)->where('kind',self::WITHDRAWAL_SCHEDULE)->orderBy('id')->get(['diagnostics']);
                foreach ($transitions as $event) {
                    $previousAnchor = json_decode((string)$event->diagnostics,true)['anchor_us'] ?? null;
                }
                if ($previousAnchor !== $currentAnchor) {
                    BaganrikiWorker::event($raceId, null, self::WITHDRAWAL_SCHEDULE, null, null, $data, null, $observedAt);
                }
                return $snap;
            }
            $events = self::pendingWithdrawalEvents($raceId);
            $period = self::withdrawalSchedulePeriods($events, $currentAnchor)['current'];
            $hash = $withdrawal === null ? null : hash('sha256', $withdrawal);
            if ($hash !== null && $currentAnchor === $anchor && self::withdrawalRequestIsCurrent($raceId,$anchor,$hash,$observedAt,$events)) {
                foreach ($period as $event) {
                    if ($event['horse_nos'] && $event['source_id'] === $hash) {
                        $out['withdrawal_saved'] = true;
                        return null;
                    }
                }
                BaganrikiWorker::event($raceId, null, self::PRE_FREEZE_WITHDRAWAL, null, null,
                    $data + ['raw_payload'=>$withdrawal], $hash, $observedAt);
                $out['withdrawal_saved'] = true;
            } else {
                if ($withdrawal !== null) { $out['code'] = 'WITHDRAWAL_SCHEDULE_UNCONFIRMED'; }
                if (!$period) {
                    BaganrikiWorker::event($raceId, null, self::PRE_FREEZE_SCHEDULE, null, null, $data, null, $observedAt);
                }
            }
            return null;
        });
    }

    /**
     * ═══════════════════════════════════════════════════════════════════════
     * @ANCHOR-20261023-NARU-LIVE  正式な取消・発走時刻の前倒しを、取得のたびに実状態へ入れます（なる 10/23 4-B）
     * ═══════════════════════════════════════════════════════════════════════
     *   【旧】applyLiveChange はありましたが、どこからも呼ばれていませんでした。
     *     凍結の後に出た取消・発走時刻の変更が、実状態へ入りませんでした。
     *   【いま】オッズ取得（ImportKeibaOdds）がバッチを採用したあと、ここを呼びます。
     *   ・取消：原ペイロードの tan が「取消」「除外」の馬（凍結のときと同じ読み方）。
     *     凍結集合にいる馬だけを足します。原ペイロードが厳密に読めない・馬番が重複するときは使いません。
     *   ・締切：t_horse_odds_finder_races.start_time から JRA の規則（発走1分前）で出し、
     *     凍結のときの締切より早いときだけ前倒しします。延長はしません。
     *   ・凍結入力（generation=0）の確定前は、同じ日程で受けた公式取消の原文を監査表に保存します。
     *     NO_SNAPSHOT でも withdrawal_saved=true なら、凍結の保存時に同じレースで再確認できます。
     *   ・Job の段なら UpdateRaceLiveJob を積み、そうでなければその場で入れます。
     *   ・失敗してもオッズ取得は止めません。
     *
     * @return array ['ran','code','cancellations','live_close_us']
     */
    public static function syncLiveFromAcquisition($race, string $rawPayload): array
    {
        $out = ['ran' => false, 'code' => null, 'cancellations' => [], 'live_close_us' => null];
        try {
            if (!BaganrikiPrompt::enabled()) { $out['code'] = 'FLAG_OFF'; return $out; }
            if (!\Schema::hasTable('t_horse_odds_finder_snapshots')
                || !\Schema::hasTable('t_horse_odds_finder_live_states')) {
                $out['code'] = 'TABLE_MISSING'; return $out;
            }
            $rid = self::officialRaceId($race->date ?? null,$race->kaisuu ?? null,$race->basho ?? null,$race->day ?? null,$race->race ?? null);
            if ($rid === null) { $out['code'] = 'RACE_ID_UNCONFIRMED'; return $out; }
            $anchor = self::withdrawalAnchor($race);
            $snap = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', $rid)
                      ->where('generation', 0)->first();
            $cancel = self::withdrawalsFromPayload($rawPayload);
            if (\Schema::hasTable('t_horse_odds_finder_audit_events')) {
                try {
                    $snap = self::recordWithdrawalObservation($rid, $anchor, $cancel ? $rawPayload : null, $out) ?? $snap;
                } catch (\Throwable $error) {
                    if ($snap !== null) { self::syncLiveStartTime((int)$snap->id,'withdrawal_journal_failure'); }
                    throw $error;
                }
            }
            if ($snap === null) { $out['code'] ??= 'NO_SNAPSHOT'; return $out; }

            $frozen = json_decode((string) ($snap->frozen_nums ?? 'null'), true);
            $frozen = is_array($frozen) ? array_map('intval', $frozen) : [];
            $cancel = array_values(array_intersect(array_unique($cancel), $frozen));

            // ── 発走時刻の前倒し ───────────────────────────────────────
            $newClose = $anchor === null ? null : BaganrikiTime::salesCloseFromPost($anchor);
            $curClose = BaganrikiWorker::dbUs($snap->sales_close_at ?? null);
            $closeUs = $newClose !== null && $curClose !== null && $newClose < $curClose ? $newClose : null;

            // ── いまの実状態と比べて、新しいものだけ渡します ─────────────
            $live = \DB::table('t_horse_odds_finder_live_states')->where('snapshot_id', (int) $snap->id)->first();
            if (BaganrikiWorker::isExpectedSnapshot($snap)) {
                $saved = BaganrikiWorker::verifiedLiveRoster($snap, $live, true, $issue);
                if ($saved === null) { return array_replace($out, BaganrikiWorker::liveStateFailure($issue)); }
                $curCancel = $saved['withdrawn'];
            } else {
                $curCancel = ($live === null) ? []
                    : array_map('intval', (array) json_decode((string) ($live->cancellations ?? '[]'), true));
            }
            $newCancel = array_values(array_diff($cancel, $curCancel));
            $curLive = ($live === null) ? null : BaganrikiWorker::dbUs($live->live_close ?? null);
            if ($closeUs !== null && $curLive !== null && $closeUs >= $curLive) { $closeUs = null; }
            if ($newCancel === [] && $closeUs === null) { $out['code'] = 'NO_CHANGE'; return $out; }

            $change = ['cancellations' => $newCancel, 'live_close_us' => $closeUs];
            $change['withdrawal_anchor_us'] = $anchor;
            if ($newCancel) { $change['withdrawal_payload_hash'] = hash('sha256',$rawPayload); }
            $out['ran'] = true;
            $out['cancellations'] = $newCancel;
            $out['live_close_us'] = $closeUs;
            //   同期の経路（SYNC）で動いているレースは Job 側が触らないので、その場で入れます。
            // E3・E5版の新しい正式取消を、後続の送信・公開が待ち行列より先に読めるようにする。
            $applyNow = $closeUs !== null || (BaganrikiWorker::isExpectedSnapshot($snap) && $newCancel !== []);
            if (!$applyNow && BaganrikiWorker::jobs() && class_exists(\App\Jobs\PredictionUpdateRaceLiveJob::class)
                && AiController::processingPathOf((int) $snap->id) !== 'SYNC') {
                \App\Jobs\PredictionUpdateRaceLiveJob::dispatch((int) $snap->id, $change);
                $out['code'] = 'JOB_DISPATCHED';
            } else {
                $r = app(AiController::class)->applyLiveChange((int) $snap->id, $change);
                $out['code'] = (string) ($r['code'] ?? '');
                if ($out['code'] === 'WITHDRAWAL_SCHEDULE_UNCONFIRMED') {
                    // A stale withdrawal cannot invalidate a separate, confirmed change on the official race row.
                    $out['cancellations'] = [];
                    $out['live_close_us'] = null;
                    $official = self::syncLiveStartTime((int)$snap->id, 'withdrawal_schedule_recheck');
                    if ($official['ran'] ?? false) { $out['live_close_us'] = $official['live_close_us']; }
                }
            }
            \Log::info('[PREDICTION-LIVE] 取得から実状態へ入れました', [
                'race_id' => $rid, 'code' => $out['code'],
                'cancellations' => $newCancel,
                'live_close' => ($closeUs === null) ? null : BaganrikiTime::toJst($closeUs),
            ]);
            return $out;
        } catch (\Throwable $e) {
            // @ANCHOR-20261005-AUX-NEVER-BREAKS  オッズ取得は止めません
            \Log::error('[PREDICTION-LIVE] 取得から実状態へ入れられません',
                ['message' => $e->getMessage(), 'at' => $e->getFile() . ':' . $e->getLine()]);
            $out['code'] = 'EXCEPTION';
            return $out;
        }
    }

    /**
     * @ANCHOR-20261020-PREDICTION-WIRE  AIを1回だけ呼びます（roleで送り先が違います）
     *
     *   1st … Anthropic（AnthropicService）
     *   2nd … DeepSeek（HTTP）
     *   自動再試行は0です（契約10章「SDKの自動再試行は0」）。
     *
     * @return array ['ok','raw','complete','code','reason']
     */
    // ══════════════════════════════════════════════════════════════════════
    // @ANCHOR-20261023-NARU-FAKEAI  試験用のレースだけに効く偽AI
    // ══════════════════════════════════════════════════════════════════════
    //   なるの依頼（8-3・8-4）は「実 worker で、対象外0送信・アクセスなしの定期起動・
    //   既存 snapshot の期限起動・受領後停止からの回復・遅い1st・遅い訂正・近接2レース」
    //   を通した記録です。外部AIを呼ばずに worker と期限の動きを確かめるため、
    //   試験用のレース（場コード 90〜99。JRA の場コードは 01〜10 なので実在しない）
    //   のときだけ、保存済みの応答を返します。
    //
    //   レース番号で振る舞いを決めます（試験用の場コードのときだけ）
    //     2R … 2nd は返ってこない（待ち時間いっぱい待って CONNECTION）
    //     3R … 1st の初回は120秒、訂正は40秒かかる（遅い1st。期限内に受け取れる長さ）
    //     5R … 1st の初回は200秒（必ず待ち時間を超えるので、こちらの上限で切れて結果不明になる）
    //     それ以外 … 3秒で返る
    //   応答の中の race_id と snapshot_hash は、送った本文の値に置き換えます。
    public static function isTestRaceId(string $raceId): bool
    {
        $p = explode('-', $raceId);
        return count($p) === 5 && preg_match('/^9[0-9]$/', $p[2]) === 1;
    }
}
