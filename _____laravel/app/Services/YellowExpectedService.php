<?php
declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * YellowExpectedService
 *
 * 20261201 追加：黄色期待値数（画面の「期待数値」）を、発走6分前の凍結データからサーバで計算する。
 *   medium（ミディアム）の候補馬選び（v1.3.3）の材料。standard・premium の黄色版でも同じ値を使う予定。
 *
 * 【定義】（v1.3.3 第6節。算出体系 basis = YELLOW_MEDIAN_WIN_6M_V1）
 *   黄色期待値数 ＝ 類似レースで同じ単勝人気だった馬の単勝オッズの中央値 ÷ その馬の今回の6分前単勝
 *
 * 【類似レースの選び方】今の画面と同じ決まり（ImportRacesPopularityRatio・SummaryPopularityRankMedian と同じ式）。
 *   違うのは、朝のオッズではなく「凍結した6分前のオッズ」でパターンを作る点だけ。
 *   ① 6分前の単勝を人気順（凍結した人気順位）に並べ、隣どうしの比（次の人気÷前の人気、小数1桁）を作る
 *   ② 同じ頭数の過去レース（t_horse_odds_finder_races_popularity_ratio）と比べ、
 *      類似度 = max(0, 1 − RMSE) × 100 が 70％以上のものを採用
 *   ③ 採用した過去レースの確定単勝（t_horse_odds_finder_race_result_history の tan）を人気順位ごとに集め、中央値を取る
 *      （奇数個＝まん中、偶数個＝まん中2つの平均を小数1桁）
 *
 * 【朝の計算と違うところ（後から結果を使わないための決まり）】
 *   ・対象レース自身と、対象レースの日付以降の過去レースは、類似の相手にしない
 *
 * このクラスは DB を読むだけで、書き込まない。
 */
final class YellowExpectedService
{
    public const BASIS = 'YELLOW_MEDIAN_WIN_6M_V1';

    /** 類似とみなす類似度の下限（％） */
    private const SIMILARITY_THRESHOLD_PERCENT = 70.0;

    /**
     * 凍結データ（snapshots の generation=0）から、1レース分の黄色期待値数を計算する。
     *
     * @param  string $raceId 例 "20261129-5-08-8-1"（日付-回-場-日-レース）
     * @return array{ok:bool, reason:?string, race_id:string, basis:string, snapshot_id:?int, num_horses:?int,
     *               pattern:?string, similar_race_count:int, horses:array<int,array<string,mixed>>}
     */
    public static function computeForRace(string $raceId): array
    {
        $result = [
            'ok'                 => false,
            'reason'             => null,
            'race_id'            => $raceId,
            'basis'              => self::BASIS,
            'snapshot_id'        => null,
            'num_horses'         => null,
            'pattern'            => null,
            'similar_race_count' => 0,
            'horses'             => [],
        ];

        $parts = explode('-', $raceId);
        if (count($parts) !== 5 || strlen($parts[0]) !== 8) {
            $result['reason'] = 'race_id の形が違います';
            return $result;
        }
        $date = substr($parts[0], 0, 4) . '-' . substr($parts[0], 4, 2) . '-' . substr($parts[0], 6, 2);
        [, $kaisuu, $basho, $day, $race] = $parts;

        $snapshot = DB::table('t_horse_odds_finder_snapshots')
            ->where('race_id', $raceId)
            ->where('generation', 0)
            ->orderBy('id')
            ->first(['id', 'frozen_rank', 'common_json']);
        if ($snapshot === null) {
            $result['reason'] = '凍結データ（snapshots generation=0）がありません';
            return $result;
        }
        $result['snapshot_id'] = (int) $snapshot->id;

        $frozenRank = json_decode((string) $snapshot->frozen_rank, true);
        $common     = json_decode((string) $snapshot->common_json, true);
        $registry   = is_array($common) ? ($common['source_registry'] ?? null) : null;
        if (!is_array($frozenRank) || $frozenRank === [] || !is_array($registry)) {
            $result['reason'] = '凍結データから人気順位またはオッズを読めません';
            return $result;
        }

        // 馬番 → 人気順位（凍結した順位）、馬番 → 6分前単勝
        $rankByHorse = [];
        $oddsByHorse = [];
        foreach ($frozenRank as $horseNo => $rank) {
            $horseNo = (int) $horseNo;
            $rankByHorse[$horseNo] = (int) $rank;
            $value = $registry["h{$horseNo}_win_odds_6"]['value'] ?? null;
            $oddsByHorse[$horseNo] = (is_int($value) || is_float($value)) && $value >= 1.0 ? (float) $value : null;
        }

        $numHorses = count($rankByHorse);
        $result['num_horses'] = $numHorses;

        // 人気順位は 1〜N が1つずつ、全頭の6分前単勝が有効であること（そろわないときは計算しない）
        $ranks = array_values($rankByHorse);
        sort($ranks);
        if ($ranks !== range(1, $numHorses)) {
            $result['reason'] = '人気順位が 1〜N でそろっていません';
            return $result;
        }
        if (in_array(null, $oddsByHorse, true)) {
            $result['reason'] = '6分前の単勝が欠けている馬がいます';
            return $result;
        }

        // ① 人気順に並べた6分前単勝から、隣どうしの比（小数1桁）を作る
        $horseByRank = array_flip($rankByHorse);
        ksort($horseByRank);
        $oddsInRankOrder = [];
        foreach ($horseByRank as $horseNo) {
            $oddsInRankOrder[] = $oddsByHorse[$horseNo];
        }
        $currentRatios = [];
        for ($i = 0; $i < $numHorses - 1; $i++) {
            $currentRatios[] = round($oddsInRankOrder[$i + 1] / $oddsInRankOrder[$i], 1);
        }
        $result['pattern'] = implode('|', $currentRatios);

        // ② 同じ頭数の過去レースと比べる（対象レース自身と、対象レースの日付以降は相手にしない）
        $ratioCount     = count($currentRatios);
        $similarRaces   = [];
        $masterRows = DB::table('t_horse_odds_finder_races_popularity_ratio')
            ->where('num_horses', $numHorses)
            ->whereNotNull('popularity_ratio')
            ->where('date', '<', $date)
            ->get(['id', 'date', 'kaisuu', 'basho', 'day', 'race', 'popularity_ratio']);
        foreach ($masterRows as $row) {
            $refRatios = array_map('floatval', explode('|', (string) $row->popularity_ratio));
            if (count($refRatios) !== $ratioCount || $ratioCount === 0) {
                continue;
            }
            $sumSquares = 0.0;
            for ($i = 0; $i < $ratioCount; $i++) {
                $sumSquares += ($currentRatios[$i] - $refRatios[$i]) ** 2;
            }
            $similarityPercent = round(max(0.0, 1.0 - sqrt($sumSquares / $ratioCount)) * 100, 1);
            if ($similarityPercent >= self::SIMILARITY_THRESHOLD_PERCENT) {
                $similarRaces[] = $row;
            }
        }
        $result['similar_race_count'] = count($similarRaces);

        // ③ 類似レースの確定単勝を、人気順位ごとに集めて中央値を取る
        $winOddsByRank = [];
        foreach ($similarRaces as $row) {
            $historyRows = DB::table('t_horse_odds_finder_race_result_history')
                ->where('date', $row->date)
                ->where('kaisuu', $row->kaisuu)
                ->where('basho_code', $row->basho)
                ->where('day', $row->day)
                ->where('race', $row->race)
                ->whereNotNull('popularity_rank')
                ->where('popularity_rank', '!=', 0)
                ->whereNotNull('tan')
                ->where('tan', '!=', '')
                ->whereRaw("tan REGEXP '^[0-9]+(\\.[0-9]+)?$'")
                ->get(['popularity_rank', 'tan']);
            foreach ($historyRows as $historyRow) {
                $rank = (int) $historyRow->popularity_rank;
                if ($rank >= 1 && $rank <= 18) {
                    $winOddsByRank[$rank][] = (float) $historyRow->tan;
                }
            }
        }

        foreach ($horseByRank as $rank => $horseNo) {
            $samples = $winOddsByRank[$rank] ?? [];
            sort($samples);
            $median = self::median($samples);
            // 中央値は有限で 1.0 以上のときだけ有効（v1.3.3 第6節）。無効なら欠測（null）
            $medianValid = $median !== null && $median >= 1.0;
            $result['horses'][$horseNo] = [
                'horse_no'        => $horseNo,
                'win_rank'        => $rank,
                'win_odds_6m'     => $oddsByHorse[$horseNo],
                'median_win_odds' => $medianValid ? $median : null,
                'sample_count'    => count($samples),
                'yellow_expected' => $medianValid ? $median / $oddsByHorse[$horseNo] : null,
            ];
        }

        $result['ok'] = true;
        return $result;
    }

    /**
     * 昇順に並べた配列の中央値（SummaryPopularityRankMedian と同じ決まり）。空なら null。
     */
    private static function median(array $sorted): ?float
    {
        $count = count($sorted);
        if ($count === 0) {
            return null;
        }
        $middle = intdiv($count, 2);
        if ($count % 2 === 1) {
            return (float) $sorted[$middle];
        }
        return round(((float) $sorted[$middle - 1] + (float) $sorted[$middle]) / 2, 1);
    }
}
