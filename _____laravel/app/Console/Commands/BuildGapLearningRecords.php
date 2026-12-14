<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * BuildGapLearningRecords
 *
 * @ANCHOR-20261214-GAP-LEARNING-RECORDS  断層の学習用の記録を、凍結した入力から作り直す（よっしーさん 12/12 質問9＝A「再開する」／なるさん 12/14 ⑤A）
 *
 * 【概要】
 *   旧い記録（ml_snapshot）は 11/7 で止まっている。旧い予想の流れの値を使う作りだったので、そのままは再開できない。
 *   代わりに、いまの予想の流れが残している「凍結した入力」（t_horse_odds_finder_snapshots・本番の世代0）から、
 *   1レース1行の記録を t_horse_odds_finder_gap_learning_records に作る。
 *
 * 【1行の中身（3つを分けて持つ。なるさん ⑤A）】
 *   input_features    凍結の時点（発走6分前）の 断層・人気・レースの条件。凍結した入力だけから作る（後から分かった値を混ぜない）
 *   prediction_result その版の予想の結果（最初に公開した候補・帯・枠・公開の時刻）。公開が無ければ null
 *   result_labels     正解 M1〜M4（レース結果から。下の定義）。結果がまだなら null・label_status=pending
 *   ほかに：凍結の時点（input_freeze_at）・保存の時刻（input_frozen_at）・版（release_version）・凍結入力の指紋・出典（source）・記録の版（record_version）
 *
 * 【正解 M1〜M4 の定義（旧 UpdateMlResultLabels と同じ）】
 *   M1: 上位完結 — 5着以内が全て6分前1〜6番人気 → 1 / それ以外 → 0
 *   M2: 下位進入 — 5着以内に6分前7〜10番人気が1頭以上 → 1 / それ以外 → 0
 *   M3: 大穴進入 — 5着以内に6分前11番人気以下が1頭以上 → 1 / それ以外 → 0
 *   M4: 馬別5着以内 — 出走全頭の各馬番が5着以内なら1、それ以外0（取消・除外は null）
 *   ※ 6分前の人気順は、凍結した入力の win_rank（＝6分前の単勝人気）を使う
 *   ※ 5着以内の有効な着順が5頭そろわない・5着以内の馬に6分前の人気が無い → label_status=excluded（M1〜M4 は null）
 *
 * 【決まり】
 *   ・learning_stage は COLLECT_ONLY（集めるだけ）。学習済みの扱いにしない。予想には一切使わない（この表を読む処理は予想の流れに無い）
 *   ・1レース1行（race_id が一意）。同じレースを2回流しても行は増えない（11/7 の重複をレースIDで除く、と同じ考え）
 *   ・分からない値は null のまま。ほかの値で埋めない
 *
 * 【使い方】
 *   php artisan keiba:buildGapLearningRecords --create-table                 # 表を作る（あれば何もしない）
 *   php artisan keiba:buildGapLearningRecords --from=2026-11-07 --dry-run    # 作らずに件数だけ見る
 *   php artisan keiba:buildGapLearningRecords --from=2026-11-07              # 11/7 以降を作る（ある行は飛ばす）
 *   php artisan keiba:buildGapLearningRecords --labels-only                  # 正解がまだの行に、正解だけ付ける
 *   php artisan keiba:buildGapLearningRecords --recent-days=8                # 毎晩の自動実行用（直近8日ぶんで、まだ無い行を作る＋正解がまだの行に正解を付ける）
 *   php artisan keiba:buildGapLearningRecords --from=2026-12-12 --force      # ある行も作り直す
 */
class BuildGapLearningRecords extends Command
{
    protected $signature = 'keiba:buildGapLearningRecords
                                {--create-table : 表 t_horse_odds_finder_gap_learning_records を作る（あれば何もしない）}
                                {--from= : この日から（YYYY-MM-DD）}
                                {--to= : この日まで（YYYY-MM-DD）}
                                {--recent-days= : 今日からこの日数だけさかのぼった日から作る（毎晩の自動実行用。例 8）。作った後、正解がまだの行に正解も付ける}
                                {--dry-run : 保存しないで、作れる件数と中身の例だけ出す}
                                {--force : すでにある行も作り直す}
                                {--labels-only : 正解（M1〜M4）がまだの行に、正解だけ付ける}';

    protected $description = '断層の学習用の記録（凍結時点の断層・人気・条件／予想の結果／正解 M1〜M4）を、凍結した入力から作る（集めるだけ・予想には使わない）';

    public const TABLE = 't_horse_odds_finder_gap_learning_records';
    public const RECORD_VERSION = 'GAP_LEARNING_V1';
    private const TOP_N = 5;

    public function handle(): int
    {
        if ($this->option('create-table')) {
            DB::statement('CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                race_id VARCHAR(32) NOT NULL,
                race_date DATE NOT NULL,
                record_version VARCHAR(40) NOT NULL,
                learning_stage VARCHAR(20) NOT NULL,
                source VARCHAR(40) NOT NULL,
                snapshot_id BIGINT UNSIGNED NULL,
                snapshot_hash CHAR(64) NULL,
                release_version VARCHAR(160) NULL,
                input_freeze_at DATETIME(6) NULL,
                input_frozen_at DATETIME(6) NULL,
                input_features JSON NOT NULL,
                prediction_result JSON NULL,
                prediction_published_at DATETIME(6) NULL,
                result_labels JSON NULL,
                label_status VARCHAR(12) NOT NULL,
                label_source VARCHAR(80) NULL,
                labeled_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE KEY uq_gap_learning_race (race_id),
                KEY idx_gap_learning_date (race_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $this->info('表 ' . self::TABLE . ' を用意しました（すでにあれば、そのままです）');
            if (!$this->option('from') && !$this->option('labels-only')) { return 0; }
        }

        $dry = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $from = (string) ($this->option('from') ?? '');
        $recent = (string) ($this->option('recent-days') ?? '');
        if ($recent !== '') {
            if (preg_match('/^\d{1,3}$/', $recent) !== 1) { $this->error('--recent-days は日数（数字）で指定してください'); return 1; }
            $from = date('Y-m-d', strtotime('-' . (int) $recent . ' days'));
            $this->info('[' . date('Y-m-d H:i:s') . '] 毎晩の実行：' . $from . ' 以降のレースの記録を作ります');
        }
        $to = (string) ($this->option('to') ?? '');
        foreach ([$from, $to] as $d) {
            if ($d !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) !== 1) { $this->error('日付は 2026-11-07 の形で指定してください'); return 1; }
        }

        if ($this->option('labels-only')) { return $this->fillLabels($dry); }
        if ($from === '') { $this->error('--from=YYYY-MM-DD を指定してください'); return 1; }

        $hasTable = \Schema::hasTable(self::TABLE);
        if (!$hasTable && !$dry) { $this->error('表がありません。先に --create-table を付けて実行してください'); return 1; }

        // 本番の世代0の凍結を、レースごとに最後の1つだけ
        $q = DB::table('t_horse_odds_finder_snapshots')->where('generation', 0)
            ->where('race_id', '>=', str_replace('-', '', $from) . '-');
        if ($to !== '') { $q->where('race_id', '<=', str_replace('-', '', $to) . '-~'); }
        $ids = $q->selectRaw('MAX(id) id')->groupBy('race_id')->pluck('id')->all();
        sort($ids);
        $this->info('対象の凍結（本番・世代0・レースごとに最後の1つ）：' . count($ids) . ' レース（' . $from . ' 〜 ' . ($to !== '' ? $to : '最後') . '）' . ($dry ? '【保存しない】' : ''));

        $made = 0; $skipped = 0; $failed = 0; $withPrediction = 0; $labels = ['filled' => 0, 'excluded' => 0, 'pending' => 0]; $byDate = []; $shown = 0; $conditionSources = [];
        foreach ($ids as $id) {
            $snap = DB::table('t_horse_odds_finder_snapshots')->where('id', $id)->first();
            if ($snap === null) { continue; }
            $raceId = (string) $snap->race_id;
            try {
                if ($hasTable && !$force && DB::table(self::TABLE)->where('race_id', $raceId)->exists()) { $skipped++; continue; }
                $in = json_decode((string) $snap->common_json, true);
                if (!is_array($in) || !is_array($in['runners'] ?? null) || !is_array($in['source_registry'] ?? null)) { throw new \RuntimeException('凍結した入力が読めません'); }
                $key = self::raceKey($raceId);
                $features = self::features($in, $key, $conditionSources);
                $prediction = self::prediction((int) $snap->id);
                [$labelStatus, $labelJson] = self::labels($key, self::rankByHorse($in));
                $row = [
                    'race_id' => $raceId, 'race_date' => $key['date'], 'record_version' => self::RECORD_VERSION, 'learning_stage' => 'COLLECT_ONLY', 'source' => 'FROZEN_SNAPSHOT_GEN0',
                    'snapshot_id' => (int) $snap->id, 'snapshot_hash' => (string) ($snap->snapshot_hash ?? ''), 'release_version' => (string) ($snap->release_version ?? ''),
                    'input_freeze_at' => $snap->input_freeze_at ?? null, 'input_frozen_at' => $snap->frozen_at ?? null,
                    'input_features' => json_encode($features, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'prediction_result' => $prediction === null ? null : json_encode($prediction['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'prediction_published_at' => $prediction['published_at'] ?? null,
                    'result_labels' => $labelJson, 'label_status' => $labelStatus,
                    'label_source' => $labelStatus === 'pending' ? null : 't_horse_odds_finder_race_result_history＋凍結入力の6分前人気',
                    'labeled_at' => $labelStatus === 'pending' ? null : date('Y-m-d H:i:s'),
                    'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
                ];
                if (!$dry) {
                    if ($force) { DB::table(self::TABLE)->where('race_id', $raceId)->delete(); }
                    DB::table(self::TABLE)->insert($row);
                }
                $made++; $labels[$labelStatus]++; if ($prediction !== null) { $withPrediction++; }
                $byDate[$key['date']] = ($byDate[$key['date']] ?? 0) + 1;
                if ($dry && $shown < 2) {
                    $shown++;
                    $this->line('  例 ' . $raceId . '：6分前の断層（単勝2倍以上）' . $features['gap_at_6min']['gap_count_win'] . 'か所・上位6頭の中 ' . $features['gap_at_6min']['gap_count_win_within_top6']
                        . '・最大の比 ' . json_encode($features['gap_at_6min']['max_win_ratio']) . '（上の馬の人気 ' . json_encode($features['gap_at_6min']['max_win_ratio_upper_rank']) . '）／条件 ' . json_encode($features['race_conditions'], JSON_UNESCAPED_UNICODE)
                        . '／予想 ' . ($prediction === null ? 'なし' : json_encode(array_column($prediction['body']['candidates'], 'horse_no'))) . '／正解 ' . $labelStatus . ' ' . mb_substr((string) $labelJson, 0, 120));
                }
            } catch (\Throwable $e) {
                $failed++;
                $this->line('  NG ' . $raceId . '：' . mb_substr($e->getMessage(), 0, 160) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
            }
        }
        ksort($byDate);
        $this->info(($dry ? '作れる' : '作った') . '行：' . $made . '／すでにあって飛ばした：' . $skipped . '／作れなかった：' . $failed);
        $this->info('  うち 予想の結果つき：' . $withPrediction . '／正解つき（filled）：' . $labels['filled'] . '・対象外（excluded）：' . $labels['excluded'] . '・結果まだ（pending）：' . $labels['pending']);
        $this->info('  日ごと：' . json_encode($byDate));
        $this->info('  レースの条件の出どころ：' . json_encode($conditionSources, JSON_UNESCAPED_UNICODE));
        if ($recent !== '' && $hasTable) { return $this->fillLabels($dry); }   // 毎晩の実行：前の晩に結果がまだだった行に、正解を付ける
        return 0;
    }

    /** race_id（20261213-5-06-4-8）を、日付・回・場・日・レースに分ける */
    private static function raceKey(string $raceId): array
    {
        $p = explode('-', $raceId);
        if (count($p) !== 5 || preg_match('/^\d{8}$/', $p[0]) !== 1) { throw new \RuntimeException('race_id の形が違います'); }
        return ['date' => substr($p[0], 0, 4) . '-' . substr($p[0], 4, 2) . '-' . substr($p[0], 6, 2), 'kaisuu' => (int) $p[1], 'basho' => (string) $p[2], 'day' => (int) $p[3], 'race' => (int) $p[4]];
    }

    /** 馬番 → 6分前の単勝人気（凍結した入力の win_rank） */
    private static function rankByHorse(array $in): array
    {
        $out = [];
        foreach ($in['runners'] as $r) { if (is_int($r['horse_no'] ?? null) && is_int($r['win_rank'] ?? null)) { $out[$r['horse_no']] = $r['win_rank']; } }
        return $out;
    }

    private static function number(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) { return (float) $v; }
        if (is_string($v) && is_numeric($v)) { return (float) $v; }
        return null;
    }

    /** 凍結の時点の 断層・人気・条件（凍結した入力だけから作る） */
    private static function features(array $in, array $key, array &$conditionSources): array
    {
        $reg = $in['source_registry'];
        $rankOf = self::rankByHorse($in);
        $noOfRank = array_flip($rankOf);
        ksort($noOfRank);
        $value = static function (string $ref) use ($reg): ?float { return isset($reg[$ref]) ? self::number($reg[$ref]['value'] ?? null) : null; };

        // 人気順の並び（6分前の単勝・複勝）
        $popularity = [];
        foreach ($noOfRank as $rank => $no) {
            $band = null;
            foreach ($in['runners'] as $r) { if (($r['horse_no'] ?? null) === $no) { $band = $r['band'] ?? null; } }
            $popularity[] = ['win_rank' => $rank, 'horse_no' => $no, 'band' => $band,
                'win_odds_6' => $value("h{$no}_win_odds_6"), 'place_min_6' => $value("h{$no}_place_min_6"), 'place_max_6' => $value("h{$no}_place_max_6")];
        }

        // 固定した隣どうし（6分前の人気順で隣の2頭）の比を、時点ごとに
        $offsets = array_values(array_filter((array) ($in['time_contract']['snapshot_offsets'] ?? [21, 18, 15, 12, 9, 6]), 'is_int'));
        $pairs = [];   // [slot][上の馬の人気] = [...]
        foreach ($reg as $id => $e) {
            if (($e['scope'] ?? null) !== 'PAIR' || !is_int($e['slot_offset'] ?? null) || !is_array($e['horse_nos'] ?? null) || count($e['horse_nos']) !== 2) { continue; }
            [$up, $dn] = array_values($e['horse_nos']);
            if (!isset($rankOf[$up], $rankOf[$dn]) || $rankOf[$dn] !== $rankOf[$up] + 1) { continue; }
            $field = (string) ($e['field'] ?? '');
            $which = $field === 'fixed_gap_win_ratio' ? 'win_ratio' : ($field === 'fixed_gap_place_ratio' ? 'place_ratio' : null);
            if ($which === null) { continue; }
            $slot = $e['slot_offset']; $ur = $rankOf[$up];
            $pairs[$slot][$ur] = ($pairs[$slot][$ur] ?? ['upper_rank' => $ur, 'upper_horse_no' => $up, 'lower_horse_no' => $dn, 'win_ratio' => null, 'place_ratio' => null]);
            $pairs[$slot][$ur][$which] = self::number($e['value'] ?? null);
        }
        $bySlot = []; $countBySlot = []; $pairSource = [];
        foreach ($offsets as $slot) {
            $pairSource[(string) $slot] = isset($pairs[$slot]) ? '凍結入力の比（PAIR）' : null;
            if (!isset($pairs[$slot])) {
                // 凍結した入力に比の行が無い版：同じ凍結入力の、その時点の単勝・複勝下限から、決まった式で計算する（単勝比＝下の馬の単勝÷上の馬の単勝、複勝比＝下の馬の複勝下限÷上の馬の複勝下限）
                foreach ($noOfRank as $rank => $up) {
                    $dn = $noOfRank[$rank + 1] ?? null; if ($dn === null) { continue; }
                    $wu = $value("h{$up}_win_odds_{$slot}"); $wd = $value("h{$dn}_win_odds_{$slot}"); $pu = $value("h{$up}_place_min_{$slot}"); $pd = $value("h{$dn}_place_min_{$slot}");
                    if ($wu === null && $pu === null) { continue; }
                    $pairs[$slot][$rank] = ['upper_rank' => $rank, 'upper_horse_no' => $up, 'lower_horse_no' => $dn,
                        'win_ratio' => ($wu !== null && $wd !== null && $wu > 0) ? round($wd / $wu, 12) : null, 'place_ratio' => ($pu !== null && $pd !== null && $pu > 0) ? round($pd / $pu, 12) : null];
                }
                if (isset($pairs[$slot])) { $pairSource[(string) $slot] = '凍結入力のオッズから計算'; }
            }
            $list = $pairs[$slot] ?? []; ksort($list);
            $bySlot[(string) $slot] = array_values($list);
            $countBySlot[(string) $slot] = count(array_filter($list, static fn($p) => $p['win_ratio'] !== null && $p['win_ratio'] >= 2));
        }
        $six = $pairs[6] ?? []; ksort($six);
        $gapWin = array_filter($six, static fn($p) => $p['win_ratio'] !== null && $p['win_ratio'] >= 2);
        $gapPlace = array_filter($six, static fn($p) => $p['place_ratio'] !== null && $p['place_ratio'] >= 2);
        $gapBoth = array_filter($six, static fn($p) => $p['win_ratio'] !== null && $p['win_ratio'] >= 2 && $p['place_ratio'] !== null && $p['place_ratio'] >= 2);
        $max = null; $maxRank = null;
        foreach ($six as $p) { if ($p['win_ratio'] !== null && ($max === null || $p['win_ratio'] > $max)) { $max = $p['win_ratio']; $maxRank = $p['upper_rank']; } }
        $gapAt6 = [
            'pair_count' => count($six),
            'gap_count_win' => count($gapWin), 'gap_count_place' => count($gapPlace), 'gap_count_win_and_place' => count($gapBoth),
            'gap_count_win_within_top6' => count(array_filter($gapWin, static fn($p) => $p['upper_rank'] <= 5)),
            'gap_win_between_6_and_7' => count(array_filter($gapWin, static fn($p) => $p['upper_rank'] === 6)) > 0,
            'gap_count_win_below6' => count(array_filter($gapWin, static fn($p) => $p['upper_rank'] >= 7)),
            'gap_win_upper_ranks' => array_values(array_map(static fn($p) => $p['upper_rank'], $gapWin)),
            'max_win_ratio' => $max, 'max_win_ratio_upper_rank' => $maxRank,
        ];

        // レースの条件（凍結した入力には無いので、レースの表から。分からなければ null）
        $conditions = ['race_name' => null, 'grade' => null, 'race_condition' => null, 'course' => null, 'distance' => null, 'inner_outer' => null, 'start_time' => null, 'source' => null];
        foreach (['t_horse_odds_finder_races', 't_horse_odds_finder_races_archive'] as $tb) {
            if (!\Schema::hasTable($tb)) { continue; }
            $rr = DB::table($tb)->where('date', $key['date'])->where('kaisuu', (string) $key['kaisuu'])->where('basho', $key['basho'])->where('day', (string) $key['day'])->where('race', $key['race'])->first();
            if ($rr !== null) {
                $conditions = ['race_name' => $rr->race_name ?? null, 'grade' => $rr->grade ?? null, 'race_condition' => $rr->race_condition ?? null, 'course' => $rr->course ?? null,
                    'distance' => $rr->dist ?? null, 'inner_outer' => $rr->inner_outer ?? null, 'start_time' => $rr->start_time ?? null, 'source' => $tb];
                break;
            }
        }
        if ($conditions['source'] === null) {
            // レースの表が週ごとに消える前の週：結果の履歴からレース名だけ（コース・距離は分からないので null のまま）
            $rh = DB::table('t_horse_odds_finder_race_result_history')->where('date', $key['date'])->where('kaisuu', $key['kaisuu'])->where('basho_code', $key['basho'])
                ->where('day', $key['day'])->where('race', $key['race'])->first(['race_name']);
            if ($rh !== null) { $conditions['race_name'] = $rh->race_name ?? null; $conditions['source'] = 't_horse_odds_finder_race_result_history（レース名だけ）'; }
        }
        if ($conditions['course'] === null && $conditions['distance'] === null && \Schema::hasTable('t_horse_odds_finder_shutsuba_history')) {
            // 出走の履歴（ずっと残る表）に、同じ日・同じ場・同じレースの行があれば、距離・コース・クラスを取る（レースの前から決まっている事柄だけ。馬場状態は結果の側の記録なので入れない）
            $sh = DB::table('t_horse_odds_finder_shutsuba_history')->where('date', $key['date'])->where('basho_code', $key['basho'])->where('race', $key['race'])
                ->whereNotNull('dist')->where('dist', '!=', '')->distinct()->get(['dist', 'grade']);
            $dists = array_values(array_unique(array_map(static fn($r) => (string) $r->dist, $sh->all())));
            if (count($dists) === 1 && preg_match('/^(\d{3,4})\s*(芝|ダ|障)/u', $dists[0], $dm) === 1) {
                $conditions['distance'] = (int) $dm[1];
                $conditions['course'] = ['芝' => '芝', 'ダ' => 'ダート', '障' => '障害'][$dm[2]];
                $grades = array_values(array_unique(array_filter(array_map(static fn($r) => (string) ($r->grade ?? ''), $sh->all()), static fn($g) => $g !== '')));
                if (count($grades) === 1) { $conditions['grade'] = $grades[0]; }
                $conditions['source'] = ($conditions['source'] === null ? '' : $conditions['source'] . '＋') . 't_horse_odds_finder_shutsuba_history（距離・コース' . (count($grades) === 1 ? '・クラス' : '') . '）';
            }
        }
        $conditionSources[$conditions['source'] ?? '分からない'] = ($conditionSources[$conditions['source'] ?? '分からない'] ?? 0) + 1;

        return [
            'horse_count' => (int) ($in['N'] ?? count($in['runners'])),
            'post_time' => $in['time_contract']['anchor_at'] ?? null,
            'input_freeze_at' => $in['input_freeze_at'] ?? null,
            'race_conditions' => $conditions,
            'popularity_at_6min' => $popularity,
            'gap_at_6min' => $gapAt6,
            'gap_count_win_by_slot' => $countBySlot,
            'pair_ratio_source_by_slot' => $pairSource,
            'fixed_adjacent_pairs_by_slot' => $bySlot,
            'frozen_signals' => $in['signals'] ?? null,
            'frozen_mode' => ['mode' => $in['mode'] ?? null, 'mode_status' => $in['mode_status'] ?? null, 'allocation_mode' => $in['allocation_mode'] ?? null,
                'S' => $in['S'] ?? null, 'S_min' => $in['S_min'] ?? null, 'S_max' => $in['S_max'] ?? null, 'legacy_gap_type' => $in['legacy_gap_type'] ?? null,
                'target_count' => $in['target_count'] ?? null, 'quota' => $in['quota'] ?? null],
        ];
    }

    /** その版の予想の結果（最初に公開したもの）。公開が無ければ null */
    private static function prediction(int $snapshotId): ?array
    {
        $pub = DB::table('t_horse_odds_finder_publications')->where('snapshot_id', $snapshotId)->orderBy('id')->first();
        if ($pub === null) { return null; }
        $cands = json_decode((string) ($pub->candidates ?? '[]'), true);
        $list = [];
        foreach ((array) $cands as $c) {
            if (!is_array($c) || !is_int($c['horse_no'] ?? null)) { continue; }
            $list[] = ['horse_no' => $c['horse_no'], 'band' => $c['band'] ?? null, 'score' => $c['score'] ?? null, 'bonus' => $c['bonus'] ?? null, 'both_public' => $c['both_public'] ?? null, 'independent_groups' => $c['independent_groups'] ?? null];
        }
        return ['published_at' => $pub->published_at ?? null, 'body' => [
            'publication_id' => $pub->publication_id ?? null,
            'candidates' => $list,
            'active_count' => $pub->active_count ?? null,
            'target_count' => $pub->publication_target_count ?? null,
            'quota' => json_decode((string) ($pub->publication_quota ?? 'null'), true),
            'shortfalls' => json_decode((string) ($pub->shortfalls ?? 'null'), true),
            'publication_count' => DB::table('t_horse_odds_finder_publications')->where('snapshot_id', $snapshotId)->count(),
        ]];
    }

    /** 正解 M1〜M4。[label_status, JSON文字列|null] */
    private static function labels(array $key, array $rankByHorse): array
    {
        $all = DB::table('t_horse_odds_finder_race_result_history')->where('date', $key['date'])->where('kaisuu', $key['kaisuu'])->where('basho_code', $key['basho'])
            ->where('day', $key['day'])->where('race', $key['race'])->get(['num', 'finishing_position']);
        $valid = $all->filter(static fn($r) => $r->finishing_position !== null && (int) $r->finishing_position >= 1 && (int) $r->finishing_position <= 99);
        if ($valid->isEmpty()) { return ['pending', null]; }
        $top = $valid->filter(static fn($r) => (int) $r->finishing_position <= self::TOP_N)->values();
        if ($top->count() < self::TOP_N) { return ['excluded', null]; }
        $ranks = [];
        foreach ($top as $h) {
            $rank = $rankByHorse[(int) $h->num] ?? null;
            if ($rank === null) { return ['excluded', null]; }
            $ranks[] = $rank;
        }
        $m1 = (max($ranks) <= 6) ? 1 : 0;
        $m2 = (count(array_filter($ranks, static fn($r) => $r >= 7 && $r <= 10)) > 0) ? 1 : 0;
        $m3 = (count(array_filter($ranks, static fn($r) => $r >= 11)) > 0) ? 1 : 0;
        $m4 = [];
        foreach ($all as $r) {
            $fp = $r->finishing_position;
            $m4[(string) (int) $r->num] = ($fp === null || (int) $fp <= 0) ? null : (((int) $fp <= self::TOP_N) ? 1 : 0);
        }
        ksort($m4, SORT_NUMERIC);
        return ['filled', json_encode(['M1' => $m1, 'M2' => $m2, 'M3' => $m3, 'M4' => (object) $m4, 'top5_ranks_at_6min' => $ranks], JSON_UNESCAPED_UNICODE)];
    }

    /** 正解がまだ（pending）の行に、正解だけ付ける */
    private function fillLabels(bool $dry): int
    {
        if (!\Schema::hasTable(self::TABLE)) { $this->error('表がありません'); return 1; }
        $done = ['filled' => 0, 'excluded' => 0, 'pending' => 0];
        foreach (DB::table(self::TABLE)->where('label_status', 'pending')->orderBy('id')->get(['id', 'race_id', 'input_features']) as $row) {
            $features = json_decode((string) $row->input_features, true);
            $rankByHorse = [];
            foreach ((array) ($features['popularity_at_6min'] ?? []) as $p) { if (is_int($p['horse_no'] ?? null) && is_int($p['win_rank'] ?? null)) { $rankByHorse[$p['horse_no']] = $p['win_rank']; } }
            [$status, $json] = self::labels(self::raceKey((string) $row->race_id), $rankByHorse);
            $done[$status]++;
            if ($status === 'pending' || $dry) { continue; }
            DB::table(self::TABLE)->where('id', $row->id)->update(['result_labels' => $json, 'label_status' => $status,
                'label_source' => 't_horse_odds_finder_race_result_history＋凍結入力の6分前人気', 'labeled_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        }
        $this->info('正解を付けた：' . $done['filled'] . '／対象外：' . $done['excluded'] . '／結果まだ：' . $done['pending'] . ($dry ? '【保存していません】' : ''));
        return 0;
    }
}
