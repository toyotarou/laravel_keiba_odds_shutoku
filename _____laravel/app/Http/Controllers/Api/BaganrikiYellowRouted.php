<?php
namespace App\Http\Controllers\Api;

/**
 * プレミア第24稿（黄色期待値数・強化版）の黄色の資料 yellow_expected_v2 を作る・確かめる。
 * @ANCHOR-20261206-R24-YELLOW-ROUTED
 *
 * 根拠：「馬眼力_プレミア_黄色期待値数強化版_第24稿_20261201.txt」の
 *       【黄色期待値数の計算と凍結入力　Laravel側の仕様】1〜4。
 *
 *   ・方式はレースと人気帯で決まる。N＝発走6分前に凍結した出走頭数。
 *       14≦N≦18 のA帯（1〜6番人気）  … CAL_3IN_14_18（強化スコア。画面での呼び名は「馬眼力指数」）
 *       それ以外（B帯・D帯、N≦13 の全帯）… SCREEN_MEDIAN（今までの画面と同じ黄色＝ 画面の中央値 ÷ 6分前単勝）
 *   ・各帯の READY の馬を、丸める前の値の大きい順に並べる。a〜b 位を同じ値で占める馬は rank_x2 ＝ a＋b。
 *   ・AI へ送るのは、方式・件数・馬ごとの順位（rank_x2）だけ。計算のもと（M・p・O・計算値）は監査用に別に返す。
 *   ・この部品は計算だけをする（DB を読まない・書かない）。今の本番の版（E5専用版）からは呼ばれない。
 *
 *   PHP 8.0 で動く書き方にしてある（123 の artisan が 8.0 のため）。
 */
final class BaganrikiYellowRouted
{
    public const BASIS = 'PREMIUM_YELLOW_ROUTED_6M_V2';
    public const METHOD_CALIBRATED = 'CAL_3IN_14_18';
    public const METHOD_SCREEN = 'SCREEN_MEDIAN';
    public const BANDS = ['A', 'B', 'D'];
    /** 基礎点の満点（7項目） */
    public const SCORE_CAP = 86;

    /** 係数の版（表・β を変えたら必ず変える） */
    public const COEFFICIENT_VERSION = 'CAL_3IN_14_18_20260926_27_N391_V1';
    public const BETA = 1.102903301455;
    /**
     * 固定表：人気 → [M＝同じ人気の過去6分前単勝の中央値（十進の文字列）, p の分子, p の分母]。
     * 学習期間は2026年9月26・27日、14〜18頭立て25レース・実出走391頭。この版で計算に使うのは1〜6番人気だけ。
     */
    public const CALIBRATED_TABLE = [
        1 => ['3.20', 31, 52],
        2 => ['4.60', 21, 52],
        3 => ['6.30', 19, 52],
        4 => ['8.40', 15, 52],
        5 => ['10.90', 11, 51],
        6 => ['14.30', 11, 51],
    ];
    /**
     * @ANCHOR-20261214-BANDS621  第6.2.1版：全頭数・全帯で同じ式（CAL_3IN_ALL_V6）。表は1〜18番人気（M・p は第24稿を継承、β も同じ）。
     *   表を作ったのは14〜18頭立て25レース。13頭以下にも同じ係数をそのまま使う（仕様書 2.2）。17・18番人気のもとの標本は各2頭。
     */
    public const METHOD_ALL = 'CAL_3IN_ALL_V6';
    public const COEFFICIENT_VERSION_ALL = 'CAL_3IN_ALL_V6_TABLE_RANK1_18_FROM_R24_V1';
    public const ALL_TABLE = [
        1 => ['3.20', 31, 52],   2 => ['4.60', 21, 52],   3 => ['6.30', 19, 52],
        4 => ['8.40', 15, 52],   5 => ['10.90', 11, 51],  6 => ['14.30', 11, 51],
        7 => ['16.30', 5, 26],   8 => ['20.20', 5, 26],   9 => ['24.90', 5, 26],
        10 => ['29.30', 5, 26],  11 => ['38.00', 5, 52],  12 => ['55.10', 11, 156],
        13 => ['71.40', 11, 156], 14 => ['81.00', 11, 156], 15 => ['118.75', 1, 23],
        16 => ['146.05', 1, 23], 17 => ['153.55', 1, 23], 18 => ['197.20', 1, 23],
    ];
    public const REFERENCE = 'REF';
    /** 参考上位として別に記録する頭数（全体順位の上から。選出には使わない） */
    public const REFERENCE_TOP = 6;

    /** p が違う2頭の大小を浮動小数で比べるとき、これより近い差は「決められない」として帯ごと使わない */
    private const LOGIT_TIE_GUARD = 1e-9;

    /** レースの頭数と帯から、黄色の方式を決める（適格馬の数や枠の数では変えない） */
    public static function methodFor(int $frozenCount, string $band): string
    {
        return ($band === 'A' && $frozenCount >= 14 && $frozenCount <= 18) ? self::METHOD_CALIBRATED : self::METHOD_SCREEN;
    }

    /** 固定表と β の指紋（監査用。表を書き換えたら変わる） */
    // public static function coefficientDigest(): string
    // {
    //     return hash('sha256', json_encode([self::COEFFICIENT_VERSION, sprintf('%.12F', self::BETA), self::CALIBRATED_TABLE]));
    // }   // 旧（〜20261214）
    public static function coefficientDigest(bool $allHorses = false): string
    {
        return $allHorses
            ? hash('sha256', json_encode([self::COEFFICIENT_VERSION_ALL, sprintf('%.12F', self::BETA), self::ALL_TABLE]))
            : hash('sha256', json_encode([self::COEFFICIENT_VERSION, sprintf('%.12F', self::BETA), self::CALIBRATED_TABLE]));
    }

    /**
     * yellow_expected_v2 を作る。
     *
     * @param string     $raceId         レースID
     * @param string     $inputFreezeAt  情報上限（凍結入力の input_freeze_at と同じ文字列）
     * @param array      $runners        凍結した全出走馬。各要素 ['horse_no'=>int, 'win_rank'=>int, 'band'=>'A'|'B'|'D', 'win_odds_6'=>十進の文字列]
     * @param array|null $screenMedians  画面の中央値（人気 → 十進の文字列。無い人気は null・未設定）。
     *                                   凍結時点で有効な版を1つに決められなかったときは null（SCREEN_MEDIAN の帯は全部使えない）
     * @return array ['ok'=>bool, 'reason'=>?string, 'block'=>?array（AIへ送る yellow_expected_v2）, 'audit'=>array（保存用。AIへは送らない）]
     */
    // public static function build(string $raceId, string $inputFreezeAt, array $runners, ?array $screenMedians): array   // 旧（〜20261214）
    /** @ANCHOR-20261214-BANDS621  $allHorses＝true は第6.2.1版：全馬に同じ式・参考（REF）の馬も行を残す・全体順位と参考上位を audit に入れる。false は今までと同じ */
    public static function build(string $raceId, string $inputFreezeAt, array $runners, ?array $screenMedians, bool $allHorses = false): array
    {
        $fail = static fn (string $why): array => ['ok' => false, 'reason' => $why, 'block' => null, 'audit' => []];
        $count = count($runners);
        if ($count === 0) { return $fail('RUNNERS_EMPTY'); }

        // 全馬：馬番・人気が重複なし、6分前単勝が正確な十進で 1.0 以上
        $seenNo = []; $seenRank = []; $odds = [];
        foreach ($runners as $r) {
            $no = $r['horse_no'] ?? null; $rank = $r['win_rank'] ?? null; $band = $r['band'] ?? null;
            // if (!is_int($no) || !is_int($rank) || !in_array($band, self::BANDS, true)) { return $fail('RUNNER_SHAPE'); }   // 旧（〜20261214）
            if (!is_int($no) || !is_int($rank) || !(in_array($band, self::BANDS, true) || ($allHorses && $band === self::REFERENCE))) { return $fail('RUNNER_SHAPE'); }
            if (isset($seenNo[$no]) || isset($seenRank[$rank]) || $rank < 1 || $rank > $count) { return $fail('RUNNER_SET'); }
            $seenNo[$no] = true; $seenRank[$rank] = true;
            $o = self::decimal($r['win_odds_6'] ?? null);
            if ($o === null || !self::atLeastOne($o)) { return $fail('WIN_ODDS_INVALID'); }
            $odds[$no] = $o;
        }

        $methodByBand = []; $validCounts = []; $bandIssues = [];
        // foreach (self::BANDS as $b) { $methodByBand[$b] = self::methodFor($count, $b); $validCounts[$b] = 0; }   // 旧（〜20261214）
        foreach (self::BANDS as $b) { $methodByBand[$b] = $allHorses ? self::METHOD_ALL : self::methodFor($count, $b); $validCounts[$b] = 0; }

        // 馬ごとの値（丸める前）
        $values = [];   // horse_no => ['band','method','status','reason','m','p_num','p_den','value_float','logit']
        foreach ($runners as $r) {
            $no = $r['horse_no']; $rank = $r['win_rank']; $band = $r['band'];
            // $method = $methodByBand[$band];   // 旧（〜20261214）
            $method = $allHorses ? self::METHOD_ALL : $methodByBand[$band];   // 参考（REF）の馬も同じ式で計算する
            $row = ['band' => $band, 'win_rank' => $rank, 'method' => $method, 'status' => 'UNAVAILABLE', 'reason' => null,
                    'odds' => $odds[$no], 'm' => null, 'p_num' => null, 'p_den' => null, 'value' => null, 'logit' => null];
            // if ($method === self::METHOD_CALIBRATED) {
            //     $t = self::CALIBRATED_TABLE[$rank] ?? null;   // 旧（〜20261214）
            if ($method === self::METHOD_CALIBRATED || $method === self::METHOD_ALL) {
                $t = ($method === self::METHOD_ALL ? self::ALL_TABLE : self::CALIBRATED_TABLE)[$rank] ?? null;
                if ($t === null) {
                    $row['reason'] = 'TABLE_RANK_MISSING';
                } else {
                    $m = self::decimal($t[0]); $p = $t[1] / $t[2];
                    $ratio = self::toFloat($m) / self::toFloat($odds[$no]);
                    $k = $ratio ** self::BETA;
                    $row['m'] = $m; $row['p_num'] = $t[1]; $row['p_den'] = $t[2];
                    $row['value'] = 100 * $p * $k / (1 - $p + $p * $k);
                    $row['logit'] = log($p / (1 - $p)) + self::BETA * log($ratio);
                    $row['status'] = 'READY';
                }
            } else {
                if ($screenMedians === null) {
                    $row['reason'] = 'SCREEN_VERSION_UNDETERMINED';
                } else {
                    $m = self::decimal($screenMedians[$rank] ?? null);
                    if ($m === null || !self::atLeastOne($m)) {
                        $row['reason'] = 'SCREEN_MEDIAN_MISSING';
                    } else {
                        $row['m'] = $m;
                        $row['value'] = self::toFloat($m) / self::toFloat($odds[$no]);   // 表示・監査用。順位は交差積で決める
                        $row['status'] = 'READY';
                    }
                }
            }
            $values[$no] = $row;
        }

        // 帯ごとに順位を付ける
        $rankX2 = [];
        foreach (self::BANDS as $b) {
            $members = array_keys(array_filter($values, static fn (array $v): bool => $v['band'] === $b));
            $ready = array_values(array_filter($members, static fn (int $no): bool => $values[$no]['status'] === 'READY'));
            // if ($methodByBand[$b] === self::METHOD_CALIBRATED && count($ready) !== count($members)) {   // 旧（〜20261214）
            if (in_array($methodByBand[$b], [self::METHOD_CALIBRATED, self::METHOD_ALL], true) && count($ready) !== count($members)) {
                // 強化スコアのA帯は、6頭そろわなければ帯ごと使わない
                $bandIssues[$b] = 'CALIBRATED_INCOMPLETE'; $ready = [];
            }
            $ordered = self::rankBand($ready, $values);
            if ($ordered === null) { $bandIssues[$b] = 'RANK_UNDECIDABLE'; $ordered = []; $ready = []; }
            if (isset($bandIssues[$b])) {
                foreach ($members as $no) {
                    if ($values[$no]['status'] === 'READY') { $values[$no]['status'] = 'UNAVAILABLE'; $values[$no]['reason'] = $bandIssues[$b]; }
                }
            }
            $validCounts[$b] = count($ready);
            foreach ($ordered as $no => $x2) { $rankX2[$no] = $x2; }
        }

        // @ANCHOR-20261214-BANDS621  第6.2.1版：全体順位と参考上位（選出には使わない。記録だけ）。全馬の値がそろい、順位を決められたときだけ
        $overall = null; $referenceTop = null; $computed = 0; $refNos = [];
        if ($allHorses) {
            foreach ($values as $no => $v) {
                if ($v['value'] !== null) { $computed++; }
                if ($v['band'] === self::REFERENCE) { $refNos[$no] = true; }
            }
            if ($computed === $count) {
                $overall = self::rankBand(array_keys($values), $values);
                if ($overall !== null) {
                    // 参考上位：全体順位の上から min(6,N) 頭。境目が同じ値のときだけ、人気の上の馬を先にする
                    $nos = array_keys($overall);
                    usort($nos, static fn (int $x, int $y): int => ($overall[$x] <=> $overall[$y]) ?: ($values[$x]['win_rank'] <=> $values[$y]['win_rank']));
                    $referenceTop = array_slice($nos, 0, min(self::REFERENCE_TOP, $count));
                }
            }
            // 参考（REF）の馬は、値を計算しても帯の順位は付けない（選出の対象外）
            foreach ($refNos as $no => $_) { $values[$no]['status'] = 'UNAVAILABLE'; $values[$no]['reason'] = 'REFERENCE_ONLY'; }
        }

        $rows = []; $auditRows = [];
        foreach ($runners as $r) {
            $no = $r['horse_no']; $v = $values[$no];
            $rows[] = ['horse_no' => $no, 'win_rank' => $v['win_rank'], 'status' => $v['status'], 'rank_x2' => $rankX2[$no] ?? null];
            $auditRows[] = ['horse_no' => $no, 'win_rank' => $v['win_rank'], 'band' => $v['band'], 'method' => $v['method'],
                'status' => $v['status'], 'unavailable_reason' => $v['reason'],
                'win_odds_6' => self::text($v['odds']), 'median' => $v['m'] === null ? null : self::text($v['m']),
                'p' => $v['p_num'] === null ? null : $v['p_num'] . '/' . $v['p_den'],
                'value' => $v['value'], 'rank_x2' => $rankX2[$no] ?? null]
                + ($allHorses ? ['overall_rank_x2' => $overall[$no] ?? null, 'reference_top' => $referenceTop === null ? null : in_array($no, $referenceTop, true)] : []);
        }
        usort($rows, static fn (array $x, array $y): int => $x['horse_no'] <=> $y['horse_no']);
        usort($auditRows, static fn (array $x, array $y): int => $x['horse_no'] <=> $y['horse_no']);

        return ['ok' => true, 'reason' => null,
            'block' => ['basis' => self::BASIS, 'race_id' => $raceId, 'input_freeze_at' => $inputFreezeAt,
                        'method_by_band' => $methodByBand, 'valid_counts' => $validCounts, 'rows' => $rows],
            // 'audit' => ['coefficient_version' => self::COEFFICIENT_VERSION, 'coefficient_digest' => self::coefficientDigest(),
            //             'band_issues' => $bandIssues, 'rows' => $auditRows]];   // 旧（〜20261214）
            'audit' => ['coefficient_version' => $allHorses ? self::COEFFICIENT_VERSION_ALL : self::COEFFICIENT_VERSION, 'coefficient_digest' => self::coefficientDigest($allHorses),
                        'band_issues' => $bandIssues, 'rows' => $auditRows]
                     + ($allHorses ? ['computed_count' => $computed, 'runner_count' => $count, 'all_computed' => $computed === $count,
                                      'overall_rank_decided' => $overall !== null, 'reference_top' => $referenceTop] : [])];
    }

    /**
     * 受け取った yellow_expected_v2 が、同じもとの値から作り直したものと完全に同じかを確かめる。
     * @return array 使えない帯の一覧（全部使えないときは ['A','B','D']。問題なしは []）
     */
    // public static function unusableBands($block, string $raceId, string $inputFreezeAt, array $runners, ?array $screenMedians): array   // 旧（〜20261214）
    public static function unusableBands($block, string $raceId, string $inputFreezeAt, array $runners, ?array $screenMedians, bool $allHorses = false): array
    {
        // $rebuilt = self::build($raceId, $inputFreezeAt, $runners, $screenMedians);   // 旧（〜20261214）
        $rebuilt = self::build($raceId, $inputFreezeAt, $runners, $screenMedians, $allHorses);
        if (!$rebuilt['ok'] || !is_array($block)) { return self::BANDS; }
        $want = $rebuilt['block'];
        // 保存した JSON を読み戻すと項目の並び順が変わることがあるので、並び順では比べない（中身だけを比べる）
        $keysGot = array_keys($block); $keysWant = array_keys($want); sort($keysGot); sort($keysWant);
        // if (array_keys($block) !== array_keys($want) || ($block['basis'] ?? null) !== self::BASIS   // 旧（〜12/6 並び順まで同じことを求めていた）
        if ($keysGot !== $keysWant || ($block['basis'] ?? null) !== self::BASIS
            || ($block['race_id'] ?? null) !== $raceId || ($block['input_freeze_at'] ?? null) !== $inputFreezeAt
            || !is_array($block['rows'] ?? null) || count($block['rows']) !== count($want['rows'])) {
            return self::BANDS;
        }
        $bandOf = [];
        foreach ($runners as $r) { $bandOf[$r['horse_no']] = $r['band']; }
        $got = [];
        foreach ($block['rows'] as $row) {
            $no = is_array($row) ? ($row['horse_no'] ?? null) : null;
            if (!is_int($no) || !isset($bandOf[$no]) || isset($got[$no])) { return self::BANDS; }   // どの帯の行か決められない
            $got[$no] = $row;
        }
        $bad = [];
        foreach ($want['rows'] as $row) {
            // if ($got[$row['horse_no']] !== $row) { $bad[$bandOf[$row['horse_no']]] = true; }   // 旧（〜12/6 並び順まで同じことを求めていた）
            $g = $got[$row['horse_no']]; $w = $row; ksort($g); ksort($w);
            // if ($g !== $w) { $bad[$bandOf[$row['horse_no']]] = true; }   // 旧（〜20261214）
            if ($g !== $w) {
                if (!in_array($bandOf[$row['horse_no']], self::BANDS, true)) { return self::BANDS; }   // 参考（REF）の行が合わない＝どの帯のものか決められない
                $bad[$bandOf[$row['horse_no']]] = true;
            }
        }
        foreach (self::BANDS as $b) {
            if (($block['method_by_band'][$b] ?? null) !== $want['method_by_band'][$b]
                || ($block['valid_counts'][$b] ?? null) !== $want['valid_counts'][$b]) { $bad[$b] = true; }
        }
        return array_values(array_filter(self::BANDS, static fn (string $b): bool => isset($bad[$b])));
    }

    /**
     * 最後の1枠の比べ合い（基礎90％・黄色10％）。整数だけで比べる。
     *   J(h) ＝ 18×(n−1)×total_score(h) ＋ 86×(2n−rank_x2(h))。J(次点) ＞ J(枠内最後) のときだけ入れ替える。
     * @param int $n  その帯の READY の頭数（valid_counts）
     * @return string 'SWAP' | 'KEEP' | 'YELLOW_UNAVAILABLE'
     */
    public static function boundaryDecision(int $n, int $incumbentScore, ?int $incumbentRankX2, int $challengerScore, ?int $challengerRankX2): string
    {
        if ($n < 2 || $incumbentRankX2 === null || $challengerRankX2 === null) { return 'YELLOW_UNAVAILABLE'; }
        return self::comparisonPoint($n, $challengerScore, $challengerRankX2) > self::comparisonPoint($n, $incumbentScore, $incumbentRankX2)
            ? 'SWAP' : 'KEEP';
    }

    public static function comparisonPoint(int $n, int $totalScore, int $rankX2): int
    {
        return 18 * ($n - 1) * $totalScore + self::SCORE_CAP * (2 * $n - $rankX2);
    }

    // ───────────────────────── ここから下は内部の部品 ─────────────────────────

    /** READY の馬に rank_x2 を付ける。大小を決められない組があれば null（その帯は使わない） */
    private static function rankBand(array $ready, array $values): ?array
    {
        if ($ready === []) { return []; }
        $undecidable = false;
        // 正なら x が上
        $cmp = static function (int $x, int $y) use ($values, &$undecidable): int {
            $a = $values[$x]; $b = $values[$y];
            if ($a['method'] === self::METHOD_SCREEN || ($a['p_num'] * $b['p_den'] === $b['p_num'] * $a['p_den'])) {
                // M_a/O_a と M_b/O_b を交差積（正確な十進）で比べる
                return self::crossCompare($a['m'], $b['odds'], $b['m'], $a['odds']);
            }
            $diff = $a['logit'] - $b['logit'];
            if (abs($diff) < self::LOGIT_TIE_GUARD) { $undecidable = true; return 0; }
            return $diff > 0 ? 1 : -1;
        };
        $order = $ready;
        usort($order, static function (int $x, int $y) use ($cmp): int {
            $c = $cmp($y, $x);
            return $c !== 0 ? $c : ($x <=> $y);
        });
        if ($undecidable) { return null; }
        $out = []; $i = 0; $total = count($order);
        while ($i < $total) {
            $j = $i;
            while ($j + 1 < $total && $cmp($order[$j + 1], $order[$i]) === 0) { $j++; }
            for ($t = $i; $t <= $j; $t++) { $out[$order[$t]] = ($i + 1) + ($j + 1); }
            $i = $j + 1;
        }
        return $undecidable ? null : $out;
    }

    /** 十進の文字列（または整数）を [整数, 小数の桁数] にする。数として読めないもの・指数表記・負の数は null */
    private static function decimal($value): ?array
    {
        if ($value instanceof BaganrikiDecimal) { $value = $value->decimal(); }
        if (is_int($value)) { $value = (string) $value; }
        if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]{0,8})(?:\.([0-9]{1,6}))?$/D', $value, $m)) { return null; }
        $frac = $m[2] ?? '';
        return [(int) ($m[1] . $frac), strlen($frac)];
    }

    private static function atLeastOne(array $d): bool { return $d[0] >= 10 ** $d[1]; }
    private static function toFloat(array $d): float { return $d[0] / (10 ** $d[1]); }
    private static function text(array $d): string
    {
        if ($d[1] === 0) { return (string) $d[0]; }
        $s = str_pad((string) $d[0], $d[1] + 1, '0', STR_PAD_LEFT);
        return substr($s, 0, -$d[1]) . '.' . substr($s, -$d[1]);
    }

    /** a×b と c×d を正確に比べる（a,b,c,d は [整数, 桁数]）。a×b が大きければ 1 */
    private static function crossCompare(array $a, array $b, array $c, array $d): int
    {
        $left = $a[0] * $b[0]; $leftScale = $a[1] + $b[1];
        $right = $c[0] * $d[0]; $rightScale = $c[1] + $d[1];
        // 値は最大でも 10^15×10^15 にならない範囲（各 9桁＋6桁）だが、桁あふれを避けるため文字列の整数で比べる
        $l = self::bigMul((string) $a[0], (string) $b[0]) . str_repeat('0', max(0, $rightScale - $leftScale));
        $r = self::bigMul((string) $c[0], (string) $d[0]) . str_repeat('0', max(0, $leftScale - $rightScale));
        $l = ltrim($l, '0'); $r = ltrim($r, '0');
        if (strlen($l) !== strlen($r)) { return strlen($l) <=> strlen($r); }
        return strcmp($l, $r) <=> 0;
    }

    /** 桁数の多い正の整数どうしの掛け算（文字列） */
    private static function bigMul(string $x, string $y): string
    {
        $x = strrev($x); $y = strrev($y);
        $res = array_fill(0, strlen($x) + strlen($y), 0);
        for ($i = 0; $i < strlen($x); $i++) {
            for ($j = 0; $j < strlen($y); $j++) { $res[$i + $j] += (int) $x[$i] * (int) $y[$j]; }
        }
        for ($i = 0; $i < count($res) - 1; $i++) { $res[$i + 1] += intdiv($res[$i], 10); $res[$i] %= 10; }
        $s = ltrim(strrev(implode('', $res)), '0');
        return $s === '' ? '0' : $s;
    }
}
