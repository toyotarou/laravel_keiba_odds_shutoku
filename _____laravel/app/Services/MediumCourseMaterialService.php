<?php
declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * MediumCourseMaterialService
 *
 * 20261201 追加：medium（ミディアム）の候補馬選び（v1.3.3）に使う「材料」を、1レース分そろえる。
 *   AI は使わない。発走6分前の凍結データ（snapshots generation=0）と、レース当日より前の履歴だけを使う。
 *   このクラスは DB を読むだけで、書き込まない。選び方（A帯・B帯）は別のクラスで行う。
 *
 * 【そろえる材料】（v1.3.3 の節番号）
 *   第3節 市場：① 継続した短縮（12分前＞9分前＞6分前。単勝で1・複勝で1）
 *               ② 直近の短縮（6分前が、それ以前でいちばん近い有効な値より低い。単勝で1・複勝で1）
 *               ③ 断層への隣接（6分前の人気順で隣どうしの単勝の比が 2.00 以上。その両側）
 *   第4節 実績：同条件（今回と同じ芝／ダート・同じ距離）の出走数 n・3着以内の回数 k・そのうち同級の回数 c
 *   第5節 復帰：今回が復帰か、過去の復帰戦の出走数 r・その3着以内の回数 h
 *   第6節 前走の着差（前走が今回と同じ芝／ダート・距離・クラスのときだけ）、黄色期待値数（YellowExpectedService）
 *
 * 【決まり】
 *   ・断層の条件は、今の予想（r12.2）の決まり「固定した隣どうしの単勝の比が 2.00 以上」を使う。
 *   ・履歴は t_horse_odds_finder_shutsuba_history（1頭につき直近最大10走）。集計の期間は全馬で同じ「直近最大10走」。
 *   ・クラスは名前から読む（新馬・未勝利・1勝・2勝・3勝・オープン。障害は別）。読めないときは「不明」で、
 *     クラスが要る比べ合い（同級 c・前走の着差）だけを飛ばす。不明どうしを同じとはみなさない。
 *   ・勝った馬の着差は 0 秒（履歴の勝ち馬の欄は2着との差なので、そのままは使わない）。
 *   ・「不明」と「確かめた 0」は分ける（不明は null）。
 */
final class MediumCourseMaterialService
{
    /** 断層とみなす、隣どうしの単勝の比（下側 ÷ 上側）の下限 */
    private const GAP_WIN_RATIO_MIN = 2.0;

    /** オッズを取る時点（発走の何分前か）。新しい順 */
    private const SLOTS = [6, 9, 12, 15, 18, 21];

    /**
     * @param  string $raceId 例 "20261129-5-08-8-1"
     * @return array<string,mixed> ok / reason / race（今回の条件）/ yellow（黄色の計算結果）/ horses（馬番 => 材料）
     */
    public static function buildForRace(string $raceId): array
    {
        $result = ['ok' => false, 'reason' => null, 'race_id' => $raceId, 'snapshot_id' => null, 'race' => null, 'yellow' => null, 'horses' => []];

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
            ->first(['id', 'frozen_rank', 'common_json', 'anchor_at']);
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

        // ── 今回のレースの条件（芝／ダート・距離・クラス）
        $result['race'] = self::raceCondition($date, $kaisuu, $basho, $day, (int) $race);
        $result['race']['anchor_at'] = (string) $snapshot->anchor_at;

        // ── 馬番 → 馬名（summary は消されないので、過去のレースでも読める）
        $nameByHorse = DB::table('t_horse_odds_finder_summary')
            ->where('date', $date)->where('kaisuu', $kaisuu)->where('basho', $basho)->where('day', $day)->where('race', $race)
            ->pluck('horse_name', 'num')
            ->all();

        // ── 馬ごとのオッズの系列（凍結データ）
        $horses = [];
        foreach ($frozenRank as $horseNo => $rank) {
            $horseNo = (int) $horseNo;
            $win = $placeMin = $placeMax = [];
            foreach (self::SLOTS as $slot) {
                $win[$slot]      = self::validOdds($registry["h{$horseNo}_win_odds_{$slot}"]['value'] ?? null);
                $placeMin[$slot] = self::validOdds($registry["h{$horseNo}_place_min_{$slot}"]['value'] ?? null);
                $placeMax[$slot] = self::validOdds($registry["h{$horseNo}_place_max_{$slot}"]['value'] ?? null);
                // 同じ時点で 下限＞上限 なら、その時点の複勝は両方とも無効
                if ($placeMin[$slot] !== null && $placeMax[$slot] !== null && $placeMin[$slot] > $placeMax[$slot]) {
                    $placeMin[$slot] = $placeMax[$slot] = null;
                }
            }
            $sustainedWin   = self::isSustainedShortening($win);
            $sustainedPlace = self::isSustainedShortening($placeMin) || self::isSustainedShortening($placeMax);
            $recentWin      = self::recentShortening($win);
            $recentPlaceMin = self::recentShortening($placeMin);
            $recentPlaceMax = self::recentShortening($placeMax);

            $horses[$horseNo] = [
                'horse_no'    => $horseNo,
                'horse_name'  => isset($nameByHorse[$horseNo]) ? (string) $nameByHorse[$horseNo] : null,
                'win_rank'    => (int) $rank,
                'win_odds'    => $win,
                'place_min'   => $placeMin,
                'place_max'   => $placeMax,
                // ① 継続した短縮（0〜2）
                'sustained_count' => ($sustainedWin ? 1 : 0) + ($sustainedPlace ? 1 : 0),
                'sustained_win'   => $sustainedWin,
                'sustained_place' => $sustainedPlace,
                // ② 直近の短縮（0〜2）。from は比べた相手の時点（分前）
                'recent_count'          => ($recentWin !== null ? 1 : 0) + (($recentPlaceMin !== null || $recentPlaceMax !== null) ? 1 : 0),
                'recent_win_from'       => $recentWin,
                'recent_place_min_from' => $recentPlaceMin,
                'recent_place_max_from' => $recentPlaceMax,
                // 6分前と、それ以前の有効な値を、少なくとも1つの系列で比べられるか
                'has_comparable_series' => self::hasComparable($win) || self::hasComparable($placeMin) || self::hasComparable($placeMax),
                // ③ 断層への隣接（下で入れる）
                'gap_adjacent' => false,
                'gap_pairs'    => [],
            ];
        }

        // ── ③ 断層：6分前の人気順で隣どうし（順位の差がちょうど1）の単勝の比が 2.00 以上なら、その両側
        $horseByRank = [];
        foreach ($horses as $horseNo => $horse) {
            $horseByRank[$horse['win_rank']] = $horseNo;
        }
        ksort($horseByRank);
        foreach ($horseByRank as $rank => $upperNo) {
            $lowerNo = $horseByRank[$rank + 1] ?? null;
            if ($lowerNo === null) {
                continue;
            }
            $upperOdds = $horses[$upperNo]['win_odds'][6];
            $lowerOdds = $horses[$lowerNo]['win_odds'][6];
            if ($upperOdds === null || $lowerOdds === null) {
                continue;
            }
            if ($lowerOdds / $upperOdds >= self::GAP_WIN_RATIO_MIN) {
                $pair = ['upper_rank' => $rank, 'upper_no' => $upperNo, 'upper_odds' => $upperOdds, 'lower_rank' => $rank + 1, 'lower_no' => $lowerNo, 'lower_odds' => $lowerOdds];
                foreach ([$upperNo, $lowerNo] as $no) {
                    $horses[$no]['gap_adjacent'] = true;
                    $horses[$no]['gap_pairs'][]  = $pair;
                }
            }
        }

        // ── 実績・前走・復帰（レース当日より前の履歴だけ）
        $names = array_values(array_filter(array_column($horses, 'horse_name'), fn ($n) => $n !== null && $n !== ''));
        $historyByName = [];
        if ($names !== []) {
            $rows = DB::table('t_horse_odds_finder_shutsuba_history')
                ->whereIn('name', $names)
                ->where('date', '<', $date)
                ->orderBy('date', 'desc')
                ->orderBy('id', 'desc')
                ->get(['name', 'date', 'race_name', 'grade', 'finishing_position', 'dist', 'fin_time_diff']);
            foreach ($rows as $row) {
                $historyByName[(string) $row->name][] = self::normalizeRun($row);
            }
        }
        foreach ($horses as $horseNo => $horse) {
            $runs = $horse['horse_name'] !== null ? ($historyByName[$horse['horse_name']] ?? []) : null;
            $horses[$horseNo] += self::recordMaterial($runs, $result['race']);
        }

        // ── 黄色期待値数
        $yellow = YellowExpectedService::computeForRace($raceId);
        $result['yellow'] = [
            'ok' => $yellow['ok'], 'reason' => $yellow['reason'], 'basis' => $yellow['basis'],
            'similar_race_count' => $yellow['similar_race_count'], 'pattern' => $yellow['pattern'],
        ];
        foreach ($horses as $horseNo => $horse) {
            $y = $yellow['ok'] ? ($yellow['horses'][$horseNo] ?? null) : null;
            $horses[$horseNo]['yellow_median_win_odds'] = $y['median_win_odds'] ?? null;
            $horses[$horseNo]['yellow_expected']        = $y['yellow_expected'] ?? null;
        }

        ksort($horses);
        $result['horses'] = $horses;
        $result['ok']     = true;
        return $result;
    }

    /** 1.0 以上の有限の数だけを有効なオッズとする。それ以外は欠測（null）。 */
    private static function validOdds($value): ?float
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 1.0 ? (float) $value : null;
    }

    /** ① 継続した短縮：12分前＞9分前＞6分前（3つとも有効で、どちらも厳密に下がっている）。 */
    private static function isSustainedShortening(array $series): bool
    {
        return $series[12] !== null && $series[9] !== null && $series[6] !== null
            && $series[12] > $series[9] && $series[9] > $series[6];
    }

    /** ② 直近の短縮：6分前が、それ以前でいちばん近い有効な値より低ければ、その相手の時点（分前）を返す。該当なしは null。 */
    private static function recentShortening(array $series): ?int
    {
        if ($series[6] === null) {
            return null;
        }
        foreach ([9, 12, 15, 18, 21] as $slot) {
            if ($series[$slot] !== null) {
                return $series[6] < $series[$slot] ? $slot : null;
            }
        }
        return null;
    }

    /** 6分前と、それ以前の有効な値の両方があるか。 */
    private static function hasComparable(array $series): bool
    {
        if ($series[6] === null) {
            return false;
        }
        foreach ([9, 12, 15, 18, 21] as $slot) {
            if ($series[$slot] !== null) {
                return true;
            }
        }
        return false;
    }

    /**
     * 今回のレースの条件。races（今週分）にあればそれを、なければ払戻の表（過去分）を使う。
     * @return array{surface:?string, distance:?int, race_class:?string, class_source:?string, race_name:?string}
     */
    private static function raceCondition(string $date, string $kaisuu, string $basho, string $day, int $race): array
    {
        $row = DB::table('t_horse_odds_finder_races')
            ->where('date', $date)->where('kaisuu', $kaisuu)->where('basho', $basho)->where('day', $day)->where('race', $race)
            ->first(['race_name', 'grade', 'race_condition', 'course', 'dist']);
        if ($row === null) {
            $row = DB::table('t_horse_odds_finder_race_result_payout')
                ->where('date', $date)->where('kaisuu', $kaisuu)->where('basho_code', $basho)->where('day', $day)->where('race', $race)
                ->first(['race_name', 'grade', 'race_condition', 'course', 'dist']);
        }
        if ($row === null) {
            return ['surface' => null, 'distance' => null, 'race_class' => null, 'class_source' => null, 'race_name' => null];
        }
        $course  = (string) ($row->course ?? '');
        $surface = $course === '芝' ? 'turf' : ($course === 'ダート' ? 'dirt' : null);
        // クラスは 条件の欄（race_condition）を先に、なければレース名から読む
        $class  = self::raceClass((string) ($row->race_condition ?? ''), (string) ($row->grade ?? ''));
        $source = $class !== null ? 'race_condition' : null;
        if ($class === null) {
            $class  = self::raceClass((string) ($row->race_name ?? ''), (string) ($row->grade ?? ''));
            $source = $class !== null ? 'race_name' : null;
        }
        return [
            'surface'      => $surface,
            'distance'     => is_numeric($row->dist ?? null) ? (int) $row->dist : null,
            'race_class'   => $class,
            'class_source' => $source,
            'race_name'    => (string) ($row->race_name ?? ''),
        ];
    }

    /**
     * 名前からクラスを読む。読めないときは null（不明）。障害は平地と別のクラスにする。
     * 新馬 newcomer／未勝利 maiden／1勝 one_win／2勝 two_win／3勝 three_win／オープン・重賞・リステッド open
     */
    private static function raceClass(string $text, string $grade): ?string
    {
        $text  = mb_convert_kana($text, 'n');   // 全角の数字を半角に
        $class = null;
        if (mb_strpos($text, '新馬') !== false || mb_strpos($text, 'メイクデビュー') !== false) {
            $class = 'newcomer';
        } elseif (mb_strpos($text, '未勝利') !== false) {
            $class = 'maiden';
        } elseif (mb_strpos($text, '1勝') !== false) {
            $class = 'one_win';
        } elseif (mb_strpos($text, '2勝') !== false) {
            $class = 'two_win';
        } elseif (mb_strpos($text, '3勝') !== false) {
            $class = 'three_win';
        } elseif (mb_strpos($text, 'オープン') !== false || trim($grade) !== '') {
            $class = 'open';
        }
        if ($class === null) {
            return null;
        }
        return mb_strpos($text, '障害') !== false ? 'jump_' . $class : $class;
    }

    /** 履歴の1走を、比べやすい形にする。 */
    private static function normalizeRun(object $row): array
    {
        $surface  = null;
        $distance = null;
        if (preg_match('/^(\d+)(芝|ダ)$/u', trim((string) ($row->dist ?? '')), $m)) {
            $distance = (int) $m[1];
            $surface  = $m[2] === '芝' ? 'turf' : 'dirt';
        }
        $position = is_numeric($row->finishing_position ?? null) ? (int) $row->finishing_position : null;
        if ($position !== null && ($position < 1 || $position > 18)) {
            $position = null;
        }
        $diffText = trim((string) ($row->fin_time_diff ?? ''));
        $timeDiff = null;
        if ($position === 1) {
            $timeDiff = 0.0;   // 勝った馬は 0 秒（欄の値は2着との差）
        } elseif ($position !== null && preg_match('/^\d+(\.\d+)?$/', $diffText)) {
            $timeDiff = (float) $diffText;
        }
        $distText = trim((string) ($row->dist ?? ''));
        return [
            'date'       => substr((string) $row->date, 0, 10),
            'race_name'  => (string) ($row->race_name ?? ''),
            'surface'    => $surface,
            'distance'   => $distance,
            'race_class' => self::raceClass((string) ($row->race_name ?? ''), (string) ($row->grade ?? '')),
            'position'   => $position,
            'time_diff'  => $timeDiff,
            // 距離の欄が空で着順も無い行（「JRAへ転入」など）は、出走ではないものとして数えない
            'is_run_row' => !($distText === '' && $position === null),
        ];
    }

    /**
     * 実績・前走・復帰の材料を作る。$runs は新しい順（null＝馬名が分からず履歴を引けない）。
     */
    private static function recordMaterial(?array $runs, array $race): array
    {
        $material = [
            'history_run_count'   => null,   // 履歴にある出走の数（直近最大10走）
            'same_condition_runs' => null,   // n
            'same_condition_top3' => null,   // k
            'same_class_top3'     => null,   // c
            'last_run'            => null,   // 前走（条件・クラス・着順・着差）
            'last_run_time_diff_comparable' => null,   // 前走が今回と同じ 芝／ダート・距離・クラス で、着差が使えるときだけ秒数
            'is_return'           => null,   // 今回が復帰か（true / false / null＝不明）
            'return_runs'         => null,   // r
            'return_top3'         => null,   // h
        ];
        if ($runs === null) {
            return $material;
        }
        $runs = array_values(array_filter($runs, fn ($run) => $run['is_run_row']));
        $material['history_run_count'] = count($runs);

        $surface  = $race['surface'] ?? null;
        $distance = $race['distance'] ?? null;
        $class    = $race['race_class'] ?? null;
        if ($surface === null || $distance === null) {
            // 今回の条件が分からないので、同条件の集計はできない（前走だけ入れる）
            $material['last_run'] = $runs[0] ?? null;
            return $material;
        }

        // 各走が「今回と同条件か」（true / false / null＝その走の条件が分からない）
        $same = [];
        foreach ($runs as $i => $run) {
            $same[$i] = ($run['surface'] === null || $run['distance'] === null)
                ? null
                : ($run['surface'] === $surface && $run['distance'] === $distance);
        }

        // ── n・k・c
        $n = 0;
        $k = 0;
        $c = 0;
        $countsKnown = true;
        $classKnown  = ($class !== null);
        foreach ($runs as $i => $run) {
            if ($same[$i] === null) {
                $countsKnown = false;   // 条件が分からない走がある → 同条件の件数は不明
                continue;
            }
            if ($same[$i] !== true) {
                continue;
            }
            if ($run['position'] === null) {
                $countsKnown = false;   // 同条件だが着順が分からない → 件数は不明
                continue;
            }
            $n++;
            if ($run['position'] <= 3) {
                $k++;
                if ($run['race_class'] === null) {
                    $classKnown = false;   // 好走した走のクラスが分からない → c は不明
                } elseif ($class !== null && $run['race_class'] === $class) {
                    $c++;
                }
            }
        }
        if ($countsKnown) {
            $material['same_condition_runs'] = $n;
            $material['same_condition_top3'] = $k;
            $material['same_class_top3']     = $classKnown ? $c : null;
        }

        // ── 前走と、前走の着差（今回と同じ 芝／ダート・距離・クラス のときだけ使える）
        $last = $runs[0] ?? null;
        $material['last_run'] = $last;
        if ($last !== null && $same[0] === true && $class !== null && $last['race_class'] === $class && $last['time_diff'] !== null) {
            $material['last_run_time_diff_comparable'] = $last['time_diff'];
        }

        // ── 今回が復帰か：前走の 芝／ダート または 距離 が今回と違い、前走より前に同条件の出走がある
        $runCount = count($runs);
        if ($last === null) {
            $material['is_return'] = false;
        } elseif ($same[0] === null) {
            $material['is_return'] = null;
        } elseif ($same[0] === true) {
            $material['is_return'] = false;
        } else {
            $hasEarlierSame = false;
            $unknownEarlier = false;
            for ($i = 1; $i < $runCount; $i++) {
                if ($same[$i] === true) {
                    $hasEarlierSame = true;
                    break;
                }
                if ($same[$i] === null) {
                    $unknownEarlier = true;
                }
            }
            $material['is_return'] = $hasEarlierSame ? true : ($unknownEarlier ? null : false);
        }

        // ── 過去の復帰戦 r・h：その走が同条件、その直前の走は別条件、さらに前に同条件の出走がある
        $r = 0;
        $h = 0;
        $returnKnown = $countsKnown;
        for ($i = 0; $i < $runCount; $i++) {
            if ($same[$i] !== true || !isset($runs[$i + 1])) {
                continue;
            }
            if ($same[$i + 1] === null) {
                $returnKnown = false;   // 直前の走の条件が分からない → 復帰戦の件数は不明
                continue;
            }
            if ($same[$i + 1] !== false) {
                continue;
            }
            $earlierSame = false;
            for ($j = $i + 2; $j < $runCount; $j++) {
                if ($same[$j] === true) {
                    $earlierSame = true;
                    break;
                }
            }
            if (!$earlierSame) {
                continue;
            }
            if ($runs[$i]['position'] === null) {
                $returnKnown = false;
                continue;
            }
            $r++;
            if ($runs[$i]['position'] <= 3) {
                $h++;
            }
        }
        if ($returnKnown) {
            $material['return_runs'] = $r;
            $material['return_top3'] = $h;
        }

        return $material;
    }
}
