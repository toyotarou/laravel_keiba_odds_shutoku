<?php

namespace App\Console\Commands;

use App\Services\WebPushService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * MakeRaceReplayList
 *
 * 【概要】
 *   レース展開リプレイ（個人の Flutter アプリ flutter_race_replay）で再生できる
 *   「成立レース」と「成立レースを走った馬」の一覧を作り、public の下にテキストで置く。
 *   アプリはこのファイルを読んで、レースから探す・馬から探すの一覧を作る。
 *
 * 【成立レース】
 *   t_horse_odds_finder_race_result_history のレースのうち、
 *   取消・中止・除外（finishing_status あり）を除いた全出走馬について、
 *   t_horse_odds_finder_shutsuba_history に走破タイム（time）と上がり3ハロン（last_3f）があるレース。
 *   shutsuba_history は毎晩 22:10 の importShutsubaHistory で増えていくので、
 *   このコマンドを毎晩動かすと、成立レースも自然に増えていく。
 *
 * 【出力するファイル】（DBは読むだけ。書き込みはしない）
 *   public/race_replay/replayable_races.txt
 *     1行が1日：「YYMMDD:場所コード2桁＋レース番号2桁＋距離,…」
 *     例 260530:08101800ダ = 2026-05-30 京都(08) 10R ダ1800m（距離は shutsuba_history の dist そのまま）
 *   public/race_replay/replayable_horses.txt
 *     成立レースを走った馬（取消・中止・除外の馬は入れない）。1行に30頭ずつ「/」区切り、あいうえお順
 *   どちらも「#」で始まる行は説明。
 *   書きかけのファイルをアプリが読まないように、一時ファイルに書いてから置きかえる。
 *
 * 【使い方】
 *   php artisan keiba:makeRaceReplayList
 */
class MakeRaceReplayList extends Command
{
    protected $signature   = 'keiba:makeRaceReplayList';
    protected $description = 'レース展開リプレイ用に、成立レースと馬の一覧を public/race_replay に書き出す';

    /** 馬の一覧の1行に入れる頭数 */
    private const HORSES_PER_LINE = 30;

    public function handle(): int
    {
        $startedAt = microtime(true);
        $this->info('========== keiba:makeRaceReplayList 開始 ' . date('Y-m-d H:i:s') . ' ==========');

        // ─────────────────────────────────────────────────────────────────
        // 【ブロック 1】成立レースを探す
        //   レースごとに「タイムのない出走馬（取消などは除く）」の数を数えて、0 のレースだけ残す
        // ─────────────────────────────────────────────────────────────────
        $races = DB::select("
            SELECT r.date, r.basho_code, r.race,
                (
                    SELECT MAX(d.dist) FROM t_horse_odds_finder_shutsuba_history d
                    WHERE d.date = r.date AND d.basho_code = r.basho_code AND d.race = r.race
                ) AS dist
            FROM t_horse_odds_finder_race_result_history r
            GROUP BY r.date, r.basho_code, r.race
            HAVING SUM(
                r.finishing_status IS NULL
                AND NOT EXISTS (
                    SELECT 1 FROM t_horse_odds_finder_shutsuba_history s
                    WHERE s.date = r.date AND s.basho_code = r.basho_code AND s.race = r.race AND s.name = r.name
                      AND s.time IS NOT NULL AND s.time <> ''
                      AND s.last_3f IS NOT NULL AND s.last_3f <> ''
                )
            ) = 0
            ORDER BY r.date DESC, r.basho_code, r.race
        ");

        if (count($races) === 0) {
            // 0件のときに空のファイルで上書きすると、アプリの一覧が空になるので、今のファイルを残す
            $this->warn('成立レースが0件でした。ファイルは書きかえずに終了します');
            return self::FAILURE;
        }

        // ─────────────────────────────────────────────────────────────────
        // 【ブロック 2】レースの一覧を、日付ごとに1行にまとめる
        // ─────────────────────────────────────────────────────────────────
        $codesByDate = [];
        foreach ($races as $race) {
            $yymmdd = date('ymd', strtotime($race->date));
            // 距離（例 1800ダ）は区切りの「,」「:」と空白を取ってから後ろに付ける
            $dist = preg_replace('/[,:\s]/u', '', (string) $race->dist);
            $codesByDate[$yymmdd][] = sprintf('%02d%02d', (int) $race->basho_code, (int) $race->race) . $dist;
        }

        $raceLines = [
            '# 再生できるレース（成立レース：取消・中止・除外を除く全出走馬に、タイムと上がり3ハロンがあるレース）',
            '# 1行が1日：「年月日(YYMMDD):場所コード2桁＋レース番号2桁＋距離,…」 例 260530:08101800ダ = 2026-05-30 京都(08) 10R ダ1800m',
            '# ' . date('Y-m-d H:i') . ' に keiba:makeRaceReplayList で作った',
        ];
        foreach ($codesByDate as $yymmdd => $codes) {
            $raceLines[] = $yymmdd . ':' . implode(',', $codes);
        }

        // ─────────────────────────────────────────────────────────────────
        // 【ブロック 3】成立レースを走った馬の一覧（取消・中止・除外の馬は入れない）
        // ─────────────────────────────────────────────────────────────────
        $raceKeys = [];
        foreach ($races as $race) {
            $raceKeys[$race->date . '|' . $race->basho_code . '|' . (int) $race->race] = true;
        }

        $names = [];
        $runners = DB::table('t_horse_odds_finder_race_result_history')
            ->select('date', 'basho_code', 'race', 'name')
            ->whereNull('finishing_status')
            ->where('date', '>=', end($races)->date)
            ->get();
        foreach ($runners as $runner) {
            if (isset($raceKeys[$runner->date . '|' . $runner->basho_code . '|' . (int) $runner->race])) {
                $names[$runner->name] = true;
            }
        }
        $names = array_keys($names);
        sort($names, SORT_STRING);

        $horseLines = [
            '# 再生できる馬（replayable_races.txt の成立レースを走った馬。取消・中止・除外の馬は入れない）',
            '# 「/」で区切った馬名。' . date('Y-m-d H:i') . ' に keiba:makeRaceReplayList で作った',
        ];
        foreach (array_chunk($names, self::HORSES_PER_LINE) as $chunk) {
            $horseLines[] = implode('/', $chunk);
        }

        // ─────────────────────────────────────────────────────────────────
        // 【ブロック 4】ファイルに書く（一時ファイルに書いてから置きかえる）
        // ─────────────────────────────────────────────────────────────────
        $directory = public_path('race_replay');
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            $this->error('フォルダを作れませんでした: ' . $directory);
            return self::FAILURE;
        }

        $this->writeFile($directory . '/replayable_races.txt', $raceLines);
        $this->writeFile($directory . '/replayable_horses.txt', $horseLines);

        $this->info(sprintf(
            '成立レース %d件（%d日分）、馬 %d頭 を書き出しました（%.1f秒）',
            count($races),
            count($codesByDate),
            count($names),
            microtime(true) - $startedAt
        ));
        $this->info('========== keiba:makeRaceReplayList 終了 ' . date('Y-m-d H:i:s') . ' ==========');

        // @ANCHOR-20261203-CRON-SYNC  ほかの夜の処理と同じく、終わったことを開発者向けお知らせに送る（画面の 0:20 の枠に出る）
        try {
            $body = sprintf("MakeRaceReplayList::handle\n正常終了\n成立レース %d件・馬 %d頭 / %.1f秒", count($races), count($names), microtime(true) - $startedAt);
            (new WebPushService())->sendPushNotifierDeveloperNews('develop', $body);
        } catch (\Throwable $e) {
            $this->warn('お知らせを送れませんでした: ' . $e->getMessage());
        }

        return self::SUCCESS;
    }

    /**
     * 行をファイルに書く。書きかけを読まれないように、一時ファイルに書いてから rename で置きかえる
     */
    private function writeFile(string $path, array $lines): void
    {
        $temporaryPath = $path . '.tmp';
        file_put_contents($temporaryPath, implode("\n", $lines) . "\n");
        rename($temporaryPath, $path);
    }
}
