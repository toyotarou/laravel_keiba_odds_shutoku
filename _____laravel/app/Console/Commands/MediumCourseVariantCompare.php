<?php

namespace App\Console\Commands;

use App\Services\MediumCourseMaterialService;
use App\Services\MediumCourseSelectionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * MediumCourseVariantCompare
 *
 * 20261201 追加：medium の選び方を4案で比べる（v1.3.3 の「販売前の検証メモ」）。AI は使わないので費用は0円。
 *   DB は読むだけで、何も書き込まない。cron には入れない（手で動かす検証用）。
 *
 *   ① 市場順位だけ   ② v1.3.3   ③ v1.3.3 から復帰実績の比べ合いだけを飛ばす   ④ v1.3.3 から黄色期待値数の比べ合いだけを飛ばす
 *
 * 【出すもの】案ごとに：選んだ延べ頭数、3着以内の頭数と率、複勝を1頭100円ずつ買ったときの購入額・払戻額・回収率。
 *             ②と比べて入れ替わった馬の数（①③④）。
 *
 * 【注意】過去のレースを今の履歴で計算し直す「比較試算」です（当時の公開の再現ではありません）。
 *   ・履歴の表は1頭につき直近10走なので、古い日付ほど、当時あった古い走が今は無いことがあります。
 *   ・結果（払戻の表）が無いレースは、集計に入れません。取消の返還は考えていません。
 *
 * 【使い方】
 *   php artisan keiba:mediumCourseVariantCompare 20261128 20261129 20261130
 */
class MediumCourseVariantCompare extends Command
{
    protected $signature   = 'keiba:mediumCourseVariantCompare {dates* : 日付（例 20261128）。いくつでも}';
    protected $description = 'medium の選び方を4案で比べる（読むだけ・AI 代0円）';

    private const VARIANTS = [
        '①市場順位だけ'     => ['market_only' => true],
        '②v1.3.3'           => [],
        '③復帰を飛ばす'     => ['skip_return' => true],
        '④黄色を飛ばす'     => ['skip_yellow' => true],
    ];

    public function handle(): int
    {
        $totals = [];
        foreach (array_keys(self::VARIANTS) as $name) {
            $totals[$name] = ['races' => 0, 'selected' => 0, 'top3' => 0, 'stake' => 0, 'payout' => 0, 'swapped' => 0, 'ok' => 0, 'partial' => 0, 'unavailable' => 0];
        }
        // 人気帯ごとの内訳（②v1.3.3 で選んだ馬）と、その人気帯の馬を全部買った場合
        $bandTotals = [];
        foreach (['A', 'B'] as $band) {
            foreach (['picked', 'all'] as $kind) {
                $bandTotals[$band][$kind] = ['count' => 0, 'top3' => 0, 'stake' => 0, 'payout' => 0];
            }
        }
        $raceCount = 0;
        $skippedNoResult = 0;
        $skippedNoMaterial = 0;
        $differences = [];

        foreach ((array) $this->argument('dates') as $dateText) {
            if (!preg_match('/^\d{8}$/', (string) $dateText)) {
                $this->warn("日付の形が違います: {$dateText}");
                continue;
            }
            $raceIds = DB::table('t_horse_odds_finder_snapshots')
                ->where('generation', 0)
                ->where('race_id', 'like', $dateText . '-%')
                ->orderBy('anchor_at')
                ->pluck('race_id')
                ->unique()
                ->values();

            foreach ($raceIds as $raceId) {
                $material = MediumCourseMaterialService::buildForRace($raceId);
                if (!$material['ok']) {
                    $skippedNoMaterial++;
                    continue;
                }
                $placePayout = $this->placePayoutByHorse($raceId);
                if ($placePayout === null) {
                    $skippedNoResult++;
                    continue;
                }
                $raceCount++;

                $picksByVariant = [];
                foreach (self::VARIANTS as $name => $options) {
                    $result = MediumCourseSelectionService::selectFromMaterial($material, $options);
                    $picks  = array_column($result['public']['selected'], 'horse_no');
                    sort($picks);
                    $picksByVariant[$name] = $picks;

                    // 人気帯ごとの内訳は ②v1.3.3 で数える
                    if ($name === '②v1.3.3') {
                        foreach ($result['public']['selected'] as $selectedHorse) {
                            $this->addToBand($bandTotals[$selectedHorse['band']]['picked'], $placePayout, (int) $selectedHorse['horse_no']);
                        }
                    }

                    $totals[$name]['races']++;
                    $totals[$name][$result['public']['status']]++;
                    foreach ($picks as $horseNo) {
                        $totals[$name]['selected']++;
                        $totals[$name]['stake'] += 100;
                        if (isset($placePayout[$horseNo])) {
                            $totals[$name]['top3']++;
                            $totals[$name]['payout'] += $placePayout[$horseNo];
                        }
                    }
                }
                // その人気帯の馬を全部買った場合（選んだ意味があったかを見るための物差し）
                $allocation = MediumCourseSelectionService::allocationFor(count($material['horses']));
                if ($allocation !== null) {
                    foreach ($material['horses'] as $horseNo => $horse) {
                        if ($horse['win_odds'][6] === null) {
                            continue;
                        }
                        if ($horse['win_rank'] >= $allocation['a_from'] && $horse['win_rank'] <= $allocation['a_to']) {
                            $this->addToBand($bandTotals['A']['all'], $placePayout, (int) $horseNo);
                        } elseif ($horse['win_rank'] >= $allocation['b_from'] && $horse['win_rank'] <= $allocation['b_to']) {
                            $this->addToBand($bandTotals['B']['all'], $placePayout, (int) $horseNo);
                        }
                    }
                }

                // ②と比べて入れ替わった馬（②に無くてその案にある馬の数）
                $base = $picksByVariant['②v1.3.3'];
                foreach ($picksByVariant as $name => $picks) {
                    $added = array_values(array_diff($picks, $base));
                    $removed = array_values(array_diff($base, $picks));
                    $totals[$name]['swapped'] += max(count($added), count($removed));
                    if ($name !== '②v1.3.3' && ($added !== [] || $removed !== [])) {
                        $mark = fn (array $nos) => implode(',', array_map(fn ($no) => $no . (isset($placePayout[$no]) ? '○' : '×'), $nos));
                        $differences[] = sprintf('%-22s %s  ②だけ[%s]  この案だけ[%s]', $raceId, $name, $mark($removed), $mark($added));
                    }
                }
            }
        }

        $this->info("対象 {$raceCount} レース（結果なしで外した {$skippedNoResult}、材料なしで外した {$skippedNoMaterial}）");
        $rows = [];
        foreach ($totals as $name => $t) {
            $rows[] = [
                $name,
                $t['races'],
                "{$t['ok']}/{$t['partial']}/{$t['unavailable']}",
                $t['selected'],
                $t['top3'],
                $t['selected'] > 0 ? number_format($t['top3'] / $t['selected'] * 100, 1) . '%' : '-',
                number_format($t['stake']),
                number_format($t['payout']),
                $t['stake'] > 0 ? number_format($t['payout'] / $t['stake'] * 100, 1) . '%' : '-',
                $name === '②v1.3.3' ? '-' : $t['swapped'],
            ];
        }
        $this->table(['案', 'レース', 'ok/partial/なし', '選んだ頭数', '3着以内', '3着内率', '購入額', '払戻額', '回収率', '②との入替'], $rows);

        $bandRows = [];
        foreach (['A' => 'A帯', 'B' => 'B帯'] as $band => $label) {
            foreach (['picked' => '②v1.3.3 で選んだ馬', 'all' => 'その人気帯の馬を全部'] as $kind => $kindLabel) {
                $t = $bandTotals[$band][$kind];
                $bandRows[] = [
                    $label,
                    $kindLabel,
                    $t['count'],
                    $t['top3'],
                    $t['count'] > 0 ? number_format($t['top3'] / $t['count'] * 100, 1) . '%' : '-',
                    number_format($t['stake']),
                    number_format($t['payout']),
                    $t['stake'] > 0 ? number_format($t['payout'] / $t['stake'] * 100, 1) . '%' : '-',
                ];
            }
        }
        $this->line('人気帯ごとの内訳（②v1.3.3 で選んだ馬と、その人気帯の馬を全部買った場合）:');
        $this->table(['帯', '買い方', '頭数', '3着以内', '3着内率', '購入額', '払戻額', '回収率'], $bandRows);

        if ($differences !== []) {
            $this->line('②と違ったレース（○＝3着以内、×＝4着以下）:');
            foreach ($differences as $line) {
                $this->line('  ' . $line);
            }
        }
        $this->line('※ 過去のレースを今の履歴で計算し直した比較試算です（当時の公開の再現ではありません）。複勝は1頭100円ずつ。');
        return 0;
    }

    /** 1頭ぶん（複勝100円）を集計に足す。 */
    private function addToBand(array &$total, array $placePayout, int $horseNo): void
    {
        $total['count']++;
        $total['stake'] += 100;
        if (isset($placePayout[$horseNo])) {
            $total['top3']++;
            $total['payout'] += $placePayout[$horseNo];
        }
    }

    /**
     * そのレースの複勝の払戻（馬番 => 100円あたりの払戻額）。結果が無ければ null。
     * 払戻の表の fuku は「馬番|払戻/馬番|払戻/…」の形。
     */
    private function placePayoutByHorse(string $raceId): ?array
    {
        [$dateText, $kaisuu, $basho, $day, $race] = explode('-', $raceId);
        $date = substr($dateText, 0, 4) . '-' . substr($dateText, 4, 2) . '-' . substr($dateText, 6, 2);
        $row = DB::table('t_horse_odds_finder_race_result_payout')
            ->where('date', $date)->where('kaisuu', $kaisuu)->where('basho_code', $basho)->where('day', $day)->where('race', $race)
            ->first(['fuku']);
        if ($row === null || trim((string) $row->fuku) === '') {
            return null;
        }
        $payout = [];
        foreach (explode('/', (string) $row->fuku) as $part) {
            $pair = explode('|', $part);
            if (count($pair) === 2 && ctype_digit(trim($pair[0])) && is_numeric(trim($pair[1]))) {
                $payout[(int) $pair[0]] = (int) $pair[1];
            }
        }
        return $payout === [] ? null : $payout;
    }
}
