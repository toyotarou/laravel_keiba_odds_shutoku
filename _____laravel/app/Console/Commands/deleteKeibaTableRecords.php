<?php

namespace App\Console\Commands;

use App\Services\WebPushService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * DeleteKeibaTableRecords
 *
 * 【概要】
 *   開発・デバッグ用のリセットコマンド。
 *   当シーズンの競馬データをすべてクリアして初期状態に戻す。
 *   TRUNCATE で高速削除し、関連ログファイルも合わせて削除する。
 *   ★本番環境での誤実行に注意。実行後は ImportKeibaSchedule から再投入が必要。
 *
 * 【処理フロー】
 *   【ブロック 1】テーブルを TRUNCATE（8テーブル）
 *   【ブロック 2】ログファイルを削除（15ファイル）
 *   【ブロック 3】WebPush 通知
 *
 * 【TRUNCATE 対象テーブル】
 *   - t_horse_odds_finder_horses       （馬情報）
 *   - t_horse_odds_finder_odds         （JRA 単勝・複勝オッズ）
 *   - t_horse_odds_finder_odds_get_timing（オッズ取得タイミング記録）
 *   - t_horse_odds_finder_odds_wide    （ワイドオッズ）
 *   - t_horse_odds_finder_race_results （レース結果）
 *   - t_horse_odds_finder_races        （レース情報）
 *   - t_horse_odds_finder_schedules    （開催スケジュール）
 *   ※ netkeiba 系テーブルはコメントアウト（廃止済み）
 *
 * 【使い方】
 *   php artisan keiba:deleteKeibaTableRecords
 */
class DeleteKeibaTableRecords extends Command
{
    // protected $signature = 'keiba:deleteKeibaTableRecords';   // 旧（〜20261214）
    // @ANCHOR-20261214-WEEKLY-ARCHIVE  --archive-only：保管用の表へ写すだけで、消さない（確かめ用・その週の分の保管のやり直し用）
    protected $signature = 'keiba:deleteKeibaTableRecords {--archive-only : 消さずに、保管用の表へ写すだけ}';
    protected $description = 'テーブルデータを削除する';

    /**
     * @ANCHOR-20261214-WEEKLY-ARCHIVE  毎週消す表のうち、予想の組み直し・検証に要るものを、保管用の表へ写す。
     *   保管用の表：元の名前＋ _archive。元の列に加えて archive_id（通し番号）と archived_week（その週の土曜の日付）を持つ。
     *   同じ週を2回写しても重ならない（その週の分をいったん消してから写す）。
     *   うまく写せない表は、控えの表（元の名前＋ _archive_fail_日付）へ丸ごと写す。それも出来なければ ok=false。
     * @return array{ok:bool, lines:array<int,string>}
     */
    private function archiveWeeklyTables(): array
    {
        $tables = ['t_horse_odds_finder_races', 't_horse_odds_finder_odds', 't_horse_odds_finder_odds_get_timing', 't_horse_odds_finder_horses',
                   't_horse_odds_finder_race_results', 't_horse_odds_finder_schedules', 't_horse_odds_finder_popularity_rank_median'];
        // その週の土曜の日付：6時間前の時刻から見て、いちばん近い過去の土曜（土曜5:50 の実行なら、1週間前の土曜になる）
        $base = new \DateTimeImmutable('-6 hours');
        $week = $base->modify('-' . ((((int) $base->format('w')) + 1) % 7) . ' days')->format('Y-m-d');
        $ok = true; $lines = ['保管する週（土曜の日付）：' . $week];
        foreach ($tables as $t) {
            $a = $t . '_archive';
            try {
                $source = (int) DB::table($t)->count();
                if (!\Schema::hasTable($a)) {
                    DB::statement("CREATE TABLE `{$a}` LIKE `{$t}`");
                    // 元の表の番号（id）は毎週 1 から振り直されるので、主キーにはしない。重なってはいけない決まり（UNIQUE）も外す
                    foreach (DB::select("SHOW INDEX FROM `{$a}` WHERE Non_unique = 0 AND Key_name <> 'PRIMARY'") as $ix) {
                        try { DB::statement("ALTER TABLE `{$a}` DROP INDEX `{$ix->Key_name}`"); } catch (\Throwable $e) {}
                    }
                    $idCol = DB::select("SHOW COLUMNS FROM `{$a}` WHERE Field = 'id'");
                    if ($idCol !== []) {
                        DB::statement("ALTER TABLE `{$a}` MODIFY `id` BIGINT NOT NULL, DROP PRIMARY KEY");
                    }
                    DB::statement("ALTER TABLE `{$a}` ADD COLUMN `archived_week` DATE NOT NULL, ADD COLUMN `archive_id` BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, ADD INDEX `idx_archived_week` (`archived_week`)");
                }
                $cols = array_map(static fn ($c) => '`' . $c->Field . '`', DB::select("SHOW COLUMNS FROM `{$t}`"));
                $list = implode(',', $cols);
                DB::table($a)->where('archived_week', $week)->delete();
                DB::statement("INSERT INTO `{$a}` ({$list}, `archived_week`) SELECT {$list}, ? FROM `{$t}`", [$week]);
                $saved = (int) DB::table($a)->where('archived_week', $week)->count();
                if ($saved !== $source) { throw new \RuntimeException("件数が合いません（元 {$source}・保管 {$saved}）"); }
                $lines[] = "{$t}：{$source} 件を {$a} に保管しました";
            } catch (\Throwable $e) {
                // 控え：鍵なしの表へ丸ごと写す
                try {
                    $f = $t . '_archive_fail_' . date('Ymd');
                    DB::statement("DROP TABLE IF EXISTS `{$f}`");
                    DB::statement("CREATE TABLE `{$f}` AS SELECT * FROM `{$t}`");
                    $source = (int) DB::table($t)->count(); $saved = (int) DB::table($f)->count();
                    if ($saved !== $source) { throw new \RuntimeException("控えの件数が合いません（元 {$source}・控え {$saved}）"); }
                    $lines[] = "{$t}：保管用の表へは写せませんでした（" . mb_substr($e->getMessage(), 0, 120) . "）。控えの表 {$f} に {$saved} 件を写しました";
                } catch (\Throwable $e2) {
                    $ok = false;
                    $lines[] = "{$t}：保管できません（" . mb_substr($e->getMessage(), 0, 120) . ' ／ 控えも不可：' . mb_substr($e2->getMessage(), 0, 120) . '）';
                }
            }
        }
        return ['ok' => $ok, 'lines' => $lines];
    }

    public function handle()
    {
        // ─────────────────────────────────────────────────────────────────
        // 【ブロック 1】テーブルを TRUNCATE（8テーブル）
        //   TRUNCATE は DELETE より高速で AUTO_INCREMENT もリセットされる。
        //   netkeiba 系テーブルはスクレイピング廃止につきコメントアウト済み。
        // ─────────────────────────────────────────────────────────────────
        $startTime = microtime(true);
        $startAt   = now()->format('Y-m-d H:i:s');
        $this->info('テーブルデータ削除処理 ── 開始  ' . $startAt);

        // @ANCHOR-20261214-WEEKLY-ARCHIVE  消す前に、その週の分を保管用の表（元の名前＋ _archive）へ写す（なるさん 12/14【5】）。
        //   予想の組み直しには races の行が要る。今までは土曜に消えて、前の週を再計算できなかった。
        //   写せたことを件数で確かめる。確かめられない表が1つでもあれば、消去を止める（なるさん 12/14 の指示）。
        $archive = $this->archiveWeeklyTables();
        foreach ($archive['lines'] as $line) { $this->info($line); }
        if ((bool) $this->option('archive-only')) {
            $this->info($archive['ok'] ? '保管だけ行いました（--archive-only。消していません）' : '保管できない表がありました（--archive-only。消していません）');
            return;
        }
        if (!$archive['ok']) {
            $this->error('保管を確かめられない表があったので、消去を止めました（何も消していません）');
            try { \Log::error('[WEEKLY-ARCHIVE] 保管を確かめられないため、土曜の消去を止めました', ['lines' => $archive['lines']]); } catch (\Throwable $e) {}
            return;
        }

        DB::statement('TRUNCATE TABLE t_horse_odds_finder_horses');
        $this->info('t_horse_odds_finder_horses をtruncateしました。');

        // DB::statement('TRUNCATE TABLE t_horse_odds_finder_netkeiba_odds');   // 廃止済み
        // DB::statement('TRUNCATE TABLE t_horse_odds_finder_netkeiba_races');  // 廃止済み

        DB::statement('TRUNCATE TABLE t_horse_odds_finder_odds');
        $this->info('t_horse_odds_finder_odds をtruncateしました。');

        DB::statement('TRUNCATE TABLE t_horse_odds_finder_odds_get_timing');
        $this->info('t_horse_odds_finder_odds_get_timing をtruncateしました。');

        // DB::statement('TRUNCATE TABLE t_horse_odds_finder_odds_wide');
        // $this->info('t_horse_odds_finder_odds_wide をtruncateしました。');

        DB::statement('TRUNCATE TABLE t_horse_odds_finder_race_results');
        $this->info('t_horse_odds_finder_race_results をtruncateしました。');

        DB::statement('TRUNCATE TABLE t_horse_odds_finder_races');
        $this->info('t_horse_odds_finder_races をtruncateしました。');

        DB::statement('TRUNCATE TABLE t_horse_odds_finder_schedules');
        $this->info('t_horse_odds_finder_schedules をtruncateしました。');
        
        // DB::statement('TRUNCATE TABLE t_horse_odds_finder_ai_analysis');
        // $this->info('t_horse_odds_finder_ai_analysis をtruncateしました。');
        
        DB::statement('TRUNCATE TABLE t_horse_odds_finder_push_send_logs');
        $this->info('t_horse_odds_finder_push_send_logs をtruncateしました。');
        
        // @ANCHOR-20261201-UNUSED-TABLES  豊田さん 12/1「動かしてても意味ないんだろ？ じゃあ、止めようぜ」
        //   書くだけで誰も読んでいなかった keiba:summaryForecastFromLastRace（毎朝7:30）を cron で止め、
        //   テーブルの名前を x_____t_horse_odds_finder_forecast_from_last_race に変えたので、ここで空にしない
        //   （名前を変えた後に TRUNCATE すると、表が無いエラーで土曜の洗い替えが途中で止まるため）。
        // DB::statement('TRUNCATE TABLE t_horse_odds_finder_forecast_from_last_race');
        // $this->info('t_horse_odds_finder_forecast_from_last_race をtruncateしました。');
        
        if (date('N') === '6') {
            DB::statement('TRUNCATE TABLE t_horse_odds_finder_popularity_rank_median');
            $this->info('t_horse_odds_finder_popularity_rank_median をtruncateしました。');
        }
        
        $this->info('テーブルデータ削除処理 ── 完了');

        // ─────────────────────────────────────────────────────────────────
        // 【ブロック 2】ログファイルを削除
        //   file_exists() で存在チェックしてから unlink() する。
        //   存在しないファイルはスキップ（エラーにしない）。
        // ─────────────────────────────────────────────────────────────────
        $logFiles = [
            '/var/www/horse_odds_finder/storage/logs/importSchedule.log',
            '/var/www/horse_odds_finder/storage/logs/importRace.log',
            '/var/www/horse_odds_finder/storage/logs/importBaseOdds.log',
            '/var/www/horse_odds_finder/storage/logs/importOdds.log',
            '/var/www/horse_odds_finder/storage/logs/importRaceResult.log',
            '/var/www/horse_odds_finder/storage/logs/importOddsWide.log',
            '/var/www/horse_odds_finder/storage/logs/importJraRaceResult.log',
            '/var/www/horse_odds_finder/storage/logs/importJraRaceOneResult.log',
            '/var/www/horse_odds_finder/storage/logs/importRaceResultHistory.log',
            '/var/www/horse_odds_finder/storage/logs/importRaceResultPayout.log',
            '/var/www/horse_odds_finder/storage/logs/importShutsubaHistory.log',
            '/var/www/horse_odds_finder/storage/logs/ImportRacesPopularityRatio.log',
            '/var/www/horse_odds_finder/storage/logs/importPayoutCourseDist.log',
            '/var/www/horse_odds_finder/storage/logs/importPayoutInnerOuter.log',
            '/var/www/horse_odds_finder/storage/logs/ImportKeibaPayoutGrade.log',

            '/var/www/horse_odds_finder/storage/logs/aiAnalysisCheck.log',
            '/var/www/horse_odds_finder/storage/logs/popularityHorseCheck.log',
            '/var/www/horse_odds_finder/storage/logs/repairStartTime.log',

            '/var/www/horse_odds_finder/storage/logs/summaryKeibaInfo.log',
            '/var/www/horse_odds_finder/storage/logs/summaryHistoryPopularityRank.log',
            '/var/www/horse_odds_finder/storage/logs/summaryHistoryFinishingPosition.log',
            '/var/www/horse_odds_finder/storage/logs/summaryPopularityRankAverage.log',
            '/var/www/horse_odds_finder/storage/logs/summaryPopularityRankMedian.log',
            '/var/www/horse_odds_finder/storage/logs/summaryForecastFromLastRace.log',
            '/var/www/horse_odds_finder/storage/logs/summaryRacesPopularityRatio.log',
            '/var/www/horse_odds_finder/storage/logs/SummaryComputeOddsCorrection.log',
            '/var/www/horse_odds_finder/storage/logs/SummaryOddsGapRecoveryRate.log',
            '/var/www/horse_odds_finder/storage/logs/SummaryOddsPhasePatternRecoveryRate.log',
            '/var/www/horse_odds_finder/storage/logs/SummaryOpiRecoveryRate.log',
            
            '/var/www/horse_odds_finder/storage/logs/SummaryCalculateHorseScore.log',
            '/var/www/horse_odds_finder/storage/logs/SummaryCalculateJockeyScore.log',
            '/var/www/horse_odds_finder/storage/logs/SummaryRacesIntrospection.log',
            
            '/var/www/horse_odds_finder/storage/logs/makeBaganrikiBrain.log',
            
            '/var/www/horse_odds_finder/storage/logs/SummaryAiRecoveryRate.log',
            '/var/www/horse_odds_finder/storage/logs/summaryFukuPopularityRankAverage.log',
            '/var/www/horse_odds_finder/storage/logs/summarySimilarRaceStats.log',
            '/var/www/horse_odds_finder/storage/logs/summaryAiAnalysisCompensate.log',

            '/var/www/horse_odds_finder/storage/logs/updateMlResultLabels.log',

            '/var/www/horse_odds_finder/storage/logs/aiPrewarm.log',
            '/var/www/horse_odds_finder/storage/logs/importHorsePedigree.log',
            '/var/www/horse_odds_finder/storage/logs/importPayoutRaceCondition.log',
            '/var/www/horse_odds_finder/storage/logs/summaryExpectedScore.log',

            // @ANCHOR-20261212-WEEKLY-LOGS  毎週消していなかったログを足した（豊田さん 12/12）。r122Sweep の2つは1週で約30MBずつ増える
            '/var/www/horse_odds_finder/storage/logs/r122Sweep.log',
            '/var/www/horse_odds_finder/storage/logs/r122Sweep2nd.log',
            '/var/www/horse_odds_finder/storage/logs/predictionAnswerWarm.log',
            '/var/www/horse_odds_finder/storage/logs/makeRaceReplayList.log',
            '/var/www/horse_odds_finder/storage/logs/deleteUnverifiedAccounts.log',
            
            '/var/www/horse_odds_finder/scripts/keibaOddsGetJraRaceResult.log',
            '/var/www/horse_odds_finder/scripts/keibaOddsGetSchedule.log',
            '/var/www/horse_odds_finder/scripts/keibaOddsGetFinishingPosition.log',
            '/var/www/horse_odds_finder/scripts/keibaOddsGetPayout.log',
            '/var/www/horse_odds_finder/scripts/keibaOddsGetRaceResultHistory.log',
            '/var/www/horse_odds_finder/scripts/keibaOddsGetShutsuba.log',
            '/var/www/horse_odds_finder/scripts/keibaOddsGetTanpuku.log',
            '/var/www/horse_odds_finder/scripts/keibaOddsGetRaceCourseDist.log',
            '/var/www/horse_odds_finder/scripts/keibaOddsGetRaceInnerOuter.log',
            '/var/www/horse_odds_finder/scripts/keibaOddsCollectStartTime.log',
            '/var/www/horse_odds_finder/scripts/keibaOddsGetRaceGrade.log'
        ];
        foreach ($logFiles as $logFile) {
            if (file_exists($logFile)) {
                unlink($logFile);
                $this->info("{$logFile} を削除しました。");
            }
        }

        // $dataFiles = glob('/var/www/horse_odds_finder/public/prompt/*.data') ?: [];
        // foreach ($dataFiles as $dataFile) {
        //     unlink($dataFile);
        //     $this->info("{$dataFile} を削除しました。");
        // }
        // $this->info('prompt/*.data の削除完了（' . count($dataFiles) . '件）');
        
        $forecastFiles = glob('/var/www/horse_odds_finder/public/forecast_from_last_race/*.txt') ?: [];
        foreach ($forecastFiles as $forecastFile) {
            unlink($forecastFile);
            $this->info("{$forecastFile} を削除しました。");
        }
        $this->info('forecast_from_last_race/*.txt の削除完了（' . count($forecastFiles) . '件）');
        
        $raceIntrospectionFiles = glob('/var/www/horse_odds_finder/public/race_introspection/*.txt') ?: [];
        foreach ($raceIntrospectionFiles as $raceIntrospectionFile) {
            unlink($raceIntrospectionFile);
            $this->info("{$raceIntrospectionFile} を削除しました。");
        }
        $this->info('race_introspection/*.txt の削除完了（' . count($raceIntrospectionFiles) . '件）');
        
        // laravel.log をクリア（削除ではなく truncate で空にする）
        // unlink() だと開きっぱなしのファイルハンドルが残るケースがあるため
        // sudo truncate -s 0 で中身だけ消してファイル自体は残す。
        $laravelLog = '/var/www/horse_odds_finder/storage/logs/laravel.log';
        shell_exec('sudo truncate -s 0 ' . escapeshellarg($laravelLog));
        $this->info("{$laravelLog} をクリアしました。");

        // ─────────────────────────────────────────────────────────────────
        // 【ブロック 3】WebPush 通知
        // ─────────────────────────────────────────────────────────────────
        $endAt    = now()->format('Y-m-d H:i:s');
        $elapsed  = round(microtime(true) - $startTime, 2);
        $this->info('テーブルデータ削除処理 ── 終了  ' . $endAt);
        $this->info('経過時間: ' . $elapsed . ' 秒');

        (new WebPushService())->sendPushNotifierDeveloperNews('develop', "DeleteKeibaTableRecords::handle");

        return 0;
    }
}
