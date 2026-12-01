<?php

namespace App\Console\Commands;

use App\Services\YellowExpectedService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * YellowExpectedCheck
 *
 * 20261201 追加：黄色期待値数（6分前の凍結データで計算したもの）を、画面に出して確かめるためのコマンド。
 *   DB は読むだけで、何も書き込まない。cron には入れない（手で動かす確かめ用）。
 *
 * 【使い方】
 *   php artisan keiba:yellowExpectedCheck 20261129-5-08-8-1      … 1レース分を表で出す
 *   php artisan keiba:yellowExpectedCheck 20261129               … その日の全レースを1行ずつ出す
 */
class YellowExpectedCheck extends Command
{
    protected $signature   = 'keiba:yellowExpectedCheck {target : race_id（例 20261129-5-08-8-1）または日付（例 20261129）}';
    protected $description = '黄色期待値数（6分前の凍結データで計算）を表示する（読むだけ）';

    public function handle(): int
    {
        $target = (string) $this->argument('target');

        if (preg_match('/^\d{8}$/', $target)) {
            $raceIds = DB::table('t_horse_odds_finder_snapshots')
                ->where('generation', 0)
                ->where('race_id', 'like', $target . '-%')
                ->orderBy('anchor_at')
                ->pluck('race_id')
                ->unique()
                ->values();
            if ($raceIds->isEmpty()) {
                $this->warn('その日の凍結データがありません: ' . $target);
                return 1;
            }
            foreach ($raceIds as $raceId) {
                $result = YellowExpectedService::computeForRace($raceId);
                if (!$result['ok']) {
                    $this->line(sprintf('%-22s 計算なし（%s）', $raceId, $result['reason']));
                    continue;
                }
                $top = collect($result['horses'])
                    ->filter(fn ($h) => $h['yellow_expected'] !== null)
                    ->sortByDesc('yellow_expected')
                    ->take(5)
                    ->map(fn ($h) => $h['horse_no'] . '番=' . number_format($h['yellow_expected'], 2))
                    ->implode(' ');
                $this->line(sprintf('%-22s %2d頭 類似%4d件  上位: %s', $raceId, $result['num_horses'], $result['similar_race_count'], $top));
            }
            return 0;
        }

        $result = YellowExpectedService::computeForRace($target);
        if (!$result['ok']) {
            $this->warn('計算なし: ' . $result['reason']);
            return 1;
        }
        $this->info(sprintf(
            '%s  %d頭  類似レース %d件  basis=%s  snapshot_id=%d',
            $result['race_id'], $result['num_horses'], $result['similar_race_count'], $result['basis'], $result['snapshot_id']
        ));
        $this->line('比のパターン: ' . $result['pattern']);
        $rows = collect($result['horses'])->sortBy('win_rank')->map(fn ($h) => [
            $h['win_rank'],
            $h['horse_no'],
            number_format($h['win_odds_6m'], 1),
            $h['median_win_odds'] === null ? '-' : number_format($h['median_win_odds'], 1),
            $h['sample_count'],
            $h['yellow_expected'] === null ? '-' : number_format($h['yellow_expected'], 2),
        ])->values()->all();
        $this->table(['人気', '馬番', '6分前単勝', '中央値', '件数', '黄色期待値数'], $rows);
        return 0;
    }
}
