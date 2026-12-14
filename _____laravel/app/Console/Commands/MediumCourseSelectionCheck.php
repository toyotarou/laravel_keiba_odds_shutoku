<?php

namespace App\Console\Commands;

use App\Services\MediumCourseSelectionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * MediumCourseSelectionCheck
 *
 * 20261201 追加：medium の公開候補（v1.3.3・サーバで計算）を、画面に出して確かめるためのコマンド。
 *   DB は読むだけで、何も書き込まない。cron には入れない（手で動かす確かめ用）。
 *
 * 【使い方】
 *   php artisan keiba:mediumCourseSelectionCheck 20261129-5-08-8-1   … 1レース分（候補・理由・決まり方）
 *   php artisan keiba:mediumCourseSelectionCheck 20261129            … その日の全レースを1行ずつ
 */
class MediumCourseSelectionCheck extends Command
{
    protected $signature   = 'keiba:mediumCourseSelectionCheck {target : race_id（例 20261129-5-08-8-1）または日付（例 20261129）}';
    protected $description = 'medium の公開候補を表示する（読むだけ）';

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
                $result = MediumCourseSelectionService::selectForRace($raceId);
                $public = $result['public'];
                $byBand = ['A' => [], 'B' => []];
                foreach ($public['selected'] as $s) {
                    $byBand[$s['band']][] = $s['horse_no'];
                }
                $last = $result['trace']['bands']['B']['last_slot']['decided_by'] ?? '-';
                $this->line(sprintf(
                    '%-22s %-11s 目標%s頭  A[%s] B[%s]  B最後の1枠: %s%s',
                    $raceId,
                    $public['status'],
                    $public['target_count'] ?? '-',
                    implode(',', $byBand['A']),
                    implode(',', $byBand['B']),
                    $last,
                    $public['note'] !== null ? '  ※' . $public['note'] : ''
                ));
            }
            return 0;
        }

        $result = MediumCourseSelectionService::selectForRace($target);
        $public = $result['public'];
        $this->info(sprintf('%s  status=%s  目標%s頭  %s', $public['race_id'], $public['status'], $public['target_count'] ?? '-', $result['trace']['rule_version']));
        if ($public['note'] !== null) {
            $this->line('note: ' . $public['note']);
        }
        foreach ($public['selected'] as $s) {
            $this->line(sprintf('  %s帯 %2d番 %s（%d番人気・単勝%s）', $s['band'], $s['horse_no'], $s['horse_name'], $s['popularity_6m'], number_format($s['win_odds_6m'], 1)));
            $this->line('      ' . $s['reason']);
        }
        $this->line('決まり方: ' . json_encode($result['trace']['bands'], JSON_UNESCAPED_UNICODE));
        // @ANCHOR-20261214-BANDS621  全頭の強化黄色（記録だけ。選出には使わない）
        $this->line('全頭の強化黄色: ' . json_encode($result['trace']['yellow_all_v6'] ?? null, JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
