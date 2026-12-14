<?php
namespace App\Http\Controllers\Api;

/**
 * プレミア第24稿（黄色期待値数・強化版）の「凍結入力」を作る・確かめる。
 * @ANCHOR-20261206-R24-YELLOW-INPUT
 *
 * 根拠：「馬眼力_プレミア_黄色期待値数強化版_第24稿_20261201.txt」
 *
 *   今の本番の版（E5専用版）の入力との違いは、次の3つだけ。
 *     1) 補正OPI・推定最終オッズ・補正係数（corr_〜）を、入力から外す        … strip()
 *     2) E5 の資料（expected_v01）を付けない
 *     3) 黄色の資料（yellow_expected_v2）を付け、その「証明」を別に残す        … attach()
 *   送信のとき・公開のときは、凍結した入力そのものから黄色の資料を作り直して、
 *   1文字も違わないことを確かめる                                              … verify()
 *
 *   ・この部品は計算と照合だけをする（DB を読まない・書かない）。
 *   ・今の本番の版（E5専用版）からは呼ばれない。版が第24稿のときだけ通る。
 *   ・PHP 8.0 で動く書き方にしてある（123 の artisan が 8.0 のため）。
 */
final class BaganrikiYellowInput
{
    /** 証明の書式の名前（中身の項目を変えたら必ず変える） */
    public const PROOF_POLICY = 'PREMIUM_YELLOW_ROUTED_6M_V2_PROOF_V1';

    /** 入力から外す項目（名前がこのとおりのもの） */
    public const REMOVED_FIELDS = ['estimated_opi', 'estimated_final_odds', 'estimated_final_place_min'];
    /** 入力から外す項目（名前がこれで始まるもの＝補正係数） */
    public const REMOVED_PREFIX = 'corr_';
    /** 入力から外す資料のまとまり */
    public const REMOVED_COVERAGE = ['estimated_odds'];

    private static function need(bool $ok, string $code): void
    {
        if (!$ok) { throw new \InvalidArgumentException($code); }
    }

    /** その項目名は、第24稿で入力から外すものか */
    public static function removedField($field): bool
    {
        return is_string($field) && (in_array($field, self::REMOVED_FIELDS, true) || strncmp($field, self::REMOVED_PREFIX, strlen(self::REMOVED_PREFIX)) === 0);
    }

    /** その索引（例：horse/3/estimated_opi/6、cohort/1/corr_sample_count/None、race/corr_end_date/None）は、外す項目のものか */
    public static function removedIndex($index): bool
    {
        foreach (explode('/', (string) $index) as $part) { if (self::removedField($part)) { return true; } }
        return false;
    }

    /**
     * 1) 補正OPI・推定最終オッズ・補正係数を、入力のすべての場所から外す。
     *    外す場所：source_registry（値の一覧）／field_catalog（項目の説明）／input_indices（索引）／coverage（資料のまとまり）
     *    残した値が、外した値をもとにしていたら止める（知らないうちに材料が欠けないように）。
     * @return array ['common'=>外した後の入力, 'removed'=>['source_refs'=>外した値の数, 'fields'=>外した項目名, 'indices'=>消した索引の数]]
     */
    public static function strip(array $base): array
    {
        self::need(is_array($base['source_registry'] ?? null) && is_array($base['input_indices'] ?? null)
            && is_array($base['field_catalog'] ?? null) && is_array($base['coverage'] ?? null), 'YELLOW_STRIP_SHAPE');
        $gone = []; $fields = [];
        foreach ($base['source_registry'] as $ref => $entry) {
            if (self::removedField($entry['field'] ?? null)) { $gone[(string) $ref] = true; $fields[$entry['field']] = true; }
        }
        foreach (array_keys($gone) as $ref) { unset($base['source_registry'][$ref]); }
        foreach ($base['source_registry'] as $ref => $entry) {
            foreach ((array) ($entry['parents'] ?? []) as $parent) {
                self::need(!isset($gone[(string) $parent]), 'YELLOW_STRIP_PARENT_' . $ref);
            }
            foreach ((array) ($entry['applicable_source_refs'] ?? []) as $other) {
                self::need(!isset($gone[(string) $other]), 'YELLOW_STRIP_LINK_' . $ref);
            }
        }
        foreach (array_keys($base['field_catalog']) as $name) {
            if (self::removedField($name)) { unset($base['field_catalog'][$name]); $fields[(string) $name] = true; }
        }
        $indices = 0;
        foreach ($base['input_indices'] as $index => $refs) {
            $kept = array_values(array_filter((array) $refs, static fn ($r): bool => !isset($gone[(string) $r])));
            if (self::removedIndex($index)) {
                self::need($kept === [], 'YELLOW_STRIP_INDEX_' . $index);
                unset($base['input_indices'][$index]); $indices++;
                continue;
            }
            self::need(count($kept) === count((array) $refs), 'YELLOW_STRIP_INDEX_MIXED_' . $index);
        }
        foreach (self::REMOVED_COVERAGE as $group) {
            if (array_key_exists($group, $base['coverage'])) {
                foreach ((array) ($base['coverage'][$group]['source_refs'] ?? []) as $r) {
                    self::need(isset($gone[(string) $r]), 'YELLOW_STRIP_COVERAGE_' . $group);
                }
                unset($base['coverage'][$group]);
            }
        }
        foreach ($base['coverage'] as $group => $cover) {
            if (!is_array($cover['source_refs'] ?? null)) { continue; }
            $base['coverage'][$group]['source_refs'] = array_values(array_filter($cover['source_refs'], static fn ($r): bool => !isset($gone[(string) $r])));
        }
        $names = array_keys($fields); sort($names, SORT_STRING);
        return ['common' => $base, 'removed' => ['source_refs' => count($gone), 'fields' => $names, 'indices' => $indices]];
    }

    /** 類似条件の成績（6分前の人気で作り直したもの）の式の名前。AI が「過去側の人気は発走6分前の単勝順」と出典で確かめられるように、名前に書いておく */
    public const SIMILAR_FORMULA = 'SIMILAR_STATS_BY_WIN_ODDS_RANK_6MIN_BEFORE_POST';
    public const SIMILAR_BASIS = 'WIN_ODDS_RANK_6MIN_BEFORE_POST';
    public const SIMILAR_BANDS = ['small' => 'N<=8', 'medium' => '9<=N<=13', 'large' => 'N>=14'];

    /**
     * @ANCHOR-20261207-R24-SIMILAR-6MIN  類似条件の成績を、6分前の人気で作り直した集計に差し替える（第24稿のときだけ。12/7 豊田さん決定）
     *   今の表（similar_race_stats）は確定オッズの人気順から作っていて、第24稿の指示文の「過去側の人気が発走6分前の順位だと
     *   出典で確認できる集計だけ使う」に合わないため、AI が使わない（12/7 の有料の試しで16頭全部「使えない」になった）。
     *   ・今の表の値（similar_〜）は全部外し、$stats（AiController::yellowSimilarStats が作る）から入れ直す
     *   ・人気順位×頭数帯ごとに、3着内率・5着内率・平均着順・4着以下の率・母数・信頼度・頭数帯に加え、3着内・5着内の件数（分子）も渡す
     *   ・レース単位で、集計期間（最初と最後の開催日）と人気の決め方（発走6分前の単勝順）を渡す
     *   ・集計が無いときは、類似成績を「使えない」（UNAVAILABLE）にする（今の表に戻すことはしない）
     * @param array      $base   strip() の後の入力
     * @param array|null $stats  ['start_date','end_date','rows'=>[['band','pop','n','t3','t5','pos_sum'],...]] または null
     * @param string     $availableAt  材料がそろっていた時刻（対象レースの開催日の0時。RFC3339）。材料は開催日より前のレースだけで、
     *                                  前日までの分は前日の夜の集計（20:10）で入っているため。凍結の時刻より前でないと読み戻しで止まる
     * @param string     $computedAt   この集計を使った時刻（凍結の時刻。RFC3339）
     */
    public static function replaceSimilar(array $base, ?array $stats, string $availableAt, string $computedAt): array
    {
        self::need(is_array($base['source_registry'] ?? null) && is_array($base['coverage'] ?? null) && is_array($base['runners'] ?? null), 'YELLOW_SIMILAR_SHAPE');
        $oldCatalog = $base['field_catalog']; $oldIndices = $base['input_indices'];
        foreach ($base['source_registry'] as $ref => $e) {
            if (strncmp((string) ($e['field'] ?? ''), 'similar_', 8) === 0) { unset($base['source_registry'][$ref]); }
        }
        $n = count($base['runners']);
        $band = $n <= 8 ? 'small' : ($n <= 13 ? 'medium' : 'large');
        $byPop = [];
        foreach ($base['runners'] as $h) { $byPop[(int) $h['win_rank']][] = (int) $h['horse_no']; }
        $rows = [];
        foreach ((array) ($stats['rows'] ?? []) as $r) {
            if (($r['band'] ?? null) === $band) { $rows[(int) $r['pop']] = $r; }
        }
        $raceId = (string) $base['race_id'];
        $mk = static function (string $ref, $value, string $scope, array $applicable, string $field, string $unit, bool $derived, string $dep) use ($raceId, $availableAt, $computedAt): array {
            return ['source_ref' => $ref, 'race_id' => $raceId, 'value' => $value, 'scope' => $scope, 'horse_nos' => [],
                    'applicable_horse_nos' => $applicable, 'field' => $field, 'unit' => $unit, 'slot_offset' => null,
                    'observed_at' => $availableAt, 'available_at' => $availableAt, 'computed_at' => $derived ? $computedAt : null,
                    'source_kind' => $derived ? 'DERIVED' : 'OBSERVED',
                    'parents' => $derived ? ['t_horse_odds_finder_summary'] : [],
                    'formula_id' => $derived ? self::SIMILAR_FORMULA : null, 'formula_version' => $derived ? 'v1' : null,
                    'dependency_key' => $dep, 'dependency_role' => 'CONTEXT'];
        };
        $refs = [];
        ksort($byPop, SORT_NUMERIC);
        foreach ($byPop as $pop => $nos) {
            $r = $rows[$pop] ?? null;
            if ($r === null || (int) $r['n'] <= 0) { continue; }
            sort($nos);
            $cnt = (int) $r['n']; $t3 = (int) $r['t3']; $t5 = (int) $r['t5']; $pos = (int) $r['pos_sum'];
            self::need($t3 >= 0 && $t3 <= $t5 && $t5 <= $cnt && $pos >= $cnt, 'YELLOW_SIMILAR_COUNTS');
            $top3 = round($t3 * 100 / $cnt, 2);
            $values = [
                'top3_rate' => [$top3, 'percent'], 'top5_rate' => [round($t5 * 100 / $cnt, 2), 'percent'],
                'avg_finishing_position' => [round($pos / $cnt, 2), 'position'], 'outside_rate' => [round(100 - $top3, 2), 'percent'],
                'sample_count' => [$cnt, 'count'],
                // 3着内・5着内の件数（分子）。名前を _count で終えないのは、サーバの検査が「同じ集計の _count の項目」を母数として読むため
                'top3_finishes' => [$t3, 'count'], 'top5_finishes' => [$t5, 'count'],
                'reliability' => [$cnt >= 30 ? 'normal' : ($cnt >= 20 ? 'low' : ($cnt >= 10 ? 'reference' : 'insufficient')), 'label'],
                'horse_count_band' => [self::SIMILAR_BANDS[$band], 'label'],
            ];
            foreach ($values as $f => [$v, $unit]) {
                $ref = 'similar_' . $band . '_p' . $pop . '_' . $f;
                $base['source_registry'][$ref] = $mk($ref, $v, 'COHORT', $nos, 'similar_' . $f, $unit, true, 'similar6_' . $band . '_p' . $pop);
                $refs[] = $ref;
            }
        }
        if ($refs !== []) {
            foreach (['similar_start_date' => [(string) $stats['start_date'], 'date'], 'similar_end_date' => [(string) $stats['end_date'], 'date'],
                      'similar_popularity_basis' => [self::SIMILAR_BASIS, 'label']] as $ref => [$v, $unit]) {
                $base['source_registry'][$ref] = $mk($ref, $v, 'RACE', [], $ref, $unit, false, $ref);
                $refs[] = $ref;
            }
            sort($refs, SORT_STRING);
            $base['coverage']['similar_statistics'] = ['status' => 'INCLUDED', 'source_refs' => $refs];
        } else {
            $base['coverage']['similar_statistics'] = ['status' => 'UNAVAILABLE',
                'reason' => 'この頭数帯・人気順位の、発走6分前の人気で作った集計がありませんでした'];
        }
        // 項目の説明と索引は、類似成績の分だけを作り直す（ほかの項目には触らない）。
        //   今までにある項目（3着内率など）は、今の本番と同じ説明をそのまま使い、新しい項目（件数・期間・人気の決め方）だけ足す
        $mine = array_filter($base['source_registry'], static fn ($e): bool => strncmp((string) ($e['field'] ?? ''), 'similar_', 8) === 0);
        $cat = BaganrikiPrompt::fieldCatalogFor($mine);
        $idx = BaganrikiPrompt::indicesFor($mine);
        $catOut = $oldCatalog;
        foreach (array_keys($catOut) as $f) { if (strncmp((string) $f, 'similar_', 8) === 0 && !isset($cat[$f])) { unset($catOut[$f]); } }
        foreach ($cat as $f => $def) { if (!isset($catOut[$f])) { $catOut[$f] = $def; } }
        $idxOut = $oldIndices;
        foreach (array_keys($idxOut) as $k) { if (strpos((string) $k, '/similar_') !== false) { unset($idxOut[$k]); } }
        foreach ($idx as $k => $list) { self::need(!isset($idxOut[$k]), 'YELLOW_SIMILAR_INDEX_' . $k); $idxOut[$k] = $list; }
        $base['field_catalog'] = $catOut; $base['input_indices'] = $idxOut;
        return $base;
    }

    /** 外すものが1つも残っていないことを確かめる（凍結の前・送信の前の両方で使う） */
    public static function assertStripped(array $in): void
    {
        self::need(!array_key_exists('expected_v01', $in), 'YELLOW_INPUT_HAS_E_PACKET');
        foreach ($in['source_registry'] as $ref => $entry) { self::need(!self::removedField($entry['field'] ?? null), 'YELLOW_INPUT_REMOVED_SOURCE_' . $ref); }
        foreach (array_keys($in['field_catalog']) as $name) { self::need(!self::removedField($name), 'YELLOW_INPUT_REMOVED_FIELD_' . $name); }
        foreach (array_keys($in['input_indices']) as $index) {
            self::need(!self::removedIndex($index), 'YELLOW_INPUT_REMOVED_INDEX_' . $index);
        }
        foreach (self::REMOVED_COVERAGE as $group) { self::need(!array_key_exists($group, $in['coverage']), 'YELLOW_INPUT_REMOVED_COVERAGE_' . $group); }
    }

    /**
     * 凍結した入力から、黄色の計算に使う全出走馬（馬番・人気・帯・発走6分前の単勝）を取り出す。
     * 単勝は、入力の中の「発走6分前の単勝」の値そのもの（AI に見せるものと同じ値）を使う。
     */
    public static function runnersFor(array $in): array
    {
        $out = [];
        foreach ($in['runners'] as $h) {
            $no = $h['horse_no'];
            $refs = $in['input_indices']["horse/$no/win_odds/6"] ?? [];
            self::need(count($refs) <= 1, 'YELLOW_MULTIPLE_ODDS_SOURCES');
            $value = $refs ? ($in['source_registry'][$refs[0]]['value'] ?? null) : null;
            $parts = $value === null ? null : BaganrikiExpectedPacket::oddsParts($value);
            $out[] = ['horse_no' => $no, 'win_rank' => $h['win_rank'], 'band' => $h['band'], 'win_odds_6' => $parts === null ? null : $parts[2]];
        }
        return $out;
    }

    /** 画面の中央値（人気 → 十進の文字列）を、証明に残せる形にそろえる。使えないときは null */
    private static function medians($screen): ?array
    {
        if (!is_array($screen) || !is_array($screen['medians'] ?? null)) { return null; }
        $out = [];
        foreach ($screen['medians'] as $rank => $value) {
            if (!is_int($rank) || $rank < 1 || $rank > 18) { return null; }
            if ($value === null) { $out[$rank] = null; continue; }
            if (is_int($value)) { $value = (string) $value; }
            if (!is_string($value) || preg_match('/^(0|[1-9][0-9]{0,8})(?:\.([0-9]{1,6}))?$/D', $value) !== 1) { return null; }
            $out[$rank] = $value;
        }
        ksort($out, SORT_NUMERIC);
        return $out;
    }

    /**
     * 3) 黄色の資料を付けて、証明を作る（外す処理 strip() を通した後の入力に対して使う）。
     * @param array      $base    役割ごとの欄・hash を付ける前の入力
     * @param array|null $screen  画面の中央値 ['medians'=>[人気=>十進の文字列|null], 'source'=>どの行から取ったか（監査用）]。
     *                            凍結の時点で1つに決められなかったときは null（画面と同じ黄色を使う帯は「使えない」になる）
     * @return array ['common'=>黄色の資料を付けた入力, 'audit'=>['expected_proof'=>証明, 'yellow'=>計算のもと]]
     */
    public static function attach(array $base, ?array $screen): array
    {
        self::need(BaganrikiCandidateSelection::scoreYellow($base['prompt_version'] ?? null)
            && BaganrikiCandidateSelection::versionPair($base['prompt_version'] ?? null, $base['schema_version'] ?? null), 'YELLOW_VERSION');
        if (!array_key_exists('prompt_text_revision', $base)) { $base['prompt_text_revision'] = BaganrikiDispatch::activeRevision(); }
        self::need(is_string($base['prompt_text_revision']), 'EXPECTED_TEXT_REVISION');
        foreach (['1st', '2nd'] as $role) { BaganrikiDispatch::system($role, 'FULL', $base['prompt_text_revision']); }
        foreach (['snapshot_hash', 'ai_role', 'role_cap', 'role_quota', 'expected_v01', 'yellow_expected_v2'] as $key) {
            self::need(!array_key_exists($key, $base), 'EXPECTED_PRE_HASH_COMMON');
        }
        self::assertStripped($base);
        $medians = self::medians($screen);
        // $built = BaganrikiYellowRouted::build((string) $base['race_id'], (string) $base['input_freeze_at'], self::runnersFor($base), $medians);   // 旧（〜20261214）
        $allHorses = BaganrikiCandidateSelection::bands621($base['prompt_version'] ?? null);   // @ANCHOR-20261214-BANDS621  第6.2.1版は全頭・全帯で同じ式
        $built = BaganrikiYellowRouted::build((string) $base['race_id'], (string) $base['input_freeze_at'], self::runnersFor($base), $medians, $allHorses);
        self::need($built['ok'] === true, 'YELLOW_BUILD_' . (string) $built['reason']);
        $base['yellow_expected_v2'] = $built['block'];
        $market = BaganrikiMarketState::verify($base);
        $witness = [
            'policy_id' => self::PROOF_POLICY,
            'basis' => BaganrikiYellowRouted::BASIS,
            'race_id' => $base['race_id'],
            'input_freeze_at' => $base['input_freeze_at'],
            'coefficient_version' => $built['audit']['coefficient_version'],
            'coefficient_digest' => $built['audit']['coefficient_digest'],
            'screen_medians' => $medians,
            'screen_source' => is_array($screen) && is_array($screen['source'] ?? null) ? $screen['source'] : null,
            'band_issues' => $built['audit']['band_issues'],
            'packet_sha256' => hash('sha256', self::canonical($built['block'])),
            'odds_binding_sha256' => BaganrikiExpectedPacket::bindingForFrozen($base),
            'market_source_sha256' => $market,
        ];
        return ['common' => $base, 'audit' => ['expected_proof' => BaganrikiExpectedPacket::sealProof($witness), 'yellow' => $built['audit']]];
    }

    /**
     * 凍結して保存した入力と証明を、送信・公開の前に確かめる。
     *   ・外すものが残っていない
     *   ・証明が保存したときのまま（SHA-256）
     *   ・入力の中の「発走6分前の単勝」と、証明に残した画面の中央値から黄色の資料を作り直して、入力の中の資料と比べる
     *     （ここだけが合わないときは止めずに、合わない帯を「黄色は使えない」として返す）
     * @return array [オッズの結び付けの指紋, 市場の指紋, 黄色を使えない帯の一覧]（指紋2つは、この後で入力そのものと照合する）
     */
    public static function verify(array $tree, $proof): array
    {
        self::need(is_array($proof) && is_string($proof['json'] ?? null) && is_string($proof['sha256'] ?? null), 'EXPECTED_E_PROOF_REQUIRED');
        $raw = $proof['json'];
        self::need(strlen($raw) <= 4194304 && hash_equals(hash('sha256', $raw), $proof['sha256']), 'EXPECTED_E_PROOF_HASH');
        $w = json_decode($raw, true, 64);
        self::need(is_array($w) && ($w['policy_id'] ?? null) === self::PROOF_POLICY && ($w['basis'] ?? null) === BaganrikiYellowRouted::BASIS, 'EXPECTED_E_PROOF_JSON');
        self::need(($w['race_id'] ?? null) === $tree['race_id']
            && BaganrikiExpectedPacket::instant($w['input_freeze_at'] ?? null) == BaganrikiExpectedPacket::instant($tree['input_freeze_at']), 'EXPECTED_E_PROOF_HEADER');
        // self::need(($w['coefficient_digest'] ?? null) === BaganrikiYellowRouted::coefficientDigest(), 'YELLOW_COEFFICIENT_CHANGED');   // 旧（〜20261214）
        $allHorses = BaganrikiCandidateSelection::bands621($tree['prompt_version'] ?? null);   // @ANCHOR-20261214-BANDS621
        self::need(($w['coefficient_digest'] ?? null) === BaganrikiYellowRouted::coefficientDigest($allHorses), 'YELLOW_COEFFICIENT_CHANGED');
        $odds = $w['odds_binding_sha256'] ?? null; $market = $w['market_source_sha256'] ?? null;
        self::need(is_string($odds) && preg_match('/^[0-9a-f]{64}$/D', $odds) === 1, 'EXPECTED_E_ODDS_BINDING');
        self::need(is_string($market) && preg_match('/^[0-9a-f]{64}$/D', $market) === 1, 'EXPECTED_MARKET_PROOF_REQUIRED');
        self::assertStripped($tree);
        $block = $tree['yellow_expected_v2'] ?? null;
        self::need(is_array($block), 'YELLOW_PACKET_REQUIRED');
        $medians = null;
        if (($w['screen_medians'] ?? null) !== null) {
            $medians = self::medians(['medians' => $w['screen_medians']]);
            self::need($medians !== null, 'YELLOW_PROOF_MEDIANS');
        }
        // 第24稿の決まり：入力そのもの（hash・版・役割・市場）が正しく、黄色の計算だけが合わないときは、
        //   レース全体を止めずに「その帯の黄色は使えない」として、基礎点だけで選ぶ。
        // $bands = BaganrikiYellowRouted::unusableBands($block, (string) $tree['race_id'], (string) $tree['input_freeze_at'], self::runnersFor($tree), $medians);   // 旧（〜20261214）
        $bands = BaganrikiYellowRouted::unusableBands($block, (string) $tree['race_id'], (string) $tree['input_freeze_at'], self::runnersFor($tree), $medians, $allHorses);
        $sealed = false;
        try { $sealed = hash_equals((string) ($w['packet_sha256'] ?? ''), hash('sha256', self::canonical($block))); } catch (\Throwable $unreadable) { $sealed = false; }
        if (!$sealed) { $bands = BaganrikiYellowRouted::BANDS; }   // 証明と違う資料が入っている → 3帯とも使わない
        return [$odds, $market, $bands];
    }

    /** 読み戻しで「黄色が使えない」と分かった帯（凍結した入力の hash ごと）。同じ処理の中の、枠を決める計算が読む */
    private static $unusable = [];

    public static function remember(string $snapshotHash, array $bands): void
    {
        self::$unusable[$snapshotHash] = array_values($bands);
    }

    /** @return array 使えない帯（'A'・'B'・'D'）。読み戻しを通っていない入力・問題なしは [] */
    public static function unusableFor($snapshotHash): array
    {
        return is_string($snapshotHash) ? (self::$unusable[$snapshotHash] ?? []) : [];
    }

    /** 並び順に左右されない形の文字列にする（整数・文字列・null・真偽だけの木に使う） */
    private static function canonical($value): string
    {
        return json_encode(self::sorted($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function sorted($value)
    {
        if (!is_array($value)) {
            self::need($value === null || is_int($value) || is_string($value) || is_bool($value), 'YELLOW_PACKET_TYPE');
            return $value;
        }
        $isList = array_keys($value) === range(0, count($value) - 1) || $value === [];
        foreach ($value as $k => $v) { $value[$k] = self::sorted($v); }
        if (!$isList) { ksort($value, SORT_STRING); }
        return $value;
    }
}
