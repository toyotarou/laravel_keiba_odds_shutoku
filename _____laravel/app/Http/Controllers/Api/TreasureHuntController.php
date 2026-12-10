<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * TreasureHuntController
 *
 * 20261210 追加：Flutter＋Rust の勉強用アプリ flutter_course_distance_stats の「お宝探し対決」（単元2）に、
 *   過去のレース結果（払戻し・各馬の人気順と着順）を返す。
 *   読むだけの API。馬眼力の画面からは使わない。
 *
 * 【決まり】（_calcCourseDistStats と同じ）
 *   ・払戻しが空のレース（tan・fuku が空）は返さない
 *   ・着順 -1（取消・除外・中止など）と、人気順のない馬は返さない
 *
 * 【返す形】通信量を減らすため、オブジェクトではなく「配列の配列」で返す
 *   races  : [払戻しのID, 日付, 競馬場, 芝ダ, 距離, 単勝の払戻し, 複勝の払戻し]
 *            例) [1234, "2025-11-24", "福島", "ダート", 1700, "11|11170", "11|2140/3|180/7|450"]
 *   horses : [払戻しのID, 馬番, 人気順, 着順]
 *            例) [1234, 11, 13, 1]
 *   ※ horses の「払戻しのID」で、races のどのレースの馬かが分かる
 */
class TreasureHuntController extends Controller
{
    /**
     * 指定した年のレース結果を返す（1年分で、レース約3,400件・馬約47,000頭）
     *
     * クエリパラメータ:
     *   year = 対象年 例: 2025（2000〜2100 に制限）
     *
     * @param  Request $request
     * @return \Illuminate\Http\JsonResponse  { races: [...], horses: [...] }
     */
    public function getHorseOddsFinderTreasureHuntRaceData(Request $request)
    {
        $year = (int) $request->query('year');

        if ($year < 2000 || $year > 2100) {
            return response()->json(['error' => 'year パラメータが不正です'], 400);
        }

        $start = sprintf('%04d-01-01', $year);       // '2025-01-01'
        $end   = sprintf('%04d-01-01', $year + 1);   // '2026-01-01'

        // レース（払戻し）
        $races = DB::table('t_horse_odds_finder_race_result_payout')
            ->select('id', 'date', 'basho', 'course', 'dist', 'tan', 'fuku')
            ->where('date', '>=', $start)
            ->where('date', '<', $end)
            ->whereNotNull('tan')
            ->where('tan', '<>', '')
            ->whereNotNull('fuku')
            ->where('fuku', '<>', '')
            ->orderBy('date')
            ->orderBy('id')
            ->get()
            ->map(fn($r) => [
                (int) $r->id,
                (string) $r->date,
                (string) $r->basho,
                (string) $r->course,
                (int) $r->dist,
                (string) $r->tan,
                (string) $r->fuku,
            ])
            ->values();

        // 各馬（人気順と着順）。払戻しと1回の JOIN でまとめて取る
        $horses = DB::table('t_horse_odds_finder_race_result_payout as p')
            ->join('t_horse_odds_finder_race_result_history as h', function ($join) {
                $join->on('h.date', '=', 'p.date')
                    ->on('h.kaisuu', '=', 'p.kaisuu')
                    ->on('h.basho_code', '=', 'p.basho_code')
                    ->on('h.day', '=', 'p.day')
                    ->on('h.race', '=', 'p.race');
            })
            ->where('p.date', '>=', $start)
            ->where('p.date', '<', $end)
            ->whereNotNull('p.tan')
            ->where('p.tan', '<>', '')
            ->whereNotNull('p.fuku')
            ->where('p.fuku', '<>', '')
            ->where('h.finishing_position', '>', 0)
            ->whereNotNull('h.popularity_rank')
            ->select('p.id as payout_id', 'h.num', 'h.popularity_rank', 'h.finishing_position')
            ->orderBy('p.id')
            ->orderBy('h.num')
            ->get()
            ->map(fn($h) => [
                (int) $h->payout_id,
                (int) $h->num,
                (int) $h->popularity_rank,
                (int) $h->finishing_position,
            ])
            ->values();

        return response()->json([
            'races'  => $races,
            'horses' => $horses,
        ]);
    }

    /**
     * 20261210 API版のお宝探し：4年分すべてのレース結果から、
     *   「競馬場×芝ダ×距離 × 人気順 × 単勝・複勝」の全通りの回収率を計算し、高い順に返す
     *   （Rust版と同じ計算を、サーバの PHP でやる版。速さ比べ用）
     *
     * 【決まり】
     *   ・馬券は「毎回100円ずつ」買ったことにする
     *   ・払戻しが空のレース、着順 -1（取消・除外・中止など）、人気順のない馬は外す
     *   ・同着は、馬番ごとに配当を引く
     *
     * クエリパラメータ:
     *   min_bets = 買った数がこれ以上の買い方だけを並べる（省略時 100）
     *   min_hits = 当たった数がこれ以上の買い方だけを並べる（省略時 0）
     *   limit    = 何件返すか（省略時 20、最大 100）
     *
     * @param  Request $request
     * @return \Illuminate\Http\JsonResponse
     *   { elapsed_ms, race_count, horse_count, combination_count, ranking: [...] }
     */
    public function getHorseOddsFinderTreasureHuntRanking(Request $request)
    {
        // かかった時間を測り始める（DBから読む時間も含める）
        $startedAt = microtime(true);

        $minBets = max(0, (int) $request->query('min_bets', 100));
        $minHits = max(0, (int) $request->query('min_hits', 0));
        $limit   = min(100, max(1, (int) $request->query('limit', 20)));

        // レース（払戻し）を全部読み、「払戻しのID → 条件と払戻しの表」にする
        $raceMap = [];

        $races = DB::table('t_horse_odds_finder_race_result_payout')
            ->select('id', 'basho', 'course', 'dist', 'tan', 'fuku')
            ->whereNotNull('tan')
            ->where('tan', '<>', '')
            ->whereNotNull('fuku')
            ->where('fuku', '<>', '')
            ->get();

        foreach ($races as $r) {
            $raceMap[(int) $r->id] = [
                'basho'    => (string) $r->basho,
                'course'   => (string) $r->course,
                'dist'     => (int) $r->dist,
                'tan_map'  => $this->_parseTreasureHuntPayoutMap($r->tan),
                'fuku_map' => $this->_parseTreasureHuntPayoutMap($r->fuku),
            ];
        }

        unset($races);

        // 各馬は数が多い（約19万頭）ので、年ごとに分けて読み、集計していく（PHP のメモリ上限 128MB 対策）
        $stats      = [];
        $horseCount = 0;

        $years = DB::table('t_horse_odds_finder_race_result_payout')
            ->selectRaw('MIN(YEAR(date)) AS min_year, MAX(YEAR(date)) AS max_year')
            ->first();

        for ($year = (int) $years->min_year; $year <= (int) $years->max_year; $year++) {
            $horses = DB::table('t_horse_odds_finder_race_result_payout as p')
                ->join('t_horse_odds_finder_race_result_history as h', function ($join) {
                    $join->on('h.date', '=', 'p.date')
                        ->on('h.kaisuu', '=', 'p.kaisuu')
                        ->on('h.basho_code', '=', 'p.basho_code')
                        ->on('h.day', '=', 'p.day')
                        ->on('h.race', '=', 'p.race');
                })
                ->where('p.date', '>=', sprintf('%04d-01-01', $year))
                ->where('p.date', '<', sprintf('%04d-01-01', $year + 1))
                ->where('h.finishing_position', '>', 0)
                ->whereNotNull('h.popularity_rank')
                ->select('p.id as payout_id', 'h.num', 'h.popularity_rank', 'h.finishing_position')
                ->get();

            foreach ($horses as $h) {
                $payoutId = (int) $h->payout_id;

                // 払戻しが空のレースは $raceMap に入っていないので、ここで外れる
                if (!isset($raceMap[$payoutId])) {
                    continue;
                }

                $this->_addTreasureHuntHorse(
                    $stats,
                    $raceMap[$payoutId],
                    (int) $h->num,
                    (int) $h->popularity_rank,
                    (int) $h->finishing_position
                );

                $horseCount++;
            }

            unset($horses);
        }

        // 全通りを並べ、条件で絞って、回収率の高い順にする
        $all     = $this->_buildTreasureHuntCombinations($stats);
        $ranking = $this->_rankTreasureHuntCombinations($all, $minBets, $minHits, $limit);

        return response()->json([
            'elapsed_ms'        => (int) round((microtime(true) - $startedAt) * 1000),
            'race_count'        => count($raceMap),
            'horse_count'       => $horseCount,
            'combination_count' => count($all),
            'ranking'           => $ranking,
        ]);
    }

    /**
     * 20261210 払戻しの文字列を「馬番 => 配当（円）」の表にする
     *   例) 「6|360/14|300」 → [6 => 360, 14 => 300]
     *
     * @param  string|null $payoutText
     * @return array<int, int>
     */
    private function _parseTreasureHuntPayoutMap(?string $payoutText): array
    {
        $map = [];

        foreach (explode('/', $payoutText ?? '') as $entry) {
            $parts = explode('|', $entry);

            if (count($parts) === 2 && is_numeric(trim($parts[0])) && is_numeric(trim($parts[1]))) {
                $map[(int) trim($parts[0])] = (int) trim($parts[1]);
            }
        }

        return $map;
    }

    /**
     * 20261210 1頭分を集計に足す（単勝と複勝の両方）
     *
     * @param  array $stats      集計（「競馬場|芝ダ|距離」→ 人気順 → 数）。中身を書き換える
     * @param  array $race       そのレースの条件と払戻しの表
     * @param  int   $num        馬番
     * @param  int   $popularity 人気順
     * @param  int   $position   着順
     */
    private function _addTreasureHuntHorse(array &$stats, array $race, int $num, int $popularity, int $position): void
    {
        $key = $race['basho'] . '|' . $race['course'] . '|' . $race['dist'];

        if (!isset($stats[$key][$popularity])) {
            $stats[$key][$popularity] = [
                'bets'        => 0,
                'tan_hits'    => 0,
                'tan_payout'  => 0,
                'fuku_hits'   => 0,
                'fuku_payout' => 0,
            ];
        }

        $s = &$stats[$key][$popularity];

        $s['bets']++;

        if ($position === 1 && isset($race['tan_map'][$num])) {
            $s['tan_hits']++;
            $s['tan_payout'] += $race['tan_map'][$num];
        }

        if ($position <= 3 && isset($race['fuku_map'][$num])) {
            $s['fuku_hits']++;
            $s['fuku_payout'] += $race['fuku_map'][$num];
        }

        unset($s);
    }

    /**
     * 20261210 集計から、全通り（競馬場×芝ダ×距離 × 人気順 × 単勝・複勝）の一覧を作る
     *
     * @param  array $stats
     * @return array
     */
    private function _buildTreasureHuntCombinations(array $stats): array
    {
        $all = [];

        foreach ($stats as $key => $byPopularity) {
            [$basho, $course, $dist] = explode('|', $key);

            foreach ($byPopularity as $popularity => $s) {
                foreach (['単勝' => 'tan', '複勝' => 'fuku'] as $betType => $prefix) {
                    $totalBet    = $s['bets'] * 100;
                    $totalPayout = $s[$prefix . '_payout'];

                    $all[] = [
                        'basho'           => $basho,
                        'course'          => $course,
                        'dist'            => (int) $dist,
                        'popularity_rank' => (int) $popularity,
                        'bet_type'        => $betType,
                        'bet_count'       => $s['bets'],
                        'hit_count'       => $s[$prefix . '_hits'],
                        'total_bet'       => $totalBet,
                        'total_payout'    => $totalPayout,
                        'return_rate'     => $totalBet === 0 ? 0.0 : round($totalPayout / $totalBet * 100, 1),
                    ];
                }
            }
        }

        return $all;
    }

    /**
     * 20261210 条件（買った数・当たった数）で絞り、回収率の高い順に limit 件を返す
     *
     * @param  array $all
     * @param  int   $minBets
     * @param  int   $minHits
     * @param  int   $limit
     * @return array
     */
    private function _rankTreasureHuntCombinations(array $all, int $minBets, int $minHits, int $limit): array
    {
        $filtered = array_values(array_filter(
            $all,
            fn($c) => $c['bet_count'] >= $minBets && $c['hit_count'] >= $minHits
        ));

        usort($filtered, fn($a, $b) => $b['return_rate'] <=> $a['return_rate']);

        return array_slice($filtered, 0, $limit);
    }

}
