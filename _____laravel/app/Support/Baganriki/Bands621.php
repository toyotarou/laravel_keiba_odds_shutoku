<?php
declare(strict_types=1);

namespace App\Support\Baganriki;

use InvalidArgumentException;

/**
 * 6.2.1 通常プレミア用の追加検査。凍結原本と回答を読み取り、書き換えない。
 * 厳密JSON、版・ハッシュ検査、根拠の検証、単勝からの強化値・順位の再計算、統合規則は呼出側で維持する。
 */
final class Bands621
{
    private const BANDS = ['A', 'B', 'D'];
    private const SCHEMA = 'baganriki-v041-r12-2-w2-score7-yellow-v2-bands621';
    private const PROMPT = self::SCHEMA.'-20261213';
    private const TEXT_REVISION = 'SCORE7_YELLOW_BANDS621_20261213';
    private const FAMILIES = ['ability', 'market', 'gap', 'win_place', 'similar_value'];
    private const HORSE_FIELDS = ['horse_no','band','tier','eligibility','family_review','evidence','counterevidence',
        'scores','score_evidence','score_status','total_score','observed_sum','observed_cap','rank_basis',
        'rank_reason','evidence_rank_evidence_ids','evidence_rank_reason','explanation'];
    // 区切り・制御・書式・結合記号、ハングルの空白字と点字の空白だけのID・出典名・正式判定・状態は無効。
    // 値の切り詰めや正規化はせず、重複と順位用IDの照合には原文を使う。
    private const TEXT_CONTENT = '/[^\p{Z}\p{Cc}\p{Cf}\p{M}\x{115F}\x{1160}\x{2800}\x{3164}\x{FFA0}]/u';
    private const FILL_FROM = ['D'=>['B'], 'B'=>['D'], 'A'=>['B','D']];
    private const PAST_COUNTS = ['past_runs_count','past_top3_count','past_top5_count'];
    private const PAST_RATES = ['past_top3_rate','past_top5_rate'];
    private const SAMPLE_COUNTS = ['sample_size','similar_count','similar_runs_count','denominator','races_count'];
    private const SAMPLE_EVENTS = ['top3_count','top5_count','similar_top3_count','similar_top5_count'];
    private const SAMPLE_FIELDS = ['top3_rate','top5_rate','similar_top3_rate','similar_top5_rate',
        ...self::SAMPLE_COUNTS];
    private const CAPS = ['H1'=>26, 'H2'=>17, 'H3'=>12, 'H4'=>11, 'H5'=>6, 'V2'=>10, 'V5'=>4];
    // 仕様書1.2。列は A・B・D。固定後の取消でも人気と所属は詰めない。
    private const QUOTAS = [
        'FIRM'     => [4=>[3,1,0], 5=>[4,1,0], 6=>[4,2,0], 7=>[5,2,0]],
        'MIXED'    => [4=>[2,2,0], 5=>[3,2,0], 6=>[3,2,1], 7=>[3,3,1]],
        'VOLATILE' => [4=>[2,1,1], 5=>[2,2,1], 6=>[3,2,1], 7=>[3,3,1]],
    ];

    // private static function need(bool $ok, string $code): void
    // {
    //     if (!$ok) throw new InvalidArgumentException('BANDS621_' . $code);
    // }   // 旧（〜20261217）
    // @ANCHOR-20261217-CHECKREPLY-ALL  なる 12/16 確認②A：合否と先頭の理由は今までどおり（最初の不一致で例外）。
    //   診断（diagnoseReply）のときだけ、例外にせず不一致を全部ためて、最後まで見る。馬の行を見ている間は馬番も残す
    private static ?array $diagCollected = null;
    private static ?int $diagHorse = null;
    private static function need(bool $ok, string $code): void
    {
        if ($ok) return;
        if (self::$diagCollected !== null) { self::$diagCollected[] = ['code' => 'BANDS621_' . $code, 'horse_no' => self::$diagHorse]; return; }
        throw new InvalidArgumentException('BANDS621_' . $code);
    }

    /**
     * @ANCHOR-20261217-CHECKREPLY-ALL  checkReply と同じ検査を、最初の不一致で止めずに最後まで流し、不一致を全部返す（診断用。合否は checkReply で決める）
     *   返す行：['code'=>…, 'horse_no'=>馬番か null（回答全体の不一致）]。途中で続けられなくなったときは 'BANDS621_CHECK_ABORTED' を最後に足す（検査不能）
     */
    public static function diagnoseReply(array $frozen, array $reply, bool $requireFull = false, array $slotRunners = []): array
    {
        self::$diagCollected = []; self::$diagHorse = null;
        try {
            try { self::checkReply($frozen, $reply, $requireFull, $slotRunners); }
            catch (\Throwable $e) { self::$diagCollected[] = ['code' => 'BANDS621_CHECK_ABORTED', 'horse_no' => self::$diagHorse, 'reason' => mb_substr($e->getMessage(), 0, 120)]; }
            $out = []; $seen = [];
            foreach (self::$diagCollected as $r) { $k = $r['code'] . '|' . json_encode($r['horse_no']); if (isset($seen[$k])) continue; $seen[$k] = true; $out[] = $r; }
            return $out;
        } finally { self::$diagCollected = null; self::$diagHorse = null; }
    }

    private static function sequence(mixed $list, string $code): array
    {
        self::need(is_array($list) && array_values($list) === $list, $code);
        return $list;
    }

    private static function byBand(mixed $map, string $code, bool $sparse = false): array
    {
        self::need(is_array($map) && !array_diff(array_keys($map), self::BANDS)
            && ($sparse || count($map) === 3), $code);
        return $map;
    }

    public static function band(mixed $rank): string
    {
        self::need(is_int($rank) && $rank >= 1 && $rank <= 18, 'WIN_RANK');
        return $rank <= 6 ? 'A' : ($rank <= 12 ? 'B' : ($rank <= 16 ? 'D' : 'REF'));
    }

    /**
     * 1stのSOURCE_DICT_V3用。入力の確定・ハッシュ作成より前にのみ呼ぶ。
     * $fieldsByRef は圧縮前の正本から取り出した source_ref => field の対応表。
     * 規則どおりに復元して元の名前と違う場合だけ、出典のfieldを明示する。
     */
    public static function prepareSourceDict(array $dict, array $fieldsByRef): array
    {
        $entries = $dict['entries'] ?? null;
        self::need(is_array($entries) && count($entries) === count($fieldsByRef), 'SOURCE_SET');
        $out = [];
        foreach ($entries as $ref => $entry) {
            $field = $fieldsByRef[$ref] ?? null;
            self::need(preg_match(self::TEXT_CONTENT, (string)$ref) === 1
                && is_array($entry) && is_string($field)
                && preg_match(self::TEXT_CONTENT, $field) === 1, 'SOURCE_FIELD');
            $slot = $entry['s'] ?? null;
            self::need($slot === null || is_int($slot), 'SOURCE_SLOT');
            if (array_key_exists('f', $entry)) {
                self::need($entry['f'] === $field, 'SOURCE_FIELD');
                $out[$ref] = $entry;
                continue;
            }
            $name = preg_replace('/^h(?:[1-9]|1[0-8])_/', '', (string)$ref, 1);
            if ($slot !== null && str_ends_with($name, '_'.$slot)) {
                $name = substr($name, 0, -strlen('_'.$slot));
            }
            if ($name !== $field) $entry['f'] = $field;
            $out[$ref] = $entry;
        }
        return array_replace($dict, ['entries'=>$out]);
    }

    /** 壊れた文字列等を配列にキャストして、空の辞書や添字0の既定値にしない。 */
    private static function sourceMap(mixed $value): array
    {
        self::need(is_array($value) || $value instanceof \stdClass, 'SOURCE_DEFAULTS');
        return (array)$value;
    }

    // 辞書自体がnullなら、キーが存在しないときと区別する。辞書内の時刻の明示nullは有効。
    private static function sourceDefaults(array $map, string $key): array
    {
        return array_key_exists($key, $map) ? self::sourceMap($map[$key]) : [];
    }

    /** 辞書内にそろう親子の循環だけを検出。出典の所在・独立性は正本で照合する。 */
    private static function checkParents(array $entries): void
    {
        $count = $children = $ready = [];
        foreach ($entries as $ref => $entry) {
            $count[$ref] = 0;
            foreach ($entry['p'] ?? [] as $parent) {
                if (!array_key_exists($parent, $entries)) continue;
                $children[$parent][] = $ref;
                ++$count[$ref];
            }
            if (!$count[$ref]) $ready[] = $ref;
        }
        // 先に親のない出典から外す。長い依存関係でも再帰の深さに依存しない。
        while ($ready) {
            $ref = array_pop($ready);
            unset($count[$ref]);
            foreach ($children[$ref] ?? [] as $child) {
                if (--$count[$child] === 0) $ready[] = $child;
            }
        }
        self::need(!$count, 'SOURCE_CYCLE');
    }

    /** 1stの送信時点で実際に採用される時刻だけを照合する。明示nullは既定値で補わない。 */
    private static function checkSourceTimes(array $dict, array $entry, array $defaults): array
    {
        $slot = $entry['s'] ?? null;
        $times = $dict['time_dict'] ?? [];
        if ($times instanceof \stdClass) $times = (array)$times;
        $resolved = ['o'=>null, 'a'=>null, 'c'=>null];
        $observed = null;
        foreach (['o','a','c'] as $key) {
            if (array_key_exists($key, $entry)) {
                $time = $entry[$key];
            } elseif ($key !== 'c') {
                $slots = $slot === null ? [] : self::sourceDefaults($defaults, $key.'s');
                $time = $slot !== null && array_key_exists($slot, $slots)
                    ? $slots[$slot] : ($key === 'a' ? $observed : ($defaults['o'] ?? null));
            } else {
                continue;
            }
            if ($key === 'o') $observed = $time;
            if (is_int($time)) {
                self::need($time >= 0 && is_array($times) && is_string($times[$time] ?? null), 'SOURCE_TIME');
                $time = $times[$time];
            }
            self::need($time === null || (is_string($time) && preg_match(self::TEXT_CONTENT, $time) === 1),
                'SOURCE_TIME');
            $resolved[$key] = $time;
        }
        return $resolved;
    }

    /**
     * 日付・秒・時差のある時刻だけを絶対時刻に換算する。
     * 小数秒は桁を落とさず比較。時刻だけの旧資料や独自の表記は正本で照合する。
     */
    private static function absoluteTime(?string $value): ?array
    {
        // 基本形式と拡張形式、小数点とコンマ、時差だけの +09 も同じ精度で読む。
        // 日時の形を先に識別し、時分秒や時差の範囲外を「時刻不明」にしない。
        // 区切りと前後の空白だけを比較用に処理。数字の途中に入った空白は取り除かない。
        if ($value === null || !preg_match(
            '/\A[\s\p{Z}]*+(?|([0-9]{4})-([0-9]{2})-([0-9]{2})|([0-9]{4})([0-9]{2})([0-9]{2}))(?:[Tt]|\h++)'
            .'(?|([0-9]{2}):([0-9]{2}):([0-9]{2})|([0-9]{2})([0-9]{2})([0-9]{2}))(?:[.,]([0-9]+))?\h*+'
            .'([Zz]|[+-][0-9]{2}(?::?[0-9]{2})?)[\s\p{Z}]*+\z/u', $value, $m)) return null;
        $fraction = rtrim($m[7], '0');
        $endOfDay = $m[4] === '24' && $m[5] === '00' && $m[6] === '00' && $fraction === '';
        self::need(checkdate((int)$m[2], (int)$m[3], (int)$m[1])
            && ($endOfDay || ((int)$m[4] < 24 && (int)$m[5] < 60 && (int)$m[6] < 60)), 'SOURCE_TIME');
        $zone = strlen($m[8]) === 1 ? '+00:00' : $m[8].(strlen($m[8]) === 3 ? ':00' : '');
        self::need((int)substr($zone, 1, 2) < 24 && (int)substr($zone, -2) < 60, 'SOURCE_TIME');
        $whole = new \DateTimeImmutable("$m[1]-$m[2]-$m[3]T$m[4]:$m[5]:$m[6]$zone");
        return [$whole->getTimestamp(), $fraction];
    }

    /** 秒以下は末尾の0を除いた十進文字列で比較し、浮動小数への変換を避ける。 */
    private static function withinFreeze(array $time, array $cutoff): bool
    {
        return $time[0] < $cutoff[0]
            || ($time[0] === $cutoff[0] && strcmp($time[1], $cutoff[1]) <= 0);
    }

    /** 1stの送信用。空辞書やキーが "0","1",... のときも entries はJSONオブジェクト。 */
    public static function sourceDictForJson(array $dict, array $fieldsByRef): array
    {
        $wire = self::prepareSourceDict($dict, $fieldsByRef);
        $auto = self::sourceDefaults($wire, 'field_auto');
        $fieldDefaults = self::sourceDefaults($wire, 'field_defaults');
        foreach ($wire['entries'] as $ref => $entry) {
            // 欠測を明示する v=null と、元値の欄がない壊れた出典を区別する。
            self::need(array_key_exists('v', $entry) && (!is_float($entry['v']) || is_finite($entry['v']))
                && (!is_string($entry['v']) || preg_match('//u', $entry['v']) === 1), 'SOURCE_VALUE');
            $field = $fieldsByRef[$ref];
            $defaults = self::sourceDefaults($auto, $field);
            // 既定の単位・用途・適用範囲等を読む場合は field_defaults[field] も辞書であること。
            foreach (['unit','dependency_role','source_kind','scope','formula_id','formula_version'] as $name) {
                if (!array_key_exists($name, $entry)) {
                    self::sourceDefaults($fieldDefaults, $field);
                    break;
                }
            }
            self::checkSourceTimes($wire, $entry, $defaults);
            foreach (['p','h','ah'] as $key) {
                if (!array_key_exists($key, $entry)) continue;
                foreach (self::sequence($entry[$key], 'SOURCE_LIST') as $value) {
                    if ($key === 'p') {
                        self::need(is_string($value) && preg_match(self::TEXT_CONTENT, $value) === 1, 'SOURCE_PARENT');
                    } else {
                        self::need(is_int($value) && $value >= 1 && $value <= 18, 'SOURCE_HORSE');
                    }
                }
            }
            if (array_key_exists('d', $entry) || array_key_exists('d', $defaults)) {
                $d = array_key_exists('d', $entry) ? $entry['d'] : $defaults['d'];
                // 整数は文字数ではなくバイト数。マルチバイト文字の途中で切らない。
                if (is_int($d)) {
                    self::need($d > 0 && $d <= strlen((string)$ref), 'SOURCE_DEPENDENCY');
                    $d = substr((string)$ref, 0, $d);
                }
                self::need(is_string($d) && preg_match(self::TEXT_CONTENT, $d) === 1, 'SOURCE_DEPENDENCY');
                // 既定の {h} は1頭に限って展開できる。単独送信時も両役照合と同じ条件。
                if (!array_key_exists('d', $entry) && is_string($defaults['d'] ?? null)
                    && str_contains($d, '{h}')) {
                    $single = isset($entry['h']) ? count($entry['h']) === 1
                        : preg_match('/^h(?:[1-9]|1[0-8])_/', (string)$ref) === 1;
                    self::need($single, 'SOURCE_DEPENDENCY');
                }
            }
        }
        self::checkParents($wire['entries']);
        // 連想配列は既にオブジェクトとして出力される。不要なキャストでNUL始まりのキーを失わない。
        if (array_values($wire['entries']) === $wire['entries']) {
            $wire['entries'] = (object)$wire['entries'];
        }
        return $wire;
    }

    /** 発走6分前の確定済み人気を照合。固定後の取消馬も runners に残す。 */
    public static function roster(array $runners): array
    {
        $map = $ranks = [];
        $n = count($runners);
        self::need($n <= 18, 'SIZE');
        foreach (self::sequence($runners, 'RUNNERS') as $runner) {
            $h = $runner['horse_no'] ?? null;
            $r = $runner['win_rank'] ?? null;
            $band = self::band($r);
            self::need(is_int($h) && $h >= 1 && $h <= 18 && !isset($map[$h])
                && $r <= $n && !isset($ranks[$r]) && ($runner['band'] ?? null) === $band, 'RUNNER');
            $ranks[$r] = true;
            $map[$h] = $band;
        }
        return $map;
    }

    /** 凍結所属と馬行の対応を検証してから使う。根拠の有無は eligibility で別に扱う。 */
    public static function rankable(array $row): bool
    {
        return in_array($row['band'] ?? null, self::BANDS, true)
            && ($row['eligibility'] ?? null) === 'ELIGIBLE';
    }

    /** 有効な6項目を消したり、欠測項目を0点で埋めたりしない。 */
    private static function complete(array $row): bool
    {
        $values = $row['scores'] ?? null;
        self::need(is_array($values) && count($values) === 7, 'SCORE_KEYS');
        $sum = $cap = 0;
        foreach (self::CAPS as $name => $maximum) {
            self::need(array_key_exists($name, $values), 'SCORE_KEYS');
            $score = $values[$name];
            if ($score === null) continue;
            self::need(is_int($score) && $score >= 0 && $score <= $maximum, 'SCORE_' . $name);
            $sum += $score;
            $cap += $maximum;
        }
        $ok = ($cap === 86);
        self::need(($row['score_status'] ?? null) === ($ok ? 'complete' : 'partial')
            && ($row['observed_sum'] ?? null) === $sum && ($row['observed_cap'] ?? null) === $cap
            && array_key_exists('total_score', $row) && $row['total_score'] === ($ok ? $sum : null), 'SCORE_SUMMARY');
        return $ok;
    }

    /** 両役で1頭につき1系統1件、最大5件。元信号の独立性は引き続き呼出側で検証する。 */
    private static function checkEvidenceFamilies(array $row, string $tier): void
    {
        // inspect で各 evidence_id の存在と一意性を確認済み。順位用IDの件数は使わない。
        $evidence = $row['evidence'];
        $n = count($evidence);
        if ($tier === 'A') self::need($n >= 2, 'TIER_A_SUPPORT');
        self::need($n <= count(self::FAMILIES), 'EVIDENCE_LIMIT');

        // 従来の抜粋試験のみ。各要素が evidence_id だけで、family_review もない場合に限る。
        $idsOnly = !array_key_exists('family_review', $row);
        foreach ($evidence as $entry) {
            if (count($entry) !== 1) $idsOnly = false;
        }
        if ($idsOnly) return;

        $seen = [];
        foreach ($evidence as $entry) {
            $family = $entry['family'] ?? null;
            self::need(in_array($family, self::FAMILIES, true), 'TIER_'.$tier.'_FAMILY');
            $seen[$family] = true;
        }
        // Tier A が単一系統の場合は、従来どおり根拠不足として診断する。
        if ($tier === 'A') self::need(count($seen) >= 2, 'TIER_A_SUPPORT');
        self::need(count($seen) === $n, 'EVIDENCE_FAMILY_DUPLICATE');
    }

    /** 必須キー自体はスキーマで検査する。抜粋にも明示された値は空白だけにしない。 */
    private static function checkText(array $obj, string $field, string $code): void
    {
        if (!array_key_exists($field, $obj)) return;
        self::need(is_string($obj[$field]) && preg_match(self::TEXT_CONTENT, $obj[$field]) === 1, $code);
    }

    private static function sourceRefs(array $obj, bool $required, string $code): array
    {
        $refs = self::sequence($obj['source_refs'] ?? null, $code);
        self::need(!$required || $refs !== [], $code);
        foreach ($refs as $ref) {
            self::need(is_string($ref) && preg_match(self::TEXT_CONTENT, $ref) === 1, $code);
        }
        return $refs;
    }

    /** 旧版の構造試験には、凍結時刻・本文版・黄色ブロックのいずれも含まれていない。 */
    private static function isExcerpt(array $frozen): bool
    {
        return !array_key_exists('input_freeze_at', $frozen)
            && !array_key_exists('prompt_text_revision', $frozen)
            && !array_key_exists('yellow_expected_v2', $frozen);
    }

    /** 市場根拠の型・観測文を照合。時点と元オッズによる加速の計算は別途必要。 */
    private static function checkMarket(array $entry, bool $excerpt): void
    {
        $accel = '支持加速（12→9→6分）';
        $other = '市場比較（支持加速を根拠にしない）';
        $text = $entry['observation'] ?? null;
        // 凍結情報のある入力では市場の区分が必須。旧抜粋でも定型文だけを通さない。
        if (!array_key_exists('market_claim', $entry)) {
            self::need($entry['family'] !== 'market' || ($excerpt && !in_array($text, [$accel,$other], true)),
                'MARKET_CLAIM');
            return;
        }
        $claim = $entry['market_claim'];
        self::need($entry['family'] === 'market' && is_array($claim) && count($claim) === 2
            && array_key_exists('metric', $claim), 'MARKET_CLAIM');
        $kind = $claim['kind'] ?? null;
        if ($kind === 'ACCELERATION') {
            self::need(in_array($claim['metric'], ['win_odds','place_min','place_max'], true)
                && $text === $accel && is_array($entry['source_refs'] ?? null)
                && count($entry['source_refs']) >= 3, 'MARKET_CLAIM');
        } else {
            self::need($kind === 'OTHER' && $claim['metric'] === null && $text === $other, 'MARKET_CLAIM');
        }
        self::need(array_key_exists('source_refs', $entry), 'EVIDENCE_REFS');
    }

    /**
     * PHPが保持している実測値を十進の有効数字と指数に分ける。1倍以上の有限な数だけに使う。
     * 整数は浮動小数に変換しない。小数は同じ値に戻せる最少桁で、JSON出力の精度設定に依存しない。
     * PHPへの変換前に失われる桁は復元できないため、凍結原本との厳密な照合は別途必要。
     */
    private static function oddsParts(int|float $value): array
    {
        if (is_int($value)) return [(string)$value, 0];
        $decimal = localeconv()['decimal_point'];
        for ($precision = 1; $precision <= 17; ++$precision) {
            $s = str_replace($decimal, '.', sprintf('%.*g', $precision, $value));
            if ((float)$s === $value) break;
        }
        [$mantissa, $power] = array_pad(explode('e', $s), 2, '0');
        [$whole, $fraction] = array_pad(explode('.', $mantissa), 2, '');
        return [$whole.$fraction, (int)$power - strlen($fraction)];
    }

    /** 積を桁数と有効数字で表す。最大でも19桁同士の筆算。大小・同値はstrcmpで判定できる。 */
    private static function oddsProduct(array $x, array $y): string
    {
        [$a, $p] = $x;
        [$b, $q] = $y;
        $digits = array_fill(0, strlen($a) + strlen($b), 0);
        for ($i = 0; $i < strlen($a); ++$i) {
            for ($j = 0; $j < strlen($b); ++$j) {
                $digits[$i+$j+1] += (int)$a[$i] * (int)$b[$j];
            }
        }
        for ($k = count($digits)-1; $k > 0; --$k) {
            $digits[$k-1] += intdiv($digits[$k], 10);
            $digits[$k] %= 10;
        }
        $result = ltrim(implode('', $digits), '0');
        return sprintf('%03d:', strlen($result) + $p + $q).rtrim($result, '0');
    }

    /** 12分前 > 9分前 > 6分前 かつ 9分前の二乗 > 12分前×6分前 となる3値があるか。 */
    private static function canAccelerate(array $odds): bool
    {
        $values = [];
        foreach ($odds as $value) {
            $parts = self::oddsParts($value);
            $values[self::oddsProduct($parts, ['1', 0])] = $parts;
        }
        ksort($values, SORT_STRING);
        $prices = array_values($values);
        // 同じ中央値に対し、最小値と直上の値が最も成立しやすい。補助資料を4件目に固定しない。
        for ($i = 1; $i+1 < count($prices); ++$i) {
            if (strcmp(self::oddsProduct($prices[$i], $prices[$i]),
                       self::oddsProduct($prices[0], $prices[$i+1])) > 0) return true;
        }
        return false;
    }

    /** 本文版を含む入力専用。資料があるが支持なしの0点と、資料不足のnullを区別する。 */
    private static function checkFamilyScores(array $row, bool $last, ?array $sources, int $size, bool $requireFull): void
    {
        $review = $row['family_review'];
        $points = $row['scores'];
        foreach (['ability'=>'H1', 'market'=>'H2', 'gap'=>'H3', 'win_place'=>'H5'] as $name=>$key) {
            $status = $review[$name]['status'];
            self::need(($status === 'DATA_MISSING') === ($points[$key] === null)
                && ($status !== 'NO_SUPPORT' || $points[$key] === 0), 'FAMILY_SCORE_'.$key);
        }
        // V2には能力資料が必須。類似成績の率と母数があればV5も採点できる。
        // H4が欠測でも、未補正OPIでの支持や複勝両端によるV5を妨げない。
        self::need($points['H1'] !== null || $points['V2'] === null, 'FAMILY_SCORE_V2');
        if ($points['H4'] !== null) {
            self::need($review['similar_value']['status'] !== 'DATA_MISSING', 'FAMILY_SCORE_H4');
            self::need($points['V5'] !== null, 'FAMILY_SCORE_V5');
        }
        // 6分前の固定人気が明示されていれば、同値の過去着順や時点不明の順位で代用しない。
        $fixedRanks = [];
        if ($last && $sources !== null) {
            foreach ($sources as $ref=>$s) {
                if ($s['f'] === 'win_rank' && $s['s'] === 6 && $s['h'] === [$row['horse_no']]
                    && ($s['scope'] ?? null) === 'HORSE' && $s['v'] === $size
                    && self::marketUnit($s, true)
                    && (!$requireFull || !empty($s['_marketRank']))) $fixedRanks[$ref] = true;
            }
            self::need(!$fixedRanks || $points['H3'] !== null, 'GAP_RANK_REF');
        }
        if ($last && $points['H3'] === 0 && isset($row['score_evidence'])) {
            // 最下位のH3=0には両方に同じ本人の固定人気が必要。
            $gapRefs = $review['gap']['source_refs'];
            $scoreRefs = $row['score_evidence']['H3']['source_refs'];
            $shared = array_intersect($gapRefs, $scoreRefs);
            self::need($shared !== [], 'GAP_RANK_REF');
            if ($sources === null) return;
            if ($fixedRanks) {
                self::need(array_intersect_key($fixedRanks, array_flip($shared)) !== [], 'GAP_RANK_REF');
                return;
            }
            foreach ($shared as $ref) {
                self::need(isset($sources[$ref]), 'SOURCE_REF');
                $s = $sources[$ref];
                if ($s['h'] !== [$row['horse_no']] || $s['v'] !== $size
                    || (array_key_exists('scope', $s) && $s['scope'] !== 'HORSE')
                    || ($s['s'] !== null && $s['s'] !== 6)) continue;
                // 運用回答では、時点不明の順位を最下位の6分前人気に読み替えない。
                if ($requireFull && $s['s'] !== 6) continue;
                if ($requireFull && $s['f'] === 'win_rank' && empty($s['_marketRank'])) {
                    // 使用禁止の親を引用した場合は、従来の具体的な診断を優先する。
                    self::checkSourceUsage([$ref],$sources,false);
                    continue;
                }
                // 旧抜粋の rank、独自の順位名は正本でも確認。能力判定に使った同じ過去走を流用しない。
                if (!self::marketUnit($s, true) || self::nonMarketField($s['f'])
                    || in_array(self::usageField($s['f']), ['win_odds','place_min','place_max','place_rank','w','p'], true)) continue;
                if ($s['f'] !== 'win_rank' && in_array($ref, $review['ability']['source_refs'], true)) continue;
                return;
            }
            self::need(false, 'GAP_RANK_REF');
        }
    }

    /** 非圧縮の行を比較用の表へ変換。送信原本・親名・型・明示nullは書き換えない。 */
    private static function registryTable(array $frozen): array
    {
        self::need(isset($frozen['race_id']), 'SOURCE_RACE');
        $records = $frozen['source_registry'];
        self::need(is_array($records) || $records instanceof \stdClass, 'SOURCE_FORMAT');
        $records = (array)$records;
        $list = array_values($records) === $records;
        $names = ['source_ref','field','value','slot_offset','horse_nos','applicable_horse_nos',
            'parents','observed_at','available_at','computed_at','dependency_key',
            'scope','dependency_role','unit','source_kind','formula_id','formula_version'];
        $rows = [];
        foreach ($records as $key=>$row) {
            if ($row instanceof \stdClass) $row = (array)$row;
            self::need(is_array($row) && isset($row['field']) && array_key_exists('value',$row),'SOURCE_FORMAT');
            if (!array_key_exists('source_ref',$row)) {
                self::need(!$list,'SOURCE_REF');
                $row['source_ref'] = (string)$key;
            }
            self::need($list || $row['source_ref'] === (string)$key,'SOURCE_REF');
            if (array_key_exists('race_id',$row))
                self::need($row['race_id'] === $frozen['race_id'],'SOURCE_RACE');
            // 一覧の依存キーは展開済み。整数を圧縮表のUTF-8バイト数として読み替えない。
            self::need(!isset($row['dependency_key']) || is_string($row['dependency_key']), 'SOURCE_DEPENDENCY');
            $row += ['horse_nos'=>[], 'applicable_horse_nos'=>[], 'parents'=>[]];
            foreach (self::sequence($row['parents'],'SOURCE_LIST') as $parent)
                self::need(is_string($parent),'SOURCE_PARENT');
            $values = [];
            foreach ($names as $name) $values[] = $row[$name] ?? null;
            $rows[] = $values;
        }
        return ['race_id'=>$frozen['race_id'], 'columns'=>$names, 'rows'=>$rows];
    }

    /** 旧試験の抜粋以外は出典が必要。未収録を「非圧縮の別経路」とみなさない。 */
    private static function compressedSources(array $frozen, bool $requireFull = false, array $slotRunners = []): ?array
    {
        $dictionary = isset($frozen['source_dict']);
        $table = isset($frozen['source_table']);
        $registry = !$dictionary && !$table && isset($frozen['source_registry']);
        if (!$dictionary && !$table && !$registry) {
            // 圧縮ブロックだけが null に変わった場合は、すべての出典照合を飛ばさない。
            self::need(isset($frozen['source_registry']) || (!array_key_exists('source_dict', $frozen)
                && !array_key_exists('source_table', $frozen)), 'SOURCE_FORMAT');
            self::need(!$requireFull, 'SOURCE_REQUIRED');
            return null;
        }
        self::need($registry || $dictionary !== $table, 'SOURCE_FORMAT');
        $block = $registry ? self::registryTable($frozen)
            : ($dictionary ? $frozen['source_dict'] : $frozen['source_table']);
        if ($block instanceof \stdClass) $block = (array)$block;
        self::need(is_array($block) && ($registry || ($frozen['ai_role'] ?? null) === ($dictionary ? '1st' : '2nd')),
            'SOURCE_FORMAT');
        self::need(isset($frozen['race_id']) && ($block['race_id'] ?? null) === $frozen['race_id'],
            'SOURCE_RACE');
        $entries = $fields = $result = [];
        if ($dictionary) {
            $raw = $block['entries'] ?? null;
            self::need(is_array($raw) || $raw instanceof \stdClass, 'SOURCE_SET');
            foreach ((array)$raw as $ref => $entry) {
                if ($entry instanceof \stdClass) $entry = (array)$entry;
                self::need(is_array($entry), 'SOURCE_VALUE');
                if (array_key_exists('race_id',$entry))
                    self::need($entry['race_id'] === $frozen['race_id'], 'SOURCE_RACE');
                if (array_key_exists('source_ref',$entry))
                    self::need($entry['source_ref'] === (string)$ref, 'SOURCE_REF');
                $slot = $entry['s'] ?? null;
                $horses = preg_match('/^h([1-9]|1[0-8])_/', (string)$ref, $m) ? [(int)$m[1]] : [];
                $name = substr((string)$ref, strlen($m[0] ?? ''));
                if (is_int($slot) && str_ends_with($name, '_'.$slot)) {
                    $name = substr($name, 0, -strlen('_'.$slot));
                }
                $fields[$ref] = $entry['f'] ?? $name;
                $entries[$ref] = $entry + ['h'=>$horses];
            }
            // 同じ時刻索引・親・バイト境界を照合。送信用の戻り値を凍結入力には戻さない。
            self::sourceDictForJson(['entries'=>$entries] + $block, $fields);
        } else {
            $columns = self::sequence($block['columns'] ?? null, 'SOURCE_COLUMNS');
            $index = $order = [];
            foreach ($columns as $pos => $name) {
                self::need(is_string($name) && preg_match(self::TEXT_CONTENT, $name) === 1
                    && !isset($index[$name]), 'SOURCE_COLUMNS');
                $index[$name] = $pos;
            }
            self::need(isset($index['source_ref'], $index['value'])
                && (!$requireFull || isset($index['field'])), 'SOURCE_COLUMNS');
            $names = ['value'=>'v','field'=>'f','slot_offset'=>'s','horse_nos'=>'h',
                'applicable_horse_nos'=>'ah','parents'=>'p','observed_at'=>'o',
                'available_at'=>'a','computed_at'=>'c','dependency_key'=>'d',
                'scope'=>'scope','dependency_role'=>'dependency_role','unit'=>'unit',
                'source_kind'=>'source_kind','formula_id'=>'formula_id','formula_version'=>'formula_version'];
            foreach (self::sequence($block['rows'] ?? null, 'SOURCE_ROWS') as $row) {
                self::need(count(self::sequence($row, 'SOURCE_ROWS')) === count($columns), 'SOURCE_ROWS');
                if (isset($index['race_id']))
                    self::need($row[$index['race_id']] === $frozen['race_id'], 'SOURCE_RACE');
                $ref = $row[$index['source_ref']];
                self::need(is_string($ref) && preg_match(self::TEXT_CONTENT, $ref) === 1
                    && !isset($entries[$ref]), 'SOURCE_SET');
                $entry = [];
                foreach ($names as $name=>$abbr) {
                    if (isset($index[$name])) $entry[$abbr] = $row[$index[$name]];
                }
                if (array_key_exists('f', $entry)) {
                    self::need(is_string($entry['f']) && preg_match(self::TEXT_CONTENT, $entry['f']) === 1, 'SOURCE_FIELD');
                }
                $fields[$ref] = $entry['f'] ?? null;
                // 表の null は出典名そのもの。辞書の field_auto を表に流用しない。
                if (!isset($entry['d'])) unset($entry['d']);
                $entries[$ref] = $entry;
                $order[] = $ref;
            }
            // 親は行番号または出典名。後続行への参照も、全行の登録後に解決する。
            foreach ($entries as $ref=>$entry) {
                if (!array_key_exists('p', $entry)) continue;
                // 要素がPHPの参照の場合も、行番号を出典名に変えて凍結元に書き戻さない。
                $parents = [];
                foreach (self::sequence($entry['p'], 'SOURCE_LIST') as $parent) {
                    if (is_int($parent)) {
                        self::need(isset($order[$parent]), 'SOURCE_PARENT');
                        $parent = $order[$parent];
                    }
                    $parents[] = $parent;
                }
                $entries[$ref]['p'] = $parents;
            }
            // 表では既定の時刻を生成しない。欄がある場合だけ辞書と同じ型・索引検査を使う。
            $check = ['entries'=>$entries, 'time_dict'=>$block['time_dict'] ?? []];
            $explicit = [];
            foreach ($entries as $ref=>$entry) {
                $explicit[$ref] = $fields[$ref] ?? (string)$ref;
            }
            self::sourceDictForJson($check, $explicit);
        }
        self::need(!$requireFull || $entries !== [], 'SOURCE_REQUIRED');
        $defaults = self::sourceDefaults($block, 'field_defaults');
        $frozenRanks = array_column($frozen['runners'], 'win_rank', 'horse_no');
        $cutoff = $requireFull ? self::absoluteTime($frozen['input_freeze_at'] ?? null) : null;
        $auto = $dictionary && $requireFull ? self::sourceDefaults($block, 'field_auto') : [];
        foreach ($entries as $ref=>$entry) {
            $field = $fields[$ref];
            // 検算用にだけ、時刻索引の展開結果と凍結上限の確認結果を保持する。
            // 辞書の任意のキーを内部の照合結果として信頼しない。
            $entry['_timed'] = false;
            unset($entry['_inverted'], $entry['_marketRank'], $entry['_sampleConflict']);
            $entry['_sampleKey'] = null;
            $scoreField = self::usageField($field);
            $isStat = $requireFull && (in_array($scoreField, self::SAMPLE_FIELDS,true)
                || in_array($scoreField, self::SAMPLE_EVENTS,true));
            // 過去実績の件数にも、同じ集計の転記を特定するためのキーを復元する。
            // 本人の率と各件数が常に同じ依存キーを持つとは仮定しない。
            if ($isStat || ($requireFull && in_array($scoreField,self::PAST_COUNTS,true))) {
                $default = $dictionary ? self::sourceDefaults($auto,$field) : [];
                // 省略と展開済みの自分自身の出典名は同じ意味。共通キーは全件展開後に解決する。
                $dep = self::sourceDependency((string)$ref,$entry,$default);
                $entry['_sampleKey'] = $dep === (string)$ref ? null : $dep;
            }
            // 観測上限も、後続の出典照合と同じ種別で検査する。
            // 表の列・辞書のキーが存在すれば、明示 null も既定値より優先する。
            $meta = ['scope'=>1,'dependency_role'=>1,'unit'=>1,
                     'source_kind'=>1,'formula_id'=>1,'formula_version'=>1];
            if ($field !== null && array_diff_key($meta, $entry)) {
                $entry += array_intersect_key(self::sourceDefaults($defaults, $field), $meta);
            }
            $entry['_observed'] = null;
            $entry['_marketObserved'] = null;
            $entry['_marketLate'] = false;
            if ($cutoff !== null && $entry['v'] !== null) {
                // 辞書だけは a 省略時に既定値・観測時刻を参照。表の欠欄と明示 null は維持。
                // 入力作成時の計算時刻 c を、元資料が利用可能になった時刻と混同しない。
                $times = $dictionary ? self::checkSourceTimes($block, $entry, self::sourceDefaults($auto, $field))
                    : self::checkSourceTimes($block, $entry + ['a'=>null], []);
                $available = self::absoluteTime($times['a']);
                if ($available !== null) {
                    self::need(self::withinFreeze($available, $cutoff), 'SOURCE_AFTER_FREEZE');
                    $entry['_timed'] = true;
                }
                // 市場の実測行では、利用可能時刻が上限内でも観測そのものが後なら採用できない。
                // 計算時刻、過去走の資料、独自の時点を持つ派生行には適用しない。
                $standard = in_array(self::usageField($field),
                    ['win_odds','place_min','place_max','win_rank','place_rank'],true);
                $explicit = $standard && ($entry['source_kind'] ?? null) === 'RAW';
                // 種別の省略・明示nullは変更しない。実測として使える行は、別名でも
                // 比較時に観測順を確認し、期限を超えた行の直接・間接の引用を拒否する。
                if ($explicit || (self::rawRow($entry) && ($standard ||
                    (($entry['scope'] ?? null) === 'HORSE' && isset($entry['s'])
                    && in_array(self::unitName($entry), ['odds','倍'], true)
                    && self::matchesOdds($entry + ['f'=>$field],$field))))) {
                    $observed = self::absoluteTime($times['o']);
                    $late = $observed !== null && !self::withinFreeze($observed, $cutoff);
                    self::need(!$explicit || !$late, 'SOURCE_OBSERVED_AFTER_FREEZE');
                    $entry['_marketObserved'] = $observed;
                    $entry['_marketLate'] = $late;
                }
                if ($isStat || in_array($scoreField,self::PAST_COUNTS,true) || in_array($scoreField,self::PAST_RATES,true))
                    $entry['_observed'] = self::absoluteTime($times['o']) ?? $times['o'];
            }
            // 実入力では、省略・既定値の脱落を本人の SIGNAL とみなさない。
            if (isset($frozen['prompt_text_revision'], $frozen['snapshot_hash'])) {
                $entry += ['scope'=>null, 'dependency_role'=>null];
            }
            // 標準名は常に検査。別表記は人気として扱える単位に限り、倍率や件数を人気と比較しない。
            $winRank = $field === 'win_rank'
                || ($requireFull && $scoreField === 'win_rank' && self::marketUnit($entry, true));
            if ($winRank && ($entry['s'] ?? null) === 6 && $entry['v'] !== null
                && ($entry['scope'] ?? null) === 'HORSE') {
                $horses = $entry['h'] ?? [];
                self::need(count($horses) === 1 && ($frozenRanks[$horses[0]] ?? null) === $entry['v'],
                    'SOURCE_RANK');
            }
            $result[$ref] = $entry + ['s'=>null,'h'=>[],'f'=>$field,'ah'=>[]];
        }
        // 内部の検証結果は凍結入力の同名キーから取得しない。全出典を展開した後に照合。
        $markets = self::marketRosters($frozenRanks, $result, $slotRunners);
        foreach ($result as $ref=>$s) {
            if (!in_array($s['f'],['win_rank','place_rank'],true)) continue;
            $result[$ref]['_rankOrigin'] = null;
            $at = $markets[$s['s']] ?? [];
            $result[$ref]['_marketRank'] = is_int($s['v']) && $s['v'] >= 1 && $s['v'] <= count($at)
                && count($s['h']) === 1 && isset($at[$s['h'][0]]) && self::marketUnit($s,true)
                && (self::rawRow($s) || self::verifiedMarketRank($s,$result,$at));
            // 検証済みの写し・再計算順位では、派生行の時刻と元の実測時刻を区別する。
            // 人気の写しなら本人の実測人気、全頭単勝からの計算なら本人の元単勝が一意に決まる。
            if ($result[$ref]['_marketRank'] && !self::rawRow($s)) {
                foreach ($s['p'] as $parent) {
                    if ($result[$parent]['h'] !== $s['h']) continue;
                    $result[$ref]['_marketObserved'] = $result[$parent]['_marketObserved'];
                    $result[$ref]['_rankOrigin'] = $parent;
                    break;
                }
            }
        }
        if ($requireFull) {
            self::checkFrozenMarket($result, $frozenRanks);
            self::markInvertedRanges($result);
        }
        // 圧縮前の一覧も一緒に渡されたときは、どちらか一方の食い違いを見逃さない。
        if ($requireFull && !$registry && isset($frozen['source_registry'])) {
            unset($frozen['source_dict'], $frozen['source_table']);
            $original = self::compressedSources($frozen, true, $slotRunners);
            if ($dictionary) self::checkSourcePair($result, $original, $block, []);
            else self::checkSourcePair($original, $result, null, $block);
        }
        return $result;
    }

    /**
     * 両役が同じ誤った単勝を持つ場合にも、固定人気を基準に照合する。
     * 6分前の元単勝だけを使う。同馬に候補が複数あっても、どの組合せでも矛盾する場合を検出。
     * 採用値は決めず、同一更新かどうかと採用単勝は引き続き呼出側で正本と照合する。
     */
    private static function checkFrozenMarket(array $sources, array $ranks): void
    {
        $prices = $alternate = [];
        foreach ($sources as $s) {
            $scope = $s['scope'] ?? null;
            $horses = $s['h'];
            if ($scope === 'PAIR') {
                self::need(count($horses) === 2 && $horses[0] !== $horses[1], 'SOURCE_SCOPE');
            } elseif ($scope === 'HORSE') {
                self::need(count($horses) === 1, 'SOURCE_SCOPE');
            } else {
                continue;
            }
            if ($s['s'] !== 6) continue;
            foreach ($horses as $h) self::need(isset($ranks[$h]), 'SOURCE_HORSE');
            if ($scope !== 'HORSE' || self::usageField($s['f']) !== 'win_odds' || ($s['dependency_role'] ?? null) !== 'SIGNAL'
                || !self::rawRow($s)
                || !self::matchesOdds($s, 'win_odds')) continue;
            $h = $horses[0];
            // 整数と浮動小数を直接比較すると、2の53乗を超える整数が同値になることがある。
            $price = self::oddsProduct(self::oddsParts($s['v']), ['1',0]);
            if ($s['f'] === 'win_odds') $prices[$h][$price] = true;
            else $alternate[$h][$price] = true;
        }
        // 標準名のない馬でも明白な人気との矛盾を検出。別表記で既存の矛盾を解消しない。
        $prices += $alternate;
        asort($ranks, SORT_NUMERIC);
        // 最初の観測より前も1倍が下限。欠測を含む区間で馬番が一度でも下がれば、
        // 同値の馬番昇順に反するため次の観測は下限を超える必要がある。欠測値は補わない。
        $lower = self::oddsProduct(['1', 0], ['1', 0]);
        $previous = null;
        $strict = false;
        foreach ($ranks as $h=>$rank) {
            if ($previous !== null && $previous > $h) $strict = true;
            $previous = $h;
            if (!isset($prices[$h])) continue;
            // 人気順に前馬の下限を満たす最小値を残す。これより大きい値で後続が緩むことはない。
            $next = null;
            foreach ($prices[$h] as $price=>$_) {
                $cmp = strcmp($lower, $price);
                if ($cmp > 0 || ($cmp === 0 && $strict)) continue;
                if ($next === null || strcmp($price, $next) < 0) $next = $price;
            }
            self::need($next !== null, 'SOURCE_WIN_ORDER');
            $lower = $next;
            $strict = false;
        }
    }

    /** 対象と用途は別に扱う。H4の集計などは、当該馬に適用できるCONTEXTでもよい。 */
    private static function appliesToHorse(array $source, int $horse): bool
    {
        $horses = $source['h'];
        if (!array_key_exists('scope', $source)) {
            // 適用先を省いた旧抜粋では正本側の検証を維持する。
            return (!$horses && !$source['ah']) || in_array($horse, $horses, true)
                || in_array($horse, $source['ah'], true);
        }
        return match ($source['scope']) {
            'HORSE' => $horses === [$horse],
            'PAIR' => count($horses) === 2 && $horses[0] !== $horses[1] && in_array($horse, $horses, true),
            'COHORT' => in_array($horse, $source['ah'], true),
            'RACE' => true,
            default => false,
        };
    }

    /** 役割が明示されたときはSIGNALだけを個別の肯定根拠に使う。 */
    private static function supportsHorse(array $source, int $horse): bool
    {
        return ($source['scope'] ?? null) !== 'RACE'
            && (!array_key_exists('dependency_role', $source) || $source['dependency_role'] === 'SIGNAL')
            && self::appliesToHorse($source, $horse);
    }

    /** 区間を明記した標準の変化率。原文は変更せず、比較と用途の検査で同じ判定を使う。 */
    private static function marketChange(?string $field): ?array
    {
        if ($field === null || !preg_match(
            '/\A[\s\p{Z}]*(?:(win_odds|place_min|place_max)_change_([0-9]+)_([0-9]+)|odds_gap_pct_21_6)[\s\p{Z}]*\z/iu',
            $field, $m)) return null;
        return isset($m[1]) ? [strtolower($m[1]), (int)$m[2], (int)$m[3]] : ['win_odds',21,6];
    }

    /** 既知の過去走・統計等と、利用目的に反する単位を除く。独自名の解決は正本で行う。 */
    private static function nonMarketField(?string $field): bool
    {
        // 既知の非市場項目は、表記が異なっても独自名のオッズや固定人気に読み替えない。
        if ($field === null) return true;
        $field = self::usageField($field);
        return str_starts_with($field, 'past_')
            || in_array($field, self::SAMPLE_EVENTS, true)
            || self::marketChange($field) !== null || self::opiField($field) !== null
            || in_array($field, ['finish','last_3f','finish_rank',
                'horse_no','distance','weight','horse_weight','sample_size','denominator',
                'similar_count','similar_runs_count','races_count','top3_rate','top5_rate',
                'similar_top3_rate','similar_top5_rate'], true);
    }

    /** 単位の比較だけで使用。凍結値と両役の出典照合では元の文字列を保持する。 */
    private static function unitName(array $s): ?string
    {
        $raw = $s['unit'] ?? null;
        if ($raw === null) return null;
        if (!is_string($raw)) return '';
        $unit = preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $raw);
        return strtolower($unit ?? '');
    }

    private static function marketUnit(array $s, bool $rank): bool
    {
        $unit = self::unitName($s);
        if ($unit === null) return true;
        if ($unit === '') return false;
        if ($rank) {
            // 着順と単複の人気は、共通の rank・順位 以外の明示単位を区別する。
            $finish = in_array($s['f'] ?? null, ['finish','past_finish','finish_rank','past_rank'], true)
                || (($s['f'] ?? null) === 'rank' && !isset($s['s']));
            if ($unit === '着' || $unit === '着順') return $finish;
            if ($unit === '人気' || $unit === '番人気') return !$finish;
        }
        if (in_array($unit, ['percent','%','％','ratio','rate','races','count','seconds',
            'second','sec','secs','s','秒','kg','m','件','頭','走','回'], true)) return false;
        return !in_array($unit, $rank ? ['odds','倍'] : ['rank','順位','着','着順','人気','番人気'], true);
    }

    private static function nonOdds(array $s): bool
    {
        return self::nonMarketField($s['f'])
            || in_array(self::usageField($s['f']), ['win_rank','place_rank','rank','w','p'], true)
            || !self::marketUnit($s, false);
    }

    /** 人気・着順・増減率などの値を元オッズの代用にしない。独自の項目名は正本でも照合する。 */
    private static function matchesOdds(array $source, string $metric): bool
    {
        $v = $source['v'];
        if (!(is_int($v) || is_float($v)) || $v < 1 || self::nonOdds($source)) return false;
        $field = self::usageField($source['f']);
        if (in_array($field, ['win_odds','place_min','place_max'], true)) return $field === self::usageField($metric);
        return true;
    }

    /** 実測値を直接表す行。既存の原本では source_kind の省略を許す。 */
    private static function rawRow(array $s): bool
    {
        return empty($s['p']) && ($s['source_kind'] ?? 'RAW') === 'RAW';
    }

    /** 単一の標準価格を同じく価格欄に写した経路を検査。別に引用した元値は残す。 */
    private static function priceCopyMatches(array $s, array $sources): bool
    {
        $ref = self::singleParentRef($s);
        if ($ref === null || !isset($sources[$ref])) return true;
        $p = $sources[$ref];
        $fields = ['win_odds','place_min','place_max'];
        $metric = self::usageField($s['f']);
        $parent = self::usageField($p['f']);
        if (!in_array($metric,$fields,true) || !in_array($parent,$fields,true)) return true;
        // 中間の写しで時点が省略されていても、前後で明示された時点は一致する必要がある。
        // 循環は展開時に検査済み。複数の異なる親や独自指標からの計算時点は推測しない。
        if ($s['s'] !== null) {
            $base = $p;
            while ($base['s'] === null) {
                $id = self::singleParentRef($base);
                if ($id === null || !isset($sources[$id]) || self::usageField($sources[$id]['f']) !== $metric) break;
                $base = $sources[$id];
            }
            if ($base['s'] !== null && $base['s'] !== $s['s']) return false;
        }
        return $metric === $parent
            && $s['h'] === $p['h'] && ($s['scope'] ?? null) === 'HORSE' && ($p['scope'] ?? null) === 'HORSE'
            && self::matchesOdds($s,$metric) && self::matchesOdds($p,$metric)
            && self::oddsProduct(self::oddsParts($s['v']), ['1',0]) === self::oddsProduct(self::oddsParts($p['v']), ['1',0]);
    }

    /** 断層の直接の親が価格の写しであれば、同馬・同指標・同時点の元値と一致すること。 */
    private static function backedPrice(array $s, array $sources): bool
    {
        if (self::rawRow($s)) return true;
        $key = self::oddsProduct(self::oddsParts($s['v']), ['1',0]);
        $metric = self::usageField($s['f']);
        $todo = $s['p'] ?? [];
        $seen = [];
        while ($todo) {
            $ref = array_pop($todo);
            if (isset($seen[$ref]) || !isset($sources[$ref]['v'])) continue;
            $seen[$ref] = true;
            $row = $sources[$ref];
            // 欠測や異なる価格の写しを飛び越えない。別の有効な経路は調べる。
            if (self::nonMarketField($row['f'])
                || in_array(self::usageField($row['f']), ['w','p','rank','win_rank','place_rank'], true)) continue;
            $field = self::usageField($row['f']);
            if (in_array($field, ['win_odds','place_min','place_max'], true)) {
                if ($row['s'] !== $s['s'] || $row['h'] !== $s['h'] || ($row['scope'] ?? 'HORSE') !== 'HORSE'
                    || $field !== $metric || !self::matchesOdds($row,$metric)
                    || self::oddsProduct(self::oddsParts($row['v']), ['1',0]) !== $key) continue;
                if (self::rawRow($row)) return true;
            }
            foreach ($row['p'] ?? [] as $parent) $todo[] = $parent;
        }
        return false;
    }

    /** 整数・浮動小数の混在でも丸めず、全候補のうち最小の下限が最大の上限を超えるか調べる。 */
    private static function invertedRange(array $lower, array $upper): bool
    {
        if (!$lower || !$upper) return false;
        $key = static fn($v) => self::oddsProduct(self::oddsParts($v), ['1',0]);
        return strcmp(min(array_map($key,$lower)), max(array_map($key,$upper))) > 0;
    }

    /** 凍結資料で確定できる逆転は、回答が片端だけを引用しても両端を判定材料から除く。 */
    private static function markInvertedRanges(array &$sources): void
    {
        $limits = $all = [];
        foreach ($sources as $ref=>$s) {
            $field = self::usageField($s['f']);
            if (!in_array($field,['place_min','place_max'],true) || ($s['scope'] ?? null) !== 'HORSE'
                || !in_array($s['s'],[21,18,15,12,9,6],true) || !self::rawRow($s)
                || !self::matchesOdds($s,$field)) continue;
            $all[$s['h'][0]][$s['s']][$field][$ref] = $s['v'];
            if ($field === $s['f']) $limits[$s['h'][0]][$s['s']][$field][$ref] = $s['v'];
        }
        // まず標準名だけで確定する逆転を維持し、別表記を含む全候補でも照合する。
        foreach (($limits === $all ? [$limits] : [$limits,$all]) as $group)
        foreach ($group as $slots) foreach ($slots as $at) {
            if (!isset($at['place_min'],$at['place_max'])) continue;
            $rows = $at['place_min'] + $at['place_max'];
            // 来歴不明の観測や独自単位が混ざった場合には、引用外まで判定を広げない。
            foreach ($rows as $ref=>$_) {
                if (!$sources[$ref]['_timed'] || !in_array(self::unitName($sources[$ref]),[null,'odds','倍'],true))
                    continue 2;
            }
            if (self::invertedRange($at['place_min'],$at['place_max'])) {
                foreach ($rows as $ref=>$_) $sources[$ref]['_inverted'] = true;
            }
        }
    }

    /** 引用・親の両端と、凍結資料で既に判明している本人・同時点の逆転を確認する。 */
    private static function invertedSlots(array $refs, array $sources, int $horse): array
    {
        $seen = $limits = $bad = [];
        while ($refs) {
            $ref = array_pop($refs);
            if (isset($seen[$ref]) || !isset($sources[$ref])) continue;
            $seen[$ref] = true;
            $s = $sources[$ref];
            foreach ($s['p'] ?? [] as $parent) $refs[] = $parent;
            $field = self::usageField($s['f']);
            if (!in_array($field, ['place_min','place_max'], true) || !is_int($s['s'])
                || $s['h'] !== [$horse] || ($s['scope'] ?? 'HORSE') !== 'HORSE'
                || !self::rawRow($s) || !self::matchesOdds($s, $field)) continue;
            $limits[$s['s']][$field][] = $s['v'];
            if (!empty($s['_inverted'])) $bad[$s['s']] = true;
        }
        foreach ($limits as $slot=>$at) {
            if (isset($at['place_min'],$at['place_max']) && self::invertedRange($at['place_min'],$at['place_max']))
                $bad[$slot] = true;
        }
        return $bad;
    }

    /**
     * 人気の上限と再計算の対象馬を時点別にそろえる。6分前の固定馬は過去にも存在し、
     * 取消馬の存在を確認できた時点と、それ以前の出走集合にだけ加える。順位の値から頭数は推定しない。
     * 任意の正本はサーバー内で渡す分前 => 馬番列。AI用の入力や回答にキーを足さない。
     */
    private static function marketRosters(array $frozen, array $sources, array $slotRunners): array
    {
        $sets = array_fill_keys([21,18,15,12,9,6], $frozen);
        foreach ($slotRunners as $slot=>$numbers) {
            self::need(isset($sets[$slot]), 'MARKET_ROSTER');
            $set = [];
            foreach (self::sequence($numbers, 'MARKET_ROSTER') as $h) {
                self::need(is_int($h) && $h >= 1 && $h <= 18 && !isset($set[$h]), 'MARKET_ROSTER');
                $set[$h] = true;
            }
            self::need(!array_diff_key($frozen, $set) && ($slot !== 6 || !array_diff_key($set,$frozen)),
                'MARKET_ROSTER');
            $sets[$slot] = $set;
        }
        foreach ($sources as $s) {
            $slot = $s['s'];
            if ($slot === 6 || !isset($sets[$slot]) || ($s['scope'] ?? null) !== 'HORSE'
                || count($s['h']) !== 1 || isset($sets[$slot][$s['h'][0]])
                || ($s['dependency_role'] ?? null) !== 'SIGNAL' || !self::rawRow($s)) continue;
            if (in_array($s['f'], ['win_rank','place_rank'], true)) {
                if (!is_int($s['v']) || $s['v'] < 1 || $s['v'] > 18 || !self::marketUnit($s,true)) continue;
            } elseif (!in_array($s['f'], ['win_odds','place_min','place_max'], true)
                || !self::matchesOdds($s,$s['f'])) continue;
            // 正本と採用市場が異なるときは一方を黙って採用しない。
            self::need(!isset($slotRunners[$slot]), 'MARKET_ROSTER');
            $sets[$slot][$s['h'][0]] = true;
        }
        // 6分前から過去へ調べる。後の正本・実測で出走が確かな馬は、その前にもいた。
        // 正本からの脱落は矛盾。正本のない時点では観測漏れを取消と解釈しない。
        // 引き継ぐのは馬番だけで、人気・価格や観測の有無は各時点の資料だけで判定する。
        $later = $frozen;
        foreach ([9,12,15,18,21] as $slot) {
            if (isset($slotRunners[$slot])) {
                self::need(!array_diff_key($later, $sets[$slot]), 'MARKET_ROSTER');
            } else {
                $sets[$slot] += $later;
            }
            $later = $sets[$slot];
        }
        return $sets;
    }

    /** 直接の親が実測人気ならその写しを照合。単勝から算出した順位は全頭から再計算する。 */
    private static function verifiedMarketRank(array $rank, array $sources, array $runners): bool
    {
        if (($rank['source_kind'] ?? null) !== 'DERIVED'
            || ($rank['scope'] ?? null) !== 'HORSE' || count($rank['h']) !== 1
            || !is_int($rank['v']) || !self::marketUnit($rank,true)
            || !in_array($rank['s'],[21,18,15,12,9,6],true)) return false;
        $horse = $rank['h'][0];
        if (!isset($runners[$horse])) return false;
        if (count($rank['p'] ?? []) === 1) {
            $p = $sources[$rank['p'][0]] ?? null;
            if ($p && $p['f'] === $rank['f'] && self::rawRow($p) && $p['s'] === $rank['s']
                && ($p['scope'] ?? null) === 'HORSE' && $p['h'] === [$horse]
                && ($p['dependency_role'] ?? null) === 'SIGNAL'
                && self::marketUnit($p,true) && $p['v'] === $rank['v']) return true;
        }
        if ($rank['f'] !== 'win_rank' || count($rank['p'] ?? []) !== count($runners)) return false;
        $prices = [];
        foreach ($rank['p'] as $ref) {
            $p = $sources[$ref] ?? null;
            if (!$p || $p['s'] !== $rank['s'] || $p['f'] !== 'win_odds' || !self::rawRow($p)
                || ($p['scope'] ?? null) !== 'HORSE' || count($p['h']) !== 1
                || ($p['dependency_role'] ?? null) !== 'SIGNAL' || !self::matchesOdds($p,'win_odds')) return false;
            $h = $p['h'][0];
            if (!isset($runners[$h]) || isset($prices[$h])) return false;
            $prices[$h] = self::oddsProduct(self::oddsParts($p['v']),['1',0]);
        }
        // 同値は馬番昇順。6分前の人気を過去の時点へ流用しない。
        $position = 1;
        foreach ($prices as $h=>$price) {
            $cmp = strcmp($price,$prices[$horse]);
            if ($cmp < 0 || ($cmp === 0 && $h < $horse)) ++$position;
        }
        return $position === $rank['v'];
    }

    /** 別スロットの実測順が逆なら、その組を使わない。供給元の時刻欠落・同時刻は逆転の証明にならない。 */
    private static function marketPairAvailable(array $times): bool
    {
        if (count($times) < 2) return false;
        krsort($times, SORT_NUMERIC);
        $earliest = null;
        foreach ($times as $slotTimes) {
            $prior = $earliest;
            foreach ($slotTimes as $time) {
                if ($time === null || ($prior !== null && self::withinFreeze($prior, $time))) return true;
                if ($earliest === null || self::withinFreeze($time, $earliest)) $earliest = $time;
            }
        }
        return false;
    }

    /** 変化率はSIGNALでも明記した2時点の元値が必要。CONTEXTには本人の直接引用も必要。 */
    private static function marketChangePair(array $s, array $change, array $refs, array $sources,
                                             int $horse, array $inverted): bool
    {
        [$metric,$from,$to] = $change;
        $signal = self::supportsHorse($s,$horse);
        $unit = self::unitName($s);
        if ((!$signal && ($s['dependency_role'] ?? null) !== 'CONTEXT') || ($s['scope'] ?? null) !== 'HORSE'
            || $s['h'] !== [$horse] || ($s['source_kind'] ?? null) !== 'DERIVED'
            || !(is_int($s['v']) || is_float($s['v'])) || count($s['p'] ?? []) !== 2
            || (!($signal && $unit === null) && !in_array($unit,['ratio','rate','percent','%','％'],true))
            || !in_array($from,[21,18,15,12,9],true) || !in_array($to,[18,15,12,9,6],true)
            || $from <= $to || ($s['s'] !== null && $s['s'] !== $to)) return false;
        $slots = [];
        $own = false;
        foreach ($s['p'] as $ref) {
            $p = $sources[$ref] ?? null;
            if (!$p || !self::rawRow($p) || $p['f'] !== $metric || ($p['scope'] ?? null) !== 'HORSE'
                || $p['h'] !== [$horse] || !self::supportsHorse($p,$horse)
                || !self::matchesOdds($p,$metric) || ($metric !== 'win_odds' && isset($inverted[$p['s']]))) return false;
            if (in_array($ref,$refs,true)) $own = true;
            $slots[$p['s']][] = $p['_marketObserved'];
        }
        // 変化幅・向きは呼出側で正本の算式に従い検証。比較自体は元値の時点だけで判定。
        return ($signal || $own) && isset($slots[$from],$slots[$to]) && self::marketPairAvailable($slots);
    }

    /** 通常の市場比較。別馬・別指標・同一時点の重複は比較対象にしない。
     * 派生出典の親は循環しても各出典を一度だけ調べ、元の観測時点で数える。 */
    private static function checkMarketComparison(array $refs, array $sources, int $horse, bool $requireFull = true): void
    {
        $seen = $times = [];
        $inverted = self::invertedSlots($refs, $sources, $horse);
        $direct = $refs;
        while ($refs) {
            $ref = array_pop($refs);
            if (isset($seen[$ref]) || !isset($sources[$ref])) continue;
            $seen[$ref] = true;
            $source = $sources[$ref];
            // 欠測の集計や写しを通じて、引用していない別時点の親を補わない。
            // 親も直接引用した場合は、その経路から通常どおり照合できる。
            if ($source['v'] === null) continue;
            $field = $source['f'];
            $change = self::marketChange($field);
            if ($change !== null) {
                // 記載区間と異なる親2件を、通常の価格比較に読み替えない。
                if ((in_array($ref,$direct,true) || self::supportsHorse($source,$horse))
                    && self::marketChangePair($source,$change,$direct,$sources,$horse,$inverted)) return;
                continue;
            }
            if (!self::supportsHorse($source, $horse)) continue;
            if (in_array($field,['win_rank','place_rank'],true)) {
                // 親の単勝は順位の検算にだけ使い、片方を人気・他方をオッズとする比較は作らない。
                if (empty($source['_marketRank'])) continue;
            } elseif (!empty($source['p'])) {
                if ($requireFull && !self::priceCopyMatches($source,$sources)) continue;
                foreach ($source['p'] as $parent) $refs[] = $parent;
                continue;
            }
            $slot = $source['s'];
            if ($source['h'] !== [$horse] || !in_array($slot,[21,18,15,12,9,6],true)) continue;
            if (isset($inverted[$slot]) && in_array(self::usageField($field), ['place_min','place_max'], true)) continue;
            if (!in_array($field,['win_rank','place_rank'],true)) {
                if (($source['source_kind'] ?? 'RAW') !== 'RAW') continue;
                if (!in_array($field,['win_odds','place_min','place_max'],true)
                    && !in_array(self::unitName($source),['odds','倍'],true)) continue;
                if ($field === null || !self::matchesOdds($source,$field)) continue;
            }
            $times[$field][$slot][] = $source['_marketObserved'];
        }
        foreach ($times as $slots) if (self::marketPairAvailable($slots)) return;
        self::need(false, 'MARKET_COMPARISON');
    }

    /** W・P の両方の親が直接読めるときは、丸め済みの 2.00 だけで断層を認めない。 */
    private static function gapThreshold(array $pair, array $sources, int $horse, int $next,
                                         string $metric, ?array $ownPrices, bool $below = false,
                                         bool $requireParents = true): bool
    {
        // W・Pは倍率。百分率や件数、着順、秒数を2倍の閾値と比較しない。
        if (!in_array(self::unitName($pair), [null,'ratio','rate','odds','倍','倍率','比','比率','×','x'], true)) return false;
        $ratio = $pair['v'];
        if (!(is_int($ratio) || is_float($ratio))) return false;
        if (!$below && $ratio < 2) return false;
        if ($below && ($ratio <= 0 || $ratio > 2 || ($metric === 'win_odds' && $ratio < 1))) return false;
        $prices = [];
        $parents = $pair['p'] ?? [];
        // DERIVEDのW・Pには両馬の計算元が必要。種別未記録の旧資料でも、
        // 時点不明や2.00ちょうどの表示比だけでは6分前の閾値を判定できない。
        if ($requireParents && !$parents && (($pair['source_kind'] ?? null) === 'DERIVED'
            || $pair['s'] !== 6 || $ratio == 2)) return false;
        $unresolved = 0;
        foreach ($parents as $ref) {
            $s = $sources[$ref] ?? null;
            if ($s === null) { ++$unresolved; continue; }
            // 既知の価格を余白・大文字の違いだけで意味不明な親にしない。
            $field = self::usageField($s['f']);
            if (!in_array($field, ['win_odds','place_min','place_max'], true)) {
                // 独自名・親付き派生値は正本側で確認。既知の着順・人気・別の断層比は価格ではない。
                if (!self::nonOdds($s) || (!empty($s['p']) && !self::nonMarketField($s['f'])
                    && !in_array(self::usageField($s['f']), ['win_rank','place_rank','rank','w','p'], true))) ++$unresolved;
                continue;
            }
            if ($s['s'] !== 6 || $field !== $metric || count($s['h']) !== 1
                || (array_key_exists('scope', $s) && $s['scope'] !== 'HORSE')) continue;
            $h = $s['h'][0];
            if ($h !== $horse && $h !== $next) continue;
            if (!self::matchesOdds($s, $metric) || !self::backedPrice($s,$sources)) return false;
            $price = self::oddsParts($s['v']);
            $value = self::oddsProduct($price, [$h === $horse ? '2' : '1', 0]);
            if (isset($prices[$h]) && $prices[$h] !== $value) return false;
            $prices[$h] = $value;
        }
        // 直接の親が明記され、全て判読できる場合は、片側の価格や人気1件だけで断層を認めない。
        if ($parents && count($prices) < 2 && !$unresolved) return false;
        if ($below) {
            // 表示2.00は両親の値で未達を確認できた場合だけ使用する。
            if (!isset($prices[$horse], $prices[$next]))
                return $pair['s'] === 6 && $ratio < 2 && (!$parents || $unresolved);
            return strcmp($prices[$next], $prices[$horse]) < 0;
        }
        if ($ownPrices !== null && isset($prices[$horse]) && !isset($ownPrices[$prices[$horse]])) return false;
        // 親が省略されている・間接参照の場合は従来どおり呼出側の検査を要する。
        return !isset($prices[$horse], $prices[$next]) || strcmp($prices[$next], $prices[$horse]) >= 0;
    }

    /** 最下位以外の断層なしは6分前のW・Pの両方で判定。片方の未達で欠測を0にしない。 */
    private static function checkGapMaterial(array $refs, array $sources, int $horse, int $next,
                                             bool $below): void
    {
        $valid = $seen = [];
        $inverted = isset(self::invertedSlots($refs,$sources,$horse)[6])
            || isset(self::invertedSlots($refs,$sources,$next)[6]);
        while ($refs) {
            $ref = array_pop($refs);
            if (isset($seen[$ref]) || !isset($sources[$ref])) continue;
            $seen[$ref] = true;
            $s = $sources[$ref];
            if ($s['v'] === null || !self::appliesToHorse($s,$horse)) continue;
            // 親にW・Pを持つ集計も許す。別馬のPAIRや別時点のW・P自体では穴埋めしない。
            if (!in_array($s['f'], ['W','P'], true)) {
                foreach ($s['p'] ?? [] as $parent) $refs[]=$parent;
                continue;
            }
            if (($s['scope'] ?? null) !== 'PAIR' || !in_array($next,$s['h'],true)
                || !in_array($s['s'],[6,null],true) || ($s['f'] === 'P' && $inverted)) continue;
            $metric = $s['f'] === 'W' ? 'win_odds' : 'place_min';
            if (self::gapThreshold($s,$sources,$horse,$next,$metric,null,$below)) $valid[$s['f']]=true;
        }
        self::need($below ? isset($valid['W'],$valid['P']) : $valid !== [], 'SCORE_MATERIAL_H3');
    }

    /** 断層は凍結人気の直下とのPAIRと上側本人の同じ券種のSIGNALの両方が必要。 */
    private static function checkGapSources(array $refs, array $sources, int $horse, ?int $next,
                                            bool $requireFull): void
    {
        $pairs = $own = [];
        self::need($next !== null, 'GAP_SUPPORT');
        $badPlace = isset(self::invertedSlots($refs, $sources, $horse)[6])
            || isset(self::invertedSlots($refs, $sources, $next)[6]);
        foreach ($refs as $ref) {
            $source = $sources[$ref];
            $horses = $source['h'];
            $scope = $source['scope'] ?? null;
            // 下側だけに属するHORSEを上側のfactsに加えない。
            self::need($scope !== 'HORSE' || $horses === [$horse], 'GAP_SUPPORT');
            if ($source['s'] !== null && $source['s'] !== 6) continue;
            // スロットを記録しない派生出典は、呼出側で親の時点を確認する。
            if (($scope === 'PAIR' || !array_key_exists('scope', $source))
                && count($horses) === 2 && in_array($horse, $horses, true)
                && in_array($next, $horses, true)) {
                $metric = match ($source['f']) {
                    'W'=>'win_odds', 'P'=>'place_min', default=>null,
                };
                if ($metric === null) {
                    // 独自名や集計は呼出側が式と親を検査する。
                    if (!self::nonMarketField($source['f'])
                        && !in_array(self::usageField($source['f']), ['win_odds','place_min','place_max','rank','win_rank','place_rank','w','p'], true))
                        $pairs['custom'][] = $source;
                } else $pairs[$metric][] = $source;
            }
            if ($horses === [$horse] && ($scope === 'HORSE' || !array_key_exists('scope', $source))
                && self::supportsHorse($source, $horse)) {
                // 価格の同値だけでは、時点が不明な本人の元オッズを6分前とはみなせない。
                $field = self::usageField($source['f']);
                if ($requireFull && $source['s'] !== 6 && in_array($field,['win_odds','place_min'],true)) continue;
                foreach (['win_odds','place_min'] as $metric) {
                    if ($metric === 'place_min' && $badPlace) continue;
                    if (!self::matchesOdds($source, $metric)) continue;
                    if (in_array($field, ['win_odds','place_min'],true)
                        && !self::backedPrice($source,$sources)) continue;
                    $own[$metric][self::oddsProduct(self::oddsParts($source['v']), ['2',0])] = true;
                }
            }
        }
        if ($own && isset($pairs['custom'])) return;
        foreach ($own as $metric=>$prices) {
            foreach ($pairs[$metric] ?? [] as $pair)
                if (self::gapThreshold($pair, $sources, $horse, $next, $metric, $prices, false, $requireFull)) return;
        }
        self::need(false, 'GAP_SUPPORT');
    }

    /** 加速で引用された実測値を12・9・6分の順に照合。補助資料の時点は固定しない。 */
    private static function checkAcceleration(array $refs, array $sources, int $horse, string $metric): void
    {
        $series = [];
        $inverted = $metric === 'win_odds' ? [] : self::invertedSlots($refs, $sources, $horse);
        foreach ($refs as $ref) {
            $source = $sources[$ref];
            ['v'=>$value, 's'=>$slot, 'h'=>$horses, 'f'=>$field] = $source;
            if (!in_array($slot, [12,9,6], true) || isset($inverted[$slot])
                || !self::matchesOdds($source, $metric)) continue;
            // 3時点とも本人の元オッズを直接引用する。派生値の時点や親を代用しない。
            if (!self::rawRow($source)) continue;
            if ($horses !== [$horse] || !self::supportsHorse($source, $horse)
                || (array_key_exists('scope', $source) && $source['scope'] !== 'HORSE')) continue;
            // 独自名は通常の市場比較と同じく単位が明示された同一項目に限る。意味は正本でも確認。
            if ($field !== $metric && !in_array(self::unitName($source), ['odds','倍'], true)) continue;
            $parts = self::oddsParts($value);
            // 同じ価格でも別観測の時刻で上書きしない。直接引用は最大4件。
            $series[$field][$slot][] = [self::oddsProduct($parts, ['1',0]), $parts, $source['_marketObserved']];
        }
        foreach ($series as $times) {
            if (!isset($times[12], $times[9], $times[6])) continue;
            foreach ($times[12] as [$x,$a,$t12]) foreach ($times[9] as [$y,$b,$t9]) foreach ($times[6] as [$z,$c,$t6]) {
                if (($t12 !== null && $t9 !== null && !self::withinFreeze($t12,$t9))
                    || ($t9 !== null && $t6 !== null && !self::withinFreeze($t9,$t6))
                    || ($t12 !== null && $t6 !== null && !self::withinFreeze($t12,$t6))) continue;
                if (strcmp($x,$y) > 0 && strcmp($y,$z) > 0
                    && strcmp(self::oddsProduct($b,$b), self::oddsProduct($a,$c)) > 0) return;
            }
        }
        self::need(false, 'MARKET_TIMES');
    }

    /** 引用した出典の収録済みの親をたどる。祖先が複数の経路で現れても1回だけ調べる。 */
    private static function sourceTree(array $refs, array $sources): array
    {
        $tree = [];
        while ($refs) {
            $ref = array_pop($refs);
            if (isset($tree[$ref]) || !isset($sources[$ref])) continue;
            $tree[$ref] = $sources[$ref];
            foreach ($sources[$ref]['p'] ?? [] as $parent) $refs[] = $parent;
        }
        return $tree;
    }

    /** 使用制限だけに使う比較名。出典の原文や採点に使う項目名は変更しない。 */
    private static function usageField(?string $field): string
    {
        return strtolower(preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $field ?? '') ?? '');
    }

    /** 使用制限と既知点の両方で同じ通常OPIの表記を判別。出典名・値は変更しない。 */
    private static function opiField(?string $field): ?string
    {
        if ($field === null || stripos($field, 'opi') === false) return null;
        $name = self::usageField($field);
        return in_array($name, ['opi','raw_opi','unadjusted_opi','未補正opi'], true) ? $name : null;
    }

    /** 計算元に実測価格が明記されているなら、本人の有効な6分前価格を少なくとも1件確認する。
     * 過去平均など別の項目のみ、または外部原簿だけの照合は引き続き呼出側で行う。
     */
    private static function opiPriceMatches(array $refs, array $sources, int $horse): bool
    {
        $hasPrice = false;
        $seen = [];
        while ($refs) {
            $ref = array_pop($refs);
            if (isset($seen[$ref]) || !isset($sources[$ref])) continue;
            $seen[$ref] = true;
            $s = $sources[$ref];
            if (!in_array(self::usageField($s['f']), ['win_odds','place_min','place_max'], true)) {
                foreach ($s['p'] ?? [] as $parent) $refs[] = $parent;
                continue;
            }
            // 標準の価格行に到達したら、その写し自体と実測を照合する。
            // 転記違いの行を飛ばして祖先の価格だけを借りず、独立の経路は残す。
            $hasPrice = true;
            if ($s['s'] === 6 && $s['h'] === [$horse] && ($s['scope'] ?? null) === 'HORSE'
                && empty($s['_inverted']) && self::matchesOdds($s,$s['f'])
                && self::backedPrice($s,$sources)) return true;
        }
        return !$hasPrice;
    }

    /** 直接の引用と、欠測時に未引用の集計を調べる場合で利用条件を統一する。 */
    private static function sourceUsageIssue(array $s, bool $allowOpi): ?string
    {
        // 禁止項目との照合だけに使用する。出典名、field、表示値は書き換えない。
        if (!empty($s['_marketLate'])) return 'SOURCE_OBSERVED_AFTER_FREEZE';
        $name = self::usageField($s['f'] ?? null);
        // 過去走、未使用の資料、明示した欠測を今回レースのオッズとして扱わない。
        if ($s['v'] !== null) {
            // 区間名からも3分前・発走時などの混入を検出。親やスロットのない摘要にも適用。
            $change = self::marketChange($name);
            if ($change !== null && ($change[1] < 6 || $change[2] < 6)) return 'SOURCE_LATE_MARKET';
            if ($s['s'] !== null && $s['s'] < 6 && ($change !== null || self::opiField($name) !== null
                || in_array($name, ['win_odds','place_min','place_max','win_rank','place_rank'], true)
                || (in_array($name, ['w','p'], true) && ($s['scope'] ?? null) === 'PAIR'))) return 'SOURCE_LATE_MARKET';
        }
        if (in_array($name, ['adjusted_opi','corrected_opi','補正opi','補正済みopi'],true)
            || (!$allowOpi && self::opiField($name) !== null)) return 'SOURCE_OPI';
        // 過去回収率専用の母数を通常の出走数・類似成績の母数と区別する。
        // 今回の結果に限定した項目名だけを拒否し、過去走の着順を巻き込まない。
        if (preg_match('/\A(?:past_(?:win|place)_(?:return_rate|roi)_(?:count|sample_size|denominator)'
            .'|過去の?(?:単勝|複勝)回収率の?(?:専用)?母数'
            .'|current_race_(?:finish|finish_rank|result|(?:win_|place_)?payout)'
            .'|今回レースの?(?:着順|結果|払戻金?))\z/u', $name)) return 'SOURCE_EXCLUDED';
        if (in_array($name, ['馬眼力指数','baganriki_index','推定確定単勝','推定確定複勝',
                '推定確定単勝オッズ','推定確定複勝オッズ','estimated_final_win_odds',
                'estimated_final_place_odds','estimated_final_place_min','estimated_final_place_max',
                '過去単勝回収率','過去複勝回収率','過去の単勝回収率','過去の複勝回収率',
                'past_win_return_rate','past_place_return_rate','past_win_roi','past_place_roi'],true)) {
            return 'SOURCE_EXCLUDED';
        }
        return null;
    }

    /** 引用した市場資料の時点とOPIの用途を確認する。集計も収録された元資料までたどる。 */
    private static function checkSourceUsage(array $refs, array $sources, bool $allowOpi): void
    {
        foreach (self::sourceTree($refs,$sources) as $s) {
            $issue = self::sourceUsageIssue($s,$allowOpi);
            if ($issue !== null) self::need(false,$issue);
        }
    }

    /** 1件ずつ親が明記された同一価格の写しに限り、本人の実測SIGNALの出典名に戻す。 */
    private static function priceSignalRoot(string $ref, int $horse, array $sources): ?string
    {
        $first = $sources[$ref] ?? null;
        $metric = self::usageField($first['f'] ?? null);
        if (!$first || !in_array($metric, ['win_odds','place_min','place_max'], true)
            || !in_array($first['s'], [21,18,15,12,9,6], true)) return null;
        $price = null;
        // 親の循環は出典一覧の展開時に検査済み。複数親では元信号を推定しない。
        while (isset($sources[$ref])) {
            $s = $sources[$ref];
            if (self::usageField($s['f']) !== $metric || $s['s'] !== $first['s']
                || ($s['scope'] ?? null) !== 'HORSE' || $s['h'] !== [$horse]
                || !self::supportsHorse($s,$horse) || !empty($s['_inverted'])
                || !self::matchesOdds($s,$s['f'])) return null;
            $value = self::oddsProduct(self::oddsParts($s['v']), ['1',0]);
            if ($price !== null && $price !== $value) return null;
            if (self::rawRow($s)) return $ref;
            if (($s['source_kind'] ?? null) !== 'DERIVED' || count($s['p'] ?? []) !== 1) return null;
            $price = $value;
            $ref = $s['p'][0];
        }
        return null;
    }

    /**
     * ひとつの根拠に不可欠な本人の元価格を特定できる場合だけ返す。
     * 価格の同値、依存グループのラベル、確認欄の余分な引用では結び付けない。
     * 独自式・複数の比較区間・能力・類似集計などは正本で独立性を確認する。
     */
    private static function priceSignals(array $entry, int $horse, array $sources): array
    {
        $family = $entry['family'];
        if ($family === 'ability') return [];
        $refs = $entry['source_refs'] ?? [];
        // 2時点の単勝人気だけを比較した場合、全頭から算出した順位には本人の元単勝が必須。
        // 実測人気とその写しは、時点や値の一致だけで単勝と結び付けない。
        if ($family === 'market' && count($refs) === 2 && $sources[$refs[0]]['f'] === 'win_rank') {
            $keys = [];
            foreach ($refs as $ref) {
                $rank = $sources[$ref];
                if ($rank['f'] !== 'win_rank' || empty($rank['_marketRank'])
                    || $rank['h'] !== [$horse] || !self::supportsHorse($rank,$horse)) return [];
                $origin = $rank['_rankOrigin'];
                if ($origin !== null && $sources[$origin]['f'] === 'win_odds') $keys[$origin] = true;
            }
            return $keys;
        }
        $pairs = $prices = $indices = $changes = [];
        foreach ($refs as $ref) {
            $s = $sources[$ref];
            $field = $s['f'];
            if ($family === 'market' && self::marketChange($field) !== null) {
                $changes[] = $s;
            } elseif ($family === 'gap' && in_array($field, ['W','P'], true)) {
                $pairs[] = $s;
            } elseif ($family === 'similar_value' && self::opiField($field) !== null) {
                $indices[] = $s;
            } elseif (in_array(self::usageField($field), ['win_odds','place_min','place_max'], true)) {
                $prices[$ref] = $s;
            } else return [];
        }
        if ($changes) {
            if (count($changes) !== 1 || count($changes[0]['p'] ?? []) !== 2) return [];
            foreach ($changes[0]['p'] as $parent) {
                if (!isset($sources[$parent])) return [];
                $prices[$parent] = $sources[$parent];
            }
        }
        $keys = $times = $fields = [];
        foreach ($prices as $ref=>$s) {
            $origin = self::priceSignalRoot((string)$ref,$horse,$sources);
            if ($origin === null) return [];
            $keys[$origin] = true;
            $fields[self::usageField($s['f'])] = true;
            $times[$s['s']] = true;
        }
        if ($family === 'market') {
            $n = ($entry['market_claim']['kind'] ?? '') === 'ACCELERATION' ? 3 : 2;
            return count($keys) === $n && count($times) === $n && count($fields) === 1 ? $keys : [];
        }
        if ($family === 'win_place') {
            return count($keys) === 2 && count($times) === 1 && count($fields) === 2
                && isset($fields['win_odds']) ? $keys : [];
        }
        if ($family === 'similar_value' && count($indices) === 1) {
            $idx = $indices[0];
            if (($idx['scope'] ?? null) !== 'HORSE' || $idx['h'] !== [$horse] || $idx['s'] !== 6
                || ($idx['source_kind'] ?? null) !== 'DERIVED') return [];
            if (!$keys && self::supportsHorse($idx,$horse)) {
                // 未補正OPI自体がSIGNALでも、価格が一意なら元信号に戻す。
                // 過去平均等の補助資料は別の市場信号に数えない。未収録や複合式は正本で確認。
                foreach ($idx['p'] ?? [] as $parent) {
                    $p = $sources[$parent] ?? null;
                    if (!$p || $p['v'] === null) return [];
                    if (($p['dependency_role'] ?? null) === 'CONTEXT' && self::rawRow($p)
                        && str_starts_with(self::usageField($p['f']),'past_')) continue;
                    $origin = self::priceSignalRoot($parent,$horse,$sources);
                    if ($origin === null || $sources[$origin]['s'] !== 6) return [];
                    $keys[$origin] = true;
                }
                return count($keys) === 1 ? $keys : [];
            }
            if (count($keys) !== 1 || !isset($times[6])) return [];
            $parents = self::sourceTree($idx['p'] ?? [],$sources);
            return isset($parents[array_key_first($keys)]) ? $keys : [];
        }
        if (count($keys) !== 1 || !isset($times[6])) return [];
        $ref = array_key_first($keys);
        if ($family === 'gap' && count($pairs) === 1
            && isset($fields[$pairs[0]['f'] === 'W' ? 'win_odds' : 'place_min'])) {
            foreach ($pairs[0]['p'] ?? [] as $parent) {
                if (self::priceSignalRoot($parent,$horse,$sources) === (string)$ref) return $keys;
            }
        }
        return [];
    }

    /** すべての肯定根拠が同じ元価格を介して直接または間接につながれば独立数は1。 */
    private static function checkTierSignals(array $support, int $horse, array $sources): void
    {
        $groups = [];
        foreach ($support as $entry) {
            $keys = self::priceSignals($entry,$horse,$sources);
            if (!$keys) return;
            foreach ($groups as $i=>$group) {
                if (!array_intersect_key($group,$keys)) continue;
                $keys += $group;
                unset($groups[$i]);
            }
            $groups[] = $keys;
        }
        self::need(count($groups) !== 1, 'TIER_A_SHARED_SIGNAL');
    }

    /** 回答内部と圧縮入力の出典を照合。適用範囲と独立数は呼出側で検証する。 */
    private static function checkDetails(array $row, string $tier, bool $last, bool $legacy,
                                         array &$factsSeen, bool $withRevision, ?array $sources, ?int $next,
                                         int $size, bool $requireFull): void
    {
        foreach (['rank_reason', 'evidence_rank_reason', 'explanation'] as $key) {
            self::checkText($row, $key, strtoupper($key));
        }
        $support = [];
        foreach ($row['evidence'] as $entry) {
            // IDだけの抜粋には family_review も出典の対応表もない。
            if (!isset($entry['family'])) continue;
            if ($withRevision) {
                self::need(!array_diff(array_keys($entry), ['evidence_id','family','dependency_group',
                    'source_refs','facts','observation','interpretation','market_claim']), 'EVIDENCE_FIELDS');
            }
            $support[$entry['family']] = $entry;
            self::checkText($entry, 'interpretation', 'INTERPRETATION');
            self::checkText($entry, 'observation', 'OBSERVATION');
            if (isset($entry['observation']) && $entry['family'] !== 'market') {
                // 30字の目安がある理由・解釈には適用しない。改行・補助平面の文字も1文字。
                self::need(preg_match('/\A.{1,20}\z/us', $entry['observation']) === 1, 'OBSERVATION');
            }
            self::checkText($entry, 'dependency_group', 'DEPENDENCY_GROUP');
            self::checkMarket($entry, $legacy);
            if (!array_key_exists('source_refs', $entry) && !array_key_exists('facts', $entry)) continue;
            $refs = self::sourceRefs($entry, true, 'EVIDENCE_REFS');
            self::need(count($refs) <= 4 && count(array_unique($refs, SORT_STRING)) === count($refs),
                'EVIDENCE_REFS');
            if ($entry['family'] === 'gap') {
                // 固定人気の最下位には直下の馬がいない。他の馬もPAIRと本人SIGNALが必要。
                self::need(!$last && count($refs) >= 2, 'GAP_SUPPORT');
            }
            $facts = self::sequence($entry['facts'] ?? null, 'EVIDENCE_FACTS');
            self::need(count($facts) === count($refs), 'EVIDENCE_FACTS');
            $odds = [];
            // 参照の並びは拘束せず、同じ文字列を1回ずつ消費する。
            foreach ($facts as $fact) {
                self::need(is_array($fact) && is_scalar($fact['value'] ?? null)
                    && (!is_float($fact['value']) || is_finite($fact['value']))
                    && (!is_string($fact['value']) || preg_match('//u', $fact['value']) === 1)
                    && (!$withRevision || count($fact) === 2), 'EVIDENCE_FACTS');
                $pos = array_search($fact['source_ref'] ?? null, $refs, true);
                self::need($pos !== false, 'EVIDENCE_FACTS');
                $v = $fact['value'];
                $source = $fact['source_ref'];
                if ($sources !== null) {
                    self::need(isset($sources[$source]), 'SOURCE_REF');
                    self::need($sources[$source]['v'] === $v, 'FACT_VALUE');
                }
                // 同一応答で同じ凍結出典を別の馬・系統が引用しても、値と型は一つ。
                if (!$legacy) {
                    self::need(!isset($factsSeen[$source]) || $factsSeen[$source] === $v, 'FACT_CONFLICT');
                    $factsSeen[$source] = $v;
                }
                if ((is_int($v) || is_float($v)) && $v >= 1) $odds[] = $v;
                unset($refs[$pos]);
            }
            if ($sources !== null) {
                $supported = false;
                foreach ($entry['source_refs'] as $ref) {
                    if (self::supportsHorse($sources[$ref], $row['horse_no'])) {
                        $supported = true;
                        break;
                    }
                }
                self::need($supported, 'SOURCE_SCOPE');
                if ($entry['family'] === 'gap') {
                    self::checkGapSources($entry['source_refs'], $sources, $row['horse_no'], $next, $requireFull);
                }
            }
            // 引用順は時刻順とは限らない。どの3値でも支持加速が成立しない場合だけ拒否する。
            // 馬番、指標、各値の実際の時刻と短縮率の再計算は正本で行う。
            if (($entry['market_claim']['kind'] ?? null) === 'ACCELERATION') {
                self::need(self::canAccelerate($odds), 'MARKET_ODDS');
                if ($sources !== null) self::checkAcceleration($entry['source_refs'], $sources,
                    $row['horse_no'], $entry['market_claim']['metric']);
            } elseif ($sources !== null && ($entry['market_claim']['kind'] ?? null) === 'OTHER') {
                self::checkMarketComparison($entry['source_refs'], $sources, $row['horse_no'], $requireFull);
            }
        }
        if (array_key_exists('family_review', $row)) {
            $review = $row['family_review'];
            self::need(is_array($review) && count($review) === count(self::FAMILIES), 'FAMILY_REVIEW');
            $missing = false;
            foreach (self::FAMILIES as $name) {
                $item = $review[$name] ?? null;
                $entry = $support[$name] ?? null;
                self::need(is_array($item) && (!$withRevision ||
                    !array_diff(array_keys($item), ['status','evidence_ids','source_refs','reason'])), 'FAMILY_REVIEW');
                $status = $item['status'] ?? null;
                self::need(in_array($status, ['SUPPORTED','NO_SUPPORT','DATA_MISSING'], true)
                    && ($status === 'SUPPORTED') === ($entry !== null), 'FAMILY_STATUS');
                if ($status === 'DATA_MISSING') $missing = true;
                self::need(($item['evidence_ids'] ?? null) === ($entry ? [$entry['evidence_id']] : []),
                    'FAMILY_IDS');
                $refs = self::sourceRefs($item, $status !== 'DATA_MISSING', 'FAMILY_REFS');
                foreach ($entry['source_refs'] ?? [] as $ref) {
                    self::need(in_array($ref, $refs, true), 'FAMILY_REFS');
                }
                self::checkText($item, 'reason', 'FAMILY_REASON');
            }
            // 他系統の欠測で有効な根拠を取り消さない。A/Bの独立性判定はここでは行わない。
            if (!$support) self::need($tier === ($missing ? 'UNVERIFIED' : 'C'), 'FAMILY_TIER');
            if ($last) {
                self::need(!isset($support['gap']), 'GAP_SUPPORT');
                // 固定最下位は本人の下にペアを作れない。欠測を0点に置き換えない。
                if (!$legacy) self::need(in_array($row['scores']['H3'], [0, null], true), 'GAP_SCORE');
            }
        }
        if (array_key_exists('score_evidence', $row)) {
            $scores = $row['score_evidence'];
            self::need(is_array($scores) && count($scores) === count(self::CAPS), 'SCORE_EVIDENCE');
            // 旧試験の7欄すべてが空オブジェクトの抜粋に限る。実回答の必須欄は従来どおり。
            $excerpt = !array_key_exists('family_review', $row)
                && !array_filter($scores, static fn($item) => $item !== []);
            foreach (self::CAPS as $name => $_) {
                $item = $scores[$name] ?? null;
                self::need(is_array($item), 'SCORE_EVIDENCE');
                if ($excerpt) continue;
                self::sourceRefs($item, $row['scores'][$name] !== null, 'SCORE_REFS');
                self::checkText($item, 'reason', 'SCORE_REASON');
                self::need(!array_diff(array_keys($item), ['source_refs','reason']), 'SCORE_EVIDENCE');
            }
        }
        if (array_key_exists('counterevidence', $row)) {
            $counter = self::sequence($row['counterevidence'], 'COUNTER_LIMIT');
            self::need(count($counter) <= 1, 'COUNTER_LIMIT');
            foreach ($counter as $item) {
                self::need(is_array($item) && (!$withRevision ||
                    !array_diff(array_keys($item), ['source_refs','reason'])), 'COUNTER_REFS');
                self::sourceRefs($item, true, 'COUNTER_REFS');
                self::checkText($item, 'reason', 'COUNTER_REASON');
            }
        }
        if ($withRevision && isset($row['family_review'])) self::checkFamilyScores($row, $last, $sources, $size, $requireFull);
        if ($sources !== null) {
            foreach (['family_review','score_evidence','counterevidence'] as $group) {
                foreach ($row[$group] ?? [] as $key => $item) {
                    $known = $applicable = $foreignPrice = false;
                    $refs = $item['source_refs'] ?? [];
                    foreach ($refs as $ref) {
                        self::need(isset($sources[$ref]), 'SOURCE_REF');
                        $s = $sources[$ref];
                        // 反証の各直接引用は、その馬に適用できる観測に限る。
                        // 能力資料には別馬の過去走を混ぜない。PAIRの親や集計の内訳は別途照合。
                        if ($requireFull && $group === 'counterevidence') {
                            self::need($s['v'] !== null, 'SOURCE_MISSING');
                            self::need(self::appliesToHorse($s, $row['horse_no']), 'SOURCE_SCOPE');
                        }
                        if ($s['v'] === null) continue;
                        // 単複とV2・V5の直接の個別価格は本人のものに限る。
                        // 断層ペアや順位・集計の計算元として登録された他馬の価格は対象外。
                        if ($requireFull && ($s['scope'] ?? null) === 'HORSE'
                            && in_array(self::usageField($s['f']), ['win_odds','place_min','place_max'], true)
                            && (($group === 'family_review' && $key === 'win_place')
                                || ($group === 'score_evidence' && in_array($key,['H5','V2','V5'],true)))) {
                            if (!self::appliesToHorse($s, $row['horse_no'])) $foreignPrice = true;
                        }
                        if ($requireFull && ($s['scope'] ?? null) === 'HORSE'
                            && (($group === 'family_review' && $key === 'ability')
                                || ($group === 'score_evidence' && in_array($key,['H1','V2'],true)))
                            && (str_starts_with($s['f'] ?? '', 'past_')
                                || in_array($s['f'], ['finish','finish_rank','last_3f'],true)
                                || ($s['f'] === 'rank' && $s['s'] === null))) {
                            self::need(self::appliesToHorse($s, $row['horse_no']), 'SOURCE_SCOPE');
                        }
                        $known = true;
                        if (self::appliesToHorse($s, $row['horse_no'])) $applicable = true;
                    }
                    // 未取得資料を確認した記録は残す。反証・既知点・判定済みの裏付けを
                    // 欠測値だけで済ませない。実測0、false、文字列 "0" は null と区別する。
                    $missingItem = ($group === 'family_review' && $item['status'] === 'DATA_MISSING')
                        || ($group === 'score_evidence' && $row['scores'][$key] === null);
                    $allowOpi = ($group === 'family_review' && $key === 'similar_value')
                        || ($group === 'score_evidence' && $key === 'V2');
                    if (!$refs || $missingItem) {
                        // 欠測理由に添える確認済み出典にも、禁止指標は使わない。
                        if ($requireFull && $refs) self::checkSourceUsage($refs, $sources, $allowOpi);
                        self::need(!$foreignPrice, 'SOURCE_SCOPE');
                        continue;
                    }
                    self::need($known, 'SOURCE_MISSING');
                    self::need($applicable, 'SOURCE_SCOPE');
                    if ($requireFull && $next !== null && (($group === 'family_review' && $key === 'gap')
                        || ($group === 'score_evidence' && $key === 'H3'))) {
                        $status = $row['family_review']['gap']['status'] ?? null;
                        $below = $status === 'NO_SUPPORT';
                        // 支持があれば0点も採点欄のPAIRを照合。確認欄の欠落を支持と誤認しない。
                        if ($below || ($key === 'H3' && ($status === 'SUPPORTED' || $row['scores']['H3'] > 0))) {
                            self::checkGapMaterial($refs, $sources, $row['horse_no'], $next, $below);
                        }
                    }
                    if ($requireFull && $group === 'family_review') {
                        // 肯定なら実際の好走根拠、支持なしなら確認欄の引用だけで判定する。
                        // 採点欄や他系統にだけある資料を借用しない。
                        $used = $support[$key]['source_refs'] ?? $refs;
                        if ($key === 'market' && $item['status'] === 'NO_SUPPORT') {
                            self::checkMarketComparison($used, $sources, $row['horse_no']);
                        }
                        $material = ['ability'=>'H1','win_place'=>'H5','similar_value'=>'SIMILAR'][$key] ?? null;
                        if ($material !== null) {
                            self::checkScoreMaterial($row['horse_no'], $material, 0, $used, $sources, true,
                                $item['status'] === 'SUPPORTED');
                        }
                    }
                    if ($requireFull && $group === 'score_evidence' && $key === 'H2') {
                        // 好走根拠と採点の資料は別々に確認する。支持なしの0点も比較が必要。
                        self::checkMarketComparison($refs, $sources, $row['horse_no']);
                    }
                    if ($withRevision && $group === 'score_evidence'
                        && (in_array($key, ['H5','V2','V5'], true)
                            || ($requireFull && in_array($key, ['H1','H4'], true)))) {
                        self::checkScoreMaterial($row['horse_no'], $key, $row['scores'][$key], $refs, $sources, $requireFull);
                    }
                    if ($requireFull) {
                        // 引用が許された用途かを確認。欠測申告との照合は全欄の検査後。
                        self::checkSourceUsage($refs, $sources, $allowOpi);
                        // 本人の資料自体が不足する場合は従来の項目別診断を優先する。
                        self::need(!$foreignPrice, 'SOURCE_SCOPE');
                    }
                }
            }
            if ($requireFull && $tier === 'A') {
                self::checkTierSignals($support, $row['horse_no'], $sources);
            }
            if ($requireFull && in_array(null, $row['scores'], true)
                && isset($row['family_review'], $row['score_evidence'])) {
                self::checkMissingScores($row, $sources, $next);
            }
        }
    }

    /**
     * 欠測の検査は「既知点の引用検査に通る」とは区別する。外部出典や未解決の親が
     * あるだけでは採点可能としない。採用時点が確かで一意な元資料は引用漏れも調べる。
     * 点数・支持の有無・順位を推定せず、該当項目だけ訂正対象として通知する。
     */
    private static function checkMissingScores(array $row, array $sources, ?int $next): void
    {
        $horse = $row['horse_no'];
        $points = $row['scores'];
        $cited = [];
        foreach (['family_review','score_evidence'] as $group) {
            foreach ($row[$group] as $item) {
                foreach ($item['source_refs'] as $ref) $cited[$ref] = true;
            }
        }
        $cited = self::sourceTree(array_keys($cited), $sources);
        $ability = $opi = false;
        $market = $observations = $stats = $pairs = [];
        foreach ($sources as $ref=>$s) {
            if ($s['v'] === null || !self::appliesToHorse($s, $horse)) continue;
            $field = $s['f'];
            $slot = $s['s'];
            $scope = $s['scope'] ?? null;
            $kind = $s['source_kind'] ?? null;
            $v = $s['v'];
            $unit = self::unitName($s);
            // 未引用の独自資料や利用時刻を確認できない旧資料は正本で照合する。
            if (!isset($cited[$ref]) && (!$s['_timed'] || !in_array($kind, ['RAW','DERIVED'], true))) continue;
            if ($scope === 'PAIR' && $next !== null && $points['H3'] === null
                && in_array($next,$s['h'],true) && in_array($field,['W','P'],true)
                && ($slot === 6 || $slot === null)) {
                // 実際に引用できない比で、片方が判定不能な断層を既知としない。
                if (self::knownParents($s,$sources)) $pairs[] = $s;
                continue;
            }
            if (!in_array($scope, ['HORSE','COHORT'], true)) continue;
            if (in_array($field,self::SAMPLE_FIELDS,true)) {
                // 率と母数を別の集団・時点から取り合わせない。複数の組合せがあれば正本で確定。
                if (!in_array($kind, [null,'RAW','DERIVED'],true)) continue;
                if (($kind === 'DERIVED' || !empty($s['p'])) && !self::knownParents($s,$sources)) continue;
                // 同時刻の別集計の母数が増えても、一意な組まで不明に戻さない。
                $group = self::sampleGroup($s);
                if (str_ends_with($field,'_rate')) {
                    // 同じ母数でも3着内率と5着内率は別の事象。同一事象の別名は同じ欄で扱う。
                    $event = str_ends_with($field,'top3_rate') ? 3 : 5;
                    if (self::validRate($s) && $unit !== null && !self::rateCopy($s,$sources))
                        $stats[$group]['rate'][$event][$ref] = $s;
                } elseif (is_int($v) && $v > 0 && in_array($unit, ['count','件','頭','走'],true)) {
                    $stats[$group]['count'][$ref] = $s;
                }
                continue;
            }
            if ($scope !== 'HORSE') continue;
            if (in_array(self::opiField($field), ['raw_opi','unadjusted_opi','未補正opi'], true) && $slot === 6
                && (is_int($v) || is_float($v)) && isset($cited[$ref])
                && (($kind === 'RAW' && self::rawRow($s))
                    || (isset($s['formula_id'],$s['formula_version']) && self::knownParents($s,$sources,true)
                        && self::opiPriceMatches($s['p'],$sources,$horse)))) $opi = true;
            // H1で引用した過去成績の率は、親を確認できた派生値でもV2の能力資料になる。
            // 市場の実測値だけに絞る前に、採点済みと同じ条件で確認する。
            if (in_array($field,['past_top3_rate','past_top5_rate'],true)
                && isset($cited[$ref]) && $unit !== null && self::pastRate($s,$sources,true)) $ability = true;
            if (!self::rawRow($s) && empty($s['_marketRank'])) continue;
            // 旧資料の rank は人気との区別が必要。着順と明記され、時点のない実測だけを使う。
            if ($field === 'rank' && $slot === null && in_array($unit,['着','着順'],true)
                && is_int($v) && $v >= 1) $ability = true;
            if (in_array($field, ['finish','past_finish','finish_rank','past_rank'],true)
                && is_int($v) && $v >= 1 && in_array($unit,[null,'rank','着','着順','順位'],true)) $ability = true;
            if (in_array($field,['last_3f','past_last_3f'],true) && (is_int($v) || is_float($v))
                && $v > 0 && in_array($unit, ['s','sec','secs','second','seconds','秒'],true)) $ability = true;
            if (!in_array($slot,[21,18,15,12,9,6],true)) continue;
            if (in_array($field, ['win_rank','place_rank'],true)) {
                // 遅着の元資料を含む未引用の派生人気は、正当な欠測を否定する証拠にならない。
                if (empty($s['_marketRank']) || (!self::rawRow($s) && !self::knownParents($s,$sources))) continue;
            } elseif (!empty($s['_inverted']) || !in_array($field,['win_odds','place_min','place_max'],true)
                || !in_array($unit, [null,'odds','倍'],true) || !self::matchesOdds($s,$field)) continue;
            $price = self::oddsProduct(self::oddsParts($v), ['1',0]);
            $signal = self::supportsHorse($s,$horse);
            $market[$slot][$field][$price] = ($market[$slot][$field][$price] ?? false) || $signal;
            if ($signal) $observations[$slot][$field][] = $s['_marketObserved'];
        }
        self::need(!$ability || $points['H1'] !== null, 'FALSE_MISSING_H1');
        $times = [];
        $winPlace = $range = $current = $badPlace = false;
        foreach ($market as $slot=>$values) {
            // 採用値が複数残る指標は断定しない。上下逆転ならその時点の単勝だけ残す。
            $at = array_filter($values, static fn($prices)=>count($prices) === 1);
            if (isset($values['place_min'],$values['place_max'])
                && (!isset($at['place_min'],$at['place_max'])
                    || strcmp(array_key_first($at['place_min']),array_key_first($at['place_max'])) > 0)) {
                unset($at['place_min'],$at['place_max']);
                if ($slot === 6) $badPlace = true;
            }
            foreach ($at as $field=>$prices) {
                if (reset($prices)) $times[$field][$slot] = $observations[$slot][$field];
            }
            $place = isset($at['place_min']) || isset($at['place_max']);
            if (isset($at['win_odds']) && $place) $winPlace = true;
            if (isset($at['place_min'],$at['place_max'])) $range = true;
            if ($slot === 6 && ($place || isset($at['win_odds']))) $current = true;
        }
        if ($points['H2'] === null) {
            foreach ($times as $slots) self::need(!self::marketPairAvailable($slots), 'FALSE_MISSING_H2');
        }
        if ($pairs) {
            self::need(!self::knownGap($pairs,$sources,$horse,$next,$badPlace), 'FALSE_MISSING_H3');
        }
        $sample = self::knownSample($stats,$row,$sources);
        self::need(!$sample || $points['H4'] !== null, 'FALSE_MISSING_H4');
        self::need(!$winPlace || $points['H5'] !== null, 'FALSE_MISSING_H5');
        self::need($points['V2'] !== null || !$ability || !($current || $opi), 'FALSE_MISSING_V2');
        self::need(!($range || $sample) || $points['V5'] !== null, 'FALSE_MISSING_V5');
    }

    /** 途中の親だけが登録済みでも、未収録・欠測の元データから採点可能とは断定しない。 */
    private static function knownParents(array $s, array $sources, bool $allowOpi = false): bool
    {
        if (empty($s['p'])) return false;
        $todo = $s['p'];
        $seen = [];
        while ($todo) {
            $ref = array_pop($todo);
            if (isset($seen[$ref])) continue;
            $seen[$ref] = true;
            $parent = $sources[$ref] ?? null;
            if (!isset($parent['v']) || !empty($parent['_inverted']) || (($parent['source_kind'] ?? null) === 'DERIVED'
                && empty($parent['p']))) return false;
            // 採点に使えない親を含む未引用の集計を理由に、正当な欠測を拒まない。
            if (self::sourceUsageIssue($parent,$allowOpi) !== null) return false;
            foreach ($parent['p'] ?? [] as $p) $todo[] = $p;
        }
        return true;
    }

    /** 親が1出典に特定できるかを確認。重複した参照や種別の省略で転記の照合を飛ばさない。 */
    private static function singleParentRef(array $s): ?string
    {
        $parents = $s['p'] ?? [];
        if (!$parents) return null;
        foreach ($parents as $ref) if ($ref !== $parents[0]) return null;
        return $parents[0];
    }

    /** 率の計算元に明記された母数を優先する。欠測・不正な母数を他の母数で埋めない。 */
    private static function sampleParents(array $rate, array $sources, array $fields = self::SAMPLE_COUNTS): array
    {
        $keys = [];
        foreach ($rate['p'] ?? [] as $parent) {
            while (!isset($keys[$parent]) && in_array($sources[$parent]['f'] ?? null,$fields,true)) {
                $keys[$parent] = true;
                $c = $sources[$parent];
                // 同じ件数の写しだと確認できる単一親だけ。部分集計など別の処理はたどらない。
                $next = self::singleParentRef($c);
                if ($next === null) break;
                $base = $sources[$next] ?? null;
                if (!$base || $base['v'] !== $c['v'] || self::unitName($c) !== self::unitName($base)
                    || self::sampleGroup(['_sampleKey'=>null]+$c) !== self::sampleGroup(['_sampleKey'=>null]+$base)
                    || !self::sameSampleContext($c,$base)) break;
                $parent = $next;
            }
        }
        return $keys;
    }

    private static function sampleGroup(array $s): string
    {
        $scope = $s['scope'] ?? null;
        $target = $scope === 'COHORT' ? $s['ah'] : $s['h'];
        sort($target, SORT_NUMERIC);
        return serialize([$scope,$target,$s['s'],$s['_observed'],$s['_sampleKey']]);
    }

    /** 件数になり得ない単位を除外する。旧資料の省略や独自単位は正本側でも照合する。 */
    private static function sampleCountUnit(array $s): bool
    {
        return !in_array(self::unitName($s),
            ['', 'rate','ratio','percent','odds','rank','seconds','second','sec','secs','s','kg','m',
             '%','％','倍','秒','順位','着','人気','着順','番人気'], true);
    }

    /** 同じ率に併記された複数の直接の母数だけを照合。単なる件数の一致ではまとめない。 */
    private static function sameSampleCounts(array $links, array $sources): bool
    {
        if (count($links) < 2) return true;
        $first = $sources[array_key_first($links)];
        $group = self::sampleGroup(['_sampleKey'=>null] + $first);
        $ids = [];
        $roots = 0;
        $unkeyed = false;
        foreach ($links as $ref=>$_) {
            $s = $sources[$ref];
            if (!is_int($s['v']) || $s['v'] < 1 || $s['v'] !== $first['v']
                || self::unitName($s) !== self::unitName($first)
                || self::sampleGroup(['_sampleKey'=>null] + $s) !== $group) return false;
            if (isset($s['_sampleKey'])) $ids[$s['_sampleKey']] = true;
            else $unkeyed = true;
            // キーの省略時は、併記された元の母数にさかのぼれる写しだけを認める。
            $parent = self::singleParentRef($s);
            if ($parent === null || !isset($links[$parent])) ++$roots;
        }
        return count($ids) <= 1 && (!$unkeyed || $roots === 1);
    }

    /** 同じ母数を直接参照する実測分子だけを比較。逆転した率を既知点にも欠測の否定にも使わない。 */
    private static function markSampleConflicts(array &$sources): void
    {
        // 省略／表のnull／出典名そのものは同値。他の資料がその名前を共通キーにした場合だけ
        // 同じ集計に復元する。独立した無指定の率と母数は従来どおり一意性で判定する。
        foreach ($sources as $source) {
            $id = $source['_sampleKey'];
            if ($id === null || !isset($sources[$id]) || isset($sources[$id]['_sampleKey'])) continue;
            $parent = $sources[$id];
            // 本人の過去件数を、依存先の名前だけで類似成績に結び付けない。
            if (in_array($source['f'],self::PAST_COUNTS,true) !== in_array($parent['f'],self::PAST_COUNTS,true)) continue;
            if (!in_array($parent['f'],self::SAMPLE_FIELDS,true)
                && !in_array($parent['f'],self::SAMPLE_EVENTS,true)
                && !in_array($parent['f'],self::PAST_COUNTS,true)) continue;
            $parent['_sampleKey'] = $id;
            if (self::sampleGroup($source) === self::sampleGroup($parent)) $sources[$id]['_sampleKey'] = $id;
        }
        // 直接リンクした率・当該分子・母数の一部だけに依存キーがある場合。
        // 対象・時点が等しく、指定先がただ一つに定まる組だけを補う。複数の
        // 率に使われる行の採用先を、入力の並びで決めない。
        $membersByDen = $idsByDen = [];
        foreach ($sources as $ref=>$rate) {
            if (!in_array($rate['f'],self::SAMPLE_FIELDS,true) || !str_ends_with($rate['f'],'_rate')
                || !self::validRate($rate) || empty($rate['p']) || !self::knownParents($rate,$sources)) continue;
            $links = self::sampleParents($rate,$sources);
            if (!$links) continue;
            $den = array_key_first($links);
            if (!is_int($sources[$den]['v']) || $sources[$den]['v'] < 1
                || !self::compatibleSample($rate,$sources[$den],$sources)) continue;
            $members = [$ref,...array_keys($links)];
            foreach ($rate['p'] as $key) {
                // 同一の率に併記したもう一方の事象も同じ集計の構成員。
                if (in_array($sources[$key]['f'],self::SAMPLE_EVENTS,true)) $members[] = $key;
            }
            $ids = [];
            $groups = [];
            foreach ($members as $key) {
                $s = $sources[$key];
                if (isset($s['_sampleKey'])) $ids[$s['_sampleKey']] = true;
                $s['_sampleKey'] = null;
                $groups[self::sampleGroup($s)] = true;
            }
            if (count($groups) !== 1 || count($ids) > 1) continue;
            // 3着内と5着内の片方しかキーを持たない場合も、同じ母数を介して照合する。
            foreach ($links as $den=>$_) {
                $idsByDen[$den] = ($idsByDen[$den] ?? []) + $ids;
                foreach ($members as $key) $membersByDen[$den][$key] = true;
            }
        }
        $inferred = [];
        foreach ($idsByDen as $den=>$ids) {
            if (count($ids) !== 1) continue;
            foreach ($membersByDen[$den] as $key=>$_) {
                if (!isset($sources[$key]['_sampleKey'])) $inferred[$key][array_key_first($ids)] = true;
            }
        }
        foreach ($inferred as $ref=>$ids) {
            if (count($ids) === 1) $sources[$ref]['_sampleKey'] = (string)array_key_first($ids);
        }
        $samples = [];
        foreach ($sources as $ref=>$rate) {
            if (!in_array($rate['f'],self::SAMPLE_FIELDS,true) || !str_ends_with($rate['f'],'_rate')
                || !self::validRate($rate) || empty($rate['p']) || !self::knownParents($rate,$sources)) continue;
            $links = self::sampleParents($rate,$sources);
            if (!$links) continue;
            $den = array_key_first($links);
            $count = $sources[$den];
            $group = self::sampleGroup($rate);
            if (!is_int($count['v']) || $count['v'] < 1 || self::sampleGroup($count) !== $group
                || !self::compatibleSample($rate,$count,$sources)) continue;
            // compatibleSample で件数・単位・同じ事象の重複を検査済み。
            // 一方の率の親に両事象の件数があるときは、両方を他の率と照合する。
            foreach ($rate['p'] as $key) {
                $p = $sources[$key];
                if (!in_array($p['f'],self::SAMPLE_EVENTS,true) || self::sampleGroup($p) !== $group) continue;
                $k = str_ends_with($p['f'],'top3_count') ? 3 : 5;
                // 片方だけが別名を併記する場合にも、共有する母数を取りこぼさない。
                foreach ($links as $den=>$_) $samples[$den][$k][$ref] = $p['v'];
            }
        }
        self::markCountConflicts($samples,$sources);
    }

    /** 同じ母数・同じ事象の件数が食い違う組、3着内件数が5着内件数を超える組を除く。 */
    private static function markCountConflicts(array $samples, array &$sources): void
    {
        foreach ($samples as $events) {
            foreach ($events as $hits) {
                if (count($hits) < 2 || min($hits) === max($hits)) continue;
                foreach ($hits as $ref=>$_) $sources[$ref]['_sampleConflict'] = true;
            }
            if (!isset($events[3],$events[5])) continue;
            $max3 = max($events[3]);
            $min5 = min($events[5]);
            foreach ($events[3] as $ref=>$n) if ($n > $min5) $sources[$ref]['_sampleConflict'] = true;
            foreach ($events[5] as $ref=>$n) if ($n < $max3) $sources[$ref]['_sampleConflict'] = true;
        }
    }

    /** 対象・時刻・集計が同じ、同一事象の候補。明示的な対応がなければ一意な組だけを認める。 */
    private static function hasSamplePair(array $rates, array $counts, array $sources, bool $timed): bool
    {
        if (!$rates || !$counts) return false;
        foreach ($rates as $rate) {
            if ($timed && (!$rate['_timed'] || !is_array($rate['_observed']))) continue;
            $links = self::sampleParents($rate,$sources);
            if ($links) {
                if (array_diff_key($links,$counts)) continue;
                if ($timed) foreach ($links as $id=>$_) if (!$counts[$id]['_timed']) continue 2;
                $key = array_key_first($links);
            } else {
                if (count($rates) !== 1 || count($counts) !== 1) continue;
                $key = array_key_first($counts);
            }
            $count = $counts[$key];
            if ((!$timed || $count['_timed']) && self::compatibleSample($rate,$count,$sources)) return true;
        }
        return false;
    }

    /** 同一の引用、又は凍結時刻・対象が確認できる一意な組。OPI単独ではH4を確定しない。 */
    private static function knownSample(array $stats, array $row, array $sources): bool
    {
        if (!$stats) return false;
        $lists = [];
        foreach ([$row['family_review']['similar_value'],$row['score_evidence']['H4'],
                  $row['score_evidence']['V5']] as $item) {
            $lists[] = self::sourceTree($item['source_refs'],$sources);
        }
        foreach ($stats as $group) {
            if (!isset($group['rate'],$group['count'])) continue;
            foreach ($group['rate'] as $rates) {
                foreach ($lists as $list) {
                    if (self::hasSamplePair(array_intersect_key($rates,$list),
                        array_intersect_key($group['count'],$list),$sources,false)) return true;
                }
                if (self::hasSamplePair($rates,$group['count'],$sources,true)) return true;
            }
        }
        return false;
    }

    /** 率・母数・分子それぞれの対象と観測時点を照合する。計算時刻は観測時刻ではない。 */
    private static function sameSampleContext(array $a, array $b): bool
    {
        if (isset($a['s'],$b['s']) && $a['s'] !== $b['s']) return false;
        if (is_array($a['_observed']) && is_array($b['_observed'])
            && $a['_observed'] !== $b['_observed']) return false;
        if (isset($a['_sampleKey'],$b['_sampleKey']) && $a['_sampleKey'] !== $b['_sampleKey']) return false;
        if (isset($a['scope'],$b['scope'])) {
            if ($a['scope'] !== $b['scope']) return false;
            $field = $a['scope'] === 'COHORT' ? 'ah' : 'h';
            $left = $a[$field];
            $right = $b[$field];
            sort($left,SORT_NUMERIC);
            sort($right,SORT_NUMERIC);
            if ($left !== $right) return false;
        }
        return true;
    }

    /** 同一事象・同値・同単位の率の転記を独立の率に数えない。
     * 呼出元は親も検査するため、原本の分子・母数・別の率との矛盾を写しで回避できない。 */
    private static function rateCopy(array $row, array $sources): bool
    {
        $parent = self::singleParentRef($row);
        if ($parent === null) return false;
        $base = $sources[$parent] ?? null;
        if (!$base || !self::validRate($base) || $base['v'] != $row['v']
            || self::unitName($row) !== self::unitName($base)) return false;
        $field = static fn($s)=>preg_replace('/^similar_/', '', $s['f'] ?? '');
        return $field($row) === $field($base)
            && self::sampleGroup(['_sampleKey'=>null]+$row) === self::sampleGroup(['_sampleKey'=>null]+$base)
            && self::sameSampleContext($row,$base);
    }

    /** 上がり3Fの実測値は、秒と確認できる正数だけを運用回答で使う。 */
    private static function lastThree(array $row, bool $full): bool
    {
        $v = $row['v'];
        $unit = self::unitName($row);
        return (is_int($v) || is_float($v)) && $v > 0 && ((!$full && $unit === null)
            || in_array($unit,['s','sec','secs','second','seconds','秒'],true));
    }

    /** 実測の転記、または同じ集計キーでの件数の転記を照合する。
     * 複数資料からの計算、独自項目や未収録の親は従来どおり正本で照合。 */
    private static function singleSourceMatches(array $row, array $sources): bool
    {
        $parent = self::singleParentRef($row);
        if ($parent === null) return true;
        $base = $sources[$parent] ?? null;
        if (!$base) return true;
        // 同一の集計キー・同じ項目で、対象と時点に相違がない件数は一致する必要がある。
        if (isset($row['_sampleKey'],$base['_sampleKey']) && self::sameSampleContext($row,$base)) {
            // 3着内と5着内を別の事象として扱う。類似集計の同義名は同じ条件で照合する。
            $same = ($row['f'] === $base['f'] && in_array($row['f'],self::PAST_COUNTS,true))
                || (in_array($row['f'],self::SAMPLE_EVENTS,true) && in_array($base['f'],self::SAMPLE_EVENTS,true)
                    && str_ends_with($row['f'],'top3_count') === str_ends_with($base['f'],'top3_count'))
                || (in_array($row['f'],self::SAMPLE_COUNTS,true) && in_array($base['f'],self::SAMPLE_COUNTS,true)
                    && ($row['f'] === $base['f'] || (self::unitName($row) === self::unitName($base)
                        && in_array(self::unitName($row),['count','races','件','頭','走','回'],true))));
            if ($same) return is_int($row['v']) && $row['v'] === $base['v'] && self::sampleCountUnit($base);
        }
        $type = static function (array $s): ?string {
            if (in_array($s['f'], ['finish','past_finish','finish_rank','past_rank'],true)
                || ($s['f'] === 'rank' && $s['s'] === null)) return 'finish';
            if (in_array($s['f'], ['last_3f','past_last_3f'],true)) return 'time';
            return null;
        };
        $kind = $type($row);
        $original = $type($base);
        if ($kind === null) return true;
        if ($original === null) {
            // 本人の単勝人気や集計の率・件数だけでは、個別走の着順や上がりを復元できない。
            $field = self::usageField($base['f']);
            return !in_array($field, ['win_odds','place_min','place_max','win_rank','place_rank','rank','w','p',
                                      'horse_no','distance','weight','horse_weight'],true)
                && !in_array($field,self::SAMPLE_FIELDS,true) && !in_array($field,self::SAMPLE_EVENTS,true)
                && !in_array($field,self::PAST_COUNTS,true) && !in_array($field,self::PAST_RATES,true)
                && self::marketChange($field) === null && self::opiField($field) === null;
        }
        return $kind === $original && ($kind === 'finish'
            ? $row['v'] === $base['v']
            : self::lastThree($row,true) && self::lastThree($base,true) && $row['v'] == $base['v']);
    }

    /** 元資料に明示された無効な個別着順を、その集計を経由して再利用しない。
     * 今回の頭数や最大馬番は、過去走の頭数の代用にはならない。 */
    private static function validFinishInputs(array $row, array $sources, ?array $own = null): bool
    {
        if (!self::singleSourceMatches($row,$sources)) return false;
        foreach (self::sourceTree($row['p'] ?? [], $sources) as $parent) {
            if (!self::singleSourceMatches($parent,$sources)) return false;
            $finish = in_array($parent['f'], ['finish','past_finish','finish_rank','past_rank'], true)
                || ($parent['f'] === 'rank' && $parent['s'] === null);
            $lastThree = in_array($parent['f'],['past_last_3f','last_3f'],true);
            // 本人の過去実績に限り、別馬の着順・出走数・入着件数を写し経由でも使わない。
            // 類似集計の他馬は残す。
            if ($own !== null && ($parent['scope'] ?? null) === 'HORSE' && $parent['h'] !== $own
                && ($finish || $lastThree || in_array($parent['f'],self::PAST_COUNTS,true)
                    || in_array($parent['f'],self::PAST_RATES,true))) return false;
            if ($own !== null && $lastThree && !self::lastThree($parent,true)) return false;
            if (!$finish) continue;
            $v = $parent['v'];
            if (!is_int($v) || $v < 1 || !self::marketUnit($parent, true)) return false;
        }
        return true;
    }

    /** 既知点の引用と誤欠測の双方で、明示された集計の矛盾を除外する。
     * 省略した時刻や独自の項目名、率の丸め・平滑化は引き続き正本で確認する。 */
    private static function compatibleSample(array $rate, array $count, array $sources): bool
    {
        if (!empty($rate['_sampleConflict']) || !self::sameSampleContext($rate,$count)
            || !self::sampleCountUnit($count)) return false;
        $links = self::sampleParents($rate,$sources);
        if (!self::sameSampleCounts($links,$sources)) return false;
        foreach ($links as $id=>$_) if (!self::sameSampleContext($rate,$sources[$id])) return false;
        if (!self::validFinishInputs($rate,$sources) || !self::validFinishInputs($count,$sources)) return false;
        // 同じ率で両方の件数を参照する場合も、両方を照合。丸めた率からは逆算しない。
        $event = str_ends_with($rate['f'],'top3_rate') ? 3 : 5;
        $hits = [];
        $other = false;
        $context = $rate;
        foreach ($rate['p'] ?? [] as $ref) {
            $p = $sources[$ref] ?? null;
            if (!$p || !in_array($p['f'],self::SAMPLE_EVENTS,true)) {
                if (!$p || !in_array($p['f'],self::SAMPLE_COUNTS,true)) $other = true;
                continue;
            }
            $k = str_ends_with($p['f'],'top3_count') ? 3 : 5;
            if (!is_int($p['v']) || $p['v'] < 0 || $p['v'] > $count['v']
                || !self::sampleCountUnit($p) || (isset($hits[$k]) && $hits[$k] !== $p['v'])
                || !self::sameSampleContext($context,$p) || !self::sameSampleContext($count,$p)) return false;
            // 写しのキーが省略されていても、元の母数と分子の明示的な不一致を見逃さない。
            foreach ($links as $id=>$_) if (!self::sameSampleContext($sources[$id],$p)) return false;
            $context['s'] ??= $p['s'];
            $context['_sampleKey'] ??= $p['_sampleKey'];
            if (!is_array($context['_observed'])) $context['_observed'] = $p['_observed'];
            $hits[$k] = $p['v'];
        }
        if (isset($hits[3],$hits[5]) && $hits[3] > $hits[5]) return false;
        // 母数と別事象の分子だけが直接の計算元なら、対応する事象の率ではない。
        return isset($hits[$event]) || !$hits || $other;
    }

    /** 断層の欠測矛盾には登録済みPAIRと両馬の直接の元値が必要。片方未達だけでは不明。 */
    private static function knownGap(array $pairs, array $sources, int $horse, int $next, bool $badPlace): bool
    {
        $below = [];
        // 下側の複勝上限はPAIRの親には通常含まれない。凍結された同時点の上下限を確認。
        $badPlace = $badPlace || isset(self::invertedSlots(array_keys($sources),$sources,$next)[6]);
        foreach ($pairs as $pair) {
            $field = $pair['f'];
            if ($field === 'P' && $badPlace) continue;
            $metric = $field === 'W' ? 'win_odds' : 'place_min';
            $seen = [];
            foreach ($pair['p'] ?? [] as $parent) {
                $s = $sources[$parent] ?? null;
                if (!$s || ($s['scope'] ?? null) !== 'HORSE' || $s['s'] !== 6 || self::usageField($s['f']) !== $metric
                    || !self::matchesOdds($s,$metric) || !self::backedPrice($s,$sources)) continue;
                $seen[$s['h'][0]] = $s;
            }
            if (!isset($seen[$horse],$seen[$next])) continue;
            if (self::gapThreshold($pair,$sources,$horse,$next,$metric,null,true)) $below[$field] = true;
            elseif (self::supportsHorse($seen[$horse],$horse)
                && self::gapThreshold($pair,$sources,$horse,$next,$metric,null)) return true;
        }
        return isset($below['W'],$below['P']);
    }

    /** 過去成績の率と、直接参照した本人の出走数・入着件数を照合する。
     * 率から件数は逆算しない。別方式の式や独自の項目名は引き続き正本で確認する。 */
    private static function pastCounts(array $s, array $sources): ?array
    {
        if (!self::validRate($s)) return null;
        if (self::rawRow($s)) return [];
        if (!self::knownParents($s,$sources) || !self::validFinishInputs($s,$sources,$s['h'])) return null;
        $event = $s['f'] === 'past_top3_rate' ? 'past_top3_count' : 'past_top5_count';
        $context = $s;
        $values = [];
        $other = false;
        foreach ($s['p'] as $id) {
            $p = $sources[$id];
            if (($p['scope'] ?? null) === 'HORSE' && $p['h'] !== $s['h']) return null;
            $field = $p['f'];
            if (!in_array($field,self::PAST_COUNTS,true)) {
                $other = true;
                continue;
            }
            if (!is_int($p['v']) || $p['v'] < 0
                || !in_array(self::unitName($p), [null,'count','races','件','走','頭','回'],true)
                || (isset($values[$field]) && $values[$field] !== $p['v'])) return null;
            if (!self::sameSampleContext($context,$p)) return null;
            $context['s'] ??= $p['s'];
            if (!is_array($context['_observed'])) $context['_observed'] = $p['_observed'];
            $values[$field] = $p['v'];
        }
        $runs = $values['past_runs_count'] ?? null;
        $three = $values['past_top3_count'] ?? null;
        $five = $values['past_top5_count'] ?? null;
        if ($runs === 0 || ($runs !== null && (($three ?? 0) > $runs || ($five ?? 0) > $runs))
            || ($three !== null && $five !== null && $three > $five)) return null;
        // 分子として3着内・5着内の逆の事象しか渡されていない場合。
        if (!$other && !isset($values[$event]) && ($three !== null || $five !== null)) return null;
        if (!isset($values[$event])) return [];
        // 当該率の分子だけに絞らず、併記された件数も共通の母数で比較する。0件は保持。
        $hits = array_filter([3=>$three,5=>$five], static fn($v)=>$v !== null);
        $den = self::sampleParents($s,$sources,['past_runs_count']);
        return array_fill_keys(array_keys($den),$hits);
    }

    /** 2本の率が同じ過去走の母数を明示している場合も、両方の件数を確認。 */
    private static function markPastConflicts(array &$sources): void
    {
        $samples = [];
        foreach ($sources as $ref=>$s) {
            if (!in_array($s['f'],self::PAST_RATES,true) || ($s['scope'] ?? null) !== 'HORSE'
                || count($s['h']) !== 1 || empty($s['p'])) continue;
            foreach (self::pastCounts($s,$sources) ?? [] as $den=>$events) {
                foreach ($events as $event=>$hits) $samples[$s['h'][0]][$den][$event][$ref] = $hits;
            }
        }
        foreach ($samples as $horse) self::markCountConflicts($horse,$sources);
    }

    private static function pastRate(array $s, array $sources, bool $full): bool
    {
        if (!$full) return self::validRate($s);
        return empty($s['_sampleConflict']) && self::pastCounts($s,$sources) !== null
            && !self::rateCopy($s,$sources);
    }

    /** 率と百分率を区別。旧資料で省かれた単位は正本照合を前提に従来の0〜1とする。 */
    private static function validRate(array $s): bool
    {
        $v = $s['v'];
        $unit = self::unitName($s);
        return (is_int($v) || is_float($v)) && $v >= 0
            && in_array($unit, [null,'rate','ratio','percent'], true)
            && $v <= ($unit === 'percent' ? 100 : 1);
    }

    /**
     * 採点欄ごとに引用した出典だけを使う。別欄にある単勝などで穴埋めしない。
     * 派生値は収録した親まで調べる。独自指標・親未収録時の意味と来歴は正本でも照合する。
     */
    private static function checkScoreMaterial(int $horse, string $key, int $points, array $refs, array $sources,
                                               bool $requireFull, bool $claim = false): void
    {
        $seen = $odds = $signals = $signalOdds = [];
        $abilitySignal = $rateSignal = $opiSignal = false;
        if ($claim) {
            // 同じ引用内の別系統のSIGNALを借りない。派生SIGNALではその親から資料を確認する。
            foreach ($refs as $ref) {
                $s = $sources[$ref];
                if (!self::supportsHorse($s,$horse)) continue;
                $signals += self::sourceTree([$ref],$sources);
                if ($s['s'] === 6 && $s['h'] === [$horse] && ($s['scope'] ?? null) === 'HORSE'
                    && in_array($s['f'], ['win_odds','place_min','place_max'],true)
                    && empty($s['_inverted']) && self::rawRow($s) && self::matchesOdds($s,$s['f'])) $signalOdds[$ref] = true;
            }
        }
        $ability = $opi = $external = false;
        $rates = $counts = [];
        $rankOnly = true;
        while ($refs) {
            $ref = array_pop($refs);
            if (isset($seen[$ref])) continue;
            $seen[$ref] = true;
            $s = $sources[$ref] ?? null;
            // 親が未収録というだけで、0着や不正単位のような既知の誤りを通さない。
            if ($s === null) {
                if (!$requireFull) $external = true;
                continue;
            }
            $v = $s['v'];
            if ($v === null || !self::appliesToHorse($s, $horse)) continue;
            $field = $s['f'] ?? '';
            $slot = $s['s'] ?? null;
            if ($requireFull && !self::priceCopyMatches($s,$sources)) continue;
            if (!in_array($field, ['win_rank','rank'], true)) $rankOnly = false;
            $own = $s['h'] === [$horse] && ($s['scope'] ?? 'HORSE') === 'HORSE';
            if (in_array($field, ['win_odds','place_min','place_max'], true)) {
                if (!$own) continue;
                if ($requireFull && !self::rawRow($s)) {
                    // 派生値のスロットを使わず、確認できる親の実測資料だけで時点を判定。
                    foreach ($s['p'] ?? [] as $parent) {
                        if (isset($sources[$parent])) $refs[] = $parent;
                    }
                    continue;
                }
                if (!empty($s['_inverted']) || !self::matchesOdds($s, $field)) continue;
                if ($slot === null) { if (!$requireFull) $external = true; continue; }
                if (!in_array($slot, [21,18,15,12,9,6], true)) continue;
                $odds[$slot][$field][] = $v;
                if (isset($signals[$ref])) $odds[$slot]['signal'] = true;
                continue;
            }
            if (self::opiField($field) !== null) {
                // 未補正であることと式の版は正本で確認する。
                if ($own && ($slot === 6 || ($slot === null && (!$requireFull || $key !== 'V2')))
                    && (is_int($v) || is_float($v))) {
                    $opiParents = self::sourceTree($s['p'] ?? [],$sources);
                    if ($requireFull && (array_filter($opiParents,static fn($p)=>!empty($p['_inverted']))
                        || !self::opiPriceMatches($s['p'] ?? [],$sources,$horse))) continue;
                    $opi = true;
                    if ($claim) {
                        if (isset($signals[$ref])) $opiSignal = true;
                        // CONTEXTは、同馬の6分前の当該元オッズを直接引用したときだけ支持に使う。
                        if ($signalOdds && (!$opiParents || array_intersect_key($signalOdds,$opiParents))) $opiSignal = true;
                    }
                }
                continue;
            }
            $abilityHere = $rateHere = $countHere = false;
            if (in_array($field, ['finish','past_finish','finish_rank','past_rank'], true)
                || ($field === 'rank' && $slot === null)) {
                // 今回の頭数は過去走の着順の上限には使わない。旧資料の rank の意味は別途照合。
                if ($own && is_int($v) && $v >= 1 && self::marketUnit($s, true)
                    && (!$requireFull || self::validFinishInputs($s,$sources,$s['h']))) $abilityHere = true;
                // 転記の破損を、同じ経路の元値で補わない。別途引用した元値は使える。
                elseif ($requireFull) continue;
            } elseif (in_array($field, ['past_last_3f','last_3f'], true)) {
                if ($own && self::lastThree($s,$requireFull)
                    && (!$requireFull || self::validFinishInputs($s,$sources,$s['h']))) $abilityHere = true;
                elseif ($requireFull) continue;
            } elseif (in_array($field, ['past_top3_rate','past_top5_rate'], true)) {
                if ($own && self::pastRate($s,$sources,$requireFull)) $abilityHere = true;
            } elseif (in_array($field, ['top3_rate','top5_rate','similar_top3_rate','similar_top5_rate'], true)) {
                if (self::validRate($s) && (!$requireFull || !self::rateCopy($s,$sources))) $rateHere = true;
            } elseif (in_array($field, self::SAMPLE_COUNTS, true)) {
                if (is_int($v) && $v > 0 && self::sampleCountUnit($s)) $countHere = true;
            } elseif (self::marketChange($field) === null
                && !in_array(self::usageField($field), ['win_odds','place_min','place_max','win_rank','place_rank',
                       'rank','w','p','past_runs_count','past_top3_count','past_top5_count',
                       'top3_count','top5_count','similar_top3_count','similar_top5_count',
                       'adjusted_opi','corrected_opi','horse_no','distance','weight','horse_weight'], true)) {
                if (empty($s['p']) || array_diff_key(array_flip($s['p']), $sources)) $external = true;
            }
            $ability = $ability || $abilityHere;
            if ($rateHere) $rates[$ref] = $s;
            if ($countHere) $counts[$ref] = $s;
            if (isset($signals[$ref])) {
                $abilitySignal = $abilitySignal || $abilityHere;
            }
            foreach ($s['p'] ?? [] as $parent) $refs[] = $parent;
        }
        // 旧検算の0点で順位だけを残した抜粋と、独自出典を正本側で照合する経路を維持する。
        if ($external || (!$requireFull && $points === 0 && $rankOnly)) return;
        if ($key === 'H1' && $ability) {
            self::need(!$claim || $abilitySignal, 'SOURCE_SIGNAL');
            return;
        }
        // 率と母数は組ごとに照合。成立しない別の組からSIGNALだけを借りない。
        $sample = false;
        foreach ($rates as $r=>$rate) {
            $parents = $requireFull ? self::sampleParents($rate,$sources) : [];
            foreach ($counts as $c=>$count) {
                if ($parents && !isset($parents[$c])) continue;
                if ($requireFull && !self::compatibleSample($rate,$count,$sources)) continue;
                $sample = true;
                $rateSignal = isset($signals[$r]) || isset($signals[$c]);
                if (!$claim || $rateSignal) break 2;
            }
        }
        if ($key === 'SIMILAR' && ($sample || $opi)) {
            self::need(!$claim || $rateSignal || $opiSignal, 'SOURCE_SIGNAL');
            return;
        }
        if (in_array($key, ['H4','V5'], true) && $sample) return;
        if ($key === 'V2' && $ability && $opi) return;
        $contextOnly = false;
        foreach ($odds as $slot=>$at) {
            // 明示された上下限が逆転しても、有効な単勝や別時点の組はそのまま使える。
            if ($key === 'V2' && $ability && $slot === 6 && isset($at['win_odds'])) return;
            $lo = $at['place_min'] ?? [];
            $hi = $at['place_max'] ?? [];
            if (self::invertedRange($lo,$hi)) continue;
            if ($key === 'V2' && $ability && $slot === 6 && ($lo || $hi)) return;
            if ($key === 'H5' && isset($at['win_odds']) && ($lo || $hi)) {
                if (!$claim || isset($at['signal'])) return;
                $contextOnly = true;
            }
            if ($key === 'V5' && $lo && $hi) return;
        }
        self::need(!$contextOnly, 'SOURCE_SIGNAL');
        self::need(false, 'SCORE_MATERIAL_'.$key);
    }

    /** 同じ誤記が複写されても、停止・暫定の分岐をすり抜けさせない。 */
    private static function checkModeValues(array $obj): void
    {
        if (array_key_exists('mode_status', $obj)) {
            self::need(in_array($obj['mode_status'], ['CONFIRMED','PROVISIONAL','UNRESOLVED'], true),
                'MODE_STATUS');
        }
        if (array_key_exists('mode', $obj)) {
            self::need(is_string($obj['mode']) && ($obj['mode'] === 'UNKNOWN'
                || isset(self::QUOTAS[$obj['mode']])), 'MODE');
        }
    }

    /** 凍結入力と保存記録で共通。原本にない欄は増設しない。 */
    private static function checkCollection(array $obj): void
    {
        if (is_string($obj['mode_policy_id'] ?? null)) self::checkText($obj, 'mode_policy_id', 'MODE_POLICY_ID');
        if (array_key_exists('learning_stage', $obj)) self::need($obj['learning_stage'] === 'COLLECT_ONLY', 'LEARNING_STAGE');
    }

    /** 方針IDが複合値のときはオブジェクトのキー順だけを除外。配列の順序・値の型は保持。 */
    private static function samePolicyId(mixed $a, mixed $b): bool
    {
        if ($a === $b) return true;
        if (!is_array($a) || !is_array($b) || count($a) !== count($b)) return false;
        // JSON配列は0から始まる連続キー。数値キーの並び替えで配列と辞書を混同しない。
        if ((array_values($a) === $a) !== (array_values($b) === $b)) return false;
        foreach ($a as $key=>$value) {
            if (!array_key_exists($key, $b) || !self::samePolicyId($value, $b[$key])) return false;
        }
        return true;
    }

    /** 明示された版・識別子と、この版で固定された運用条件の検査。 */
    private static function checkIdentity(array $obj, bool $input = true): void
    {
        self::checkText($obj, 'race_id', 'RACE_ID');
        self::checkText($obj, 'mode', 'MODE');
        self::checkText($obj, 'mode_status', 'MODE_STATUS');
        self::checkCollection($obj);
        if (array_key_exists('ai_role', $obj)) {
            self::need(in_array($obj['ai_role'], ['1st','2nd'], true), 'AI_ROLE');
        }
        foreach (['schema_version'=>self::SCHEMA, 'prompt_version'=>self::PROMPT] as $key=>$id) {
            if (array_key_exists($key, $obj)) self::need($obj[$key] === $id, strtoupper($key));
        }
        if (array_key_exists('snapshot_hash', $obj)) {
            self::need(is_string($obj['snapshot_hash'])
                && preg_match('/^[a-f0-9]{64}$/D', $obj['snapshot_hash']) === 1, 'SNAPSHOT_HASH');
        }
        if (array_key_exists('prompt_text_revision', $obj)) {
            self::need($input && $obj['prompt_text_revision'] === self::TEXT_REVISION, 'PROMPT_TEXT_REVISION');
            self::checkModeValues($obj);
            // 入力側で版IDを示すときは2つで1組。旧試験用の両方省略は引き続き許す。
            if (isset($obj['schema_version']) || isset($obj['prompt_version'])) {
                self::need(isset($obj['schema_version']), 'SCHEMA_VERSION');
                self::need(isset($obj['prompt_version']), 'PROMPT_VERSION');
            }
        }
        if (!$input) return;
        // 黄色の内側だけの破損と、照合元となる凍結時刻自体の不備を区別する。
        self::checkText($obj, 'input_freeze_at', 'INPUT_FREEZE_AT');
        self::need(!isset($obj['model_version']), 'MODEL_VERSION');
        if (array_key_exists('buy_recommended', $obj)) self::need($obj['buy_recommended'] === false, 'BUY_RECOMMENDED');
        $state = $obj['mode_status'] ?? null;
        if ($state === 'UNRESOLVED') {
            if (array_key_exists('selection_enabled', $obj)) self::need($obj['selection_enabled'] === false, 'MODE_STATUS');
        } elseif ($state === 'PROVISIONAL') {
            if (array_key_exists('mode', $obj)) self::need($obj['mode'] === 'UNKNOWN', 'MODE');
            self::need(!isset($obj['S']), 'PROVISIONAL_S');
        }
    }

    /** 版つきの凍結入力と明細がある回答。旧試験の版なし抜粋と区別する。 */
    private static function detailedReply(array $frozen, array $reply): bool
    {
        // 旧試験の中にはハッシュと馬行があっても、凍結入力に版がないものがある。
        // 運用時は requireFull=true を使い、識別子がすべて欠落しても旧試験扱いにしない。
        if (self::isExcerpt($frozen) || !array_intersect_key($frozen,
            ['schema_version'=>1,'prompt_version'=>1,'prompt_text_revision'=>1])) return false;
        $rows = self::sequence($reply['horses'] ?? null, 'HORSES');
        if (!isset($frozen['snapshot_hash']) && !isset($frozen['schema_version'])
            && !isset($frozen['prompt_version']) && !isset($reply['schema_version'])
            && !isset($reply['prompt_version'])) return false;
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            if (array_intersect_key($row, ['family_review'=>1,'counterevidence'=>1,
                    'rank_reason'=>1,'evidence_rank_reason'=>1,'explanation'=>1])) return true;
            // 従来の抜粋では、採点資料は空の辞書、根拠はIDと系統まで。
            if (is_array($row['score_evidence'] ?? null) && array_filter($row['score_evidence'])) return true;
            if (!is_array($row['evidence'] ?? null)) continue;
            foreach ($row['evidence'] as $item) {
                if (is_array($item) && array_diff_key($item, ['evidence_id'=>1,'family'=>1])) return true;
            }
        }
        return false;
    }

    /** 型と値は checkDetails で確認済み。明細を含む回答では入れ子の必須欄も省略しない。 */
    private static function checkRequiredDetails(array $row): void
    {
        self::need(!array_diff(self::HORSE_FIELDS, array_keys($row)), 'HORSE_FIELDS');
        foreach ($row['evidence'] as $entry) {
            self::need(isset($entry['dependency_group'], $entry['source_refs'], $entry['facts'],
                $entry['observation'], $entry['interpretation']), 'EVIDENCE_FIELDS');
        }
        foreach (['family_review'=>'FAMILY_REASON', 'score_evidence'=>'SCORE_REASON',
                  'counterevidence'=>'COUNTER_REASON'] as $key=>$code) {
            foreach ($row[$key] as $item) self::need(isset($item['reason']), $code);
        }
    }

    private static function inspect(array $frozen, array $reply, bool $requireFull, array $slotRunners): array
    {
        // 凍結入力から本文版だけが落ちても、全馬明細を旧抜粋として処理しない。
        $detailed = $requireFull || self::detailedReply($frozen, $reply);
        if ($detailed) self::need(isset($frozen['prompt_text_revision']), 'PROMPT_TEXT_REVISION');
        // 本文版つきでレース・ハッシュを申告した回答は凍結元と照合できること。
        // 黄色ブロック内部だけの破損は、従来どおり帯別の判定へ回す。
        $identified = isset($frozen['prompt_text_revision'])
            && ($detailed || isset($frozen['schema_version']) || isset($frozen['prompt_version'])
                || isset($reply['schema_version']) || isset($reply['prompt_version'])
                || isset($reply['race_id']) || isset($reply['snapshot_hash']));
        if ($identified) {
            foreach (['race_id','snapshot_hash','input_freeze_at'] as $key)
                self::need(array_key_exists($key, $frozen), strtoupper($key));
        }
        // 転記元と転記先がともにある項目を照合。復旧で存在しない欄を増設しない。
        foreach (['ai_role','race_id','snapshot_hash','schema_version','prompt_version'] as $key) {
            if (array_key_exists($key, $frozen) && array_key_exists($key, $reply)) {
                self::need($frozen[$key] === $reply[$key], strtoupper($key));
            }
        }
        // 同じ誤った値を両側に複写しても、旧版や不正な識別子を受け付けない。
        self::checkIdentity($frozen);
        self::checkIdentity($reply, false);
        $map = self::roster(self::sequence($frozen['runners'] ?? null, 'RUNNERS'));
        self::need($map !== [] && ($frozen['N'] ?? null) === count($map), 'N');
        $legacy = self::isExcerpt($frozen);
        $byRank = array_column($frozen['runners'], 'horse_no', 'win_rank');
        $ranks = array_flip($byRank);
        $last = $byRank[$frozen['N']];
        $members = array_fill_keys(self::BANDS, []);
        $basis = array_fill_keys(self::BANDS, 'SCORE');
        $horses = [];
        $factsSeen = [];
        $sources = self::compressedSources($frozen, $requireFull, $slotRunners);
        if ($requireFull) {
            // 採点・欠測の両方で既知項目を独自資料と誤認しない。辞書・表・一覧の
            // 照合を終えた作業用の行だけに適用し、凍結原文と出典名は保持する。
            foreach ($sources as $ref=>$s) {
                $field = self::usageField($s['f']);
                if ($field === $s['f']) continue;
                if (in_array($field, self::SAMPLE_FIELDS,true) || in_array($field,self::SAMPLE_EVENTS,true)
                    || in_array($field,self::PAST_RATES,true) || in_array($field,self::PAST_COUNTS,true)
                    || in_array($field,['finish','past_finish','finish_rank','past_rank','rank','past_last_3f','last_3f'],true))
                    $sources[$ref] = ['f'=>$field] + $s;
            }
            self::markSampleConflicts($sources);
            self::markPastConflicts($sources);
        }
        foreach (self::sequence($reply['horses'] ?? null, 'HORSES') as $row) {
            $h = $row['horse_no'] ?? null;
            $b = $row['band'] ?? null;
            self::$diagHorse = is_int($h) ? $h : null;   // @ANCHOR-20261217-CHECKREPLY-ALL
            self::need(is_int($h) && isset($map[$h]) && $map[$h] === $b && !isset($horses[$h]), 'HORSE');
            self::need(!array_key_exists('buy_recommended', $row), 'HORSE_FIELDS');
            $horses[$h] = $row;
            $complete = self::complete($row);
            $ids = [];
            foreach (self::sequence($row['evidence'] ?? null, 'EVIDENCE') as $e) {
                self::need(is_array($e), 'EVIDENCE_ID');
                $id = $e['evidence_id'] ?? null;
                self::need(is_string($id) && preg_match(self::TEXT_CONTENT, $id) === 1
                    && !in_array($id, $ids, true), 'EVIDENCE_ID');
                $ids[] = $id;
            }
            $tier = $row['tier'] ?? null;
            self::need(in_array($tier, ['A','B','C','UNVERIFIED'], true), 'TIER');
            $status = $tier === 'C' ? 'NO_EVIDENCE' : ($tier === 'UNVERIFIED' ? 'UNVERIFIED' : 'ELIGIBLE');
            self::need(($row['eligibility'] ?? null) === $status && (($ids !== []) === ($status === 'ELIGIBLE')), 'SUPPORT');
            if ($status === 'ELIGIBLE') self::checkEvidenceFamilies($row, $tier);
            self::checkDetails($row, $tier, $h === $last, $legacy, $factsSeen,
                isset($frozen['prompt_text_revision']), $sources, $byRank[$ranks[$h] + 1] ?? null, count($map), $requireFull);

            $used = self::sequence($row['evidence_rank_evidence_ids'] ?? null, 'RANK_IDS');
            if (!self::rankable($row)) {
                self::need(($row['rank_basis'] ?? null) === 'NOT_RANKED' && $used === [], 'NOT_RANKED');
                continue;
            }
            self::need($used !== [], 'RANK_REQUIRED');
            $seen = [];
            foreach ($used as $id) {
                self::need(in_array($id, $ids, true) && !in_array($id, $seen, true), 'RANK_ID');
                $seen[] = $id;
            }
            $members[$b][] = $h;
            if (!$complete) $basis[$b] = 'EVIDENCE';
        }
        self::$diagHorse = null;   // @ANCHOR-20261217-CHECKREPLY-ALL
        self::need(count($horses) === count($map), 'HORSE_SET');
        foreach ($members as $b => $numbers) {
            foreach ($numbers as $h) {
                self::need(($horses[$h]['rank_basis'] ?? null) === $basis[$b], 'RANK_BASIS_' . $b);
            }
        }
        if ($detailed) {
            foreach ($horses as $row) self::checkRequiredDetails($row);
        }
        return [$horses, $members, $basis, $map, $identified, $detailed];
    }

    private static function checkOrder(mixed $order, array $members): void
    {
        $order = self::sequence($order, 'ORDER');
        foreach ($order as $h) self::need(is_int($h), 'ORDER_TYPE');
        sort($order, SORT_NUMERIC);
        sort($members, SORT_NUMERIC);
        self::need($order === $members, 'ORDER_SET');
    }

    /** 役割別枠とは別にレース全体の枠を照合。抜粋形式では渡された側だけでも型を確認する。 */
    private static function checkRaceQuota(array $frozen, array $reply, bool $on): ?array
    {
        $first = null;
        foreach ([$frozen, $reply] as $data) {
            if (!array_key_exists('quota', $data)) continue;
            if (!$on) {
                self::need($data['quota'] === null, 'RACE_QUOTA');
                continue;
            }
            $quota = self::byBand($data['quota'], 'RACE_QUOTA');
            foreach (self::BANDS as $b) {
                $q = $quota[$b];
                self::need(is_int($q) && $q >= 0 && ($first === null || $first[$b] === $q), 'RACE_QUOTA');
            }
            $first = array_replace(array_fill_keys(self::BANDS, 0), $quota);
        }
        return $first;
    }

    private static function target(int $n): int
    {
        return $n <= 8 ? min(4, $n) : ($n <= 13 ? 5 : ($n <= 15 ? 6 : 7));
    }

    /** 同じ転記誤りが両側にあっても、凍結時点の頭数・役割・配分規則から検出する。 */
    private static function checkAllocation(array $frozen, array $reply, array $map, bool $on): array
    {
        $role = $frozen['ai_role'] ?? null;
        self::need(in_array($role, ['1st', '2nd'], true) && ($reply['ai_role'] ?? null) === $role, 'AI_ROLE');
        // 本文版を明示した通常入力に、過去の抜粋だけの「両側省略」を適用しない。
        if (isset($frozen['prompt_text_revision'])) {
            foreach (['target_count','role_cap','allocation_mode','quota','mode','mode_status',
                      'mode_policy_id','learning_stage'] as $key) {
                self::need(array_key_exists($key, $frozen) && array_key_exists($key, $reply),
                    $key === 'quota' ? 'RACE_QUOTA' : strtoupper($key));
            }
        }
        $race = self::checkRaceQuota($frozen, $reply, $on);
        self::need(array_key_exists('role_quota', $frozen) && array_key_exists('role_quota', $reply), 'QUOTA');
        $zero = array_fill_keys(self::BANDS, 0);
        $target = self::target(count($map));
        $cap = !$on ? 0 : ($role === '1st' ? $target : min(5, $target));
        // 抜粋試験では両側から省略できる。片側の脱落、型違い、値違いは拒否する。
        // 判定方針IDと学習段階は、既存定義で検証済みの凍結値に対して転記の一致を確認する。
        foreach (['role_cap', 'target_count', 'allocation_mode', 'mode', 'mode_status',
                  'mode_policy_id', 'learning_stage'] as $key) {
            if (!array_key_exists($key, $frozen) && !array_key_exists($key, $reply)) continue;
            self::need(array_key_exists($key, $frozen) && array_key_exists($key, $reply)
                && ($key === 'mode_policy_id' ? self::samePolicyId($frozen[$key], $reply[$key])
                                              : $frozen[$key] === $reply[$key]), strtoupper($key));
            $v = $frozen[$key];
            if ($key === 'role_cap') self::need($v === $cap, 'ROLE_CAP');
            if ($key === 'target_count') self::need($v === $target || (!$on && ($v === null || $v === 0)), 'TARGET_COUNT');
            if ($key === 'allocation_mode') {
                // 停止時だけ明示的なnullを許可する。正式modeのUNKNOWNは配分には使わない。
                self::need((!$on && $v === null) || (is_string($v) && isset(self::QUOTAS[$v])),
                    'ALLOCATION_MODE');
            }
        }
        if (!$on) {
            self::need($frozen['role_quota'] === null && $reply['role_quota'] === null, 'DISABLED_QUOTA');
            return $zero;
        }
        $quota = array_replace($zero, self::byBand($frozen['role_quota'], 'QUOTA'));
        $reported = self::byBand($reply['role_quota'], 'REPLY_QUOTA');
        foreach ($quota as $band => $n) {
            self::need(is_int($n) && $n >= 0 && $n <= $cap && $reported[$band] === $n, 'QUOTA_'.$band);
        }
        self::need(array_sum($quota) === $cap, 'ROLE_CAP');
        $modes = isset($frozen['allocation_mode']) ? [$frozen['allocation_mode']] : array_keys(self::QUOTAS);
        $matchedRace = false;
        foreach ($modes as $mode) {
            $expected = self::liveQuota($map, $target, $mode);
            if ($race !== null && $expected !== $race) continue;
            $matchedRace = true;
            // 2ndは全体枠のB・Dを保ち、Aだけを減らす。
            $expected['A'] -= $target - $cap;
            if ($quota === $expected) return $quota;
        }
        throw new InvalidArgumentException($matchedRace ? 'BANDS621_ROLE_QUOTA' : 'BANDS621_RACE_QUOTA');
    }

    /** 検証済みの合計・V小計・H小計の降順、最後に馬番昇順。黄色による入替前だけに適用。 */
    private static function checkScoreOrder(array $order, array $horses, string $band): void
    {
        $previous = null;
        foreach ($order as $h) {
            $row = $horses[$h];
            $total = $row['total_score'];
            $v = $row['scores']['V2'] + $row['scores']['V5'];
            $key = [-$total, -$v, -($total - $v), $h];
            self::need($previous === null || $previous < $key, 'SCORE_ORDER_' . $band);
            $previous = $key;
        }
    }

    /**
     * 単独送信・復旧でも、凍結入力にある枠の矛盾を回答待ちにしない。
     * 黄色だけを抜き出した単体試験は従来通り。復旧に通常回答の転記欄を要求しない。
     */
    private static function checkFrozenAllocation(array $frozen, array $map, array $recovery = []): void
    {
        // 本文版つきの配分欄がすべて落ちても、黄色だけの旧試験用抜粋に戻さない。
        if (!isset($frozen['prompt_text_revision']) &&
            (!isset($frozen['ai_role']) || !array_key_exists('role_quota', $frozen))) return;
        $on = $frozen['selection_enabled'] ?? null;
        self::need(is_bool($on), 'ENABLED');
        if (array_key_exists('selection_enabled', $recovery)) {
            self::need($recovery['selection_enabled'] === $on, 'ENABLED');
        }
        // 復旧形式に同名欄がある場合だけ照合する。帯のキー順は配分の意味を変えない。
        self::checkAllocation($frozen, $recovery + $frozen, $map, $on);
    }

    /**
     * 入力作成時の検査。実際に送るブロックの全行を検査し、空帯・参考馬も照合する。
     * 正規の利用不能行は異常としない。元値に基づく強化順位の再現は別途必要。
     */
    public static function checkYellowInput(array $frozen, bool $requireFull = false, array $slotRunners = []): void
    {
        self::checkedSources($frozen, $requireFull, $slotRunners);
    }

    /** 単独検査と両役の検査で同じ復元結果を利用する。 */
    private static function checkedSources(array $frozen, bool $requireFull, array $slotRunners): ?array
    {
        if ($requireFull) self::need(isset($frozen['prompt_text_revision']), 'PROMPT_TEXT_REVISION');
        self::checkIdentity($frozen);
        // 凍結後に送る実入力では各役のハッシュが必要。両役で同じ値を要求しない。
        if (isset($frozen['prompt_text_revision'])) {
            self::need(isset($frozen['snapshot_hash']), 'SNAPSHOT_HASH');
        } elseif (isset($frozen['schema_version']) || isset($frozen['prompt_version'])) {
            throw new InvalidArgumentException('BANDS621_PROMPT_TEXT_REVISION');
        }
        $map = self::roster(self::sequence($frozen['runners'] ?? null, 'RUNNERS'));
        self::need($map !== [] && ($frozen['N'] ?? null) === count($map), 'N');
        self::yellowRanks($frozen, $map, true);
        $sources = self::compressedSources($frozen, $requireFull, $slotRunners);
        self::checkFrozenAllocation($frozen, $map);
        return $sources;
    }

    /** 両役の照合と欠測判定に同じ展開規則を用いる。 */
    private static function sourceDependency(string $ref, array $item, array $defaults): string
    {
        $d = $item['d'] ?? $defaults['d'] ?? $ref;
        if (is_int($d)) {
            $d = substr($ref, 0, $d);
        } elseif (!isset($item['d']) && isset($defaults['d']) && str_contains($d, '{h}')) {
            // 既定値の置換だけに適用。複数馬のどれかを推測して補わない。
            self::need(count($item['h']) === 1, 'PAIR_SOURCE_DEPENDENCY');
            $d = str_replace('{h}', (string)$item['h'][0], $d);
        }
        return $d;
    }

    /** 圧縮方法に固有の省略、依存キーのバイト数、時刻索引を比較用にだけ展開する。 */
    private static function sourceSignature(string $ref, array $item, array $block,
                                            ?array $auto): array
    {
        $defaults = $auto === null ? [] : self::sourceDefaults($auto, $item['f']);
        if ($auto === null) {
            // 2ndの表に1stの「aがなければo」を当てはめない。
            $item += ['o'=>null, 'a'=>null, 'c'=>null];
        }
        $d = self::sourceDependency($ref, $item, $defaults);
        $horses = $item['h'];
        $applicable = $item['ah'];
        $parents = $item['p'] ?? [];
        sort($horses, SORT_NUMERIC);
        sort($applicable, SORT_NUMERIC);
        sort($parents, SORT_STRING);
        return [
            'VALUE'=>$item['v'], 'FIELD'=>$item['f'], 'HORSES'=>[$horses,$applicable],
            'SLOT'=>$item['s'], 'TIME'=>self::checkSourceTimes($block, $item, $defaults),
            'DEPENDENCY'=>$d, 'PARENTS'=>$parents,
            'META'=>[$item['scope'] ?? null, $item['unit'] ?? null, $item['dependency_role'] ?? null,
                     $item['source_kind'] ?? null, $item['formula_id'] ?? null, $item['formula_version'] ?? null],
        ];
    }

    private static function checkSourcePair(array $left, array $right, ?array $dict, array $table): void
    {
        self::need(count($left) === count($right) && !array_diff_key($left, $right), 'PAIR_SOURCE_SET');
        $auto = $dict === null ? null : self::sourceDefaults($dict, 'field_auto');
        foreach ($left as $ref=>$entry) {
            $a = self::sourceSignature((string)$ref, $entry, $dict ?? [], $auto);
            $b = self::sourceSignature((string)$ref, $right[$ref], $table, null);
            foreach ($a as $name=>$value) {
                self::need($value === $b[$name], 'PAIR_SOURCE_'.$name);
            }
        }
    }

    /**
     * 送信前に両役の凍結入力がそろっている場合の追加照合。片方しかないときは単独で検査する。
     * 入力の並び・役割別の枠・圧縮方式・ハッシュは別々。共通部分を参照するだけで転記しない。
     */
    public static function checkFrozenPair(array $first, array $second, bool $requireFull = false, array $slotRunners = []): void
    {
        $shared = ['race_id','input_freeze_at','prompt_text_revision','N','selection_enabled','target_count',
                   'mode','mode_status','allocation_mode','mode_policy_id','learning_stage'];
        // 版IDのある入力を、片方だけIDのない旧抜粋と組み合わせない。
        if (isset($first['schema_version'], $first['prompt_version'])
            || isset($second['schema_version'], $second['prompt_version'])) {
            array_push($shared, 'schema_version', 'prompt_version');
        }
        $tables = $materials = [];
        foreach (['1st'=>$first, '2nd'=>$second] as $role=>$input) {
            self::need(($input['ai_role'] ?? null) === $role, 'PAIR_ROLE');
            foreach (array_merge($shared, ['role_cap','role_quota','quota']) as $key) {
                self::need(array_key_exists($key, $input), 'PAIR_'.strtoupper($key));
            }
            self::need(is_bool($input['selection_enabled']), 'PAIR_SELECTION_ENABLED');
            $materials[$role] = self::checkedSources($input, $requireFull, $slotRunners);
            // 枠の再計算は上の単独検査で実施済み。共通の配分と頭数が同じなら全体枠も一致する。
            // 単独検査済みの全馬。空帯・1頭帯・参考馬、同値群、欠測も馬番ごとに照合する。
            $table = [];
            foreach ($input['yellow_expected_v2']['rows'] as $row) {
                $table[$row['horse_no']] = [$row['win_rank'], $row['status'], $row['rank_x2']];
            }
            ksort($table, SORT_NUMERIC);
            $tables[] = $table;
        }
        foreach ($shared as $key) {
            self::need($key === 'mode_policy_id' ? self::samePolicyId($first[$key], $second[$key])
                                                  : $first[$key] === $second[$key], 'PAIR_'.strtoupper($key));
        }
        if (array_key_exists('S', $first) && array_key_exists('S', $second))
            self::need($first['S'] === $second['S'], 'PAIR_S');
        self::need($tables[0] === $tables[1], 'PAIR_YELLOW_ROWS');
        // 非圧縮入力はすでに展開済みのため、辞書固有の既定時刻を適用しない。
        if (isset($materials['1st'], $materials['2nd'])) {
            self::checkSourcePair($materials['1st'], $materials['2nd'],
                isset($first['source_dict']) ? (array)$first['source_dict'] : null,
                (array)($second['source_table'] ?? []));
        }
    }

    /** 同一帯だけを検査。形式エラーは null、正規の利用不能帯・空帯・参考区分は []。 */
    private static function yellowBand(array $block, string $b, array $rows, int $n): ?array
    {
        if (count($rows) !== $n) return null;
        $valid = 0;
        if ($b !== 'REF') {
            if (($block['method_by_band'][$b] ?? null) !== 'CAL_3IN_ALL_V6') return null;
            $valid = $block['valid_counts'][$b] ?? null;
            if ($valid !== 0 && $valid !== $n) return null;
        }
        $table = [];
        foreach ($rows as $h=>$row) {
            if (!array_key_exists('rank_x2', $row)) return null;
            if ($valid === 0) {
                if (($row['status'] ?? null) !== 'UNAVAILABLE' || $row['rank_x2'] !== null) return null;
            } else {
                if (($row['status'] ?? null) !== 'READY' || !is_int($row['rank_x2'])) return null;
                $table[$h] = $row['rank_x2'];
            }
        }
        // 範囲や総和だけでは同順位群を再現できない。a～b位の全頭が a+b であること。
        $groups = array_count_values($table);
        ksort($groups, SORT_NUMERIC);
        $start = 1;
        foreach ($groups as $rank=>$size) {
            if ($rank !== 2*$start + $size - 1) return null;
            $start += $size;
        }
        return $table;
    }

    /**
     * 回答検査では比較できる帯だけを返す。時刻・本文版・黄色のない旧抜粋は null、全帯で利用不能なら []。
     * 入力作成時はブロック必須。同一の検査を通し、壊れた帯が一つでもあれば組み直す。
     */
    private static function yellowRanks(array $frozen, array $map, bool $strict = false): ?array
    {
        if (!array_key_exists('yellow_expected_v2', $frozen)) {
            self::need(!$strict, 'YELLOW_BLOCK');
            // 凍結時刻か本文版がある入力での脱落は共通部の破損。KEEP・SWAPの無検証通過を防ぐ。
            return self::isExcerpt($frozen) ? null : [];
        }
        $block = $frozen['yellow_expected_v2'];
        if (!is_array($block) || count($block) !== 6 || ($block['basis'] ?? null) !== 'PREMIUM_YELLOW_ROUTED_6M_V2') {
            self::need(!$strict, 'YELLOW_BLOCK');
            return [];
        }
        foreach (['race_id','input_freeze_at'] as $key) {
            $id = $frozen[$key] ?? null;
            if (!is_string($id) || preg_match(self::TEXT_CONTENT, $id) !== 1 || ($block[$key] ?? null) !== $id) {
                self::need(!$strict, 'YELLOW_IDENTITY');
                return [];
            }
        }
        $rows = $block['rows'] ?? null;
        if (!is_array($rows) || array_values($rows) !== $rows) {
            self::need(!$strict, 'YELLOW_ROWS');
            return [];
        }
        foreach (['method_by_band','valid_counts'] as $key) {
            if (!is_array($block[$key] ?? null) || array_diff(array_keys($block[$key]), self::BANDS)) {
                self::need(!$strict, 'YELLOW_BANDS');
                return [];
            }
        }
        $ranks = array_column($frozen['runners'], 'win_rank', 'horse_no');
        $counts = array_count_values($map);
        $groups = array_fill_keys(self::BANDS, []) + ['REF'=>[]];
        $bad = [];
        foreach ($rows as $row) {
            $h = is_array($row) ? ($row['horse_no'] ?? null) : null;
            if (!is_int($h) || !isset($map[$h])) {
                self::need(!$strict, 'YELLOW_HORSE');
                return []; // 帰属不明
            }
            $b = $map[$h];
            if (count($row) !== 4 || ($row['win_rank'] ?? null) !== $ranks[$h] || isset($groups[$b][$h])) {
                $bad[$b] = true;
            }
            $groups[$b][$h] = $row;
        }
        $ready = [];
        foreach ($groups as $b=>$set) {
            $table = isset($bad[$b]) ? null : self::yellowBand($block, $b, $set, $counts[$b] ?? 0);
            if ($strict) self::need($table !== null, 'YELLOW_BAND_'.$b);
            if ($table !== null && count($table) >= 2) $ready[$b] = $table;
        }
        return $ready;
    }

    /** 初回・訂正。role_quota と selection_enabled は凍結入力を正本とする。 */
    public static function checkReply(array $frozen, array $reply, bool $requireFull = false, array $slotRunners = []): void
    {
        $issues = self::sequence($reply['validation_issues'] ?? null, 'VALIDATION_ISSUES');
        [$horses, $members, $basis, $map, $identified, $detailed] = self::inspect($frozen, $reply, $requireFull, $slotRunners);
        // 本文の通常・訂正の23欄。凍結情報・購入推奨や、旧比較欄を回答に混ぜない。
        $allowed = ['schema_version','prompt_version','ai_role','race_id','snapshot_hash','selection_enabled',
            'mode','mode_status','allocation_mode','mode_policy_id','target_count','role_cap','quota',
            'role_quota','learning_stage','horses','band_ranks','evidence_band_ranks','selection_ranks',
            'yellow_reviews','public_candidates','shortfalls','validation_issues'];
        self::need(!array_diff(array_keys($reply), $allowed), 'REPLY_FIELDS');
        $revised = isset($frozen['prompt_text_revision']);
        // 版を含む通常回答で識別欄を省略させない。復旧には原本にないキーを増設しない。
        if ($identified) {
            foreach (['schema_version','prompt_version','race_id','snapshot_hash'] as $key) {
                self::need(array_key_exists($key, $reply), strtoupper($key));
            }
        }
        // inspect 済みの全馬を使う。欠番は除き、REF・固定後の取消馬も診断対象に残す。
        foreach ($issues as $issue) {
            self::need(is_array($issue) && array_key_exists('horse_no', $issue), 'VALIDATION_ISSUE_HORSE');
            if ($revised) self::need(count($issue) === 5 && !array_diff(array_keys($issue),
                ['code','severity','horse_no','field','reason']), 'VALIDATION_ISSUE_FIELDS');
            $id = $issue['horse_no'];
            self::need($id === null || (is_int($id) && isset($horses[$id])), 'VALIDATION_ISSUE_HORSE');
            self::checkText($issue, 'code', 'VALIDATION_ISSUE_CODE');
            if (array_key_exists('severity', $issue)) {
                self::need(in_array($issue['severity'], ['INFO','WARNING','ERROR'], true), 'VALIDATION_ISSUE_SEVERITY');
            }
            self::need(!isset($issue['field']) || is_string($issue['field']), 'VALIDATION_ISSUE_FIELD');
            self::checkText($issue, 'reason', 'VALIDATION_ISSUE_REASON');
        }
        // 固定人気の最下位は、順位出典が未登録でH3が欠測なら入力不足の診断を残す。
        // 馬行の並びや最大馬番は人気順とは異なる。復旧には通常用の診断欄を要求しない。
        if ($requireFull) {
            $last = array_column($frozen['runners'], 'horse_no', 'win_rank')[$frozen['N']];
            if ($horses[$last]['scores']['H3'] === null) {
                self::need(in_array($last, array_column($issues, 'horse_no'), true), 'GAP_RANK_ISSUE');
            }
        }
        $on = $frozen['selection_enabled'] ?? null;
        self::need(is_bool($on) && ($reply['selection_enabled'] ?? null) === $on, 'ENABLED');
        $quota = self::checkAllocation($frozen, $reply, $map, $on);
        $yellow = $on ? self::yellowRanks($frozen, $map) : null;
        foreach (['band_ranks','evidence_band_ranks','selection_ranks','yellow_reviews'] as $key) {
            self::byBand($reply[$key] ?? null, $key);
        }
        $chosen = $missing = [];
        foreach ($members as $b => $numbers) {
            $q = $quota[$b];
            foreach (['band_ranks','evidence_band_ranks','selection_ranks'] as $key) {
                self::checkOrder($reply[$key][$b], $numbers);
            }
            // 配列の代入だけでは、呼出側が参照している要素が共有される。
            // 検証済みの馬番だけを値で取り出し、SWAP後も回答の基礎順位を保つ。
            $order = [];
            foreach ($reply['band_ranks'][$b] as $horseNo) $order[] = $horseNo;
            if ($basis[$b] === 'EVIDENCE') self::need($reply['evidence_band_ranks'][$b] === $order, 'EVIDENCE_ORDER');
            else self::checkScoreOrder($order, $horses, $b);
            $rev = $reply['yellow_reviews'][$b];
            if (isset($frozen['prompt_text_revision'])) {
                self::need(is_array($rev) && count($rev) === 3, 'REVIEW_' . $b);
            }
            $d = $rev['decision'] ?? null;
            $i = $j = null;
            if (!$on) self::need($d === 'SELECTION_DISABLED', 'DISABLED');
            elseif (!$q || count($order) <= $q) self::need($d === 'NO_BOUNDARY', 'BOUNDARY');
            else {
                $i = $order[$q-1];
                $j = $order[$q];
                if ($horses[$i]['tier'] !== $horses[$j]['tier']) self::need($d === 'TIER_MISMATCH', 'TIER_PAIR');
                elseif ($basis[$b] === 'EVIDENCE') self::need($d === 'EVIDENCE_BASIS', 'PARTIAL');
                else {
                    self::need(in_array($d, ['KEEP','SWAP','YELLOW_UNAVAILABLE'], true), 'DECISION');
                    if ($yellow !== null) {
                        $expected = 'YELLOW_UNAVAILABLE';
                        if (isset($yellow[$b])) {
                            $rx = $yellow[$b];
                            $n = count($rx); // 凍結時の全馬。非適格を除いて詰め直さない。
                            $left = 18*($n-1)*$horses[$i]['total_score'] + 86*(2*$n - $rx[$i]);
                            $right = 18*($n-1)*$horses[$j]['total_score'] + 86*(2*$n - $rx[$j]);
                            $expected = $right > $left ? 'SWAP' : 'KEEP';
                        }
                        self::need($d === $expected, 'YELLOW_DECISION_'.$b);
                    }
                }
                if ($d === 'SWAP') [$order[$q-1], $order[$q]] = [$j, $i];
            }
            self::need(array_key_exists('incumbent', $rev) && $rev['incumbent'] === $i
                && array_key_exists('challenger', $rev) && $rev['challenger'] === $j
                && $reply['selection_ranks'][$b] === $order, 'REVIEW_' . $b);
            array_push($chosen, ...array_slice($order, 0, $q));
            if ($q > count($order)) $missing[$b] = $q - count($order);
        }
        self::need(($reply['public_candidates'] ?? null) === $chosen, 'PUBLIC');
        $rowFields = [...self::HORSE_FIELDS, 'public_candidate','nonselect_reason'];
        foreach ($horses as $h => $row) {
            if ($revised) self::need(!array_diff(array_keys($row), $rowFields), 'HORSE_FIELDS');
            $selected = in_array($h, $chosen, true);
            self::need(($row['public_candidate'] ?? null) === $selected
                && array_key_exists('nonselect_reason', $row), 'FLAG');
            if ($selected) {
                self::need($row['nonselect_reason'] === null, 'SELECTED_REASON');
                continue;
            }
            $code = !$on ? 'SELECTION_DISABLED' : ($row['band'] === 'REF' ? 'REFERENCE_ONLY'
                : (self::rankable($row) ? 'BAND_QUOTA' : $row['eligibility']));
            self::need(($row['nonselect_reason']['code'] ?? null) === $code, 'REASON');
            if ($revised) self::need(!array_diff(array_keys($row['nonselect_reason']), ['code','reason']), 'NONSELECT_FIELDS');
            if ($detailed) self::need(array_key_exists('reason', $row['nonselect_reason']), 'NONSELECT_FIELDS');
            self::checkText($row['nonselect_reason'], 'reason', 'NONSELECT_REASON');
        }
        foreach (self::sequence($reply['shortfalls'] ?? null, 'SHORTFALLS') as $row) {
            $b = $row['band'] ?? null;
            self::need(is_string($b) && isset($missing[$b]) && ($row['requested'] ?? null) === $quota[$b]
                && ($row['eligible'] ?? null) === count($members[$b])
                && ($row['missing'] ?? null) === $missing[$b], 'SHORTFALL');
            if ($revised) self::need(count($row) === 5 && array_key_exists('reason', $row), 'SHORTFALL_FIELDS');
            self::checkText($row, 'reason', 'SHORTFALL_REASON');
            unset($missing[$b]);
        }
        self::need(!$missing, 'MISSING_SHORTFALL');
    }

    /** 復旧の馬行と申告順位。未設定の帯は従来の出典検証・再構築を必ず経由する。 */
    public static function checkRecovery(array $frozen, array $recovery, bool $requireFull = false, array $slotRunners = []): void
    {
        [$horses, $members, $basis, $map] = self::inspect($frozen, $recovery, $requireFull, $slotRunners);
        self::checkFrozenAllocation($frozen, $map, $recovery);
        if (!self::isExcerpt($frozen)) {
            self::need(!isset($recovery['model_version']), 'MODEL_VERSION');
            if (($frozen['mode_status'] ?? null) === 'PROVISIONAL') {
                self::need(!isset($recovery['S']), 'PROVISIONAL_S');
            }
            // 復旧で任意のSを転記した場合、凍結済みの値を上書きさせない。
            // 省略と明示的なnullを区別し、暫定時の診断は従来どおり優先する。
            if (array_key_exists('S', $frozen) && array_key_exists('S', $recovery)) {
                self::need($recovery['S'] === $frozen['S'], 'RECOVERY_S');
            }
            // 復旧された基礎順位は未公開。公開候補・非選出理由は通常形式で再計算する。
            // 公開専用のキーは、馬行と最上位を取り違えた場合でも混入を認めない。
            $public = ['public_candidates'=>true, 'public_candidate'=>true,
                       'nonselect_reason'=>true, 'buy_recommended'=>true];
            self::need(!array_intersect_key($recovery, $public), 'RECOVERY_PUBLIC');
            foreach (['N','input_freeze_at'] as $key) {
                if (array_key_exists($key, $recovery)) self::need(array_key_exists($key, $frozen)
                    && $recovery[$key] === $frozen[$key], strtoupper($key));
            }
            foreach ($horses as $row) {
                self::need(!array_intersect_key($row, $public), 'RECOVERY_PUBLIC');
                if (isset($frozen['prompt_text_revision'])) {
                    self::need(!array_diff(array_keys($row), self::HORSE_FIELDS), 'HORSE_FIELDS');
                }
            }
        }
        $base = self::byBand($recovery['base_ranks'] ?? null, 'BASE_RANKS', true);
        $sources = self::byBand($recovery['rank_sources'] ?? null, 'RANK_SOURCES');
        foreach (self::BANDS as $b) {
            if (isset($base[$b])) {
                self::checkOrder($base[$b], $members[$b]);
                if ($basis[$b] === 'SCORE') self::checkScoreOrder($base[$b], $horses, $b);
            } else self::need($sources[$b] === null, 'SOURCE_WITHOUT_ORDER');
        }
    }

    /** REFは残存頭数に数え、実際の枠を置くのはA・B・Dだけ。 */
    private static function liveQuota(array $active, int $target, string $mode): array
    {
        self::need(isset(self::QUOTAS[$mode]), 'ALLOCATION_MODE');
        $base = $target <= 3 ? [$target,0,0] : self::QUOTAS[$mode][$target];
        $q = array_combine(self::BANDS, $base);
        $capacity = array_count_values($active) + array_fill_keys(self::BANDS, 0);
        foreach (['D'=>['B','A'], 'B'=>['D','A'], 'A'=>['B','D']] as $from=>$destinations) {
            $excess = max(0, $q[$from] - $capacity[$from]);
            $q[$from] -= $excess;
            foreach ($destinations as $to) {
                $move = min($excess, max(0, $capacity[$to] - $q[$to]));
                $q[$to] += $move;
                $excess -= $move;
            }
        }
        return $q;
    }

    /** モード未指定時に欠員行から確定できる不足数。数量がなければ下限の1枠で検査する。 */
    private static function minimumGap(array $row, int $used): int
    {
        $code = 'LIVE_SHORTFALL_' . $row['band'];
        if (array_key_exists('filled', $row)) {
            self::need($row['filled'] === $used, $code);
        }
        $gap = null;
        if (array_key_exists('requested', $row)) {
            self::need(is_int($row['requested']) && $row['requested'] > $used, $code);
            $gap = $row['requested'] - $used;
        }
        if (array_key_exists('missing', $row)) {
            self::need(is_int($row['missing']) && $row['missing'] > 0
                && ($gap === null || $row['missing'] === $gap), $code);
            $gap = $row['missing'];
        }
        return $gap ?? 1;
    }

    /** 旧呼出しでの整合性の確認。モード自体を決めず、成立する配分があるかを調べる。 */
    private static function possibleQuota(array $active, int $target, array $used, array $shortfalls): array
    {
        foreach (array_keys(self::QUOTAS) as $mode) {
            $q = self::liveQuota($active, $target, $mode);
            foreach (self::BANDS as $b) {
                $gap = $q[$b] - $used[$b];
                if ($gap < 0 || ($gap > 0) !== isset($shortfalls[$b])) continue 2;
                if (!$gap) continue;
                $row = $shortfalls[$b];
                if (($row['requested'] ?? $q[$b]) !== $q[$b] || ($row['missing'] ?? $gap) !== $gap) continue 2;
            }
            // 件数を省いた欠員の大きさだけが未確定。空きが残る帯に補充可能馬はいないはず。
            return $q;
        }
        throw new InvalidArgumentException('BANDS621_LIVE_NO_MATCH');
    }

    /** 各帯の直接枠を先に確保し、残った適格馬だけで補充する。表示順は問わない。 */
    private static function checkDistribution(array $order, array $q, array $picks, array $fills, array $used): void
    {
        $wanted = $next = $remaining = $expectedFills = [];
        foreach (self::BANDS as $b) {
            $next[$b] = min(count($order[$b]), $q[$b]);
            $remaining[$b] = $q[$b] - $next[$b];
            for ($i = 0; $i < $next[$b]; ++$i) {
                $h = $order[$b][$i];
                self::need(isset($picks[$h]) && !isset($fills[$h]), 'DIRECT_'.$b);
                $wanted[$h] = true;
            }
        }
        // Dの欠員、Bの欠員、Aの欠員の順。同じ補充元の先頭は一度だけ消費する。
        foreach (self::FILL_FROM as $dest => $sources) {
            foreach ($sources as $from) {
                while ($remaining[$dest] > 0 && $next[$from] < count($order[$from])) {
                    $h = $order[$from][$next[$from]++];
                    $wanted[$h] = true;
                    $expectedFills[$h] = $dest;
                    --$remaining[$dest];
                }
            }
            self::need($q[$dest] - $remaining[$dest] === $used[$dest], 'UNFILLED_'.$dest);
        }
        self::need(!array_diff_key($wanted, $picks) && !array_diff_key($picks, $wanted), 'MERGED_CANDIDATES');
        // 同じ集合でも補充馬と補充先の対応が異なる記録は認めない。
        self::need($expectedFills === $fills, 'FILL_PLAN');
    }

    /** 第4引数は選出可能時の凍結 allocation_mode。旧呼出しでも目標と各帯の実在頭数を検査する。 */
    public static function checkMerge(array $runners, array $activeNos, array $result,
                                      ?string $allocationMode = null): void
    {
        $map = self::roster($runners);
        $active = $picks = [];
        foreach (self::sequence($activeNos, 'ACTIVE') as $h) {
            self::need(is_int($h) && isset($map[$h]) && !isset($active[$h]), 'ACTIVE_HORSE');
            $active[$h] = $map[$h];
        }
        foreach (self::sequence($result['public_candidates'] ?? null, 'MERGED') as $h) {
            self::need(is_int($h) && isset($active[$h]) && $active[$h] !== 'REF' && !isset($picks[$h]), 'MERGED_HORSE');
            $picks[$h] = $active[$h];
        }
        $target = self::target(count($active));
        self::need(count($picks) <= $target, 'LIVE_TARGET');
        $filled = $shortfalls = [];
        // 補充した馬を依頼元の枠に戻し、actual_quota（馬の所属別）と分けて検査する。
        $used = array_count_values($picks) + array_fill_keys(self::BANDS, 0);
        foreach (self::sequence($result['fill'] ?? null, 'FILL') as $row) {
            $h = $row['horse_no'] ?? null;
            self::need(is_int($h) && isset($picks[$h]) && !isset($filled[$h])
                && ($row['actual'] ?? null) === $picks[$h]
                && in_array($row['requested'] ?? null, self::BANDS, true), 'FILL_HORSE');
            self::need(in_array($picks[$h], self::FILL_FROM[$row['requested']], true), 'FILL_DIRECTION');
            $filled[$h] = $row['requested'];
            --$used[$picks[$h]];
            ++$used[$row['requested']];
        }
        foreach (self::sequence($result['shortfalls'] ?? null, 'SHORTFALLS') as $row) {
            self::need(in_array($row['band'] ?? null, self::BANDS, true), 'SHORTFALL_BAND');
            $b = $row['band'];
            self::need(!isset($shortfalls[$b]), 'DUPLICATE_SHORTFALL');
            $shortfalls[$b] = $row;
        }
        // 統合記録自体にも選出停止が明記された場合、配分どおりの候補でも公開しない。
        // 旧3引数呼出しでは、従来どおり停止・不採用時の空結果も検査できる。
        $enabled = $result['selection_enabled'] ?? null;
        if (array_key_exists('selection_enabled', $result)) {
            self::need(is_bool($enabled), 'LIVE_ENABLED');
            if (!$enabled) self::need(!$picks && !$shortfalls, 'LIVE_DISABLED');
        }
        // 選出可能と明示されたら、候補ゼロでも実在する枠に欠員申告が必要。
        // 選出状態を持たない過去の空結果は停止・不採用の可能性がある。
        $running = $enabled === true || $picks || $shortfalls;
        // 保存時に付く任意の判定欄も照合する。旧3引数形式には必須欄を増やさない。
        if (array_key_exists('buy_recommended', $result)) {
            self::need($result['buy_recommended'] === false, 'BUY_RECOMMENDED');
        }
        self::checkCollection($result);
        self::need(!isset($result['model_version']), 'MODEL_VERSION');
        self::checkModeValues($result);
        if (array_key_exists('mode_status', $result)) {
            $state = $result['mode_status'];
            if ($state === 'UNRESOLVED') self::need(!$running, 'LIVE_DISABLED');
            if ($state === 'PROVISIONAL') {
                if (array_key_exists('mode', $result)) self::need($result['mode'] === 'UNKNOWN', 'MODE');
                self::need(!isset($result['S']), 'PROVISIONAL_S');
            }
        }
        if (array_key_exists('allocation_mode', $result)) {
            $saved = $result['allocation_mode'];
            self::need((!$running && $saved === null) || (is_string($saved) && isset(self::QUOTAS[$saved])),
                'ALLOCATION_MODE');
            self::need($allocationMode === null || $saved === $allocationMode, 'LIVE_MODE');
            if ($running) $allocationMode = $saved;
        }
        if ($allocationMode !== null) {
            $quota = self::liveQuota($active, $target, $allocationMode);
            foreach (self::BANDS as $b) {
                $missing = $quota[$b] - $used[$b];
                self::need($missing >= 0 && ($missing > 0) === isset($shortfalls[$b]), 'LIVE_QUOTA_'.$b);
                if ($missing === 0) continue;
                foreach (['requested'=>$quota[$b], 'filled'=>$used[$b], 'missing'=>$missing] as $key=>$value) {
                    if (array_key_exists($key, $shortfalls[$b])) {
                        self::need($shortfalls[$b][$key] === $value, 'LIVE_SHORTFALL_'.$b);
                    }
                }
            }
        } else {
            // 3引数ではモードを推測せず、候補と欠員から判明した枠の下限を照合する。
            $capacity = array_count_values($active);
            $minimum = count($picks);
            foreach (self::BANDS as $b) {
                $gap = isset($shortfalls[$b]) ? self::minimumGap($shortfalls[$b], $used[$b]) : 0;
                self::need($gap <= ($capacity[$b] ?? 0) - $used[$b], 'LIVE_CAPACITY_'.$b);
                $minimum += $gap;
            }
            self::need($minimum <= $target, 'LIVE_TARGET');
            $quota = $running ? self::possibleQuota($active, $target, $used, $shortfalls) : null;
        }
        foreach (['agreement_bonus','public_proof_hashes'] as $key) {
            if (!array_key_exists($key, $result)) continue;
            self::need(is_array($result[$key]), 'MERGED_MAP');
            foreach ($result[$key] as $h => $_) self::need(isset($active[$h]) && $active[$h] !== 'REF', 'MERGED_REFERENCE');
        }
        if (array_key_exists('actual_quota', $result)) {
            $actual = self::byBand($result['actual_quota'], 'ACTUAL_QUOTA');
            $counts = array_count_values($picks);
            foreach (self::BANDS as $b) self::need($actual[$b] === ($counts[$b] ?? 0), 'ACTUAL_QUOTA');
        }
        // 補充や欠員があるのに順位表がないと、選べる馬が残っているか確認できない。
        self::need((!$filled && !$shortfalls) || array_key_exists('band_order', $result), 'BAND_ORDER_REQUIRED');
        if (array_key_exists('band_order', $result)) {
            $seen = [];
            foreach (self::byBand($result['band_order'], 'BAND_ORDER') as $b => $list) {
                // 補充馬も固定所属で扱う。候補の表示順を仮定せず、帯内の上位集合を照合する。
                $passedOver = false;
                foreach (self::sequence($list, 'BAND_ORDER_LIST') as $h) {
                    self::need(is_int($h) && ($active[$h] ?? null) === $b && !isset($seen[$h]), 'MERGED_ORDER');
                    $seen[$h] = true;
                    if (!isset($picks[$h])) $passedOver = true;
                    else self::need(!$passedOver, 'MERGED_PREFIX_' . $b);
                }
            }
            self::need(!array_diff_key($picks, $seen), 'MERGED_ORDER_LOST');
            if ($quota !== null) self::checkDistribution($result['band_order'], $quota, $picks, $filled, $used);
            // band_order は取消反映後の全適格馬。候補外でも順位内なら加点可能。
            // 順位外の馬に残った正の一致加点は拒否し、加点なしの0は保持できる。
            foreach ($result['agreement_bonus'] ?? [] as $h => $bonus) {
                if (isset($seen[$h])) continue;
                $positive = (is_int($bonus) || is_float($bonus)) && $bonus > 0;
                // DB読戻し時の十進文字列。指数部を除いた仮数でゼロを判別し、丸めて0にしない。
                if (is_string($bonus) && is_numeric($bonus)) {
                    $value = ltrim($bonus);
                    $positive = $value[0] !== '-' && preg_match('/[1-9]/', substr($value, 0, strcspn($value, 'eE'))) === 1;
                }
                self::need(!$positive, 'MERGED_BONUS_ORDER');
            }
        }
    }
}
