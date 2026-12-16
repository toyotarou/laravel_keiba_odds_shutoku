<?php
declare(strict_types=1);

namespace App\Services;

/**
 * MediumCourseSelectionService
 *
 * 20261201 追加：medium（ミディアム）の公開候補を選ぶ（v1.3.3・AI は使わない）。
 *   材料は MediumCourseMaterialService が作る。このクラスは「選び方」と「理由の1行」だけを持つ。
 *   同じ材料なら、いつ動かしても同じ結果になる。DB は読まないし、書かない（材料作りが読むだけ）。
 *
 * 【選び方】（v1.3.3 の節番号）
 *   第1節 頭数ごとの枠：7〜8頭＝A帯 1〜4番人気から3頭・B帯 5〜7番人気から1頭
 *                        9〜12頭＝A帯 1〜6番人気から3頭・B帯 7〜10番人気から2頭
 *                        13〜15頭＝A帯 1〜6番人気から4頭・B帯 7〜12番人気から2頭
 *                        16〜18頭＝A帯 2〜7番人気から4頭・B帯 8〜13番人気から3頭
 *   第3節 市場順位：①継続した短縮の多い順 → ②直近の短縮の多い順 → ③断層に隣接を先 → 馬番の小さい順
 *   第4節 A帯：市場順位で規定数まで。最後の1頭と次点の①②③が全部同じときだけ、
 *              同条件の率と回数 → 前走の着差 → 黄色期待値数 の順に比べる。決まらなければ最後の1頭のまま。
 *   第5節 B帯：先頭から（規定数−1）頭は市場順位で固定。最後の1枠は「市場代表」と「実績で挑戦する馬（同条件で3着以内2回以上）」で決める。
 *              決まらないときは 複勝の裏付け → 得意条件への復帰実績 → 前走の着差 → 黄色期待値数。最後まで決まらなければ市場代表。
 *   第7節 出力：race_id・target_count・status・selected・note。
 */
final class MediumCourseSelectionService
{
    // public const RULE_VERSION = 'MEDIUM_V1_3_3_SERVER_20261201';   // 旧（20261201 18:10 まで）
    // 20261201 v1.4.3（黄色期待値数強化版・よっしーさん 12/1 指摘 002）：14〜18頭立ての1〜6番人気は、黄色の比べ合いを強化スコアの順位で行う
    // public const RULE_VERSION = 'MEDIUM_V1_4_3_SERVER_20261201';   // 旧（20261203 まで）
    // @ANCHOR-20261203-MEDIUM-HISTORY-LINK  v1.4.5：過去走は同じ馬と確かめられたものだけ（MediumCourseMaterialService）。保存は版ごとなので、過去のレースも計算し直される
    // public const RULE_VERSION = 'MEDIUM_V1_4_5_SERVER_20261203';   // 旧（12/3 16:00〜夕方。過去走は出馬表の履歴だけ）
    // @ANCHOR-20261203-MEDIUM-HISTORY-MERGE  過去走を、公式の着順の記録と出馬表の履歴を合わせた直近10実走に
    // public const RULE_VERSION = 'MEDIUM_V1_4_5_SERVER_20261203B';   // 旧（12/3 18:05〜夜）
    // @ANCHOR-20261203-MEDIUM-HISTORY-STRICT  過去走の確かめを厳しくした版
    // public const RULE_VERSION = 'MEDIUM_V1_4_5_SERVER_20261203C';   // 旧（12/3 21:00〜12/4 朝）
    // 20261204 新馬戦以外で記録が両方空なだけの馬は保留（よっしーさん）
    // public const RULE_VERSION = 'MEDIUM_V1_4_5_SERVER_20261204';   // 旧（12/4〜12/6）
    // @ANCHOR-20261206-MEDIUM-NAME-FROM-ENTRIES  開催当日も馬名を出馬表から読めるようにした（MediumCourseMaterialService）。保存は版ごとなので、12/5・12/6 も計算し直される
    // public const RULE_VERSION = 'MEDIUM_V1_4_5_SERVER_20261206';   // 旧（12/6 18:26〜夜）
    // @ANCHOR-20261206-RENAME-CALIBRATED  理由の文の「強化スコア」を「馬眼力指数」に変えた。保存は版ごとなので、文も作り直される
    public const RULE_VERSION = 'MEDIUM_V1_4_5_SERVER_20261206B';

    /**
     * 強化スコア（CAL_3IN_14_18）の固定表：人気 → [M＝発走6分前の単勝中央値（0.1倍単位の整数）, p の分子, p の分母]。
     * 係数は2026年9月26・27日、14〜18頭立て25レース・391頭から固定した版（今回のレースで作り直さない）。
     */
    private const CALIBRATED_TABLE = [
        1 => [32, 31, 52],
        2 => [46, 21, 52],
        3 => [63, 19, 52],
        4 => [84, 15, 52],
        5 => [109, 11, 51],
        6 => [143, 11, 51],
    ];
    private const CALIBRATED_BETA = 1.102903301455;

    /** 頭数ごとの枠：[頭数の下限, 上限, A帯の人気の下限, 上限, A帯の頭数, B帯の人気の下限, 上限, B帯の頭数] */
    private const ALLOCATIONS = [
        [7, 8, 1, 4, 3, 5, 7, 1],
        [9, 12, 1, 6, 3, 7, 10, 2],
        [13, 15, 1, 6, 4, 7, 12, 2],
        [16, 18, 2, 7, 4, 8, 13, 3],
    ];

    /**
     * 頭数ごとの枠を返す（検証の集計で、人気帯の範囲を同じ表から読むため）。対象外の頭数は null。
     * @return array{a_from:int,a_to:int,a_quota:int,b_from:int,b_to:int,b_quota:int}|null
     */
    public static function allocationFor(int $numHorses): ?array
    {
        foreach (self::ALLOCATIONS as $row) {
            if ($numHorses >= $row[0] && $numHorses <= $row[1]) {
                return ['a_from' => $row[2], 'a_to' => $row[3], 'a_quota' => $row[4], 'b_from' => $row[5], 'b_to' => min($row[6], $numHorses), 'b_quota' => $row[7]];
            }
        }
        return null;
    }

    /**
     * 1レース分を、凍結データから選ぶ（材料作り → 選ぶ）。
     * @return array{public:array<string,mixed>, trace:array<string,mixed>, material:array<string,mixed>}
     */
    public static function selectForRace(string $raceId): array
    {
        $material = MediumCourseMaterialService::buildForRace($raceId);
        return self::selectFromMaterial($material) + ['material' => $material];
    }

    /**
     * 材料から選ぶ（DB を使わない。確かめ・再現用にも使う）。
     *
     * $options は販売前の検証（v1.3.3 の検証メモの4案の比べ合い）のときだけ使う。本番は何も渡さない（＝v1.3.3 そのまま）。
     *   market_only => true … 市場順位だけで選ぶ（実績・前走着差・黄色・複勝の裏付け・復帰実績を使わない）
     *   skip_return => true … 得意条件への復帰実績の比べ合いだけを飛ばす
     *   skip_yellow => true … 黄色期待値数の比べ合いだけを飛ばす
     *   screen_only => true … 20261201 v1.4.3 の⑤：強化スコアを使わず、全馬を今までの画面の期待数値で比べる
     *
     * @return array{public:array<string,mixed>, trace:array<string,mixed>}
     */
    public static function selectFromMaterial(array $material, array $options = []): array
    {
        $options += ['market_only' => false, 'skip_return' => false, 'skip_yellow' => false, 'screen_only' => false];
        $raceId = $material['race_id'] ?? null;
        $public = ['race_id' => $raceId, 'target_count' => null, 'status' => 'unavailable', 'selected' => [], 'note' => null];
        $trace  = ['rule_version' => self::RULE_VERSION, 'num_horses' => null, 'bands' => []];

        if (!($material['ok'] ?? false)) {
            $public['note'] = 'レース全体を判定できません：' . ($material['reason'] ?? '材料がありません');
            return ['public' => $public, 'trace' => $trace];
        }
        $horses    = $material['horses'];
        $numHorses = count($horses);
        $trace['num_horses'] = $numHorses;

        // 人気順位は 1〜N が1つずつであること
        $ranks = array_column($horses, 'win_rank');
        sort($ranks);
        if ($numHorses === 0 || $ranks !== range(1, $numHorses)) {
            $public['note'] = 'レース全体を判定できません：発走6分前の人気順位が 1〜N でそろっていません';
            return ['public' => $public, 'trace' => $trace];
        }

        // 20261201 v1.4.3：各馬の黄色の方式（CAL＝強化スコア／SCREEN＝画面の期待数値／UNAVAILABLE）と強化スコアの順位を付ける
        $horses = self::attachYellowMethod($horses, $numHorses, (bool) $options['screen_only']);
        $trace['yellow_method'] = array_map(fn ($h) => $h['yellow_method'], $horses);
        // @ANCHOR-20261214-BANDS621  第6.2.1版（質問8＝B）：全頭の強化黄色（CAL_3IN_ALL_V6）を計算して記録する。選ぶ馬・帯・比べ合いには使わない（今のまま）。
        //   記録（trace）にはいつも残す。お客様へ返す中身（public）に入れるのは、第6.2.1版を本番にしたとき（BANDS621_READY=true）から。
        try { $trace['yellow_all_v6'] = self::allHorseYellow($horses); }
        catch (\Throwable $allYellowError) { $trace['yellow_all_v6'] = ['status' => 'ERROR', 'reason' => mb_substr($allYellowError->getMessage(), 0, 200), 'horses' => []]; }   // 記録だけのものなので、ここで何か起きても選出は止めない
        if (\App\Http\Controllers\Api\BaganrikiCandidateSelection::BANDS621_READY) { $public['yellow_all_v6'] = $trace['yellow_all_v6']; }

        $allocation = null;
        foreach (self::ALLOCATIONS as $row) {
            if ($numHorses >= $row[0] && $numHorses <= $row[1]) {
                $allocation = $row;
                break;
            }
        }
        if ($allocation === null) {
            $public['note'] = "レース全体を判定できません：出走{$numHorses}頭は選出枠の対象外です";
            return ['public' => $public, 'trace' => $trace];
        }
        [, , $aFrom, $aTo, $aQuota, $bFrom, $bTo, $bQuota] = $allocation;
        $bTo = min($bTo, $numHorses);
        $public['target_count'] = $aQuota + $bQuota;

        $conditionText = self::conditionText($material['race'] ?? []);

        // 選出対象：馬名・人気・発走6分前の単勝がそろった馬
        $eligible = array_filter($horses, fn ($h) => ($h['horse_name'] ?? null) !== null && $h['horse_name'] !== '' && $h['win_odds'][6] !== null);

        $bandA = array_filter($eligible, fn ($h) => $h['win_rank'] >= $aFrom && $h['win_rank'] <= $aTo);
        $bandB = array_filter($eligible, fn ($h) => $h['win_rank'] >= $bFrom && $h['win_rank'] <= $bTo);

        [$selectedA, $traceA] = self::selectBandA($bandA, $aQuota, $conditionText, $options);
        [$selectedB, $traceB] = self::selectBandB($bandB, $bQuota, $conditionText, $options);
        $trace['bands'] = ['A' => $traceA, 'B' => $traceB];

        $selected = [];
        foreach (['A' => $selectedA, 'B' => $selectedB] as $band => $picked) {
            foreach ($picked as $horseNo => $reason) {
                $h = $horses[$horseNo];
                $selected[$horseNo] = [
                    'horse_no'      => $horseNo,
                    'horse_name'    => $h['horse_name'],
                    'band'          => $band,
                    'popularity_6m' => $h['win_rank'],
                    'win_odds_6m'   => $h['win_odds'][6],
                    'reason'        => $reason,
                ];
            }
        }
        ksort($selected);
        $public['selected'] = array_values($selected);

        $countA = count($selectedA);
        $countB = count($selectedB);
        if ($countA === $aQuota && $countB === $bQuota) {
            $public['status'] = 'ok';
        } else {
            $public['status'] = ($countA + $countB) > 0 ? 'partial' : 'unavailable';
            $notes = [];
            if ($countA < $aQuota) {
                $notes[] = "A帯 {$countA}／{$aQuota}頭（{$aFrom}〜{$aTo}番人気に、オッズの短縮・断層への隣接がある馬が足りません）";
            } else {
                $notes[] = "A帯 {$countA}／{$aQuota}頭";
            }
            if ($countB < $bQuota) {
                $notes[] = "B帯 {$countB}／{$bQuota}頭（{$bFrom}〜{$bTo}番人気に、オッズの短縮・断層への隣接がある馬や、同条件で3着以内2回以上の馬が足りません）";
            } else {
                $notes[] = "B帯 {$countB}／{$bQuota}頭";
            }
            $public['note'] = implode('、', $notes);
        }

        return ['public' => $public, 'trace' => $trace];
    }

    // ─────────────────────────────────────────────────────────────────────
    // 第3節 市場順位
    // ─────────────────────────────────────────────────────────────────────

    /** 市場候補か：6分前と以前の値を比べられる系列があり、①＞0・②＞0・③該当 のどれかを満たす。 */
    private static function isMarketCandidate(array $h): bool
    {
        return $h['has_comparable_series'] && ($h['sustained_count'] > 0 || $h['recent_count'] > 0 || $h['gap_adjacent']);
    }

    /** 市場順位で並べる：①の多い順 → ②の多い順 → ③該当を先 → 馬番の小さい順。 */
    private static function sortByMarket(array $horses): array
    {
        $list = array_values($horses);
        usort($list, fn ($x, $y) => [$y['sustained_count'], $y['recent_count'], $y['gap_adjacent'] ? 1 : 0, $x['horse_no']]
            <=> [$x['sustained_count'], $x['recent_count'], $x['gap_adjacent'] ? 1 : 0, $y['horse_no']]);
        return $list;
    }

    /** ①②③が全部同じか。 */
    private static function sameMarketSignals(array $x, array $y): bool
    {
        return $x['sustained_count'] === $y['sustained_count'] && $x['recent_count'] === $y['recent_count'] && $x['gap_adjacent'] === $y['gap_adjacent'];
    }

    // ─────────────────────────────────────────────────────────────────────
    // 第4節 A帯
    // ─────────────────────────────────────────────────────────────────────

    /** @return array{0:array<int,string>,1:array<string,mixed>} [馬番 => 理由, 経過] */
    private static function selectBandA(array $band, int $quota, string $conditionText, array $options): array
    {
        $market = self::sortByMarket(array_filter($band, fn ($h) => self::isMarketCandidate($h)));
        $trace  = ['quota' => $quota, 'market_order' => array_column($market, 'horse_no'), 'boundary' => null];

        $picked = array_slice($market, 0, $quota);
        $extra  = [];   // 馬番 => 理由に足す文
        if (count($market) > $quota && !$options['market_only']) {
            $last = $market[$quota - 1];
            $next = $market[$quota];
            if (self::sameMarketSignals($last, $next)) {
                [$winner, $decidedBy, $detail] = self::breakTieForBandA($last, $next, $conditionText, $options);
                $trace['boundary'] = ['provisional' => $last['horse_no'], 'runner_up' => $next['horse_no'], 'decided_by' => $decidedBy, 'winner' => $winner['horse_no']];
                if ($winner['horse_no'] === $next['horse_no']) {
                    $picked[$quota - 1] = $next;
                    $extra[$next['horse_no']] = "{$last['horse_no']}番と市場の評価が同じで、{$detail}";
                } elseif ($decidedBy !== null) {
                    $extra[$last['horse_no']] = "{$next['horse_no']}番と市場の評価が同じで、{$detail}";
                } else {
                    $extra[$last['horse_no']] = "{$next['horse_no']}番と市場の評価（継続した短縮{$last['sustained_count']}・直近の短縮{$last['recent_count']}）が同じで、実績・前走着差・黄色期待値数でも差がつかず、馬番の小さい{$last['horse_no']}番を優先";
                }
            }
        }

        $selected = [];
        foreach ($picked as $h) {
            $reason = self::marketReason($h);
            if (isset($extra[$h['horse_no']])) {
                $reason .= '。' . $extra[$h['horse_no']];
            }
            $selected[$h['horse_no']] = $reason;
        }
        return [$selected, $trace];
    }

    /**
     * A帯の最後の1頭（$last）と次点（$next）を比べる：同条件の率と回数 → 前走の着差 → 黄色期待値数。
     * @return array{0:array,1:?string,2:?string} [勝った馬, 決まった項目（null＝決まらず $last のまま）, 理由に使う文]
     */
    private static function breakTieForBandA(array $last, array $next, string $conditionText, array $options): array
    {
        $byRecord = self::compareRateAndCount($last, $next);
        if ($byRecord !== 0) {
            $winner = $byRecord > 0 ? $last : $next;
            $loser  = $byRecord > 0 ? $next : $last;
            return [$winner, 'same_condition_record', "同条件（{$conditionText}）の実績が上（{$winner['horse_no']}番は" . self::recordText($winner) . "、{$loser['horse_no']}番は" . self::recordText($loser) . '）'];
        }
        $byTimeDiff = self::compareLastRunTimeDiff($last, $next);
        if ($byTimeDiff !== 0) {
            $winner = $byTimeDiff > 0 ? $last : $next;
            $loser  = $byTimeDiff > 0 ? $next : $last;
            return [$winner, 'last_run_time_diff', "同じ条件・同じクラスだった前走の着差が小さい（{$winner['horse_no']}番" . self::seconds($winner['last_run_time_diff_comparable']) . "、{$loser['horse_no']}番" . self::seconds($loser['last_run_time_diff_comparable']) . '）'];
        }
        $byYellow = $options['skip_yellow'] ? 'none' : self::compareYellow($last, $next);
        if ($byYellow === 'challenger') {
            return [$next, 'yellow_expected', self::yellowText($next, $last)];
        }
        if ($byYellow === 'incumbent') {
            return [$last, 'yellow_expected', self::yellowText($last, $next)];
        }
        return [$last, null, null];
    }

    // ─────────────────────────────────────────────────────────────────────
    // 第5節 B帯
    // ─────────────────────────────────────────────────────────────────────

    /** @return array{0:array<int,string>,1:array<string,mixed>} [馬番 => 理由, 経過] */
    private static function selectBandB(array $band, int $quota, string $conditionText, array $options): array
    {
        $market = self::sortByMarket(array_filter($band, fn ($h) => self::isMarketCandidate($h)));

        // 検証用：市場順位だけで選ぶ（実績で挑戦する馬を使わない）
        if ($options['market_only']) {
            $selected = [];
            foreach (array_slice($market, 0, $quota) as $h) {
                $selected[$h['horse_no']] = self::marketReason($h);
            }
            return [$selected, ['quota' => $quota, 'market_order' => array_column($market, 'horse_no'), 'last_slot' => ['decided_by' => 'market_only_variant', 'winner' => null]]];
        }
        $fixed  = array_slice($market, 0, $quota - 1);
        $marketRepresentative = $market[$quota - 1] ?? null;
        // 規定数−1 頭に満たないときは、市場候補は全部固定で、市場代表はいない
        if (count($market) < $quota) {
            $fixed = $market;
            $marketRepresentative = null;
        }

        $excluded = array_column($fixed, 'horse_no');
        if ($marketRepresentative !== null) {
            $excluded[] = $marketRepresentative['horse_no'];
        }
        // 実績で挑戦できる馬：固定・市場代表を除き、同条件の n・k が有効で k≧2
        $challengers = array_values(array_filter(
            $band,
            fn ($h) => !in_array($h['horse_no'], $excluded, true) && $h['same_condition_runs'] !== null && $h['same_condition_top3'] !== null && $h['same_condition_top3'] >= 2
        ));

        $trace = [
            'quota'                 => $quota,
            'market_order'          => array_column($market, 'horse_no'),
            'fixed'                 => array_column($fixed, 'horse_no'),
            'market_representative' => $marketRepresentative['horse_no'] ?? null,
            'challengers'           => array_column($challengers, 'horse_no'),
            'direct_comparisons'    => [],
            'last_slot'             => null,
        ];

        $selected = [];
        foreach ($fixed as $h) {
            $selected[$h['horse_no']] = self::marketReason($h);
        }

        // 固定だけで規定数に達している（市場候補が規定数−1頭で、最後の1枠が別にある）場合も、最後の1枠を下で決める
        if (count($selected) >= $quota) {
            return [$selected, $trace];
        }

        // ── 手順1：片方しかいない
        if ($marketRepresentative === null) {
            if ($challengers === []) {
                $trace['last_slot'] = ['decided_by' => 'shortage', 'winner' => null];
                return [$selected, $trace];
            }
            $winner = self::pickChallenger($challengers);
            $trace['last_slot'] = ['decided_by' => 'record_only_no_market_representative', 'winner' => $winner['horse_no']];
            $selected[$winner['horse_no']] = self::recordReason($winner, $conditionText) . '（オッズの短縮がある馬がほかにいないため、実績で採用）';
            return [$selected, $trace];
        }
        if ($challengers === []) {
            $trace['last_slot'] = ['decided_by' => 'market_only', 'winner' => $marketRepresentative['horse_no']];
            $selected[$marketRepresentative['horse_no']] = self::marketReason($marketRepresentative);
            return [$selected, $trace];
        }

        // ── 手順2：全部の挑戦馬を、同じ市場代表と1頭ずつ比べる
        $superiorChallengers = [];
        foreach ($challengers as $challenger) {
            $verdict = self::compareRecordDirect($marketRepresentative, $challenger);
            $trace['direct_comparisons'][] = ['challenger' => $challenger['horse_no'], 'verdict' => $verdict];
            if ($verdict === 'challenger') {
                $superiorChallengers[] = $challenger;
            }
        }
        if ($superiorChallengers !== []) {
            $winner = self::pickChallenger($superiorChallengers);
            $trace['last_slot'] = ['decided_by' => 'record_direct', 'winner' => $winner['horse_no']];
            $selected[$winner['horse_no']] = self::recordReason($winner, $conditionText)
                . "。市場代表の{$marketRepresentative['horse_no']}番（" . self::recordText($marketRepresentative) . '）より同条件の実績が上';
            return [$selected, $trace];
        }

        // ── 手順3：実績代表を1頭決めて、市場代表と比べる
        $recordRepresentative = self::pickChallenger($challengers);
        $verdict = self::compareRecordDirect($marketRepresentative, $recordRepresentative);
        if ($verdict === 'incumbent') {
            $trace['last_slot'] = ['decided_by' => 'record_direct_market_representative', 'winner' => $marketRepresentative['horse_no'], 'record_representative' => $recordRepresentative['horse_no']];
            $selected[$marketRepresentative['horse_no']] = self::marketReason($marketRepresentative)
                . "。同条件の実績でも{$recordRepresentative['horse_no']}番より上（" . self::recordText($marketRepresentative) . '）';
            return [$selected, $trace];
        }

        // 保留 → 複勝の裏付け → 得意条件への復帰実績 → 前走の着差 → 黄色期待値数
        $winner    = $marketRepresentative;
        $decidedBy = null;
        $detail    = null;
        $loserNo   = $recordRepresentative['horse_no'];

        $byPlace = self::comparePlaceSupport($marketRepresentative, $recordRepresentative);
        if ($byPlace !== 0) {
            $winner    = $byPlace > 0 ? $marketRepresentative : $recordRepresentative;
            $decidedBy = 'place_support';
            $detail    = '複勝下限が発走12分前' . self::odds($winner['place_min'][12]) . '→9分前' . self::odds($winner['place_min'][9]) . '→6分前' . self::odds($winner['place_min'][6]) . 'と続けて短縮';
        }
        if ($decidedBy === null && !$options['skip_return']) {
            $byReturn = self::compareReturnRecord($marketRepresentative, $recordRepresentative);
            if ($byReturn !== 0) {
                $winner    = $byReturn > 0 ? $marketRepresentative : $recordRepresentative;
                $decidedBy = 'return_record';
                $detail    = "{$conditionText}に戻った過去{$winner['return_runs']}戦で、{$winner['return_top3']}回が3着以内";
            }
        }
        if ($decidedBy === null) {
            $byTimeDiff = self::compareLastRunTimeDiff($marketRepresentative, $recordRepresentative);
            if ($byTimeDiff !== 0) {
                $winner    = $byTimeDiff > 0 ? $marketRepresentative : $recordRepresentative;
                $other     = $byTimeDiff > 0 ? $recordRepresentative : $marketRepresentative;
                $decidedBy = 'last_run_time_diff';
                $detail    = "同じ条件・同じクラスだった前走の着差が小さい（{$winner['horse_no']}番" . self::seconds($winner['last_run_time_diff_comparable']) . "、{$other['horse_no']}番" . self::seconds($other['last_run_time_diff_comparable']) . '）';
            }
        }
        if ($decidedBy === null && !$options['skip_yellow']) {
            $byYellow = self::compareYellow($marketRepresentative, $recordRepresentative);
            if ($byYellow === 'challenger') {
                $winner    = $recordRepresentative;
                $decidedBy = 'yellow_expected';
                $detail    = self::yellowText($recordRepresentative, $marketRepresentative);
            } elseif ($byYellow === 'incumbent') {
                $decidedBy = 'yellow_expected';
                $detail    = self::yellowText($marketRepresentative, $recordRepresentative);
            }
        }
        if ($winner['horse_no'] === $recordRepresentative['horse_no']) {
            $loserNo = $marketRepresentative['horse_no'];
        }

        $trace['last_slot'] = [
            'decided_by'            => $decidedBy ?? 'undecided_keep_market_representative',
            'winner'                => $winner['horse_no'],
            'record_representative' => $recordRepresentative['horse_no'],
        ];
        $base = $winner['horse_no'] === $marketRepresentative['horse_no'] ? self::marketReason($winner) : self::recordReason($winner, $conditionText);
        if ($decidedBy !== null) {
            $selected[$winner['horse_no']] = $base . "。{$loserNo}番との比較は、{$detail}";
        } else {
            $selected[$winner['horse_no']] = $base . "。実績で挑戦した{$loserNo}番とは、実績・複勝・復帰実績・前走着差・黄色期待値数のどれでも差がつかず、市場で上位の{$winner['horse_no']}番を維持";
        }
        return [$selected, $trace];
    }

    /**
     * 挑戦馬の集まりから1頭を選ぶ：全頭の同級回数 c が分かっているときだけ c≧2 を先 → 同条件3着内率の高い順 → 3着以内の回数の多い順 → 馬番の小さい順。
     */
    private static function pickChallenger(array $challengers): array
    {
        $allClassKnown = true;
        foreach ($challengers as $h) {
            if ($h['same_class_top3'] === null) {
                $allClassKnown = false;
                break;
            }
        }
        usort($challengers, function ($x, $y) use ($allClassKnown) {
            if ($allClassKnown) {
                $byClass = (($y['same_class_top3'] >= 2) ? 1 : 0) <=> (($x['same_class_top3'] >= 2) ? 1 : 0);
                if ($byClass !== 0) {
                    return $byClass;
                }
            }
            // 率 k/n を、割り算せずに掛け算で比べる（丸めない）
            $byRate = ($y['same_condition_top3'] * $x['same_condition_runs']) <=> ($x['same_condition_top3'] * $y['same_condition_runs']);
            if ($byRate !== 0) {
                return $byRate;
            }
            return [$y['same_condition_top3'], $x['horse_no']] <=> [$x['same_condition_top3'], $y['horse_no']];
        });
        return $challengers[0];
    }

    /**
     * 市場代表（incumbent）と挑戦馬（challenger）の実績を直接比べる。
     * @return string 'incumbent' / 'challenger' / 'pending'（保留）
     */
    private static function compareRecordDirect(array $incumbent, array $challenger): string
    {
        foreach ([$incumbent, $challenger] as $h) {
            if ($h['same_condition_runs'] === null || $h['same_condition_top3'] === null) {
                return 'pending';
            }
        }
        $incumbentHasTwo  = $incumbent['same_condition_top3'] >= 2;
        $challengerHasTwo = $challenger['same_condition_top3'] >= 2;
        if ($incumbentHasTwo !== $challengerHasTwo) {
            return $incumbentHasTwo ? 'incumbent' : 'challenger';
        }
        if ($incumbentHasTwo && $challengerHasTwo && $incumbent['same_class_top3'] !== null && $challenger['same_class_top3'] !== null) {
            $incumbentClassTwo  = $incumbent['same_class_top3'] >= 2;
            $challengerClassTwo = $challenger['same_class_top3'] >= 2;
            if ($incumbentClassTwo !== $challengerClassTwo) {
                return $incumbentClassTwo ? 'incumbent' : 'challenger';
            }
        }
        $byRecord = self::compareRateAndCount($incumbent, $challenger);
        return $byRecord > 0 ? 'incumbent' : ($byRecord < 0 ? 'challenger' : 'pending');
    }

    // ─────────────────────────────────────────────────────────────────────
    // 比べ合い（どれも：正＝1頭目が上、負＝2頭目が上、0＝引き分け・比べられない）
    // ─────────────────────────────────────────────────────────────────────

    /** 同条件の率と回数：3着内率が厳密に高く、かつ3着以内の回数も相手以上の馬が上。 */
    private static function compareRateAndCount(array $x, array $y): int
    {
        foreach ([$x, $y] as $h) {
            if ($h['same_condition_runs'] === null || $h['same_condition_top3'] === null || $h['same_condition_runs'] <= 0) {
                return 0;
            }
        }
        $rate = ($x['same_condition_top3'] * $y['same_condition_runs']) <=> ($y['same_condition_top3'] * $x['same_condition_runs']);
        if ($rate > 0 && $x['same_condition_top3'] >= $y['same_condition_top3']) {
            return 1;
        }
        if ($rate < 0 && $y['same_condition_top3'] >= $x['same_condition_top3']) {
            return -1;
        }
        return 0;
    }

    /** 前走の着差：両馬とも前走が今回と同じ 芝／ダート・距離・クラス で着差が使えるときだけ、小さい馬が上。 */
    private static function compareLastRunTimeDiff(array $x, array $y): int
    {
        $dx = $x['last_run_time_diff_comparable'];
        $dy = $y['last_run_time_diff_comparable'];
        if ($dx === null || $dy === null) {
            return 0;
        }
        return $dy <=> $dx;
    }

    /**
     * 黄色期待値数：挑戦する側（challenger）の 中央値×相手の単勝 が、相手の 中央値×自分の単勝 より大きいときだけ交代。
     * @return string 'challenger'（交代）/ 'incumbent'（維持する側が厳密に上）/ 'none'（同じ・比べられない）
     */
    private static function compareYellow(array $incumbent, array $challenger): string
    {
        // 20261201 v1.4.3：方式が違う組（強化スコアと画面の期待数値）は比べない。強化スコアどうしは6頭の中の順位で比べる
        $methodI = $incumbent['yellow_method'] ?? 'SCREEN';
        $methodJ = $challenger['yellow_method'] ?? 'SCREEN';
        if ($methodI !== $methodJ || $methodI === 'UNAVAILABLE') {
            return 'none';
        }
        if ($methodI === 'CAL') {
            $ri = $incumbent['yellow_cal_rank_x2'];
            $rj = $challenger['yellow_cal_rank_x2'];
            if ($ri === null || $rj === null) {
                return 'none';
            }
            return $rj < $ri ? 'challenger' : ($rj > $ri ? 'incumbent' : 'none');
        }

        $mi = $incumbent['yellow_median_win_odds'];
        $mj = $challenger['yellow_median_win_odds'];
        $oi = $incumbent['win_odds'][6];
        $oj = $challenger['win_odds'][6];
        if ($mi === null || $mj === null || $oi === null || $oj === null) {
            return 'none';
        }
        // 表示用に丸める前の値を、0.1 刻みの整数にして掛け算で比べる（オッズと中央値は小数1桁）
        $left  = (int) round($mj * 10) * (int) round($oi * 10);
        $right = (int) round($mi * 10) * (int) round($oj * 10);
        return $left > $right ? 'challenger' : ($left < $right ? 'incumbent' : 'none');
    }

    /**
     * @ANCHOR-20261214-BANDS621  全頭の強化黄色（premium の第6.2.1版と同じ式・同じ表：BaganrikiYellowRouted::ALL_TABLE・BETA）。
     *   C ＝ 100 × p × k / (1 − p ＋ p × k)、k ＝ (M / O)^β。M・p は人気順位ごとの固定の表、O は発走6分前の単勝。
     *   1頭でも単勝（1.0倍以上）が無ければ全頭 UNAVAILABLE（premium と同じ決まり）。順位は丸める前の値で決め、同点は a＋b（rank_x2）。
     *   reference_top ＝ 全体の上位6頭の印（参考。選出には使わない）。
     * @return array{method:string, coefficient_version:string, status:string, horses:array<int,array<string,mixed>>}
     */
    private static function allHorseYellow(array $horses): array
    {
        $R = \App\Http\Controllers\Api\BaganrikiYellowRouted::class;
        $out = ['method' => $R::METHOD_ALL, 'coefficient_version' => $R::COEFFICIENT_VERSION_ALL, 'status' => 'UNAVAILABLE', 'horses' => []];
        $rows = [];
        foreach ($horses as $no => $h) {
            $rank = (int) ($h['win_rank'] ?? 0);
            $odds = $h['win_odds'][6] ?? null;
            if (!isset($R::ALL_TABLE[$rank]) || $odds === null || $odds < 1.0) {
                return $out;
            }
            [$mText, $pNum, $pDen] = $R::ALL_TABLE[$rank];
            $m = (float) $mText;
            $p = $pNum / $pDen;
            $k = ($m / $odds) ** $R::BETA;
            $rows[$no] = ['win_rank' => $rank, 'score' => 100 * $p * $k / (1 - $p + $p * $k), 'logit' => log($p / (1 - $p)) + $R::BETA * log($m / $odds)];
        }
        if ($rows === []) {
            return $out;
        }
        $order = array_keys($rows);
        usort($order, fn ($a, $b) => ($rows[$b]['logit'] <=> $rows[$a]['logit']) ?: ($a <=> $b));
        $i = 0;
        while ($i < count($order)) {
            $j = $i;
            while ($j + 1 < count($order) && abs($rows[$order[$j + 1]]['logit'] - $rows[$order[$i]]['logit']) < 1e-9) {
                $j++;
            }
            for ($t = $i; $t <= $j; $t++) {
                $no = $order[$t];
                $out['horses'][] = ['horse_no' => $no, 'win_rank' => $rows[$no]['win_rank'], 'score' => round($rows[$no]['score'], 2),
                                    'overall_rank_x2' => ($i + 1) + ($j + 1), 'reference_top' => ($i + 1) <= $R::REFERENCE_TOP];
            }
            $i = $j + 1;
        }
        $out['status'] = 'READY';
        return $out;
    }

    /**
     * 20261201 v1.4.3：各馬に黄色の方式を付ける（よっしーさん 12/1 指摘 002）。
     *   14〜18頭立ての1〜6番人気 … CAL（強化スコア）。6頭すべてに発走6分前の単勝（1.0倍以上）がそろわなければ6頭とも UNAVAILABLE。
     *   それ以外（13頭以下の全馬・14〜18頭立ての7番人気以下）… SCREEN（今までの画面の期待数値）。
     *   $screenOnly（検証の⑤）のときは全馬 SCREEN。
     * 強化スコア C ＝ 100 × p × k / (1 − p ＋ p × k)、k ＝ (M / O)^β。順位は丸める前の値で決め、同じ順位を占める馬には
     * yellow_cal_rank_x2 ＝ a ＋ b（a〜b 位を同点で占める）を付ける。同じ p の2頭は M×O の交差積（0.1倍単位の整数）で比べる。
     */
    private static function attachYellowMethod(array $horses, int $numHorses, bool $screenOnly): array
    {
        foreach ($horses as $no => $h) {
            $horses[$no]['yellow_method']      = 'SCREEN';
            $horses[$no]['yellow_cal_score']   = null;
            $horses[$no]['yellow_cal_rank_x2'] = null;
        }
        if ($screenOnly || $numHorses < 14 || $numHorses > 18) {
            return $horses;
        }

        $rows = [];
        foreach ($horses as $no => $h) {
            if ($h['win_rank'] < 1 || $h['win_rank'] > 6) {
                continue;
            }
            $horses[$no]['yellow_method'] = 'CAL';
            $odds = $h['win_odds'][6];
            if ($odds === null || $odds < 1.0) {
                $rows = null;   // 6頭そろわない
                continue;
            }
            if ($rows === null) {
                continue;
            }
            [$m10, $pNum, $pDen] = self::CALIBRATED_TABLE[$h['win_rank']];
            $m = $m10 / 10;
            $p = $pNum / $pDen;
            $k = ($m / $odds) ** self::CALIBRATED_BETA;
            $rows[$no] = [
                'score' => 100 * $p * $k / (1 - $p + $p * $k),
                'logit' => log($p / (1 - $p)) + self::CALIBRATED_BETA * log($m / $odds),
                'm10'   => $m10,
                'o10'   => (int) round($odds * 10),
                'p'     => $pNum . '/' . $pDen,
            ];
        }
        if ($rows === null || count($rows) !== 6) {
            foreach ($horses as $no => $h) {
                if ($h['yellow_method'] === 'CAL') {
                    $horses[$no]['yellow_method'] = 'UNAVAILABLE';
                }
            }
            return $horses;
        }

        // 正なら x が上
        $cmp = function (array $x, array $y): int {
            if ($x['p'] === $y['p']) {
                return ($x['m10'] * $y['o10']) <=> ($y['m10'] * $x['o10']);
            }
            return $x['logit'] <=> $y['logit'];
        };
        $order = array_keys($rows);
        usort($order, fn ($a, $b) => $cmp($rows[$b], $rows[$a]));
        $i = 0;
        while ($i < count($order)) {
            $j = $i;
            while ($j + 1 < count($order) && $cmp($rows[$order[$j + 1]], $rows[$order[$i]]) === 0) {
                $j++;
            }
            for ($t = $i; $t <= $j; $t++) {
                $no = $order[$t];
                $horses[$no]['yellow_cal_score']   = $rows[$no]['score'];
                $horses[$no]['yellow_cal_rank_x2'] = ($i + 1) + ($j + 1);
            }
            $i = $j + 1;
        }
        return $horses;
    }

    /** 複勝の裏付け：下限が 12→9→6分前 と続けて短縮した馬が上。両馬とも短縮なら、上限も続けて短縮した馬が上。 */
    private static function comparePlaceSupport(array $x, array $y): int
    {
        foreach ([$x, $y] as $h) {
            foreach ([12, 9, 6] as $slot) {
                if ($h['place_min'][$slot] === null) {
                    return 0;
                }
            }
        }
        $shortened = fn (array $series) => $series[12] > $series[9] && $series[9] > $series[6];
        $xMin = $shortened($x['place_min']);
        $yMin = $shortened($y['place_min']);
        if ($xMin !== $yMin) {
            return $xMin ? 1 : -1;
        }
        if (!$xMin) {
            return 0;
        }
        foreach ([$x, $y] as $h) {
            foreach ([12, 9, 6] as $slot) {
                if ($h['place_max'][$slot] === null) {
                    return 0;
                }
            }
        }
        $xMax = $shortened($x['place_max']);
        $yMax = $shortened($y['place_max']);
        return $xMax === $yMax ? 0 : ($xMax ? 1 : -1);
    }

    /**
     * 得意条件への復帰実績：両馬とも今回が復帰で、復帰戦の内訳 r・h が確かなときだけ。
     * h が2以上で、h/r が相手より厳密に高く、h も相手以上の馬が上。
     */
    private static function compareReturnRecord(array $x, array $y): int
    {
        foreach ([$x, $y] as $h) {
            $n = $h['same_condition_runs'];
            $k = $h['same_condition_top3'];
            $r = $h['return_runs'];
            $t = $h['return_top3'];
            if ($h['is_return'] !== true || $n === null || $k === null || $r === null || $t === null) {
                return 0;
            }
            if (!($t >= 0 && $t <= $r && $r <= $n && $t <= $k && ($r - $t) <= ($n - $k) && $r > 0)) {
                return 0;
            }
        }
        $rate = ($x['return_top3'] * $y['return_runs']) <=> ($y['return_top3'] * $x['return_runs']);
        if ($x['return_top3'] >= 2 && $rate > 0 && $x['return_top3'] >= $y['return_top3']) {
            return 1;
        }
        if ($y['return_top3'] >= 2 && $rate < 0 && $y['return_top3'] >= $x['return_top3']) {
            return -1;
        }
        return 0;
    }

    // ─────────────────────────────────────────────────────────────────────
    // 理由の1行（数字は実際に使ったものだけ）
    // ─────────────────────────────────────────────────────────────────────

    /** 市場で選んだ馬の理由：実際に該当した短縮・断層を、時点とオッズで書く。 */
    private static function marketReason(array $h): string
    {
        $parts = [];
        if ($h['sustained_win']) {
            $parts[] = '単勝が発走12分前' . self::odds($h['win_odds'][12]) . '→9分前' . self::odds($h['win_odds'][9]) . '→6分前' . self::odds($h['win_odds'][6]) . 'と続けて短縮';
        } elseif ($h['recent_win_from'] !== null) {
            $from = $h['recent_win_from'];
            $parts[] = "単勝が{$from}分前" . self::odds($h['win_odds'][$from]) . 'から6分前' . self::odds($h['win_odds'][6]) . 'に短縮';
        }
        $placeDone = false;
        foreach ([['place_min', '複勝下限'], ['place_max', '複勝上限']] as [$key, $label]) {
            $series = $h[$key];
            if (!$placeDone && $series[12] !== null && $series[9] !== null && $series[6] !== null && $series[12] > $series[9] && $series[9] > $series[6]) {
                $parts[] = "{$label}が発走12分前" . self::odds($series[12]) . '→9分前' . self::odds($series[9]) . '→6分前' . self::odds($series[6]) . 'と続けて短縮';
                $placeDone = true;
            }
        }
        if (!$placeDone) {
            foreach ([['recent_place_min_from', 'place_min', '複勝下限'], ['recent_place_max_from', 'place_max', '複勝上限']] as [$fromKey, $key, $label]) {
                if (!$placeDone && $h[$fromKey] !== null) {
                    $from = $h[$fromKey];
                    $parts[] = "{$label}が{$from}分前" . self::odds($h[$key][$from]) . 'から6分前' . self::odds($h[$key][6]) . 'に短縮';
                    $placeDone = true;
                }
            }
        }
        if ($h['gap_adjacent']) {
            foreach ($h['gap_pairs'] as $pair) {
                $parts[] = "{$pair['upper_rank']}番人気" . self::odds($pair['upper_odds']) . "倍と{$pair['lower_rank']}番人気" . self::odds($pair['lower_odds']) . '倍の間の断層に隣接';
            }
        }
        return '発走6分前までに、' . implode('、', $parts);
    }

    /** 実績で選んだ馬の理由。 */
    private static function recordReason(array $h, string $conditionText): string
    {
        $text = "{$conditionText}では" . self::recordText($h);
        if ($h['same_class_top3'] !== null && $h['same_class_top3'] >= 2) {
            $text .= "（うち今回と同じクラスで{$h['same_class_top3']}回）";
        }
        return $text;
    }

    /** 「8戦中5回が3着以内」。 */
    private static function recordText(array $h): string
    {
        if ($h['same_condition_runs'] === null || $h['same_condition_top3'] === null) {
            return '同条件の実績は不明';
        }
        if ($h['same_condition_runs'] === 0) {
            return '同条件の出走なし';
        }
        return "{$h['same_condition_runs']}戦中{$h['same_condition_top3']}回が3着以内";
    }

    /** 「発走6分前の黄色期待値数は8番1.20（中央値12.0÷単勝10.0）、9番1.10（16.5÷15.0）で8番が上」。 */
    private static function yellowText(array $winner, array $loser): string
    {
        // 20261201 v1.4.3：強化スコアで決めたときは「強化スコアは8番29.12点（6頭中2位）、9番23.82点（3位）で8番が上」
        if (($winner['yellow_method'] ?? 'SCREEN') === 'CAL') {
            // $cal = fn (array $h) => "{$h['horse_no']}番" . number_format($h['yellow_cal_score'], 2) . '点（6頭中' . intdiv($h['yellow_cal_rank_x2'] + 1, 2) . '位）';   // 旧（〜20261215）
            // @ANCHOR-20261215-MEDIUM-REASON-NO-FORMULA  よっしーさん 12/14：選び方を推測されないよう、「6頭中○位」（比べる範囲）は出さない。点数は残す
            $cal = fn (array $h) => "{$h['horse_no']}番" . number_format($h['yellow_cal_score'], 2) . '点';
            // return '発走6分前の強化スコアは' . $cal($winner) . '、' . $cal($loser) . "で{$winner['horse_no']}番が上";   // 旧（〜12/6）
            // @ANCHOR-20261206-RENAME-CALIBRATED  お客様に見せる文では、強化スコアを「馬眼力指数」と呼ぶ（よっしーさん 12/5）
            return '発走6分前の馬眼力指数は' . $cal($winner) . '、' . $cal($loser) . "で{$winner['horse_no']}番が上";
        }
        // $one = fn (array $h) => "{$h['horse_no']}番" . number_format($h['yellow_median_win_odds'] / $h['win_odds'][6], 2)
        //     . '（中央値' . self::odds($h['yellow_median_win_odds']) . '÷単勝' . self::odds($h['win_odds'][6]) . '）';
        // return '発走6分前の黄色期待値数は' . $one($winner) . '、' . $one($loser) . "で{$winner['horse_no']}番が上";   // 旧（〜20261215）
        // @ANCHOR-20261215-MEDIUM-REASON-NO-FORMULA  計算の中身（中央値÷単勝）は出さず、数字と「いつもの同じ人気の馬より買われているか」の一言だけにする。呼び名は画面と同じ「期待数値」
        $one = static function (array $h): string {
            $v = $h['yellow_median_win_odds'] / $h['win_odds'][6];
            $word = $v > 1 ? 'いつもの同じ人気より買われている' : ($v < 1 ? 'いつもの同じ人気ほどは買われていない' : 'いつもの同じ人気と同じくらい');
            return "{$h['horse_no']}番" . number_format($v, 2) . "（{$word}）";
        };
        return '発走6分前の期待数値は' . $one($winner) . '、' . $one($loser) . "で{$winner['horse_no']}番が上";
    }

    private static function odds(?float $value): string
    {
        return $value === null ? '不明' : number_format($value, 1, '.', '');
    }

    private static function seconds(?float $value): string
    {
        return $value === null ? '不明' : number_format($value, 1, '.', '') . '秒';
    }

    /** 「ダート1400m」。条件が分からないときは「同条件」。 */
    private static function conditionText(array $race): string
    {
        $surface = ($race['surface'] ?? null) === 'turf' ? '芝' : ((($race['surface'] ?? null) === 'dirt') ? 'ダート' : null);
        if ($surface === null || ($race['distance'] ?? null) === null) {
            return '同条件';
        }
        return $surface . $race['distance'] . 'm';
    }
}
