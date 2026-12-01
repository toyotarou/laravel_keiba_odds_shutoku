<?php

namespace App\Console\Commands;

use App\Services\MediumCourseMaterialService;
use Illuminate\Console\Command;

/**
 * MediumCourseMaterialCheck
 *
 * 20261201 追加：medium の候補馬選び（v1.3.3）に使う材料を、画面に出して確かめるためのコマンド。
 *   DB は読むだけで、何も書き込まない。cron には入れない（手で動かす確かめ用）。
 *
 * 【使い方】
 *   php artisan keiba:mediumCourseMaterialCheck 20261129-5-08-8-1
 */
class MediumCourseMaterialCheck extends Command
{
    protected $signature   = 'keiba:mediumCourseMaterialCheck {race_id : 例 20261129-5-08-8-1}';
    protected $description = 'medium の候補馬選びに使う材料を表示する（読むだけ）';

    public function handle(): int
    {
        $result = MediumCourseMaterialService::buildForRace((string) $this->argument('race_id'));
        if (!$result['ok']) {
            $this->warn('材料なし: ' . $result['reason']);
            return 1;
        }
        $race = $result['race'];
        $this->info(sprintf(
            '%s  %s  条件: %s %sm  クラス: %s（%s）  黄色: 類似%d件',
            $result['race_id'],
            $race['race_name'] ?? '',
            $race['surface'] ?? '不明',
            $race['distance'] ?? '不明',
            $race['race_class'] ?? '不明',
            $race['class_source'] ?? '-',
            $result['yellow']['similar_race_count']
        ));

        $show = fn ($v, int $decimals = 1) => $v === null ? '-' : (is_float($v) ? number_format($v, $decimals) : (string) $v);
        $rows = collect($result['horses'])->sortBy('win_rank')->map(function ($h) use ($show) {
            $last = $h['last_run'];
            return [
                $h['win_rank'],
                $h['horse_no'],
                mb_strimwidth((string) ($h['horse_name'] ?? '?'), 0, 14, '…'),
                $show($h['win_odds'][12]) . '/' . $show($h['win_odds'][9]) . '/' . $show($h['win_odds'][6]),
                $show($h['place_min'][12]) . '/' . $show($h['place_min'][9]) . '/' . $show($h['place_min'][6]),
                $h['sustained_count'],
                $h['recent_count'],
                $h['gap_adjacent'] ? '○' : '',
                $show($h['same_condition_runs']) . '/' . $show($h['same_condition_top3']) . '/' . $show($h['same_class_top3']),
                $last === null ? '-' : (($last['surface'] ?? '?') . ($last['distance'] ?? '?') . ' ' . ($last['race_class'] ?? '?') . ' ' . $show($last['position']) . '着'),
                $show($h['last_run_time_diff_comparable']),
                $h['is_return'] === null ? '?' : ($h['is_return'] ? '○' : ''),
                $show($h['return_runs']) . '/' . $show($h['return_top3']),
                $show($h['yellow_expected'], 2),
            ];
        })->values()->all();
        $this->table(
            ['人気', '馬番', '馬名', '単勝12/9/6', '複下12/9/6', '①', '②', '③断層', 'n/k/c', '前走', '着差', '復帰', 'r/h', '黄色'],
            $rows
        );
        $this->line('①継続した短縮(0〜2) ②直近の短縮(0〜2) ③断層への隣接  n=同条件の出走 k=3着以内 c=同級の3着以内  「-」は不明');
        return 0;
    }
}
