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
    /**
     * @ANCHOR-20261203-MEDIUM-HISTORY-LINK  よっしーさん 12/3（v1.4.5）：過去走は「同じ馬だと確かめられたもの」だけを使う。
     *   こちらのデータには個体IDが無く、出馬表の履歴（shutsuba_history）も馬名で引く。そこで、使う走ごとに
     *   JRA の公式の着順の記録（race_result_history）と「同じ日・同じ場・同じレース番号・同じ馬名・同じ着順」で照らす。
     *   ・1走でも照らし合わせられ、食い違う走が無い → 同じ馬と確かめられた（confirmed）
     *   ・食い違う走がある（そのレースの記録はあるのに、その馬名が無い・着順が違う）→ 不明（実績は使わない）
     *   ・照らし合わせられる走が1つも無い（地方・海外だけ、など）→ 不明（実績は使わない）
     *   ・過去走が1つも無い（初出走）→ 0 走として扱う（今まで通り）
     *   地方・海外のレース、こちらの記録が欠けている日は、照らせない走として数える（食い違いにはしない）。
     */
    public const HISTORY_RUN_LIMIT = 10;

    /** 断層とみなす、隣どうしの単勝の比（下側 ÷ 上側）の下限 */
    private const GAP_WIN_RATIO_MIN = 2.0;

    /** オッズを取る時点（発走の何分前か）。新しい順 */
    private const SLOTS = [6, 9, 12, 15, 18, 21];

    /**
     * @param  string $raceId 例 "20261129-5-08-8-1"
     * @return array<string,mixed> ok / reason / race（今回の条件）/ yellow（黄色の計算結果）/ horses（馬番 => 材料）
     */
    // public static function buildForRace(string $raceId): array   // 旧（〜12/3 夕方）
    // @ANCHOR-20261203-MEDIUM-HISTORY-MERGE  $legacyHistory=true は、直す前（出馬表の履歴だけ）の集計。検証の比べ合いにだけ使う
    // public static function buildForRace(string $raceId, bool $legacyHistory = false): array   // 旧（12/3 18:05〜夜）
    // @ANCHOR-20261203-MEDIUM-HISTORY-STRICT  $historyMode：'strict'＝今の本番／'loose'＝12/3 18:05 の版／'legacy'（または true）＝出馬表の履歴だけ。
    //   'strict' 以外は検証の比べ合いにだけ使う。$withRuns=true で、各馬に使った過去走（history_runs）も付ける（確かめ用）
    public static function buildForRace(string $raceId, $historyMode = 'strict', bool $withRuns = false): array
    {
        $historyMode   = ($historyMode === true) ? 'legacy' : (($historyMode === false) ? 'strict' : (string) $historyMode);
        $legacyHistory = ($historyMode === 'legacy');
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
            // ->first(['id', 'frozen_rank', 'common_json', 'anchor_at']);   // 旧（〜12/3）
            ->first(['id', 'frozen_rank', 'common_json', 'anchor_at', 'created_at']);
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
        // @ANCHOR-20261206-MEDIUM-NAME-FROM-ENTRIES  開催当日は summary がまだ無いので、出馬表（t_horse_odds_finder_horses）から馬名を読む
        //   summary は毎晩 20:10 に作られるため、開催当日は空。馬名が分からないと全頭の過去走が「no_name」になり、
        //   ミディアムが1頭も選べなかった（12/5・12/6 の全レース。12/5 よっしーさんのご確認で発覚）。
        //   出馬表は土曜の洗い替えで消えるが、その頃には summary ができているので、summary を先に読み、足りない馬だけ出馬表で補う。
        $nameFromEntries = DB::table('t_horse_odds_finder_horses')
            ->where('date', $date)->where('kaisuu', $kaisuu)->where('basho', $basho)->where('day', $day)->where('race', $race)
            ->pluck('name', 'num')
            ->all();
        foreach ($nameFromEntries as $no => $entryName) {
            if ((!isset($nameByHorse[$no]) || $nameByHorse[$no] === '') && is_string($entryName) && trim($entryName) !== '') {
                $nameByHorse[$no] = trim($entryName);
            }
        }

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
        // @ANCHOR-20261203-MEDIUM-HISTORY-MERGE  よっしーさん 12/3 夕方：出馬表の履歴だけでは直近10実走がそろわない馬がいた
        //   （出馬表の履歴は 2026年7月から貯め始めた「出馬表に載る直近4走」の積み重ねで、古い走が無い）。
        //   → JRA の公式の着順の記録（2023年1月〜）と合わせて、直近10実走を作る。そろったと確かめられない馬は、実績の比べ合いだけ保留。
        $names = array_values(array_filter(array_column($horses, 'horse_name'), fn ($n) => $n !== null && $n !== ''));
        if (!$legacyHistory) {
            // $merged = self::mergedHistory($names, $date);   // 旧（12/3 18:05〜夜）
            // @ANCHOR-20261203-MEDIUM-HISTORY-STRICT  凍結した時刻より後に入った出馬表の履歴は使わない（当時使えた記録だけ）
            $merged = self::mergedHistory($names, $date, [
                'strict'    => ($historyMode === 'strict'),
                'frozen_at' => (string) ($snapshot->created_at ?? $snapshot->anchor_at ?? ''),
                'race_name' => (string) ($result['race']['race_name'] ?? ''),
            ]);
            $result['history_stats'] = self::$lastHistoryStats;
            foreach ($horses as $horseNo => $horse) {
                $name = $horse['horse_name'];
                if ($name === null || $name === '') {
                    $horses[$horseNo] += self::recordMaterial(null, $result['race']);
                    $horses[$horseNo]['history_link'] = ['status' => 'no_name', 'reason' => '馬名が分からない', 'runs_used' => 0];
                    continue;
                }
                $entry = $merged[$name];
                $hold  = !in_array($entry['link']['status'], ['confirmed', 'confirmed_career', 'first_run'], true);
                $horses[$horseNo] += self::recordMaterial($entry['runs'], $result['race'], $hold);
                $horses[$horseNo]['history_link'] = $entry['link'];
                if ($withRuns) {
                    $horses[$horseNo]['history_runs'] = $entry['runs'];
                }
            }
        } else {
            // ↓ 直す前（12/3 16:00 に入れた形。出馬表の履歴だけ）。検証の比べ合い用に残す
            $historyByName = [];
            if ($names !== []) {
                $rows = DB::table('t_horse_odds_finder_shutsuba_history')
                    ->whereIn('name', $names)
                    ->where('date', '<', $date)
                    ->orderBy('date', 'desc')
                    ->orderBy('id', 'desc')
                    // ->get(['name', 'date', 'race_name', 'grade', 'finishing_position', 'dist', 'fin_time_diff']);   // 旧（〜12/3）
                    ->get(['name', 'date', 'basho', 'race', 'race_name', 'grade', 'finishing_position', 'dist', 'fin_time_diff']);
                foreach ($rows as $row) {
                    $historyByName[(string) $row->name][] = self::normalizeRun($row);
                }
            }
            // foreach ($horses as $horseNo => $horse) {
            //     $runs = $horse['horse_name'] !== null ? ($historyByName[$horse['horse_name']] ?? []) : null;
            //     $horses[$horseNo] += self::recordMaterial($runs, $result['race']);
            // }   // 旧（〜12/3）
            // @ANCHOR-20261203-MEDIUM-HISTORY-LINK  先に「直近10実走」を取り、そのあと同じ馬かを確かめてから数える
            foreach ($historyByName as $name => $runs) {
                $runs = array_values(array_filter($runs, fn ($run) => $run['is_run_row']));
                $historyByName[$name] = array_slice($runs, 0, self::HISTORY_RUN_LIMIT);
            }
            $links = self::confirmHistoryLinks($historyByName);
            foreach ($horses as $horseNo => $horse) {
                $name = $horse['horse_name'];
                $runs = $name !== null ? ($historyByName[$name] ?? []) : null;
                $link = ($name === null) ? ['status' => 'no_name', 'checked' => 0, 'confirmed' => 0, 'conflicts' => []]
                    : ($links[$name] ?? ['status' => 'no_history', 'checked' => 0, 'confirmed' => 0, 'conflicts' => []]);
                // 同じ馬と確かめられないときは、実績を「不明」にする（履歴を引けないときと同じ扱い）
                $useRuns = ($link['status'] === 'confirmed' || $link['status'] === 'no_history') ? $runs : null;
                $horses[$horseNo] += self::recordMaterial($useRuns, $result['race']);
                $horses[$horseNo]['history_link'] = $link;
            }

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
        // @ANCHOR-20261203-MEDIUM-RACE-CLASS  races の条件の欄が空のとき（11/30 までのレースは全部空）、払戻の表の条件の欄を見る（レースのあとにしか無い）
        //   → 20261203 夜 やめた（よっしーさん：今回のレースのクラスは、発走6分前までに取れた出馬表などの記録だけで決める。
        //      払戻の記録はレースのあとにしか入らないので使わない。分からなければ同級の比べ合いだけ保留）@ANCHOR-20261203-MEDIUM-HISTORY-STRICT
        // if ($class === null) {
        //     $payoutCondition = DB::table('t_horse_odds_finder_race_result_payout')
        //         ->where('date', $date)->where('kaisuu', $kaisuu)->where('basho_code', $basho)->where('day', $day)->where('race', $race)
        //         ->value('race_condition');
        //     $class  = self::raceClass((string) ($payoutCondition ?? ''), (string) ($row->grade ?? ''));
        //     $source = $class !== null ? 'payout_race_condition' : null;
        // }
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
            'basho'      => (string) ($row->basho ?? ''),   // 20261203 同じ馬かを確かめるため（@ANCHOR-20261203-MEDIUM-HISTORY-LINK）
            'race_no'    => is_numeric($row->race ?? null) ? (int) $row->race : null,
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

    /** @ANCHOR-20261203-MEDIUM-HISTORY-STRICT  直前の mergedHistory の集計（凍結より後に入っていて使わなかった出馬表の履歴の行数・頭数） */
    public static array $lastHistoryStats = ['entry_rows_after_freeze' => 0, 'horses_with_rows_after_freeze' => 0];

    /** 公式の記録が欠けているレース日（日付 => 競馬場の名前）。1回だけ読む */
    private static ?array $holeDaysCache = null;

    /**
     * @ANCHOR-20261203-MEDIUM-HISTORY-STRICT  公式の着順の記録で、その日・その場のレースが12そろっていない日を返す。
     *   そろっていない日は、この馬がその欠けたレースを走っていたかもしれないので、公式の記録だけで「直近10走」と決められない。
     */
    private static function officialHoleDays(): array
    {
        if (self::$holeDaysCache === null) {
            $rows = DB::table('t_horse_odds_finder_race_result_history')
                ->selectRaw('date, basho, COUNT(DISTINCT race) AS race_count')
                ->groupBy('date', 'basho')
                ->havingRaw('COUNT(DISTINCT race) < 12')
                ->get();
            $days = [];
            foreach ($rows as $r) {
                $days[substr((string) $r->date, 0, 10)][] = (string) $r->basho;
            }
            ksort($days);
            self::$holeDaysCache = $days;
        }
        return self::$holeDaysCache;
    }

    /**
     * 20261204 確かめ用：その馬の出馬表の履歴の「最初の回」（いちばん早く取り込んだ日）に載っていた行を1行の文字にする。
     * 行が無ければ「出馬表の履歴なし」。
     */
    public static function firstSheetRows(string $name, string $date): string
    {
        $rows = DB::table('t_horse_odds_finder_shutsuba_history')
            ->where('name', $name)->where('date', '<', $date)
            ->orderBy('created_at')->orderBy('date', 'desc')
            ->get(['date', 'basho', 'race', 'race_name', 'dist', 'finishing_position', 'created_at']);
        if (count($rows) === 0) {
            return '出馬表の履歴なし';
        }
        $firstDay = substr((string) $rows[0]->created_at, 0, 10);
        $parts = [];
        foreach ($rows as $r) {
            if (substr((string) $r->created_at, 0, 10) !== $firstDay) {
                continue;
            }
            $parts[] = substr((string) $r->date, 0, 10) . ' ' . $r->basho . ($r->race ?? '') . 'R ' . $r->race_name . ' ' . $r->dist . ' ' . ($r->finishing_position ?? '?') . '着';
        }
        return "最初の回（{$firstDay} 取り込み）" . count($parts) . '行：' . implode(' / ', $parts);
    }

    /** JRA の競馬場（出馬表の履歴の basho と、公式の記録の basho は同じ書き方） */
    private const JRA_VENUES = ['札幌', '函館', '福島', '新潟', '東京', '中山', '中京', '京都', '阪神', '小倉'];

    /** 出馬表に載る過去走の数（これより少ない行しか無かった馬は、その時点の全走が載っていた） */
    private const ENTRY_SHEET_RUNS = 4;

    /**
     * @ANCHOR-20261203-MEDIUM-HISTORY-MERGE  馬名ごとに、直近10実走を作る。
     *
     * 【使う記録】
     *   A. JRA の公式の着順の記録 t_horse_odds_finder_race_result_history（2023-01-05〜。JRA の走だけ。取消・除外は実走に数えない）
     *      芝／ダート・距離・条件は t_horse_odds_finder_race_result_payout から（同じ日・場・レース番号）。
     *   B. 出馬表の履歴 t_horse_odds_finder_shutsuba_history（2026年7月〜。出馬表に載った直近4走の積み重ね。地方・海外の走も入る）
     *   同じ日の走が A・B の両方にあれば、場・着順が同じことを確かめて1走にまとめる（着差は B から）。
     *
     * 【そろったと確かめられる場合】（status）
     *   first_run        … A・B とも 0 走（初出走）
     *   confirmed        … 直近10実走がそろった
     *   confirmed_career … 通算10走未満と確かめられた（B の最初の回が4走未満＝その時点の全走／いちばん古い走が新馬戦）
     * 【保留】（実績の比べ合いだけ使わない）
     *   hold_incomplete  … 10走に足りず、初出走の走まで確かめられない／地方・海外の走がある馬で、B より古い期間が要る（古い地方・海外は確かめられない）
     *   hold_conflict    … A と B が食い違う（同じ馬名の別の馬かもしれない）
     *
     * @param  string[] $names
     * @return array<string,array{runs:array<int,array<string,mixed>>,link:array<string,mixed>}>
     */
    // public static function mergedHistory(array $names, string $date): array   // 旧（12/3 18:05〜夜）
    public static function mergedHistory(array $names, string $date, array $options = []): array
    {
        // @ANCHOR-20261203-MEDIUM-HISTORY-STRICT  よっしーさん 12/3 夜の確認を受けて、確かめを厳しくした（strict）。
        //   ・凍結した時刻より後に入った出馬表の履歴は使わない
        //   ・公式の記録だけで足す期間に、こちらの公式の記録が欠けているレース日（その場の12レースがそろっていない日）が重なる馬は保留
        //   ・出馬表の履歴の途中に抜けがある馬（その期間に、出馬表に無い公式の走がある）は、出馬表が続いているとはみなさない
        //   ・初出走は、新馬戦か、同じレースのほかの馬の出馬表が届いているときだけ確定
        $strict   = (bool) ($options['strict'] ?? true);
        $frozenAt = (string) ($options['frozen_at'] ?? '');
        $raceName = (string) ($options['race_name'] ?? '');
        $isDebutRace = str_contains($raceName, '新馬') || str_contains($raceName, 'メイクデビュー');
        self::$lastHistoryStats = ['entry_rows_after_freeze' => 0, 'horses_with_rows_after_freeze' => 0];
        $out = [];
        foreach ($names as $name) {
            $out[$name] = ['runs' => [], 'link' => ['status' => 'first_run', 'reason' => '公式の記録・出馬表の履歴とも 0 走', 'runs_used' => 0,
                'both' => 0, 'official_only' => 0, 'entry_only' => 0, 'known_runs' => 0, 'conflicts' => [], 'basis' => 'FIRST_RUN']];
        }
        if ($names === []) {
            return $out;
        }

        // ── B. 出馬表の履歴
        $entryRows = DB::table('t_horse_odds_finder_shutsuba_history')
            ->whereIn('name', $names)
            ->where('date', '<', $date)
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc')
            ->get(['name', 'date', 'basho', 'race', 'race_name', 'grade', 'finishing_position', 'dist', 'fin_time_diff', 'created_at']);
        $entryByName = [];
        $lateNames   = [];
        $sheetSeen   = false;   // このレースの馬の出馬表が、前の3日のうちに届いているか
        $sheetFrom   = date('Y-m-d', strtotime($date . ' -3 days'));
        foreach ($entryRows as $row) {
            if ($strict && $frozenAt !== '' && (string) $row->created_at >= $frozenAt) {
                self::$lastHistoryStats['entry_rows_after_freeze']++;
                $lateNames[(string) $row->name] = true;
                continue;   // 凍結より後に入った行（当時は使えなかった）
            }
            if (substr((string) $row->created_at, 0, 10) >= $sheetFrom) {
                $sheetSeen = true;
            }
            $run = self::normalizeRun($row);
            $run['created_day'] = substr((string) $row->created_at, 0, 10);
            $entryByName[(string) $row->name][] = $run;
        }

        // ── A. 公式の着順の記録
        $officialRows = DB::table('t_horse_odds_finder_race_result_history')
            ->whereIn('name', $names)
            ->where('date', '<', $date)
            ->get(['name', 'date', 'basho', 'basho_code', 'race', 'race_name', 'finishing_position', 'finishing_status']);
        $officialByName = [];
        $dates = [];
        foreach ($officialRows as $row) {
            $day = substr((string) $row->date, 0, 10);
            $officialByName[(string) $row->name][$day] = $row;
            $dates[$day] = true;
        }
        foreach ($entryByName as $runs) {
            foreach ($runs as $run) {
                $dates[$run['date']] = true;
            }
        }
        // レースの条件（芝／ダート・距離・条件の欄）と、こちらに記録があるレース
        $condition = [];
        $raceKnown = [];
        if ($dates !== []) {
            $rows = DB::table('t_horse_odds_finder_race_result_payout')
                ->whereIn('date', array_keys($dates))
                ->get(['date', 'basho_code', 'race', 'race_name', 'grade', 'race_condition', 'course', 'dist']);
            foreach ($rows as $r) {
                $condition[substr((string) $r->date, 0, 10) . '|' . (string) $r->basho_code . '|' . (int) $r->race] = $r;
            }
            $rows = DB::table('t_horse_odds_finder_race_result_history')
                ->whereIn('date', array_keys($dates))
                ->distinct()
                ->get(['date', 'basho', 'race']);
            foreach ($rows as $r) {
                $raceKnown[substr((string) $r->date, 0, 10) . '|' . (string) $r->basho . '|' . (int) $r->race] = true;
            }
        }

        self::$lastHistoryStats['horses_with_rows_after_freeze'] = count($lateNames);
        $holeDays = $strict ? self::officialHoleDays() : [];
        foreach ($names as $name) {
            $entryAll  = $entryByName[$name] ?? [];
            $entryRuns = array_values(array_filter($entryAll, fn ($run) => $run['is_run_row']));
            $official  = $officialByName[$name] ?? [];
            $conflicts = [];
            $byDay     = [];

            foreach ($official as $day => $row) {
                $status = (string) ($row->finishing_status ?? '');
                if ($status === '取消' || $status === '除外') {
                    $byDay[$day] = null;   // 出走していない（実走に数えない）
                    continue;
                }
                $c = $condition[$day . '|' . (string) $row->basho_code . '|' . (int) $row->race] ?? null;
                $course  = (string) ($c->course ?? '');
                $class   = $c !== null ? self::raceClass((string) ($c->race_condition ?? ''), (string) ($c->grade ?? '')) : null;
                if ($class === null) {
                    $class = self::raceClass((string) ($c->race_name ?? $row->race_name ?? ''), (string) ($c->grade ?? ''));
                }
                $position = is_numeric($row->finishing_position) ? (int) $row->finishing_position : null;
                $byDay[$day] = [
                    'date'       => $day,
                    'basho'      => (string) $row->basho,
                    'race_no'    => (int) $row->race,
                    'race_name'  => (string) ($row->race_name ?? ''),
                    'surface'    => $course === '芝' ? 'turf' : ($course === 'ダート' ? 'dirt' : null),
                    'distance'   => ($c !== null && is_numeric($c->dist ?? null)) ? (int) $c->dist : null,
                    'race_class' => $class,
                    'position'   => ($position !== null && $position >= 1 && $position <= 18) ? $position : null,
                    'time_diff'  => null,
                    'is_run_row' => true,
                    'source'     => 'official_only',
                ];
            }

            $nonJra = count($entryAll) !== count($entryRuns);   // 「JRAへ転入」などの行がある
            foreach ($entryRuns as $run) {
                $day   = $run['date'];
                $isJra = in_array($run['basho'], self::JRA_VENUES, true);
                if (array_key_exists($day, $byDay)) {
                    $o = $byDay[$day];
                    if ($o === null) {
                        if ($run['position'] !== null) {
                            $conflicts[] = "{$day} 公式は取消・除外、出馬表の履歴は {$run['position']}着";
                        }
                        continue;
                    }
                    if ($o['basho'] !== $run['basho'] || ($o['position'] !== null && $run['position'] !== null && $o['position'] !== $run['position'])) {
                        $conflicts[] = "{$day} 公式 {$o['basho']}{$o['race_no']}R {$o['position']}着・出馬表の履歴 {$run['basho']}{$run['race_no']}R {$run['position']}着";
                        continue;
                    }
                    // 1走にまとめる（着差は出馬表の履歴から。条件・クラスは公式に無いときだけ補う）
                    $o['time_diff']  = $run['time_diff'];
                    $o['surface']    = $o['surface'] ?? $run['surface'];
                    $o['distance']   = $o['distance'] ?? $run['distance'];
                    $o['race_class'] = $o['race_class'] ?? $run['race_class'];
                    $o['position']   = $o['position'] ?? $run['position'];
                    $o['source']     = 'both';
                    $byDay[$day]     = $o;
                    continue;
                }
                if ($isJra && $run['race_no'] !== null && isset($raceKnown[$day . '|' . $run['basho'] . '|' . $run['race_no']])) {
                    $conflicts[] = "{$day} {$run['basho']}{$run['race_no']}R の公式の記録に、この馬名が無い";
                    continue;
                }
                if (!$isJra) {
                    $nonJra = true;
                }
                unset($run['created_day']);
                $run['source'] = 'entry_only';   // 地方・海外、またはこちらの公式の記録が欠けているレース
                $byDay[$day]   = $run;
            }

            $runs = array_values(array_filter($byDay, fn ($run) => $run !== null));
            usort($runs, fn ($x, $y) => strcmp($y['date'], $x['date']));
            $known = count($runs);
            $top   = array_slice($runs, 0, self::HISTORY_RUN_LIMIT);

            // 出馬表の履歴が切れ目なく続いている期間（いちばん古い行の日より後）
            $entryOldest = $entryRuns === [] ? null : min(array_column($entryRuns, 'date'));
            $covered     = $entryOldest === null ? 0 : count(array_filter($runs, fn ($run) => $run['date'] >= $entryOldest));
            // 出馬表の履歴の最初の回が4走未満 → その時点の全走が載っていた（＝通算の走数が分かる）
            $firstBatchSmall = false;
            if ($entryAll !== [] && count($entryAll) < self::HISTORY_RUN_LIMIT) {
                $firstDay = min(array_column($entryAll, 'created_day'));
                $firstBatchSmall = count(array_filter($entryAll, fn ($run) => $run['created_day'] === $firstDay)) < self::ENTRY_SHEET_RUNS;
            }
            $olderOfficial = $entryOldest === null ? 0 : count(array_filter($runs, fn ($run) => $run['date'] < $entryOldest));
            $oldest        = $runs === [] ? null : $runs[$known - 1];
            $debutKnown    = $oldest !== null && $oldest['source'] !== 'entry_only'
                && (str_contains($oldest['race_name'], '新馬') || str_contains($oldest['race_name'], 'メイクデビュー'));

            $basis = null;
            if ($strict) {
                // 出馬表の履歴の途中に抜けがあるか（出馬表が続いているはずの期間に、出馬表に無い公式の走がある）
                $chainBroken = $entryOldest !== null
                    && count(array_filter($runs, fn ($run) => $run['source'] === 'official_only' && $run['date'] > $entryOldest)) > 0;
                $knownDays = array_fill_keys(array_column($runs, 'date'), true);
                // 公式の記録だけに頼る期間 [$from, $to) に、公式の記録が欠けているレース日があるか（この馬が走った日は除く）
                $holesIn = function (string $from, string $to) use ($holeDays, $knownDays): array {
                    $found = [];
                    foreach ($holeDays as $day => $venues) {
                        if ($day >= $from && $day < $to && !isset($knownDays[$day])) {
                            $found[] = $day . ' ' . implode('・', $venues);
                        }
                    }
                    return $found;
                };
                if ($conflicts !== []) {
                    [$status, $reason, $basis] = ['hold_conflict', '公式の記録と出馬表の履歴が食い違う', 'HOLD_CONFLICT'];
                } elseif ($firstBatchSmall && $olderOfficial > 0) {
                    [$status, $reason, $basis] = ['hold_conflict', '出馬表では全走が載っていたはずなのに、それより古い公式の記録がある（同じ馬名の別の馬かもしれない）', 'HOLD_CONFLICT'];
                } elseif ($known === 0) {
                    if ($isDebutRace) {
                        [$status, $reason, $basis] = ['first_run', '今回が新馬戦で、公式の記録・出馬表の履歴とも 0 走', 'FIRST_DEBUT_RACE'];
                    // } elseif ($sheetSeen) {
                    //     [$status, $reason, $basis] = ['first_run', '同じレースのほかの馬の出馬表は届いていて、この馬は公式の記録・出馬表の履歴とも 0 走', 'FIRST_EMPTY_SHEET_SEEN'];   // 旧（12/3 21:00〜12/4）
                    // 20261204 よっしーさん：新馬戦以外で記録が両方空なだけでは、その馬自身の通算0戦の裏付けにならない → 保留
                    } elseif ($sheetSeen) {
                        [$status, $reason, $basis] = ['hold_incomplete', '新馬戦以外で、公式の記録・出馬表の履歴とも 0 走。その馬自身が初出走だと確かめる記録が無い', 'HOLD_EMPTY_NOT_DEBUT'];
                    } else {
                        [$status, $reason, $basis] = ['hold_incomplete', 'このレースの出馬表の履歴が届いておらず、初出走かどうか確かめられない', 'HOLD_NO_SHEET'];
                    }
                } elseif (!$chainBroken && $covered >= self::HISTORY_RUN_LIMIT) {
                    [$status, $reason, $basis] = ['confirmed', '出馬表の履歴が続いている期間だけで直近10実走がそろう', 'ENTRY_10'];
                } elseif (!$chainBroken && $firstBatchSmall) {
                    $oldestIsDebut = $oldest !== null && (str_contains($oldest['race_name'], '新馬') || str_contains($oldest['race_name'], 'メイクデビュー'));
                    [$status, $reason, $basis] = ['confirmed_career', "出馬表の最初の回に全走が載っていた（通算 {$known} 走）", $oldestIsDebut ? 'CAREER_FIRST_SHEET_DEBUT' : 'CAREER_FIRST_SHEET'];
                } elseif ($nonJra) {
                    [$status, $reason, $basis] = ['hold_incomplete', '地方・海外の走がある馬で、出馬表の履歴より古い期間の地方・海外の走を確かめられない', 'HOLD_NON_JRA'];
                } elseif ($known < self::HISTORY_RUN_LIMIT && !$debutKnown) {
                    [$status, $reason, $basis] = ['hold_incomplete', "分かる走は {$known} 走で、初出走の走まで確かめられない", 'HOLD_NO_DEBUT'];
                } else {
                    $from  = $known >= self::HISTORY_RUN_LIMIT ? $top[self::HISTORY_RUN_LIMIT - 1]['date'] : $oldest['date'];
                    $to    = ($chainBroken || $entryOldest === null) ? $date : $entryOldest;
                    $holes = $holesIn($from, $to);
                    if ($holes !== []) {
                        [$status, $reason, $basis] = ['hold_incomplete', '公式の記録だけで足す期間に、こちらの公式の記録が欠けているレース日がある（' . $holes[0] . (count($holes) > 1 ? ' ほか' . (count($holes) - 1) . '日' : '') . '）', 'HOLD_MISSING_RACE'];
                    } elseif ($known >= self::HISTORY_RUN_LIMIT) {
                        [$status, $reason, $basis] = ['confirmed', '出馬表の履歴より古い分を公式の記録で足して、直近10実走がそろう（地方・海外の走の兆しなし・公式の欠けと重ならない）', 'OFFICIAL_FILL_10'];
                    } else {
                        [$status, $reason, $basis] = ['confirmed_career', "いちばん古い走が新馬戦（通算 {$known} 走。公式の欠けと重ならない）", 'CAREER_DEBUT'];
                    }
                }
            } else {
                // ↓ 12/3 18:05 の版（検証の比べ合い用に残す）
                if ($conflicts !== []) {
                    [$status, $reason] = ['hold_conflict', '公式の記録と出馬表の履歴が食い違う'];
                } elseif ($firstBatchSmall && $olderOfficial > 0) {
                    [$status, $reason] = ['hold_conflict', '出馬表では全走が載っていたはずなのに、それより古い公式の記録がある（同じ馬名の別の馬かもしれない）'];
                } elseif ($known === 0) {
                    [$status, $reason] = ['first_run', '公式の記録・出馬表の履歴とも 0 走'];
                } elseif ($covered >= self::HISTORY_RUN_LIMIT) {
                    [$status, $reason] = ['confirmed', '出馬表の履歴が続いている期間だけで直近10実走がそろう'];
                } elseif ($firstBatchSmall) {
                    [$status, $reason] = ['confirmed_career', "出馬表の最初の回に全走が載っていた（通算 {$known} 走）"];
                } elseif ($nonJra) {
                    [$status, $reason] = ['hold_incomplete', '地方・海外の走がある馬で、出馬表の履歴より古い期間の地方・海外の走を確かめられない'];
                } elseif ($known >= self::HISTORY_RUN_LIMIT) {
                    [$status, $reason] = ['confirmed', '出馬表の履歴より古い分を公式の記録で足して、直近10実走がそろう'];
                } elseif ($debutKnown) {
                    [$status, $reason] = ['confirmed_career', "いちばん古い走が新馬戦（通算 {$known} 走）"];
                } else {
                    [$status, $reason] = ['hold_incomplete', "分かる走は {$known} 走で、初出走の走まで確かめられない"];
                }

            }

            $count = fn (string $source) => count(array_filter($top, fn ($run) => $run['source'] === $source));
            $out[$name] = ['runs' => $top, 'link' => [
                'status' => $status, 'reason' => $reason, 'runs_used' => count($top), 'known_runs' => $known,
                'both' => $count('both'), 'official_only' => $count('official_only'), 'entry_only' => $count('entry_only'),
                'conflicts' => $conflicts, 'basis' => $basis ?? ('LOOSE_' . strtoupper($status)),
            ]];
        }
        return $out;
    }

    /**
     * @ANCHOR-20261203-MEDIUM-HISTORY-LINK  馬名ごとに、使う過去走が JRA の公式の着順の記録と合うかを確かめる。
     * @param  array<string,array<int,array<string,mixed>>> $historyByName 馬名 => 直近10実走（新しい順）
     * @return array<string,array<string,mixed>> 馬名 => status（confirmed / unconfirmed / conflict / no_history）・照らせた数・合った数・食い違い
     */
    private static function confirmHistoryLinks(array $historyByName): array
    {
        $links = [];
        $dates = [];
        foreach ($historyByName as $runs) {
            foreach ($runs as $run) {
                $dates[$run['date']] = true;
            }
        }
        // そのレースの記録があるか（場・レース番号ごと）と、その中の馬名 => 着順
        $raceRows = [];
        if ($dates !== []) {
            // こちらに記録があるレース（日・場・レース番号）
            $races = DB::table('t_horse_odds_finder_race_result_history')
                ->whereIn('date', array_keys($dates))
                ->distinct()
                ->get(['date', 'basho', 'race']);
            foreach ($races as $r) {
                $raceRows[substr((string) $r->date, 0, 10) . '|' . (string) $r->basho . '|' . (int) $r->race] = [];
            }
            // その中の、今回の出走馬の馬名と着順
            $rows = DB::table('t_horse_odds_finder_race_result_history')
                ->whereIn('date', array_keys($dates))
                ->whereIn('name', array_keys($historyByName))
                ->get(['date', 'basho', 'race', 'name', 'finishing_position']);
            foreach ($rows as $r) {
                $key = substr((string) $r->date, 0, 10) . '|' . (string) $r->basho . '|' . (int) $r->race;
                $raceRows[$key][(string) $r->name] = is_numeric($r->finishing_position) ? (int) $r->finishing_position : null;
            }
        }
        foreach ($historyByName as $name => $runs) {
            if ($runs === []) {
                $links[$name] = ['status' => 'no_history', 'checked' => 0, 'confirmed' => 0, 'conflicts' => []];
                continue;
            }
            $checked = 0;
            $confirmed = 0;
            $conflicts = [];
            foreach ($runs as $run) {
                $key = $run['date'] . '|' . $run['basho'] . '|' . (int) $run['race_no'];
                if ($run['race_no'] === null || !isset($raceRows[$key])) {
                    continue;   // 地方・海外・こちらの記録が欠けている日 → 照らせない（食い違いにはしない）
                }
                $checked++;
                if (!array_key_exists($name, $raceRows[$key])) {
                    $conflicts[] = "{$run['date']} {$run['basho']}{$run['race_no']}R に馬名が無い";
                    continue;
                }
                $official = $raceRows[$key][$name];
                if ($run['position'] !== null && $official !== null && $official !== $run['position']) {
                    $conflicts[] = "{$run['date']} {$run['basho']}{$run['race_no']}R の着順が違う（履歴 {$run['position']}着・公式 {$official}着）";
                    continue;
                }
                $confirmed++;
            }
            $status = ($conflicts !== []) ? 'conflict' : (($confirmed > 0) ? 'confirmed' : 'unconfirmed');
            $links[$name] = ['status' => $status, 'checked' => $checked, 'confirmed' => $confirmed, 'conflicts' => $conflicts];
        }
        return $links;
    }

    /**
     * 実績・前走・復帰の材料を作る。$runs は新しい順（null＝馬名が分からず履歴を引けない）。
     */
    // private static function recordMaterial(?array $runs, array $race): array   // 旧（〜12/3 夕方）
    // @ANCHOR-20261203-MEDIUM-HISTORY-MERGE  $hold=true：直近10実走がそろったと確かめられない馬。同条件の数（n・k・c）と復帰（r・h）は不明のまま、前走だけ入れる
    private static function recordMaterial(?array $runs, array $race, bool $hold = false): array
    {
        $material = [
            'history_run_count'   => null,   // 履歴にある出走の数（直近最大10走）。同じ馬と確かめられないときも null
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
        $material['history_run_count'] = $hold ? null : count($runs);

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

        if ($hold) {
            // 前走は分かっているので、前走の着差の比べ合いだけは使える。件数は不明（null）のまま返す
            $last = $runs[0] ?? null;
            // 20261203 夜：いちばん新しい走が「公式だけ」（前の晩の出馬表に載っていない走）のときは、それが本当に前走か確かめられないので使わない
            if ($last !== null && ($last['source'] ?? '') === 'official_only') {
                $last = null;
            }
            $material['history_run_count'] = null;
            $material['last_run'] = $last;
            if ($last !== null && ($same[0] ?? null) === true && $class !== null && $last['race_class'] === $class && $last['time_diff'] !== null) {
                $material['last_run_time_diff_comparable'] = $last['time_diff'];
            }
            return $material;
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
