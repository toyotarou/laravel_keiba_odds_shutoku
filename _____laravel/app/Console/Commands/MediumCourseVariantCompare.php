<?php

namespace App\Console\Commands;

use App\Services\MediumCourseMaterialService;
use App\Services\MediumCourseSelectionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * MediumCourseVariantCompare
 *
 * 20261201 追加：medium の選び方を5案で比べる（v1.3.3 の「販売前の検証メモ」）。AI は使わないので費用は0円。
 *   DB は読むだけで、何も書き込まない。cron には入れない（手で動かす検証用）。
 *
 *   ① 市場順位だけ   ② v1.4.3   ③ v1.4.3 から復帰実績の比べ合いだけを飛ばす   ④ v1.4.3 から黄色期待値数の比べ合いだけを飛ばす
 *   ⑤ 20261201 v1.4.3：強化スコアを使わず、全馬を今までの画面の期待数値で比べる（方式の切り替えの差を見る）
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
    // protected $signature   = 'keiba:mediumCourseVariantCompare {dates* : 日付（例 20261128）。いくつでも}';   // 旧（〜12/3）
    // @ANCHOR-20261203-MEDIUM-HISTORY-MERGE  --dump=レースID:馬番 で、その馬の直近10実走（どの記録から取ったか）を出す
    protected $signature   = 'keiba:mediumCourseVariantCompare {dates* : 日付（例 20261128）。いくつでも} {--dump=* : レースID:馬番（例 20261130-5-05-9-11:9）}';
    protected $description = 'medium の選び方を5案で比べる（読むだけ・AI 代0円）';

    private const VARIANTS = [
        '①市場順位だけ'     => ['market_only' => true],
        '②v1.4.5'           => [],
        '③復帰を飛ばす'     => ['skip_return' => true],
        '④黄色を飛ばす'     => ['skip_yellow' => true],
        '⑤全部画面の期待数値' => ['screen_only' => true],   // 20261201 v1.4.3 の⑤（強化スコアを使わない）
        '⑥履歴を直す前'       => ['legacy_history' => true],   // 20261203 過去走を出馬表の履歴だけで数えていたとき（12/3 16:00 の形）
        '⑦12/3 18:05の版'     => ['loose_history' => true],    // 20261203 夜：確かめを厳しくする前（@ANCHOR-20261203-MEDIUM-HISTORY-STRICT）
    ];

    /** @ANCHOR-20261203-MEDIUM-HISTORY-MERGE  1頭の直近10実走と、どの記録から取ったか・集計を出す（読むだけ）。 */
    private function dumpHorse(string $target): void
    {
        [$raceId, $horseNo] = array_pad(explode(':', $target, 2), 2, '');
        $horseNo  = (int) $horseNo;
        // $material = MediumCourseMaterialService::buildForRace($raceId);   // 旧（〜12/3 夜）
        $material = MediumCourseMaterialService::buildForRace($raceId, 'strict', true);
        $legacy   = MediumCourseMaterialService::buildForRace($raceId, true);
        $horse    = $material['horses'][$horseNo] ?? null;
        if (!$material['ok'] || $horse === null) {
            $this->warn("{$target}：材料がありません");
            return;
        }
        $date = substr($raceId, 0, 4) . '-' . substr($raceId, 4, 2) . '-' . substr($raceId, 6, 2);
        $name = (string) $horse['horse_name'];
        // $entry = MediumCourseMaterialService::mergedHistory([$name], $date)[$name];   // 旧（〜12/3 夜）
        $entry = ['link' => $horse['history_link'], 'runs' => $horse['history_runs'] ?? []];
        $race  = $material['race'];
        $this->info("==== {$raceId} {$horseNo}番 {$name}（今回：" . ($race['surface'] ?? '?') . ' ' . ($race['distance'] ?? '?') . 'm・クラス ' . ($race['race_class'] ?? '不明') . '）');
        $this->line('  今回のクラスの出どころ：' . ($race['class_source'] ?? '読めず（不明）') . '　凍結 ' . ($race['anchor_at'] ?? ''));
        $this->line('  判定：' . $entry['link']['status'] . '／' . ($entry['link']['basis'] ?? '') . '（' . $entry['link']['reason'] . '）　分かる走 ' . $entry['link']['known_runs'] . '　使う走 ' . $entry['link']['runs_used']
            . '　内訳 両方の記録 ' . $entry['link']['both'] . '・公式だけ ' . $entry['link']['official_only'] . '・出馬表の履歴だけ ' . $entry['link']['entry_only']);
        $label = ['both' => '公式＋出馬表', 'official_only' => '公式だけ', 'entry_only' => '出馬表だけ'];
        foreach ($entry['runs'] as $i => $run) {
            $sameCondition = ($run['surface'] !== null && $run['distance'] !== null && $run['surface'] === ($race['surface'] ?? null) && $run['distance'] === ($race['distance'] ?? null));
            $this->line(sprintf('  %2d走前 %s %s%sR %s %s%sm %s着 クラス %s [%s]%s', $i + 1, $run['date'], $run['basho'], $run['race_no'] ?? '-', $run['race_name'],
                $run['surface'] ?? '?', $run['distance'] ?? '?', $run['position'] ?? '?', $run['race_class'] ?? '不明', $label[$run['source']] ?? $run['source'], $sameCondition ? ' ←同条件' : ''));
        }
        $show = fn ($v) => $v === null ? '不明' : (string) $v;
        $this->line('  集計（今）　　：同条件 n=' . $show($horse['same_condition_runs']) . ' k=' . $show($horse['same_condition_top3']) . ' 同級 c=' . $show($horse['same_class_top3'])
            . ' 復帰 r=' . $show($horse['return_runs']) . ' h=' . $show($horse['return_top3']));
        $old = $legacy['horses'][$horseNo];
        $this->line('  集計（直す前）：同条件 n=' . $show($old['same_condition_runs']) . ' k=' . $show($old['same_condition_top3']) . ' 同級 c=' . $show($old['same_class_top3'])
            . '（出馬表の履歴 ' . $show($old['history_run_count']) . ' 走）');
    }

    public function handle(): int
    {
        foreach ((array) $this->option('dump') as $target) {
            $this->dumpHorse((string) $target);
        }
        $historyChangedHorses = 0;   // 直す前と比べて、同条件の数（n・k）か保留かが変わった馬
        $historyChangedRaces  = 0;
        // @ANCHOR-20261203-MEDIUM-HISTORY-STRICT  根拠ごとの頭数・今回のクラスの出どころ・凍結より後に入った出馬表の行・返還
        $basisTotals = [];
        $classSourceTotals = [];
        $lateRows = 0;
        $lateHorses = 0;
        $looseChangedHorses = 0;
        $looseChangedRaces  = 0;
        // 20261204 よっしーさん：根拠ごとの馬の一覧（CAREER_FIRST_SHEET・HOLD_EMPTY_NOT_DEBUT）と、①と②の違いの選んだ理由
        $basisExamples = [];
        $marketDiffLines = [];
        $totals = [];
        foreach (array_keys(self::VARIANTS) as $name) {
            $totals[$name] = ['races' => 0, 'selected' => 0, 'top3' => 0, 'stake' => 0, 'payout' => 0, 'swapped' => 0, 'ok' => 0, 'partial' => 0, 'unavailable' => 0, 'refund_count' => 0, 'refund' => 0];
        }
        // 人気帯ごとの内訳（②v1.4.5 で選んだ馬）と、その人気帯の馬を全部買った場合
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
        // @ANCHOR-20261203-MEDIUM-HISTORY-LINK  過去走が同じ馬と確かめられたか（頭数）。不明の例も少し出す
        $linkTotals = [];
        $linkExamples = [];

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

                $legacyMaterial = MediumCourseMaterialService::buildForRace($raceId, true);
                $looseMaterial  = MediumCourseMaterialService::buildForRace($raceId, 'loose');
                $scratched      = $this->scratchedHorses($raceId);
                $classKey = (string) ($material['race']['class_source'] ?? '読めず');
                $classSourceTotals[$classKey] = ($classSourceTotals[$classKey] ?? 0) + 1;
                $lateRows   += (int) ($material['history_stats']['entry_rows_after_freeze'] ?? 0);
                $lateHorses += (int) ($material['history_stats']['horses_with_rows_after_freeze'] ?? 0);
                $looseChangedInRace = 0;
                $changedInRace  = 0;
                foreach ($material['horses'] as $horseNo => $horse) {
                    $status = $horse['history_link']['status'] ?? 'unknown';
                    $linkTotals[$status] = ($linkTotals[$status] ?? 0) + 1;
                    $basisKey = (string) ($horse['history_link']['basis'] ?? '-');
                    $basisTotals[$basisKey] = ($basisTotals[$basisKey] ?? 0) + 1;
                    if (in_array($basisKey, ['CAREER_FIRST_SHEET', 'HOLD_EMPTY_NOT_DEBUT'], true)) {
                        $firstSheet = MediumCourseMaterialService::firstSheetRows((string) $horse['horse_name'], substr($raceId, 0, 4) . '-' . substr($raceId, 4, 2) . '-' . substr($raceId, 6, 2));
                        $basisExamples[$basisKey][] = sprintf('%-22s %2d番 %s：%s', $raceId, $horseNo, (string) $horse['horse_name'], $firstSheet);
                    }
                    $loose = $looseMaterial['horses'][$horseNo] ?? null;
                    if ($loose === null || $loose['same_condition_runs'] !== $horse['same_condition_runs'] || $loose['same_condition_top3'] !== $horse['same_condition_top3']) {
                        $looseChangedHorses++;
                        $looseChangedInRace++;
                    }
                    if (str_starts_with($status, 'hold_') && count($linkExamples) < 12) {
                        $linkExamples[] = sprintf('%-22s %2d番 %s %s：%s %s', $raceId, $horseNo, (string) $horse['horse_name'], $status,
                            (string) ($horse['history_link']['reason'] ?? ''), implode(' / ', $horse['history_link']['conflicts'] ?? []));
                    }
                    $old = $legacyMaterial['horses'][$horseNo] ?? null;
                    if ($old === null || $old['same_condition_runs'] !== $horse['same_condition_runs'] || $old['same_condition_top3'] !== $horse['same_condition_top3']) {
                        $historyChangedHorses++;
                        $changedInRace++;
                    }
                }
                if ($changedInRace > 0) {
                    $historyChangedRaces++;
                }
                if ($looseChangedInRace > 0) {
                    $looseChangedRaces++;
                }

                $picksByVariant = [];
                $reasonsByVariant = [];
                foreach (self::VARIANTS as $name => $options) {
                    // $result = MediumCourseSelectionService::selectFromMaterial($material, $options);   // 旧（〜12/3）
                    // $result = !empty($options['legacy_history'])
                    //     ? MediumCourseSelectionService::selectFromMaterial($legacyMaterial, [])
                    //     : MediumCourseSelectionService::selectFromMaterial($material, $options);   // 旧（12/3 18:05〜夜）
                    if (!empty($options['legacy_history'])) {
                        $result = MediumCourseSelectionService::selectFromMaterial($legacyMaterial, []);
                    } elseif (!empty($options['loose_history'])) {
                        $result = MediumCourseSelectionService::selectFromMaterial($looseMaterial, []);
                    } else {
                        $result = MediumCourseSelectionService::selectFromMaterial($material, $options);
                    }
                    $picks  = array_column($result['public']['selected'], 'horse_no');
                    sort($picks);
                    $picksByVariant[$name] = $picks;
                    $reasonsByVariant[$name] = array_column($result['public']['selected'], 'reason', 'horse_no');

                    // 人気帯ごとの内訳は ②v1.4.5 で数える
                    if ($name === '②v1.4.5') {
                        foreach ($result['public']['selected'] as $selectedHorse) {
                            $this->addToBand($bandTotals[$selectedHorse['band']]['picked'], $placePayout, (int) $selectedHorse['horse_no']);
                        }
                    }

                    $totals[$name]['races']++;
                    $totals[$name][$result['public']['status']]++;
                    foreach ($picks as $horseNo) {
                        $totals[$name]['selected']++;
                        $totals[$name]['stake'] += 100;
                        // 返還：選んだ馬が取消・除外になったとき（複勝100円がそのまま返る）
                        if (isset($scratched[(int) $horseNo])) {
                            $totals[$name]['refund_count']++;
                            $totals[$name]['refund'] += 100;
                        }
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
                $base = $picksByVariant['②v1.4.5'];
                $onlyBase   = array_values(array_diff($base, $picksByVariant['①市場順位だけ']));
                $onlyMarket = array_values(array_diff($picksByVariant['①市場順位だけ'], $base));
                if ($onlyBase !== [] || $onlyMarket !== []) {
                    $marketDiffLines[] = sprintf('%-22s ②だけ[%s] ①だけ[%s]（②%d頭・①%d頭）', $raceId, implode(',', $onlyBase), implode(',', $onlyMarket), count($base), count($picksByVariant['①市場順位だけ']));
                    foreach ($onlyBase as $no) {
                        $marketDiffLines[] = "    ②の{$no}番の理由：" . ($reasonsByVariant['②v1.4.5'][$no] ?? '');
                    }
                    foreach ($onlyMarket as $no) {
                        $marketDiffLines[] = "    ①の{$no}番の理由：" . ($reasonsByVariant['①市場順位だけ'][$no] ?? '');
                    }
                }
                foreach ($picksByVariant as $name => $picks) {
                    $added = array_values(array_diff($picks, $base));
                    $removed = array_values(array_diff($base, $picks));
                    $totals[$name]['swapped'] += max(count($added), count($removed));
                    if ($name !== '②v1.4.5' && ($added !== [] || $removed !== [])) {
                        $mark = fn (array $nos) => implode(',', array_map(fn ($no) => $no . (isset($placePayout[$no]) ? '○' : '×'), $nos));
                        $differences[] = sprintf('%-22s %s  ②だけ[%s]  この案だけ[%s]', $raceId, $name, $mark($removed), $mark($added));
                    }
                }
            }
        }

        $this->info("対象 {$raceCount} レース（結果なしで外した {$skippedNoResult}、材料なしで外した {$skippedNoMaterial}）");
        ksort($linkTotals);
        $this->line('直近10実走がそろったか（頭数）：' . json_encode($linkTotals, JSON_UNESCAPED_UNICODE));
        $this->line('  confirmed＝10走そろった／confirmed_career＝通算10走未満と確かめた／first_run＝初出走／hold_incomplete＝そろったと確かめられず保留／hold_conflict＝食い違いで保留');
        $this->line("直す前（出馬表の履歴だけ）と比べて、同条件の数（n・k）か保留かが変わった馬：{$historyChangedHorses} 頭（{$historyChangedRaces} レース）");
        $this->line("12/3 18:05 の版と比べて、同条件の数（n・k）か保留かが変わった馬：{$looseChangedHorses} 頭（{$looseChangedRaces} レース）");
        ksort($basisTotals);
        $this->line('根拠ごとの頭数：' . json_encode($basisTotals, JSON_UNESCAPED_UNICODE));
        $this->line('  ENTRY_10＝出馬表の履歴だけで10走／OFFICIAL_FILL_10＝古い分を公式で足して10走／CAREER_FIRST_SHEET(_DEBUT)＝出馬表の最初の回が4走未満（_DEBUT はいちばん古い走が新馬戦）／CAREER_DEBUT＝公式で新馬戦までたどれた');
        $this->line('  FIRST_DEBUT_RACE＝今回が新馬戦で0走／FIRST_EMPTY_SHEET_SEEN＝新馬戦以外で、出馬表は届いていて0走／HOLD_NON_JRA＝地方・海外あり／HOLD_NO_DEBUT＝初出走まで不明／HOLD_MISSING_RACE＝公式の欠けと重なる／HOLD_NO_SHEET＝出馬表なし');
        $this->line('今回のレースのクラスの出どころ（レース数）：' . json_encode($classSourceTotals, JSON_UNESCAPED_UNICODE) . '　race_condition＝出馬表の条件の欄／race_name＝レース名／読めず＝不明（同級の比べ合いを保留）');
        $this->line("凍結より後に入っていて使わなかった出馬表の履歴：{$lateRows} 行（{$lateHorses} 頭）");
        foreach ($basisExamples as $basisKey => $lines) {
            $this->line("== {$basisKey} の馬（出馬表の最初の回に載っていた過去走）");
            foreach ($lines as $line) {
                $this->line('  ' . $line);
            }
        }
        $this->line('== ①市場順位だけ と ②v1.4.5 の違い（馬番と選んだ理由）');
        foreach ($marketDiffLines as $line) {
            $this->line('  ' . $line);
        }
        foreach ($linkExamples as $line) {
            $this->line('  ' . $line);
        }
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
                $name === '②v1.4.5' ? '-' : $t['swapped'],
                $t['refund_count'] . '頭・' . number_format($t['refund']) . '円',
                ($t['stake'] - $t['refund']) > 0 ? number_format($t['payout'] / ($t['stake'] - $t['refund']) * 100, 1) . '%' : '-',
            ];
        }
        $this->table(['案', 'レース', 'ok/partial/なし', '選んだ頭数', '3着以内', '3着内率', '購入額', '払戻額', '回収率', '②との入替', '返還', '返還を入れた回収率'], $rows);
        $this->line('  返還を入れた回収率 ＝ 払戻額 ÷（購入額 − 返還額）。返還＝選んだ馬が取消・除外になった分（1頭100円）。');

        $bandRows = [];
        foreach (['A' => 'A帯', 'B' => 'B帯'] as $band => $label) {
            foreach (['picked' => '②v1.4.5 で選んだ馬', 'all' => 'その人気帯の馬を全部'] as $kind => $kindLabel) {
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
        $this->line('人気帯ごとの内訳（②v1.4.5 で選んだ馬と、その人気帯の馬を全部買った場合）:');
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
    /** @ANCHOR-20261203-MEDIUM-HISTORY-STRICT  そのレースで取消・除外になった馬番（返還の対象）。馬番 => 状態 */
    private function scratchedHorses(string $raceId): array
    {
        [$dateText, $kaisuu, $basho, $day, $race] = explode('-', $raceId);
        $date = substr($dateText, 0, 4) . '-' . substr($dateText, 4, 2) . '-' . substr($dateText, 6, 2);
        return DB::table('t_horse_odds_finder_race_result_history')
            ->where('date', $date)->where('basho_code', $basho)->where('race', $race)
            ->whereIn('finishing_status', ['取消', '除外'])
            ->pluck('finishing_status', 'num')
            ->all();
    }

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
