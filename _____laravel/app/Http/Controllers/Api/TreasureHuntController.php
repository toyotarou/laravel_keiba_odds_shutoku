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
}
