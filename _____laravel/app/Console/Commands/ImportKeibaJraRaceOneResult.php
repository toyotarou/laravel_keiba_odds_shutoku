<?php

namespace App\Console\Commands;

use App\Services\WebPushService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * ImportKeibaJraRaceOneResult
 *
 * 【概要】
 *   発走時刻から 10 / 15 / 20 / 25 / 30 分後のいずれかに当たる cron 実行時に
 *   JRAサイトから最新レース結果（着順・馬名）を取得し、
 *   t_horse_odds_finder_race_results に INSERT する。
 *   結果確定が遅れるケースに備えて Node.js を最大2回実行し（1回目不一致 → 2回目リトライ）、
 *   INSERT 完了レースは WebPush 通知でユーザーに知らせる。
 *
 * 【処理フロー】
 *   【ブロック 1】DEBUGオプション解析・開始バナー
 *   【ブロック 2】当日レース一覧を取得（通常は当日、DEBUG時は最新日付）
 *   【ブロック 3】発走後タイミング（+10〜+30分）にヒットしたレースを収集
 *   【ブロック 4】登録済みキーセットを一括先読み（重複 INSERT 防止）
 *   【ブロック 5】通知済みレースキーセットを一括先読み（二重通知防止）
 *   【ブロック 6】1回目 Node.js 実行 → 全ヒットレースを照合
 *   【ブロック 7】2回目 Node.js 実行（1回目でマッチしなかったレースのみ再試行）
 *   【ブロック 8】WebPush 通知送信 & notified_at 更新
 *   【ブロック 9】払戻金の即時取得（keiba:importRaceResultPayout を開催単位で呼び出す）
 *   ── プライベートメソッド ──
 *   【ブロック 10】matchAndInsert(): レース照合・INSERT・通知キュー登録
 *   【ブロック 11】fetchResults(): Node.js 実行して結果配列を返す
 *
 * 【払戻金の即時取得について】
 *   従来は 21:50 の cron（keiba:importRaceResultPayout）でのみ払戻金を取得していたが、
 *   レース結果が確定した時点（発走+10〜30分）では払戻金も既に確定しているため、
 *   結果を新規 INSERT したレースについて、その場で払戻金も取得する（【ブロック 9】）。
 *   ・既に払戻金が登録済みのレースは、呼び出し前にここで判定してスキップする
 *     （発走+10分で上位馬だけ INSERT → +15分で残りの馬を INSERT、のように
 *       同じレースで2回 INSERT が発生するため。判定しないと呼び先が空振りして
 *       「SKIP」の開発者通知が毎レース飛んでしまう）
 *   ・21:50 の cron はそのまま残す（取りこぼしの保険）。既存レースはスキップされる
 *
 * 【使い方】
 *   php artisan keiba:importJraRaceOneResult
 *   php artisan keiba:importJraRaceOneResult --debug   （タイミングチェック無効）
 *
 * 【多重起動防止について】
 *   現在はロックファイルコードがコメントアウトされている。
 *   同一 cron が複数並走しても matchAndInsert 内の $existingKeys チェックで
 *   二重 INSERT は防がれるため、実害はない。
 */
class ImportKeibaJraRaceOneResult extends Command
{
    protected $signature = 'keiba:importJraRaceOneResult {--debug : タイミングチェックをスキップして全レース処理する}';
    protected $description = 'JRAからひとつのレース結果（着順）を取得する';

    public function handle(): void
    {
        // @ANCHOR-20261214-NO-RACE-DAY-SKIP  今日は開催が無いと確かめられた日は、何もせずに終わる（平日の昼の負荷を減らす）
        if (\App\Console\Commands\ImportKeibaSchedule::confirmedNoRaceToday()) { return; }
        // // ── 多重起動防止 ─────────────────────────────────────────────
        // $lockFile = sys_get_temp_dir() . '/keiba_importJraRaceOneResult.lock';
        // if (file_exists($lockFile)) {
        //     $this->warn('別のプロセスが実行中のため終了します: ' . $lockFile);
        //     return;
        // }
        // file_put_contents($lockFile, getmypid());
        // register_shutdown_function(fn() => @unlink($lockFile));

        // ─────────────────────────────────────────────────────────────────
        // 【ブロック 1】DEBUGオプション解析・開始バナー
        //   --debug オプションがある場合はタイミングチェックをスキップし、
        //   当日または DB 内最新日付の全レースを処理対象にする。
        // ─────────────────────────────────────────────────────────────────
        $isDebug = (bool) $this->option('debug');

        $this->info('');
        $this->info('========== keiba:importJraRaceOneResult 開始 ' . date('Y-m-d H:i:s') . ' ==========');
        if ($isDebug) {
            $this->warn('【DEBUGモード】タイミングチェックをスキップします。');
        }

        $date = date("Y-m-d");
        $now  = time();

        // ─────────────────────────────────────────────────────────────────
        // 【ブロック 2】当日レース一覧を取得
        //   通常モード: 当日（$date）のレースのみ対象
        //   DEBUGモード（--date なし）: テーブル内の最大日付（最新レース日）を対象にする
        //   --date 指定時: 指定日付を対象にする（バックフィル用）
        // ─────────────────────────────────────────────────────────────────
        $query = DB::table('t_horse_odds_finder_races');
        if ($isDebug) {
            $nearestDate = DB::table('t_horse_odds_finder_races')->max('date');
            $query->where('date', $nearestDate ?? $date);
        } else {
            $query->where('date', $date);
        }

        $resultRaces = $query
            ->orderBy('kaisuu')
            ->orderBy('basho')
            ->orderBy('day')
            ->orderBy('race')
            ->orderBy('start_time')
            ->get();

        $this->info("当日レース取得 → {$resultRaces->count()} 件");

        // ─────────────────────────────────────────────────────────────────
        // 【ブロック 3】発走後タイミング（+10〜+30分）にヒットしたレースを収集
        //   $diff = (現在時刻 - 発走時刻) / 60（分）
        //   [10, 15, 20, 25, 30] のいずれかに一致するレースのみ処理する。
        //   JRA公式の結果掲載が遅れる場合を考慮して30分後まで複数タイミングを設定。
        //   DEBUGモード時はタイミング不問で全レースを $hitRaces に追加する。
        // ─────────────────────────────────────────────────────────────────
        $hitRaces = [];
        foreach ($resultRaces as $race) {
            $targetTime  = strtotime("{$race->date} {$race->start_time}");
            $diffSeconds = $now - $targetTime;
            $diff        = (int) round($diffSeconds / 60);

            if (!$isDebug && !in_array($diff, [10, 15, 20, 25, 30])) {
                continue;
            }

            $race->_diff = $diff;
            $hitRaces[]  = $race;

            if (in_array($diff, [10, 15, 20, 25, 30])) {
                $this->info("  ヒット: kaisuu={$race->kaisuu} {$race->basho_name} {$race->day}日目 R{$race->race} (発走+{$diff}分)");
            } else {
                $this->info("  [DEBUG] kaisuu={$race->kaisuu} {$race->basho_name} {$race->day}日目 R{$race->race} (発走+{$diff}分)");
            }
        }

        // ─────────────────────────────────────────────────────────────────
        // 【ブロック 3.5】AI予想を作っている最中のレースがあれば、結果の取得を見送る
        //   @ANCHOR-20261122-RESULT-AVOID-PREDICTION
        //   11/21・11/22 の京都10R（15:01発走）は、入力を固める 14:56 に、もう一方の会場の10R と京都9R の結果取得
        //   （Node.js）と払戻金の取得（Node.js）がちょうど重なり、サーバが重くなっていました（空きメモリ 260MB 前後）。
        //   11/22 は 2nd の送信が43秒遅れて時間切れになり、京都10R の予想を公開できませんでした。
        //   そこで、発走まで2〜8分のレース（6分前オッズの取得 → 入力を固める → AI予想 → 公開 の最中）があるあいだは、
        //   結果の取得をその回だけ見送ります（豊田さん 11/22 「お任せします」で A 案）。
        //   ・発走+10〜25分のレースは、次の回（5分後）に取ります（今も 10・15・20・25・30分後に取りに行く作り）。
        //   ・発走+30分（最後の回）は、まだ結果が1件も無いレースだけ取ります。結果がもう入っているレースは見送ります
        //     （残りの馬と払戻金は、夜 20:20 の importJraRaceResult と 21:50 の importRaceResultPayout が埋めます）。
        // ─────────────────────────────────────────────────────────────────
        if (!$isDebug && !empty($hitRaces)) {
            $busyRace = null;
            foreach ($resultRaces as $r) {
                $untilStart = (strtotime("{$r->date} {$r->start_time}") - $now) / 60;
                if ($untilStart >= 2 && $untilStart <= 8) { $busyRace = $r; break; }
            }
            if ($busyRace !== null) {
                $keptRaces = [];
                foreach ($hitRaces as $race) {
                    if ($race->_diff >= 30) {
                        $hasResult = DB::table('t_horse_odds_finder_race_results')
                            ->where('date', $race->date)->where('kaisuu', $race->kaisuu)->where('basho', $race->basho)
                            ->where('day', $race->day)->where('race', $race->race)->whereNotNull('result')
                            ->exists();
                        if (!$hasResult) { $keptRaces[] = $race; continue; }
                    }
                    $this->info("  見送り: kaisuu={$race->kaisuu} {$race->basho_name} {$race->day}日目 R{$race->race} (発走+{$race->_diff}分)"
                              . " … {$busyRace->basho_name} R{$busyRace->race} のAI予想中のため");
                }
                $hitRaces = $keptRaces;
            }
        }

        if (empty($hitRaces)) {
            $this->info('ヒットするレースなし。終了します。');
            $this->info('========== keiba:importJraRaceOneResult 終了 ' . date('Y-m-d H:i:s') . ' ==========');
            $this->info('');
            return;
        }

        // ─────────────────────────────────────────────────────────────────
        // 【ブロック 4】登録済みキーセットを一括先読み（重複 INSERT 防止）
        //   キー形式: "{kaisuu}-{basho}-{day}-{race}-{num}"
        //   ->keys()->flip()->all() でキーを値にした連想配列を生成し、
        //   isset($existingKeys[$key]) で O(1) 検索できるようにする。
        //   INSERT 後はメモリ上に追記して同一実行内の重複も防ぐ。
        // ─────────────────────────────────────────────────────────────────
        $existingKeys = DB::table('t_horse_odds_finder_race_results')
            ->where('date', $date)
            ->whereNotNull('result')
            ->get(['kaisuu', 'basho', 'day', 'race', 'num'])
            ->keyBy(fn($r) => "{$r->kaisuu}-{$r->basho}-{$r->day}-{$r->race}-{$r->num}")
            ->keys()
            ->flip()
            ->all();

        $this->info("登録済み結果取得 → " . count($existingKeys) . " 件");

        // ─────────────────────────────────────────────────────────────────
        // 【ブロック 5】通知済みレースキーセットを一括先読み（二重通知防止）
        //   キー形式: "{kaisuu}-{basho}-{day}-{race}"（馬番は含まない）
        //   notified_at が設定済みのレースは WebPush 通知をスキップする。
        //   ->unique()->flip()->all() でハッシュセットとして利用する。
        // ─────────────────────────────────────────────────────────────────
        $notifiedRaceKeys = DB::table('t_horse_odds_finder_race_results')
            ->where('date', $date)
            ->whereNotNull('notified_at')
            ->get(['kaisuu', 'basho', 'day', 'race'])
            ->map(fn($r) => "{$r->kaisuu}-{$r->basho}-{$r->day}-{$r->race}")
            ->unique()
            ->flip()
            ->all();

        $this->info("通知済みレース取得 → " . count($notifiedRaceKeys) . " 件");

        $inserted     = 0;
        $skipped      = 0;
        $notifyRaces  = [];
        $payoutRaces  = [];   // 今回 INSERT が発生したレース（払戻金取得の対象候補）

        // ─────────────────────────────────────────────────────────────────
        // 【ブロック 6】1回目 Node.js 実行 → 全ヒットレースを照合
        //   fetchResults() で JRA サイトから最新の結果一覧を取得する。
        //   取得した結果を全ヒットレースに対して matchAndInsert() で照合する。
        //   照合失敗（結果未掲載）のレースは $unmatchedRaces に積む。
        // ─────────────────────────────────────────────────────────────────
        $this->info('');
        $this->info('  [1回目] Node.js 実行中...');
        $start   = microtime(true);
        $results = $this->fetchResults();
        $fetchMs = round((microtime(true) - $start) * 1000);

        if ($results === null) {
            $this->error('Node.js スクリプトの実行失敗（出力なし）');
            $this->info('========== keiba:importJraRaceOneResult 終了 ' . date('Y-m-d H:i:s') . ' ==========');
            $this->info('');
            return;
        }

        $this->info("  [1回目] 取得完了 → {$fetchMs}ms / " . count($results) . " 件");

        $unmatchedRaces = [];
        foreach ($hitRaces as $race) {
            $found = $this->matchAndInsert($race, $results, $existingKeys, $notifiedRaceKeys, $inserted, $skipped, $notifyRaces, $payoutRaces);
            if (!$found) {
                $unmatchedRaces[] = $race;
                $this->warn("  [1回目] マッチなし: {$race->basho_name} R{$race->race} → 2回目で再試行します");
            }
        }

        // ─────────────────────────────────────────────────────────────────
        // 【ブロック 7】2回目 Node.js 実行（1回目でマッチしなかったレースのみ再試行）
        //   JRA公式の結果掲載タイムラグにより1回目で取れないケースを救済する。
        //   2回目でもマッチしない場合は次回 cron 実行時（5分後）に自動リトライされる。
        // ─────────────────────────────────────────────────────────────────
        if (!empty($unmatchedRaces)) {
            $this->info('');
            $this->info('  [2回目] Node.js 再実行中...');
            $start    = microtime(true);
            $results2 = $this->fetchResults();
            $fetchMs  = round((microtime(true) - $start) * 1000);

            if ($results2 === null) {
                $this->warn('  [2回目] Node.js 実行失敗。スキップします。');
            } else {
                $this->info("  [2回目] 取得完了 → {$fetchMs}ms / " . count($results2) . " 件");
                foreach ($unmatchedRaces as $race) {
                    $found = $this->matchAndInsert($race, $results2, $existingKeys, $notifiedRaceKeys, $inserted, $skipped, $notifyRaces, $payoutRaces);
                    if (!$found) {
                        $this->warn("  [2回目] マッチなし: {$race->basho_name} R{$race->race} → 次回cron実行時に再試行されます");
                    }
                }
            }
        }

        $this->info('');
        $this->info("INSERT完了 → 登録: {$inserted} 件 / スキップ: {$skipped} 件");

        // ─────────────────────────────────────────────────────────────────
        // 【ブロック 8】WebPush 通知送信 & notified_at 更新
        //   $notifyRaces は matchAndInsert() が通知対象として積んだレースの連想配列。
        //   キー = "{kaisuu}-{basho}-{day}-{race}" で重複通知を防ぐ。
        //   送信後に t_horse_odds_finder_race_results の全馬行へ notified_at を一括更新する。
        // ─────────────────────────────────────────────────────────────────
        $notifyCount = count($notifyRaces);
        $this->info("通知対象レース → {$notifyCount} 件");

        foreach ($notifyRaces as $raceKey => $race) {
            $deepLinkUrl = 'https://baganriki.com/horse_odds_finder/?' . http_build_query([
                'date'    => $race->date,
                'kbd'     => "{$race->kaisuu}_{$race->basho}_{$race->day}",
                'name'    => "{$race->kaisuu}回{$race->basho_name}{$race->day}日",
                'race'    => $race->race,
                'ranking' => '1',
                'zoomed'  => '0',
            ]);

            (new WebPushService())->sendPushNotifierOddsNews(
                'レース結果が確定しました',
                "{$race->date} {$race->kaisuu}回{$race->basho_name}{$race->day}日\nR{$race->race} {$race->race_name}",
                $deepLinkUrl,
            );

            // 同レースの全馬行をまとめて notified_at 更新（whereNull で二重更新を防ぐ）
            DB::table('t_horse_odds_finder_race_results')
                ->where('date',    $race->date)
                ->where('kaisuu',  $race->kaisuu)
                ->where('basho',   $race->basho)
                ->where('day',     $race->day)
                ->where('race',    $race->race)
                ->whereNull('notified_at')
                ->update(['notified_at' => date('Y-m-d H:i:s')]);

            $this->info("  通知送信済み & notified_at 更新: {$race->basho_name} R{$race->race}");
        }

        // ─────────────────────────────────────────────────────────────────
        // 【ブロック 9】払戻金の即時取得（keiba:importRaceResultPayout を呼び出す）
        //   結果が確定したタイミング（発走+10〜30分）では払戻金も確定しているため、
        //   今回 INSERT が発生したレースについてのみ、その場で払戻金を取得する。
        //   ・払戻金が登録済みのレースは呼び出さずにスキップする。
        //     （同じレースで結果 INSERT が2回に分かれることがあり、2回目は払戻金が既にあるため）
        //   ・失敗しても例外は握りつぶし、21:50 の cron が従来どおり拾う
        // ─────────────────────────────────────────────────────────────────
        $this->info('');
        $this->info('払戻金取得対象 → ' . count($payoutRaces) . ' レース');

        foreach ($payoutRaces as $race) {
            $kaisai = "{$race->kaisuu}回{$race->basho_name}{$race->day}日";
            if (!preg_match('/^[0-9]+回.+[0-9]+日$/u', $kaisai)) {
                $this->warn("  払戻金スキップ（開催名を組み立てられません）: {$kaisai}");
                continue;
            }

            // 払戻金が登録済みなら呼び出さない（空振りと「SKIP」通知を防ぐ）
            $payoutExists = DB::table('t_horse_odds_finder_race_result_payout')
                ->where('date',       $race->date)
                ->where('kaisuu',     (int) $race->kaisuu)
                ->where('basho_code', $race->basho)
                ->where('day',        (int) $race->day)
                ->where('race',       (int) $race->race)
                ->exists();
            if ($payoutExists) {
                $this->info("  払戻金スキップ（登録済み）: {$kaisai} {$race->race}R");
                continue;
            }

            $yearmonth = substr($race->date, 0, 7);
            $this->info("  払戻金取得開始: {$kaisai} {$race->race}R (yearmonth={$yearmonth})");
            try {
                Artisan::call('keiba:importRaceResultPayout', [
                    '--yearmonth' => $yearmonth,
                    '--kaisai'    => $kaisai,
                    '--race'      => $race->race,
                ]);
                $this->line(Artisan::output());
                $this->info("  払戻金取得終了: {$kaisai} {$race->race}R");
            } catch (\Throwable $e) {
                $this->error("  払戻金取得でエラー: {$kaisai} {$race->race}R → " . $e->getMessage());
            }
        }

        $this->info('========== keiba:importJraRaceOneResult 終了 ' . date('Y-m-d H:i:s') . ' ==========');
        $this->info('');
    }

    /**
     * 【ブロック 10】matchAndInsert: レース照合・INSERT・通知キュー登録
     *
     * JRA結果配列 ($results) の中に $race と一致するエントリを探す。
     * 一致判定: kaisuu / basho_name / day / race が全て trim 一致
     * 一致した馬を $existingKeys でチェックし、未登録のものだけ INSERT する。
     * INSERT した馬の所属レースが通知未済の場合は $notifyRaces に追加する。
     *
     * 戻り値: 1件でもヒットすれば true、1件もなければ false（次回リトライ対象）
     *
     * @param array $notifiedRaceKeys 通知済みレースキーのセット（読み取り専用）
     * @param array $payoutRaces       INSERT が発生したレースを積む配列（【ブロック 9】の払戻金取得対象）
     */
    private function matchAndInsert(
        object $race,
        array  $results,
        array  &$existingKeys,
        array  $notifiedRaceKeys,
        int    &$inserted,
        int    &$skipped,
        array  &$notifyRaces,
        array  &$payoutRaces
    ): bool {
        $found = false;

        foreach ($results as $v) {
            if (
                trim($race->kaisuu)     == trim($v['kaisuu']) &&
                trim($race->basho_name) == trim($v['basho'])  &&
                trim($race->day)        == trim($v['day'])     &&
                trim($race->race)       == trim($v['race'])
            ) {
                $found = true;

                $key    = "{$race->kaisuu}-{$race->basho}-{$race->day}-{$race->race}-{$v['horse_num']}";
                $exists = isset($existingKeys[$key]);

                if (!$exists) {
                    DB::table('t_horse_odds_finder_race_results')->insert([
                        'date'        => $race->date,
                        'kaisuu'      => $race->kaisuu,
                        'basho'       => $race->basho,
                        'basho_name'  => $race->basho_name,
                        'day'         => $race->day,
                        'race'        => $race->race,
                        'race_name'   => $race->race_name,
                        'num'         => $v['horse_num'],
                        'horse_name'  => $v['horse_name'],
                        'result'      => $v['rank'],
                        'notified_at' => null,
                    ]);

                    $existingKeys[$key] = true;

                    // 通知済みでないレースのみ通知対象に追加
                    $raceKey = "{$race->kaisuu}-{$race->basho}-{$race->day}-{$race->race}";
                    if (!isset($notifiedRaceKeys[$raceKey])) {
                        $notifyRaces[$raceKey] = $race;
                    }

                    // 結果が確定したレースとして払戻金取得の対象候補に積む（レース単位で重複排除）
                    $payoutRaces[$raceKey] = $race;

                    $this->info("    INSERT: {$v['horse_name']} ({$v['horse_num']}番) → {$v['rank']}着");
                    $inserted++;
                } else {
                    $this->warn("    SKIP (登録済み): {$v['horse_name']} ({$v['horse_num']}番)");
                    $skipped++;
                }
            }
        }

        return $found;
    }

    /**
     * 【ブロック 11】fetchResults: Node.js 実行して結果配列を返す
     *
     * keibaOddsGetJraRaceResult.mjs を実行し、JRAサイトの最新レース結果を取得する。
     * timeout 300: 6開催分のページ遷移があるため余裕を持たせる。
     * 出力 JSON の構造: { "results": [ { kaisuu, basho, day, race, horse_num, horse_name, rank }, ... ] }
     *
     * 取得失敗（出力なし / JSON パース不可 / results キー欠落）の場合は null を返す。
     */
    private function fetchResults(): ?array
    {
        $nodeBin    = '/home/centos/.nvm/versions/node/v24.15.0/bin/node';
        $scriptPath = base_path('scripts/keibaOddsGetJraRaceResult.mjs');

        if (!file_exists($scriptPath)) {
            $this->error("スクリプトが見つかりません: {$scriptPath}");
            return null;
        }

        // timeout 300: 6開催×ページ遷移があるため余裕を持たせる
        $command = 'timeout 300 ' . $nodeBin . ' ' . escapeshellarg($scriptPath) . ' 2>/dev/null';
        $output  = shell_exec($command);

        if (!$output) {
            return null;
        }

        $data = json_decode($output, true);
        if (json_last_error() !== JSON_ERROR_NONE || !isset($data['results'])) {
            return null;
        }

        return $data['results'];
    }
}
