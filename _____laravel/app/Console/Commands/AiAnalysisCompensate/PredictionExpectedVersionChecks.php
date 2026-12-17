<?php
namespace App\Console\Commands\AiAnalysisCompensate;

use App\Http\Controllers\Api\AiController;
use App\Services\WebPushService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * E3・E5を使う版の確認（--prediction-expected-○○ の中身）
 *
 * keiba:ai-analysis-compensate（SummaryAiAnalysisCompensate）の一部です。
 * 中身は元の SummaryAiAnalysisCompensate.php から、1文字も変えずに移しました。
 */
trait PredictionExpectedVersionChecks
{
    /**
     * @ANCHOR-20261110-PREDICTION-EXPECTED-CHECK  予想の版の凍結と、送る原文の準備だけを試します。
     *   AIへは送りません（費用0円）。トランザクションの中で行い、最後に必ず元に戻します。
     *   保存済みの 11/8 のレースを、試験の世代（REPLAY＝900）で凍結し直し、
     *   ・E3・E5 を付けた版になっているか、比べられる馬が何頭か（比べられない理由も）
     *   ・1st は名前で引ける形（SOURCE_DICT_V3）、2nd は表の形（SOURCE_TABLE_V1）で、元に戻すと1バイトも違わないか
     *   ・1st の system に3指標の頼み書きが入っているか
     *   を表示します。
     */
    private function runPredictionExpectedCheck(): void
    {
        // $races = [['2026-11-08', '5', '05', '2', 6], ['2026-11-08', '5', '08', '2', 8], ['2026-11-08', '3', '03', '2', 11]];
        // 11/9 19:13：上の2レースは世代900がもう固定済みで作り直されないので、まだ固定していない次の非公開試験の2レースで確かめます（最後に元に戻すので、試験の邪魔はしません）
        $races = [['2026-11-08', '5', '05', '2', 3], ['2026-11-08', '5', '08', '2', 5]];
        foreach (['BAGANRIKI_PREDICTION_EXPECTED' => '1'] as $k => $v) { putenv("{$k}={$v}"); $_ENV[$k] = $v; $_SERVER[$k] = $v; }
        $A = \App\Http\Controllers\Api\AiController::class;
        $c = app($A);
        $prep = new \ReflectionMethod($A, 'expectedPrepare');
        $prep->setAccessible(true);
        $ng = 0;
        \DB::beginTransaction();
        try {
            foreach ($races as [$d, $k, $b, $dy, $rc]) {
                // その日の凍結時刻（発走5分前の3秒後）に時計を合わせて作り直します（試験のときだけ。本番では使いません）
                $rr = \DB::table('t_horse_odds_finder_races')->where('date', $d)->where('kaisuu', $k)->where('basho', $b)
                        ->where('day', $dy)->where('race', $rc)->first();
                $st = \App\Http\Controllers\Api\BaganrikiTime::normalizeRaceStartClock((string) ($rr->start_time ?? ''));
                $anchorUs = (int) \App\Http\Controllers\Api\BaganrikiTime::us($d . 'T' . $st . '+09:00');
                \App\Http\Controllers\Api\BaganrikiWorker::setTestNow($anchorUs + \App\Http\Controllers\Api\BaganrikiTime::INPUT_FREEZE_OFFSET_SEC * 1000000 + 3000000);
                $f = $c->freezePredictionInput($d, $k, $b, $dy, $rc, [], 'REPLAY');
                $this->line('');
                $this->line("==== {$f['race_id']} 凍結: " . ($f['ok'] ? 'OK' : 'NG') . ' ' . ($f['code'] ?? '') . ' ' . ($f['reason'] ?? ''));
                if (!$f['ok']) { $ng++; continue; }
                $snap = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', $f['race_id'])->where('generation', 900)->first();
                $isExp = \App\Http\Controllers\Api\BaganrikiCandidateSelection::isExpected($snap->release_version);
                $this->line('  版: ' . ($isExp ? 'E3・E5版' : '違う版 ' . $snap->release_version));
                if (!$isExp) { $ng++; continue; }
                $in = json_decode((string) $snap->input_json_1st, true);
                $rows = (array) ($in['expected_v01']['rows'] ?? []);
                $pairs = count(array_filter((array) ($in['source_registry'] ?? []), static fn($e) => is_array($e) && ($e['scope'] ?? '') === 'PAIR'));
                $sig = count(array_filter((array) ($in['source_registry'] ?? []), static fn($e) => is_array($e) && ($e['dependency_role'] ?? '') === 'SIGNAL' && str_starts_with((string) ($e['field'] ?? ''), 'past_')));
                $this->line('  断層の材料（隣り合う2頭の比）: ' . $pairs . '件 ／ 能力の根拠に使える過去走の実測値: ' . $sig . '件');
                $why = []; $e3 = 0; $e5 = 0; $m = null;
                foreach ($rows as $row) {
                    if (($row['E3'] ?? null) !== null) { $e3++; }
                    if (($row['E5'] ?? null) !== null) { $e5++; }
                    $m = $row['M'] ?? $m;
                    $key = (string) ($row['status'] ?? '') . (($row['reason'] ?? null) !== null && $row['reason'] !== $row['status'] ? ' ' . $row['reason'] : '');
                    $why[$key] = ($why[$key] ?? 0) + 1;
                }
                $this->line('  E3・E5 の行: ' . count($rows) . '頭（E3が出た馬 ' . $e3 . '頭・E5が出た馬 ' . $e5 . '頭、基準にした過去レース M=' . ($m ?? '-') . '）');
                foreach ($why as $kk => $n) { $this->line("    {$kk}: {$n}頭"); }
                // 過去レースの使われ方（よっしー⑤：比べられない理由）
                $au = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $snap->id)->where('kind', 'PREDICTION_EXPECTED_AUDIT')->first();
                $aj = $au ? json_decode((string) $au->diagnostics, true) : null;
                if (is_array($aj)) {
                    $pk = $aj['packet'] ?? $aj;
                    $this->line('  過去レース：使えた ' . count((array) ($pk['pool_ids'] ?? [])) . 'レース／外した理由 '
                        . json_encode($pk['excluded'] ?? [], JSON_UNESCAPED_UNICODE) . '／キー ' . implode(',', array_keys($aj)));
                }
                $A::$testExpectedNowUs = (int) \App\Http\Controllers\Api\BaganrikiTime::us((string) $in['input_freeze_at']) + 5000000;
                foreach (['1st', '2nd'] as $role) {
                    $p = $prep->invoke(null, $snap, $role, null);
                    if (!$p['ok']) { $ng++; $this->error("  {$role} 準備: NG {$p['reason']}"); continue; }
                    $pr = $p['prepared'];
                    // よっしー③「1レース分の送信例」：最初のレースだけ、送る原文を /tmp に書き出します（試験用。あとで消します）
                    if ($f['race_id'] === '20261108-5-05-2-6') {
                        @file_put_contents("/tmp/expected_send_example_{$role}_user.json", $pr['user_json']);
                        @file_put_contents("/tmp/expected_send_example_{$role}_system.txt", $pr['system_text']);
                    }
                    $this->line("  {$role} 準備: OK 形式={$pr['format']} 本文=" . strlen($pr['user_json'])
                        . 'バイト（元 ' . strlen((string) $snap->{'input_json_' . $role}) . 'バイト）'
                        . ' 指標の指示=' . (strpos($pr['system_text'], 'race_metrics') !== false ? 'あり' : 'なし')
                        . ' 名前で引ける形の説明=' . (strpos($pr['system_text'], '【送信形式 SOURCE_DICT_V3】') !== false ? 'あり' : 'なし'));
                }
                $A::$testExpectedNowUs = null;
            }
        } catch (\Throwable $e) {
            $ng++;
            $this->error('例外: ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
        } finally {
            \DB::rollBack();
            $A::$testExpectedNowUs = null;
            \App\Http\Controllers\Api\BaganrikiWorker::setTestNow(null);
        }
        $this->line('');
        $ng === 0 ? $this->info('==== 結果: すべてOK（DBは元に戻しました）') : $this->error("==== 結果: NG {$ng}件（DBは元に戻しました）");
    }

    /**
     * @ANCHOR-20261110-PREDICTION-EXPECTED-MEASURE  E3・E5版の 1st の返事に、実際に何秒かかるかを測ります（よっしー⑤「時間は実測」）
     *   非公開試験の世代900（11/8 東京6R）の送る原文を作り、締切を気にせず Claude に1回だけ送ります。
     *   予想の保存・公開はしません。返事の原文は /tmp/expected_measure_1st_raw.txt に置きます（調べたらあとで消します）。
     */
    private function runPredictionExpectedMeasure(): void
    {
        foreach (['BAGANRIKI_PREDICTION_EXPECTED' => '1'] as $k => $v) { putenv("{$k}={$v}"); $_ENV[$k] = $v; $_SERVER[$k] = $v; }
        $NS = '\\App\\Http\\Controllers\\Api\\';
        $W = $NS . 'BaganrikiWorker'; $T = $NS . 'BaganrikiTime'; $A = $NS . 'AiController';
        $snap = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', '20261108-5-05-2-6')->where('generation', 900)->first();
        if ($snap === null) { $this->error('世代900の凍結がありません（先に --prediction-expected-private を1回動かしてください）'); return; }
        $in = json_decode((string) $snap->input_json_1st, true);
        $prep = new \ReflectionMethod($A, 'expectedPrepare'); $prep->setAccessible(true);
        $A::$testExpectedNowUs = (int) $T::us((string) $in['input_freeze_at']) + 5000000;
        try {
            $p = $prep->invoke(null, $snap, '1st', null);
        } finally {
            $A::$testExpectedNowUs = null;
        }
        if (!$p['ok']) { $this->error('原文を作れません：' . $p['reason']); return; }
        $pr = $p['prepared'];
        $model = (string) (env('BAGANRIKI_PREDICTION_1ST_MODEL', '') ?: 'claude-haiku-5-5');
        $maxTok = (int) (env('BAGANRIKI_PREDICTION_1ST_MAX_TOKENS', '') ?: 65536);
        $this->line("送る：形式={$pr['format']} system=" . strlen($pr['system_text']) . 'バイト user=' . strlen($pr['user_json']) . "バイト モデル={$model} 上限トークン={$maxTok}");
        $t0 = microtime(true);
        try {
            $res = \Illuminate\Support\Facades\Http::withHeaders([
                    'x-api-key' => config('services.anthropic.api_key'), 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json',
                ])->timeout(420)->post('https://api.anthropic.com/v1/messages', [
                    'model' => $model, 'max_tokens' => $maxTok, 'thinking' => ['type' => 'disabled'],
                    'system' => $pr['system_text'], 'messages' => [['role' => 'user', 'content' => $pr['user_json']]],
                ]);
        } catch (\Throwable $e) {
            $this->error(sprintf('送信エラー（%.0f秒）：%s', microtime(true) - $t0, $e->getMessage()));
            return;
        }
        $sec = microtime(true) - $t0;
        $j = $res->json();
        $raw = '';
        foreach ((array) ($j['content'] ?? []) as $blk) { if (($blk['type'] ?? '') === 'text') { $raw .= (string) $blk['text']; } }
        @file_put_contents('/tmp/expected_measure_1st_raw.txt', $raw);
        $u = (array) ($j['usage'] ?? []);
        $this->line(sprintf('返事：%.0f秒 状態=%d 終わり方=%s 返事=%dバイト 入力トークン=%s 出力トークン=%s', $sec, $res->status(),
            (string) ($j['stop_reason'] ?? '-'), strlen($raw), (string) ($u['input_tokens'] ?? '-'), (string) ($u['output_tokens'] ?? '-')));
        $in1 = (int) ($u['input_tokens'] ?? 0); $out1 = (int) ($u['output_tokens'] ?? 0);
        $hi = $in1 > 100000;
        $usd = $in1 / 1e6 * ($hi ? 0.50 : 0.10) + $out1 / 1e6 * ($hi ? 2.50 : 0.50);
        $this->line(sprintf('料金の目安：%.4fドル（約%.1f円）', $usd, $usd * 150));
        if (!$res->successful()) { $this->error('API のエラー：' . mb_substr((string) $res->body(), 0, 300)); }
    }

    /**
     * @ANCHOR-20261130-PREFACE-RETRY-CHECK  1st が評価を断ったレース（11/28 東京3R・京都3R）の確かめ
     *   保存済みの世代0の 1st 入力（送った user 本文と同じもの）を、今の本文（先頭に「このサービスと依頼の説明」を足した版）と組み合わせ、
     *   本番と同じモデル・設定で Claude へ1回だけ送ります。予想の保存・公開はせず、DBには何も書きません。
     *   返事の原文は /tmp/preface_check_<race_id>_1st.txt に置きます（見たら消します）。
     *   あわせて 2nd の今の本文が組み立てられるか（送らない）も見ます。
     */
    private function runPredictionPrefaceCheck(string $raceIds): void
    {
        foreach (['BAGANRIKI_PREDICTION_EXPECTED' => '1'] as $k => $v) { putenv("{$k}={$v}"); $_ENV[$k] = $v; $_SERVER[$k] = $v; }
        $NS = '\\App\\Http\\Controllers\\Api\\';
        $T = $NS . 'BaganrikiTime'; $A = $NS . 'AiController'; $D = $NS . 'BaganrikiDispatch';
        $active = $D::activeRevision();
        $this->line("今の本文の版：{$active}");
        $prep = new \ReflectionMethod($A, 'expectedPrepare'); $prep->setAccessible(true);
        $model = (string) (env('BAGANRIKI_PREDICTION_1ST_MODEL', '') ?: 'claude-haiku-5-5');
        $maxTok = (int) (env('BAGANRIKI_PREDICTION_1ST_MAX_TOKENS', '') ?: 65536);
        $th1 = strtolower(trim((string) env('BAGANRIKI_PREDICTION_1ST_THINKING', '')));
        $ef1 = strtolower(trim((string) env('BAGANRIKI_PREDICTION_1ST_EFFORT', '')));
        $totalYen = 0.0;
        foreach (array_filter(array_map('trim', explode(',', $raceIds))) as $raceId) {
            $this->line('');
            $this->info("==== {$raceId}");
            $snap = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', $raceId)->where('generation', 0)->first();
            if ($snap === null) { $this->error('世代0の凍結がありません'); continue; }
            $in = json_decode((string) $snap->input_json_1st, true);
            // $A::$testExpectedNowUs = (int) $T::us((string) $in['input_freeze_at']) + 5000000;   // 旧（早期凍結のレースは、凍結の5秒後がまだ送れる時間の前で EXPECTED_SEND_WINDOW になった）
            // @ANCHOR-20261130-PREFACE-RETRY-CHECK  本番で 1st を送ったときと同じ時刻に合わせる（送った記録が無いときだけ、凍結の5秒後）
            $sentAt = \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $snap->id)->where('role', '1st')->orderBy('id')->value('reserved_at');
            $sentUs = $sentAt !== null ? \App\Http\Controllers\Api\BaganrikiWorker::dbUs($sentAt) : null;
            $A::$testExpectedNowUs = $sentUs ?? ((int) $T::us((string) $in['input_freeze_at']) + 5000000);
            $this->line('試験の時計：' . ($sentUs !== null ? '本番で1stを送った時刻' : '凍結の5秒後'));
            try {
                $p1 = $prep->invoke(null, $snap, '1st', null);
                $p2 = $prep->invoke(null, $snap, '2nd', null);
            } finally {
                $A::$testExpectedNowUs = null;
            }
            if (!$p1['ok']) { $this->error('1st の原文を作れません：' . $p1['reason']); continue; }
            $pr = $p1['prepared'];
            $system = $D::system('1st', (string) $pr['format'], null);   // 今の本文（入力に書かれた版ではなく、今の版）
            $sys2 = ($p2['ok'] ?? false) ? $D::system('2nd', (string) $p2['prepared']['format'], null) : null;
            $this->line(sprintf('2nd の今の本文：%s（%sバイト・先頭に説明%s）', $sys2 === null ? '組み立てられない' : '組み立てOK',
                $sys2 === null ? '-' : (string) strlen($sys2), ($sys2 !== null && str_starts_with($sys2, '【このサービスと依頼の説明】')) ? 'あり' : 'なし'));
            $this->line(sprintf('1st 送る：形式=%s system=%dバイト（先頭に説明%s） user=%dバイト モデル=%s', $pr['format'], strlen($system),
                str_starts_with($system, '【このサービスと依頼の説明】') ? 'あり' : 'なし', strlen((string) $pr['user_json']), $model));
            $t0 = microtime(true);
            try {
                $res = \Illuminate\Support\Facades\Http::withHeaders([
                        'x-api-key' => config('services.anthropic.api_key'), 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json',
                    ])->timeout(420)->post('https://api.anthropic.com/v1/messages', array_merge([
                        'model' => $model, 'max_tokens' => $maxTok,
                        'system' => $system, 'messages' => [['role' => 'user', 'content' => $pr['user_json']]],
                    ],
                    in_array($th1, ['disabled', 'adaptive'], true) ? ['thinking' => ['type' => $th1]] : [],
                    in_array($ef1, ['low', 'medium', 'high', 'xhigh', 'max'], true) ? ['output_config' => ['effort' => $ef1]] : []));
            } catch (\Throwable $e) {
                $this->error(sprintf('送信エラー（%.0f秒）：%s', microtime(true) - $t0, $e->getMessage()));
                continue;
            }
            $sec = microtime(true) - $t0;
            $j = $res->json();
            $raw = '';
            foreach ((array) ($j['content'] ?? []) as $blk) { if (($blk['type'] ?? '') === 'text') { $raw .= (string) $blk['text']; } }
            @file_put_contents('/tmp/preface_check_' . $raceId . '_1st.txt', $raw);
            $u = (array) ($j['usage'] ?? []);
            $in1 = (int) ($u['input_tokens'] ?? 0); $out1 = (int) ($u['output_tokens'] ?? 0);
            $usd = $in1 / 1e6 * 1.00 + $out1 / 1e6 * 5.00;   // 目安（高めに見ています）
            $totalYen += $usd * 150;
            $this->line(sprintf('返事：%.0f秒 状態=%d 終わり方=%s 返事=%dバイト 入力トークン=%d 出力トークン=%d', $sec, $res->status(),
                (string) ($j['stop_reason'] ?? '-'), strlen($raw), $in1, $out1));
            if (!$res->successful()) { $this->error('API のエラー：' . mb_substr((string) $res->body(), 0, 300)); continue; }
            $body = trim($raw);
            if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $body, $m) === 1) { $body = $m[1]; }
            // @ANCHOR-20261130-PREFACE-RETRY-CHECK  返事は本文の決まりどおり BEGIN／END の目印で挟まれているので、目印の内側を読む（11/30 19:16 の1回目は目印のせいで「読めない」と誤判定した）
            $hasMarks = (strpos($body, '<<<BAGANRIKI_V041_R8_BEGIN>>>') !== false && strpos($body, '<<<BAGANRIKI_V041_R8_END>>>') !== false);
            if ($hasMarks && preg_match('/<<<BAGANRIKI_V041_R8_BEGIN>>>\s*(.*?)\s*<<<BAGANRIKI_V041_R8_END>>>/s', $body, $m2) === 1) { $body = $m2[1]; }
            $dec = json_decode($body, true);
            if (is_array($dec)) {
                $this->info('判定：決まった形の答えが返った（断りではない）。目印=' . ($hasMarks ? 'あり' : 'なし'));
                foreach ($dec as $k => $v) {
                    $this->line('  ' . $k . '：' . (is_array($v) ? ('配列 ' . count($v) . '件') : mb_substr(json_encode($v, JSON_UNESCAPED_UNICODE), 0, 80)));
                }
            } else {
                $this->error('判定：JSONとして読めない（断り・途中切れの可能性）。先頭：' . mb_substr($body, 0, 200));
            }
            if (strlen($raw) <= 4000) {   // 短い返事は中身を全部見る（20〜40KB が普通。短いときは空の答えの疑い）
                $this->line('---- 返事の全文（短いので全部出します）');
                $this->line($raw);
                $this->line('---- ここまで');
            }
        }
        $this->line('');
        $this->line(sprintf('料金の目安（高め）：合計 約%.0f円', $totalYen));
    }

    /**
     * @ANCHOR-20261110-PREDICTION-EXPECTED-PRIVATE  非公開2レース（よっしー⑤）
     *   本番と同じ流れ（凍結 → 両AIへ初回 → 受け取り・検査・必要なら訂正 → 公開 → 画面用の返し方）を、
     *   保存済みの 11/8 のレースで、試験の世代（REPLAY＝900）として実際に動かします。
     *   ・お客様の画面は世代0だけを読むので、ここで作るものは画面に出ません。
     *   ・時計はそのレースの凍結時刻に合わせます（試験のときだけ）。AIの待ち時間は本物の時間で進みます。
     *   ・プロンプトのファイルは「_private」を付けた別名で保存します（本番のファイルを上書きしない）。
     *   ・記録（送った全文・ハッシュ・受け取った原文・採否・公開）はDBに残します。よっしーへの報告に使います。
     *   ・料金がかかります（両AIで1レース数十円程度の見込み）。1日の上限（10ドル）を超えるときは送らずに止まります。
     */
    /**
     * @ANCHOR-20261110-PREDICTION-EXPECTED-CHECKDAY  その日の全レースで、凍結と両AIへ送る原文の準備が通るかを確かめます（AIへは送らない・0円）
     *   送る原文は「詰めた形を元に戻して、凍結した正本と値・型・順序まで一致するか」を照合してから作ります（一致しなければ送りません）。
     *   ここでは、その照合が実際のレースで止まらないか（よっしーR15.22〜R15.24 で直した型・順序・指数表記の問題が起きていないか）を全レースで見ます。
     *   あわせて、E3・E5 が比べられた頭数と、比べられなかった理由を数えます。レースごとにDBを元に戻します。
     */
    /**
     * @ANCHOR-20261111-CHECK-POOLSTRICT  監査記録から pool_ids を読みます（障害比較 --prediction-expected-jump-compare と同じ判定）
     *   キーが無い・型が配列でない → 例外（確認コマンドは不合格・終了コード1）
     *   キーがあって正しい空配列     → [] を返す（正常な M=0）
     *   最上位の pool_ids を先に見て、無ければ packet.pool_ids を見ます。
     */
    public static function strictPoolIdsFromAudit(array $aj): array
    {
        if (array_key_exists('pool_ids', $aj)) { $pool = $aj['pool_ids']; }
        elseif (is_array($aj['packet'] ?? null) && array_key_exists('pool_ids', $aj['packet'])) { $pool = $aj['packet']['pool_ids']; }
        else { throw new \RuntimeException('監査記録に pool_ids がありません（0件とは区別）'); }
        if (!is_array($pool)) { throw new \RuntimeException('pool_ids の型が不正'); }
        return $pool;
    }

    /** @ANCHOR-20261111-CHECK-POOLSTRICT  試験のときだけ使います（本番は null のまま） */
    public static ?\Closure $testCheckDayTamper = null;   // 当日確認で読んだ監査記録を書き換える（異常の再現用）
    public static ?int $testCheckDayLimit = null;          // 当日確認で見るレース数を先頭から絞る
    public static ?array $testCheckDayLastNg = null;       // 直前の当日確認の NG 行

    /**
     * @ANCHOR-20261111-EXPECTED-JUMP  トランザクションの中でだけ、そのレースの世代900の行を外します（呼び出し側が必ずロールバックする前提）
     */
    private static function hideGen900InTransaction(string $raceId): void
    {
        if (\DB::transactionLevel() < 1) { throw new \RuntimeException('トランザクションの外では外しません'); }
        $sids = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', $raceId)->where('generation', 900)->pluck('id')->all();
        if ($sids === []) { return; }
        $aids = \DB::table('t_horse_odds_finder_ai_attempts')->whereIn('snapshot_id', $sids)->pluck('id')->all();
        if ($aids !== []) { \DB::table('t_horse_odds_finder_validation_results')->whereIn('attempt_id', $aids)->delete(); }
        foreach (['t_horse_odds_finder_publications', 't_horse_odds_finder_publication_intents', 't_horse_odds_finder_audit_events', 't_horse_odds_finder_ai_attempts', 't_horse_odds_finder_live_states'] as $t) {
            \DB::table($t)->whereIn('snapshot_id', $sids)->delete();
        }
        \DB::table('t_horse_odds_finder_race_runs')->where('race_id', $raceId)->where('generation', 900)->delete();
        \DB::table('t_horse_odds_finder_snapshots')->whereIn('id', $sids)->delete();
    }

    /**
     * @ANCHOR-20261111-EXPECTED-JUMP  障害レースの扱いを直す前（障害も FLAT）と後で、E3・E5 の材料を比べます（なる 11/11 の確認依頼）
     *   レースごと・前後それぞれ別のトランザクションで凍結し、最後に必ずロールバックします。AIへは送りません。
     *   比べるもの：基準集団 pool_ids（障害レースが入っているか）、M、各馬の status・p0_3・p0_5・E3・E5
     */
    private function runPredictionExpectedJumpCompare(string $date): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) { $this->error('日付は 2026-11-08 の形で指定してください'); return; }
        foreach (['BAGANRIKI_PREDICTION_EXPECTED' => '1'] as $k => $v) { putenv("{$k}={$v}"); $_ENV[$k] = $v; $_SERVER[$k] = $v; }
        $NS = '\\App\\Http\\Controllers\\Api\\';
        $A = $NS . 'AiController'; $T = $NS . 'BaganrikiTime'; $W = $NS . 'BaganrikiWorker';
        $c = app($A);
        $jumpIds = [];
        foreach (\DB::table('t_horse_odds_finder_expected_score')->where('class_group', 'JUMP')->where('date', '<', $date)
                   ->select('date', 'kaisuu', 'basho', 'day', 'race')->distinct()->get() as $j) {
            $jumpIds[$A::buildPredictionRaceId(substr((string) $j->date, 0, 10), (string) $j->kaisuu, (string) $j->basho, (string) $j->day, (int) $j->race)] = true;
        }
        $races = \DB::table('t_horse_odds_finder_races')->where('date', $date)
                   ->orderBy('basho')->orderBy('race')->get(['kaisuu', 'basho', 'day', 'race', 'start_time', 'race_name', 'grade', 'course']);
        $this->line("==== {$date} の全レース（" . count($races) . 'レース）で、障害レースの扱いを直す前と後の E3・E5 の材料を比べます（AIへは送りません・0円）');
        $this->line('  ' . $date . ' より前の障害レース（クラス JUMP）：' . count($jumpIds) . '件 ' . implode(' ', array_keys($jumpIds)));
        $tot = ['races' => 0, 'ng' => 0, 'pool_jump_before' => 0, 'pool_jump_after' => 0, 'changed_races' => 0, 'changed_horses' => 0, 'status_before' => [], 'status_after' => []];
        foreach ($races as $r) {
            $tot['races']++;
            $rid = $A::buildPredictionRaceId($date, (string) $r->kaisuu, (string) $r->basho, (string) $r->day, (int) $r->race);
            $st = $T::normalizeRaceStartClock((string) ($r->start_time ?? ''));
            $anchorUs = (int) $T::us($date . 'T' . $st . '+09:00');
            $res = [];
            foreach (['before' => true, 'after' => false] as $mode => $legacy) {
                \DB::beginTransaction();
                try {
                    $A::$expectedLegacyJumpAsFlat = $legacy;
                    self::hideGen900InTransaction($rid);
                    $W::setTestNow($anchorUs + $T::INPUT_FREEZE_OFFSET_SEC * 1000000 + 3000000);
                    $f = $c->freezePredictionInput($date, (string) $r->kaisuu, (string) $r->basho, (string) $r->day, (int) $r->race, [], 'REPLAY');
                    if (!$f['ok']) { $res[$mode] = ['ng' => (string) ($f['code'] ?? '') . ' ' . mb_substr((string) ($f['reason'] ?? ''), 0, 80)]; }
                    else {
                        // @ANCHOR-20261111-CHECK-STRICT  なる 11/11 3章：必要な記録の欠落を「0件」と区別して NG にします
                        $snap = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', $rid)->where('generation', 900)->first();
                        if ($snap === null) { throw new \RuntimeException('凍結の行がありません'); }
                        $in = json_decode((string) $snap->input_json_1st, true);
                        if (!is_array($in) || !is_array($in['expected_v01']['rows'] ?? null) || !is_array($in['runners'] ?? null)) { throw new \RuntimeException('expected_v01.rows または runners がありません'); }
                        $rows = [];
                        foreach ($in['expected_v01']['rows'] as $row) {
                            if (!is_array($row) || !is_int($row['horse_no'] ?? null) || isset($rows[$row['horse_no']])) { throw new \RuntimeException('expected_v01.rows の馬番が不正・重複'); }
                            $rows[$row['horse_no']] = $row;
                        }
                        $runnerNos = array_map(static fn($x) => (int) ($x['horse_no'] ?? -1), $in['runners']);
                        sort($runnerNos); $rowNos = array_keys($rows); sort($rowNos);
                        if ($runnerNos !== $rowNos) { throw new \RuntimeException('expected_v01.rows の馬番が出走馬と一致しません'); }
                        $au = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $snap->id)->where('kind', 'PREDICTION_EXPECTED_AUDIT')->first();
                        $aj = $au ? json_decode((string) $au->diagnostics, true) : null;
                        if (!is_array($aj)) { throw new \RuntimeException('監査記録 PREDICTION_EXPECTED_AUDIT がありません'); }
                        if (array_key_exists('pool_ids', $aj)) { $pool = $aj['pool_ids']; }
                        elseif (is_array($aj['packet'] ?? null) && array_key_exists('pool_ids', $aj['packet'])) { $pool = $aj['packet']['pool_ids']; }
                        else { throw new \RuntimeException('監査記録に pool_ids がありません（0件とは区別）'); }
                        if (!is_array($pool)) { throw new \RuntimeException('pool_ids の型が不正'); }
                        $res[$mode] = ['rows' => $rows, 'pool' => $pool, 'jump' => array_values(array_filter($pool, static fn($id) => isset($jumpIds[$id])))];
                    }
                } catch (\Throwable $e) {
                    $res[$mode] = ['ng' => '例外: ' . mb_substr($e->getMessage(), 0, 100)];
                } finally {
                    \DB::rollBack();
                    $A::$expectedLegacyJumpAsFlat = false;
                    $W::setTestNow(null);
                }
            }
            $line = sprintf('%-20s %s', $rid, mb_substr((string) $r->race_name, 0, 14));
            $isJump = (\App\Console\Commands\SummaryExpectedScore::classGroup((string) ($r->course ?? ''), (string) ($r->grade ?? ''), (string) ($r->race_name ?? ''), null) === 'JUMP');
            if (isset($res['before']['ng']) || isset($res['after']['ng'])) {
                $tot['ng']++;
                $this->line($line . ' NG 前=' . ($res['before']['ng'] ?? 'OK') . ' 後=' . ($res['after']['ng'] ?? 'OK'));
                continue;
            }
            $b = $res['before']; $a = $res['after'];
            foreach ($b['rows'] as $row) { $k = (string) $row['status']; $tot['status_before'][$k] = ($tot['status_before'][$k] ?? 0) + 1; }
            foreach ($a['rows'] as $row) { $k = (string) $row['status']; $tot['status_after'][$k] = ($tot['status_after'][$k] ?? 0) + 1; }
            $tot['pool_jump_before'] += count($b['jump']); $tot['pool_jump_after'] += count($a['jump']);
            $diff = [];
            foreach ($b['rows'] as $no => $rb) {
                $ra = $a['rows'][$no] ?? null;
                if ($ra === null) { $diff[] = $no . ':行なし'; continue; }
                $d = [];
                foreach (['status', 'M', 'p0_3', 'p0_5', 'E3', 'E5'] as $k) {
                    if (json_encode($rb[$k] ?? null) !== json_encode($ra[$k] ?? null)) {
                        $d[] = $k . ' ' . json_encode($rb[$k] ?? null) . '→' . json_encode($ra[$k] ?? null);
                    }
                }
                if ($d) { $diff[] = $no . '番(' . implode(', ', $d) . ')'; }
            }
            if ($diff) { $tot['changed_races']++; $tot['changed_horses'] += count($diff); }
            // @ANCHOR-20261111-CHECK-STRICT  期待する結果を合否条件にします（人が読むだけにしない）
            $why = [];
            if ($a['jump'] !== []) { $why[] = '直した後も基準集団に障害レース'; }
            if ($isJump) {
                foreach ($a['rows'] as $no => $ra) {
                    if (($ra['status'] ?? null) !== 'OUT_OF_SCOPE' || ($ra['E3'] ?? null) !== null || ($ra['E5'] ?? null) !== null) { $why[] = $no . '番が対象外になっていない'; }
                }
            } elseif ($b['jump'] === [] && $diff !== []) {
                $why[] = '障害の混入が無かった平地レースで値が変わった';
            }
            if ($why) { $tot['ng']++; $tot['ng_why'][] = $rid . '：' . implode('、', array_unique($why)); }
            $line .= ' M ' . count($b['pool']) . '→' . count($a['pool']) . ' 障害の混入 ' . count($b['jump']) . '→' . count($a['jump'])
                   . ($b['jump'] ? '（' . implode(',', $b['jump']) . '）' : '') . ' 値が変わった馬 ' . count($diff) . '頭';
            $this->line($line);
            foreach (array_slice($diff, 0, 20) as $dd) { $this->line('      ' . $dd); }
        }
        $this->line('');
        $this->line('==== まとめ');
        $this->line("  レース数 {$tot['races']} ／ NG {$tot['ng']} ／ 基準集団に入った障害レース（延べ） 前 {$tot['pool_jump_before']} → 後 {$tot['pool_jump_after']}");
        $this->line("  値が変わったレース {$tot['changed_races']} ／ 値が変わった馬 {$tot['changed_horses']}頭");
        $this->line('  E3・E5 の状態（前） ' . json_encode($tot['status_before'], JSON_UNESCAPED_UNICODE));
        $this->line('  E3・E5 の状態（後） ' . json_encode($tot['status_after'], JSON_UNESCAPED_UNICODE));
        // if ($tot['ng'] === 0 && $tot['pool_jump_after'] === 0) { ... }   // 旧（0件でも成功表示になりえた）
        // @ANCHOR-20261111-CHECK-STRICT  対象レース0件・NGあり・混入ありは不合格。不合格は終了コード1（例外）で呼び出し元に伝えます
        foreach (($tot['ng_why'] ?? []) as $w) { $this->line('  NG ' . $w); }
        if ($tot['races'] > 0 && $tot['ng'] === 0 && $tot['pool_jump_after'] === 0) { $this->info('==== 結果: 合格（対象 ' . $tot['races'] . 'レース・直した後は障害レースの混入0・障害は全頭対象外・ほかの平地は変化なし。DBはレースごとに元に戻しました）'); }
        else { $this->error('==== 結果: 不合格（対象 ' . $tot['races'] . 'レース・NG ' . $tot['ng'] . '件。DBはレースごとに元に戻しました）'); throw new \RuntimeException('障害レースの比較: 不合格'); }
    }

    /**
     * @ANCHOR-20261111-CHECK-POOLSTRICT  当日確認の pool_ids の扱いを、正常1件・異常を含む7件で確かめます（なる 11/11 夜）
     *   ① 読み出し関数だけの確認（DBに触りません）
     *   ② 当日確認そのものを、指定日の最初の1レースで、監査記録を書き換えて流します（DBはレースごとに元に戻ります）
     *   どれか1つでも期待と違えば、最後に例外を投げます（終了コード1）。
     */
    private function runPredictionExpectedPoolStrictTest(string $date): void
    {
        $ok = 0; $bad = 0;
        $check = function (string $name, bool $pass, string $detail = '') use (&$ok, &$bad) {
            if ($pass) { $ok++; $this->line('  OK  ' . $name . ($detail !== '' ? '（' . $detail . '）' : '')); }
            else { $bad++; $this->error('  NG  ' . $name . ($detail !== '' ? '（' . $detail . '）' : '')); }
        };
        $throws = static function (array $aj): ?string {
            try { self::strictPoolIdsFromAudit($aj); return null; } catch (\RuntimeException $e) { return $e->getMessage(); }
        };
        $this->line('==== ① 読み出し関数（DBに触りません）');
        $check('P-01 最上位の正しい空配列は M=0', self::strictPoolIdsFromAudit(['pool_ids' => []]) === []);
        $check('P-02 packet の正しい空配列は M=0', self::strictPoolIdsFromAudit(['packet' => ['pool_ids' => []]]) === []);
        $check('P-03 中身ありはそのまま', self::strictPoolIdsFromAudit(['packet' => ['pool_ids' => ['a', 'b']]]) === ['a', 'b']);
        $m = $throws(['packet' => ['excluded' => []]]);
        $check('P-04 キー欠落は不合格', $m !== null && str_contains($m, 'pool_ids がありません'), (string) $m);
        $m = $throws(['pool_ids' => null]);
        $check('P-05 null は型不正で不合格', $m !== null && str_contains($m, '型が不正'), (string) $m);
        $m = $throws(['packet' => ['pool_ids' => 'x']]);
        $check('P-06 文字列は型不正で不合格', $m !== null && str_contains($m, '型が不正'), (string) $m);
        $m = $throws(['packet' => 'x']);
        $check('P-07 packet が配列でなくキーも無いときは不合格', $m !== null && str_contains($m, 'pool_ids がありません'), (string) $m);

        $this->line('');
        $this->line('==== ② 当日確認そのもの（' . $date . ' の最初の1レース・AIへは送りません・DBは元に戻します）');
        $cases = [
            ['C-01 書き換えなし → 合格', null, true, null],
            ['C-02 pool_ids を消す → 不合格（終了コード1）', static function (array $aj): array {
                unset($aj['pool_ids']); if (is_array($aj['packet'] ?? null)) { unset($aj['packet']['pool_ids']); } return $aj; }, false, 'pool_ids がありません'],
            ['C-03 pool_ids を文字列にする → 不合格（終了コード1）', static function (array $aj): array {
                if (is_array($aj['packet'] ?? null) && array_key_exists('pool_ids', $aj['packet'])) { $aj['packet']['pool_ids'] = 'x'; } else { $aj['pool_ids'] = 'x'; } return $aj; }, false, '型が不正'],
            ['C-04 pool_ids を正しい空配列にする → 合格・M=0', static function (array $aj): array {
                if (is_array($aj['packet'] ?? null) && array_key_exists('pool_ids', $aj['packet'])) { $aj['packet']['pool_ids'] = []; } else { $aj['pool_ids'] = []; } return $aj; }, true, null],
        ];
        self::$testCheckDayLimit = 1;
        try {
            foreach ($cases as [$name, $tamper, $wantPass, $wantMsg]) {
                self::$testCheckDayTamper = $tamper;
                self::$testCheckDayLastNg = null;
                $passed = true;
                $this->line('  ---- ' . $name);
                try { $this->runPredictionExpectedCheckDay($date); }
                catch (\RuntimeException $e) { $passed = false; }
                $ngText = implode(' / ', (array) self::$testCheckDayLastNg);
                if ($wantPass) {
                    $check($name, $passed && self::$testCheckDayLastNg === [], $ngText);
                } else {
                    $check($name, !$passed && $wantMsg !== null && str_contains($ngText, $wantMsg), $ngText);
                }
            }
        } finally {
            self::$testCheckDayTamper = null;
            self::$testCheckDayLimit = null;
        }
        $this->line('');
        if ($bad === 0) { $this->info("==== 結果: すべてOK（{$ok}件）"); return; }
        $this->error("==== 結果: 不合格（OK {$ok}件・NG {$bad}件）");
        throw new \RuntimeException('pool_ids の確認: 不合格');
    }

    private function runPredictionExpectedCheckDay(string $date): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) { $this->error('日付は 2026-11-08 の形で指定してください'); return; }
        foreach (['BAGANRIKI_PREDICTION_EXPECTED' => '1'] as $k => $v) { putenv("{$k}={$v}"); $_ENV[$k] = $v; $_SERVER[$k] = $v; }
        $NS = '\\App\\Http\\Controllers\\Api\\';
        $A = $NS . 'AiController'; $T = $NS . 'BaganrikiTime'; $W = $NS . 'BaganrikiWorker';
        $c = app($A);
        $prep = new \ReflectionMethod($A, 'expectedPrepare'); $prep->setAccessible(true);
        $races = \DB::table('t_horse_odds_finder_races')->where('date', $date)
                   ->orderBy('basho')->orderBy('race')->get(['kaisuu', 'basho', 'day', 'race', 'start_time']);
        if (self::$testCheckDayLimit !== null) { $races = $races->take(self::$testCheckDayLimit)->values(); }   // @ANCHOR-20261111-CHECK-POOLSTRICT  試験のときだけ
        $this->line("==== {$date} の全レース（" . count($races) . 'レース）で、凍結と送る原文の準備を試します（AIへは送りません・0円）');
        $sum = ['races' => 0, 'freeze_ok' => 0, 'prep_ok' => ['1st' => 0, '2nd' => 0], 'ng' => [], 'status' => [], 'horses' => 0,
                'bytes' => ['1st' => [0, 0], '2nd' => [0, 0]], 'excluded' => [], 'target' => [], 'target_by_n' => [], 'rows_md5' => [], 'freeze_sec' => []];
        foreach ($races as $r) {
            $sum['races']++;
            $st = $T::normalizeRaceStartClock((string) ($r->start_time ?? ''));
            $anchorUs = (int) $T::us($date . 'T' . $st . '+09:00');
            \DB::beginTransaction();
            $line = '';
            try {
                // @ANCHOR-20261111-EXPECTED-JUMP  前の試験の世代900が残っているレースは、このトランザクションの中でだけ外して凍結し直します（最後に元に戻ります）
                self::hideGen900InTransaction(\App\Http\Controllers\Api\AiController::buildPredictionRaceId($date, (string) $r->kaisuu, (string) $r->basho, (string) $r->day, (int) $r->race));
                $W::setTestNow($anchorUs + $T::INPUT_FREEZE_OFFSET_SEC * 1000000 + 3000000);
                $tFreeze = microtime(true);   // @ANCHOR-20261130-CHECK-E5-SAME  凍結1回の秒数
                $f = $c->freezePredictionInput($date, (string) $r->kaisuu, (string) $r->basho, (string) $r->day, (int) $r->race, [], 'REPLAY');
                $sum['freeze_sec'][] = round(microtime(true) - $tFreeze, 2);
                foreach (\App\Http\Controllers\Api\AiController::$expectedPartsLast as $pk => $pv) { $sum['parts'][$pk][] = $pv; }   // @ANCHOR-20261130-EXPECTED-PARTS-TIMING
                $line = sprintf('%-20s ', (string) ($f['race_id'] ?? ($r->basho . '-' . $r->race)));
                if (!$f['ok']) {
                    $line .= '凍結: NG ' . ($f['code'] ?? '') . ' ' . mb_substr((string) ($f['reason'] ?? ''), 0, 80);
                    $sum['ng'][] = $line;
                } else {
                    $sum['freeze_ok']++;
                    $snap = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', $f['race_id'])->where('generation', 900)->first();
                    // @ANCHOR-20261111-CHECK-STRICT  必要な記録の欠落を NG にします（0件と区別）
                    if ($snap === null) { throw new \RuntimeException('凍結の行がありません'); }
                    $in = json_decode((string) $snap->input_json_1st, true);
                    if (!is_array($in) || !is_array($in['expected_v01']['rows'] ?? null) || !is_array($in['runners'] ?? null)) { throw new \RuntimeException('expected_v01.rows または runners がありません'); }
                    if (count($in['expected_v01']['rows']) !== count($in['runners'])) { throw new \RuntimeException('expected_v01.rows の頭数が出走馬と一致しません'); }
                    $rows = (array) ($in['expected_v01']['rows'] ?? []);
                    // @ANCHOR-20261130-CHECK-E5-SAME  E5 の使い回し（直し2）の前後で、各馬の E5 の行（値・status・M など）が1つも変わらないかを比べるための照合値
                    $sum['rows_md5'][(string) $f['race_id']] = md5(json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
                    $sum['horses'] += count($rows);
                    foreach ($rows as $row) { $k = (string) ($row['status'] ?? '?'); $sum['status'][$k] = ($sum['status'][$k] ?? 0) + 1; }
                    // @ANCHOR-20261111-PREDICTION-EXPECTED-WHY  よっしー11/11 ①：E3・E5 が比較に使えない理由を分けて数えます
                    //   UNAVAILABLE_INPUT … 行の reason（INCOMPLETE_ODDS6／MISSING_CONDITIONS／MISSING_ODDS21／FORMULA_NUMERIC_RANGE／HISTORY_NOT_PROVIDED）
                    //   LOW_SUPPORT       … COMPARISON_READY の条件（M≥100・K≥20・W≥10・n_eff≥15）のうち、どれが足りないか（重複あり）
                    foreach ($rows as $row) {
                        $st = (string) ($row['status'] ?? '?');
                        if ($st === 'UNAVAILABLE_INPUT' || $st === 'OUT_OF_SCOPE') {
                            $rs = (string) ($row['reason'] ?? '?');
                            $sum['why'][$st][$rs] = ($sum['why'][$st][$rs] ?? 0) + 1;
                            $sum['why_race'][$st . ':' . $rs][(string) $f['race_id']] = ($sum['why_race'][$st . ':' . $rs][(string) $f['race_id']] ?? 0) + 1;
                        } elseif ($st === 'LOW_SUPPORT') {
                            foreach (['M<100' => (($row['M'] ?? 0) < 100), 'K<20' => (($row['K'] ?? 0) < 20), 'W<10' => (($row['W'] ?? 0) < 10), 'n_eff<15' => (($row['n_eff'] ?? 0) < 15)] as $lab => $hit) {
                                if ($hit) { $sum['low'][$lab] = ($sum['low'][$lab] ?? 0) + 1; }
                            }
                        }
                        if (array_key_exists('M', $row) && $row['M'] !== null) { $mm = (int) $row['M']; $sum['m_hist'][$mm] = ($sum['m_hist'][$mm] ?? 0) + 1; }
                    }
                    $au = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $snap->id)->where('kind', 'PREDICTION_EXPECTED_AUDIT')->first();
                    $aj = $au ? json_decode((string) $au->diagnostics, true) : null;
                    if (self::$testCheckDayTamper !== null && is_array($aj)) { $aj = (self::$testCheckDayTamper)($aj); }   // @ANCHOR-20261111-CHECK-POOLSTRICT  試験のときだけ
                    if (!is_array($aj)) { throw new \RuntimeException('監査記録 PREDICTION_EXPECTED_AUDIT がありません'); }
                    // @ANCHOR-20261111-CHECK-POOLSTRICT  なる 11/11 夜：pool_ids の欠落・型不正は空配列扱いにせず NG（正しい空配列だけが M=0）
                    $pool = self::strictPoolIdsFromAudit($aj);
                    $pk = is_array($aj) ? ($aj['packet'] ?? $aj) : [];
                    foreach ((array) ($pk['excluded'] ?? []) as $why => $n) { $sum['excluded'][$why] = ($sum['excluded'][$why] ?? 0) + (int) $n; }
                    // $line .= '凍結: OK ' . count($rows) . '頭 M=' . count((array) ($pk['pool_ids'] ?? []));   // 旧（欠落も M=0 と表示していた）
                    // @ANCHOR-20261126-CHECK-TARGET-COUNT  豊田さん11/26「出走頭数に応じた頭数が予想頭数に上がること」を毎レース確かめます
                    //   決まり：出走頭数N≤8→min(N,4)、9〜13→5、14〜15→6、16以上→7。1stの枠の合計＝予想頭数、2ndの枠の合計＝min(5,予想頭数)。
                    $nAct = (int) ($in['N'] ?? 0);
                    $tgWant = $nAct <= 8 ? min($nAct, 4) : ($nAct <= 13 ? 5 : ($nAct <= 15 ? 6 : 7));
                    $tgGot = (int) ($snap->target_count ?? -1);
                    $q1 = array_sum(array_map('intval', (array) json_decode((string) $snap->quota_1st, true)));
                    $q2 = array_sum(array_map('intval', (array) json_decode((string) $snap->quota_2nd, true)));
                    $selOn = (bool) ($in['selection_enabled'] ?? false);
                    $tgOk = $tgGot === $tgWant && (!$selOn || ($q1 === $tgGot && $q2 === min(5, $tgGot)));
                    $sum['target'][$tgOk ? 'ok' : 'ng'] = ($sum['target'][$tgOk ? 'ok' : 'ng'] ?? 0) + 1;
                    $sum['target_by_n'][$nAct] = $tgGot;
                    $line .= ' 出走' . $nAct . '頭→予想' . $tgGot . '頭' . ($tgOk ? '(OK)' : '(NG 決まりでは' . $tgWant . '頭)') . ' 枠1st=' . $q1 . ' 2nd=' . $q2 . ($selOn ? '' : ' 選出停止') . ' ';
                    if (!$tgOk) { $sum['ng'][] = $line . '予想頭数が決まりと違う'; }
                    $line .= '凍結: OK ' . count($rows) . '頭 M=' . count($pool);
                    $A::$testExpectedNowUs = (int) $T::us((string) $in['input_freeze_at']) + 5000000;
                    foreach (['1st', '2nd'] as $role) {
                        $p = $prep->invoke(null, $snap, $role, null);
                        if (!$p['ok']) { $line .= " {$role}: NG " . mb_substr((string) $p['reason'], 0, 80); $sum['ng'][] = $line; continue; }
                        $pr = $p['prepared'];
                        $sum['prep_ok'][$role]++;
                        $sum['bytes'][$role][0] += strlen($pr['user_json']);
                        $sum['bytes'][$role][1] += strlen((string) $snap->{'input_json_' . $role});
                        $line .= " {$role}: OK {$pr['format']}";
                    }
                    $A::$testExpectedNowUs = null;
                }
            } catch (\Throwable $e) {
                $line .= ' 例外: ' . mb_substr($e->getMessage(), 0, 120);
                $sum['ng'][] = $line;
            } finally {
                \DB::rollBack();
                $A::$testExpectedNowUs = null;
                $W::setTestNow(null);
            }
            $this->line($line);
        }
        $this->line('');
        $this->line('==== まとめ');
        $this->line("  レース数 {$sum['races']} ／ 凍結できた {$sum['freeze_ok']} ／ 1stの準備OK {$sum['prep_ok']['1st']} ／ 2ndの準備OK {$sum['prep_ok']['2nd']}");
        foreach (['1st', '2nd'] as $role) {
            [$w, $o] = $sum['bytes'][$role];
            $this->line(sprintf('  %s：送る本文の合計 %d バイト（元 %d バイト、%.1f%%）', $role, $w, $o, $o > 0 ? $w * 100 / $o : 0));
        }
        ksort($sum['target_by_n']);   // @ANCHOR-20261126-CHECK-TARGET-COUNT
        // @ANCHOR-20261130-CHECK-E5-SAME  直し2の前後で比べる値：全レースの E5 の行の照合値（1つにまとめたもの）・凍結1回の秒数・PHPのメモリの最大
        ksort($sum['rows_md5']);
        $this->line('  E5の行の照合値（全レース） ' . md5(json_encode($sum['rows_md5'] ?? [])) . '　レース数 ' . count($sum['rows_md5'] ?? []));
        $fs = $sum['freeze_sec'] ?? [];
        // @ANCHOR-20261130-EXPECTED-PARTS-TIMING  E3・E5 の段の中の段階ごとの平均秒数（全レース）
        $pa = [];
        foreach (($sum['parts'] ?? []) as $pk => $pvs) { $pa[$pk] = count($pvs) > 0 ? round(array_sum($pvs) / count($pvs), 2) : null; }
        $this->line('  E3・E5 の段の中の平均秒数 ' . json_encode($pa, JSON_UNESCAPED_UNICODE));
        $this->line('  凍結1回の秒数 1レース目 ' . ($fs[0] ?? '-') . '秒／2レース目以降の平均 ' . (count($fs) > 1 ? round(array_sum(array_slice($fs, 1)) / (count($fs) - 1), 2) : '-') . '秒　PHPのメモリの最大 ' . (int) round(memory_get_peak_usage(true) / 1048576) . 'MB');
        $this->line('  予想頭数の確認 OK ' . ($sum['target']['ok'] ?? 0) . ' ／ NG ' . ($sum['target']['ng'] ?? 0) . '　出走頭数→予想頭数 ' . json_encode($sum['target_by_n'] ?? [], JSON_UNESCAPED_UNICODE));
        $this->line('  E3・E5 の状態（頭数） ' . json_encode($sum['status'], JSON_UNESCAPED_UNICODE) . ' 合計 ' . $sum['horses'] . '頭');
        $this->line('  過去レースを外した理由（延べ） ' . json_encode($sum['excluded'], JSON_UNESCAPED_UNICODE));
        // @ANCHOR-20261111-PREDICTION-EXPECTED-WHY
        $this->line('  比較に使えない理由（材料不足・対象外の内訳・頭数） ' . json_encode($sum['why'] ?? [], JSON_UNESCAPED_UNICODE));
        foreach (($sum['why_race'] ?? []) as $lab => $byRace) { ksort($byRace); $this->line('    ' . $lab . ' のレース別頭数 ' . json_encode($byRace, JSON_UNESCAPED_UNICODE)); }
        $this->line('  類似例が少ない馬で、足りない条件（頭数・重複あり） ' . json_encode($sum['low'] ?? [], JSON_UNESCAPED_UNICODE));
        $mh = $sum['m_hist'] ?? []; ksort($mh);
        $this->line('  比べられた過去レース数 M の分布（M＝その数：頭数） ' . json_encode($mh, JSON_UNESCAPED_UNICODE));
        // if ($sum['ng'] === []) { ... }   // 旧（対象0件でも「すべてOK」になりえた）
        // @ANCHOR-20261111-CHECK-STRICT  対象0件・凍結や準備が全件そろわない・NGありは不合格。不合格は終了コード1（例外）
        self::$testCheckDayLastNg = $sum['ng'];   // @ANCHOR-20261111-CHECK-POOLSTRICT
        $allOk = $sum['races'] > 0 && $sum['ng'] === [] && $sum['freeze_ok'] === $sum['races']
                 && $sum['prep_ok']['1st'] === $sum['races'] && $sum['prep_ok']['2nd'] === $sum['races'];
        if ($allOk) { $this->info('==== 結果: すべてOK（対象 ' . $sum['races'] . 'レース。DBはレースごとに元に戻しました）'); }
        else {
            $this->error('==== 結果: 不合格（対象 ' . $sum['races'] . 'レース・NG ' . count($sum['ng']) . '件。DBはレースごとに元に戻しました）'); foreach ($sum['ng'] as $n) { $this->line('  ' . $n); }
            throw new \RuntimeException('当日確認: 不合格');
        }
    }

    /**
     * @ANCHOR-20261110-PREDICTION-EXPECTED-SUMMARY  1レースの成否を、段階ごとに分けて数えます（なる11/10 2章・4章・5章）
     *   役割ごと：返事に書いた行数／根拠を書いた馬／検査を通った行数／選出資格あり（ELIGIBLE）／帯ごとの順位の採用元／送り直し
     *   レース：最終候補、E3・E5 の境界判断（AIの判断と、比べられる状態かどうかから決まるサーバの判断）、表示指標の値と null の理由
     *   null の理由：NO_TARGET（対象の人気帯の馬がいない）／ROLE_UNUSED（1st の返事を使えなかった）／AI_NULL（AIが null を返した）
     *               ／CHECK_FAILED（AIは値を出したが検査で外れた）／OK
     *   E3・E5 の境界：候補と次点の両方が COMPARISON_READY でなければ、サーバは KEEP/SWAP を出さない（E_UNAVAILABLE かそれより前の停止理由）。
     *   AIが KEEP/SWAP と書いていたら mismatch=true にします（公開の候補はサーバの判定で決めるので、AIの判断は使いません）。
     */
    private function predictionExpectedRaceSummary(object $snap, array $insByRole): array
    {
        $in = json_decode((string) $snap->input_json_1st, true) ?: [];
        $runners = (array) ($in['runners'] ?? []);
        $rankOf = [];
        foreach ($runners as $r) { if (isset($r['horse_no'])) { $rankOf[(int) $r['horse_no']] = is_int($r['win_rank'] ?? null) ? $r['win_rank'] : null; } }
        $estat = [];
        foreach ((array) ($in['expected_v01']['rows'] ?? []) as $row) {
            $no = (int) ($row['horse_no'] ?? (is_string($row['horse_id'] ?? null) ? substr($row['horse_id'], 1) : 0));
            if ($no > 0) { $estat[$no] = (string) ($row['status'] ?? '?'); }
        }
        $pub = \DB::table('t_horse_odds_finder_publications')->where('snapshot_id', $snap->id)->orderByDesc('id')->first();
        $ev = $pub ? (json_decode((string) $pub->evidence, true) ?: []) : [];
        $out = ['race_id' => $snap->race_id, 'runners' => count($runners), 'roles' => [], 'published' => $pub !== null,
                'final_candidates' => $pub ? array_map(static fn($c) => ['horse_no' => $c['horse_no'] ?? null, 'band' => $c['band'] ?? null],
                                                       (array) (json_decode((string) $pub->candidates, true) ?: [])) : []];
        foreach (['1st', '2nd'] as $role) {
            $ins = $insByRole[$role] ?? [];
            $reply = $ins['reply_json'] ?? null;
            if (!is_array($reply)) {
                $raw = (string) (\DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $snap->id)->where('role', $role)->where('attempt_no', 0)->value('raw_response') ?? '');
                $a = strpos($raw, '{'); $b = strrpos($raw, '}');
                $reply = ($a !== false && $b !== false) ? json_decode(substr($raw, $a, $b - $a + 1), true) : null;
            }
            $rows = is_array($reply['horses'] ?? null) ? $reply['horses'] : [];
            $evH = 0; foreach ($rows as $h) { if (is_array($h['evidence'] ?? null) && $h['evidence'] !== []) { $evH++; } }
            $usable = (array) ($ins['normal'] ?? []);
            $elig = 0; foreach ($usable as $h) { if (($h['eligibility'] ?? null) === 'ELIGIBLE') { $elig++; } }
            $reviews = [];
            foreach ((array) ($reply['expected_reviews'] ?? []) as $band => $rv) {
                if (!is_array($rv)) { continue; }
                $i = $rv['incumbent'] ?? null; $j = $rv['challenger'] ?? null;
                $ready = is_int($i) && is_int($j) && ($estat[$i] ?? '') === 'COMPARISON_READY' && ($estat[$j] ?? '') === 'COMPARISON_READY';
                $allowed = (!is_int($i) || !is_int($j)) ? 'NO_BOUNDARY' : ($ready ? 'KEEP/SWAP（E3・E5の比較で決まる）' : 'E_UNAVAILABLE（またはその前の停止理由）');
                $reviews[$band] = ['ai_decision' => $rv['decision'] ?? null, 'incumbent' => $i, 'challenger' => $j,
                                   'e_status' => ['incumbent' => is_int($i) ? ($estat[$i] ?? null) : null, 'challenger' => is_int($j) ? ($estat[$j] ?? null) : null],
                                   'server_allows' => $allowed,
                                   'mismatch' => in_array($rv['decision'] ?? null, ['KEEP', 'SWAP'], true) && !$ready];
            }
            $out['roles'][$role] = ['code' => $ins['code'] ?? null, 'rows_returned' => count($rows), 'rows_with_evidence' => $evH,
                'rows_passed_inspection' => count($usable), 'eligible' => $elig, 'tidied' => count((array) ($ins['tidied'] ?? [])),
                'rank_source' => $ev['rank_source'][$role] ?? null, 'expected_reviews' => $reviews];
        }
        $rm = $ev['race_metrics'] ?? null;
        $ai = $insByRole['1st']['reply_json']['race_metrics'] ?? null;
        $first = $out['roles']['1st'];
        $hasLower = false; $hasBig = false;
        foreach ($rankOf as $rk) { if ($rk !== null && $rk >= 7 && $rk <= 10) { $hasLower = true; } if ($rk !== null && $rk >= 11) { $hasBig = true; } }
        $metrics = [];
        foreach (['wave_level' => true, 'lower_entry' => $hasLower, 'big_gap_entry' => $hasBig] as $k => $target) {
            $val = $rm['values'][$k] ?? null;
            $why = 'OK';
            if ($val === null) {
                if (!$target) { $why = 'NO_TARGET'; }
                elseif (($first['code'] ?? '') === 'AI_FAILURE' || ($first['rows_passed_inspection'] ?? 0) === 0 || $rm === null) { $why = 'ROLE_UNUSED'; }
                elseif (!is_int($ai[$k]['value'] ?? null)) { $why = 'AI_NULL'; }
                else { $why = 'CHECK_FAILED'; }
            }
            $metrics[$k] = ['published' => $val, 'ai' => $ai[$k]['value'] ?? null, 'status' => $rm['status'][$k] ?? null, 'why_null' => $why];
        }
        $out['race_metrics'] = $metrics;
        $u = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $snap->id)->where('kind', 'R122_USAGE')->where('related_id', '1st#0')->value('diagnostics');
        $ud = $u ? json_decode((string) $u, true) : null;
        if (is_array($ud['resent'] ?? null)) {
            $rs = $ud['resent']; foreach ((array) ($rs['sends'] ?? []) as $ri => $sd) { unset($rs['sends'][$ri]['raw_unused']); }
            $out['roles']['1st']['resent'] = $rs;
        }
        return $out;
    }

    /**
     * @ANCHOR-20261110-PREDICTION-EXPECTED-EXPORT  非公開試験（世代900）の記録を、1レースずつファイルに書き出します（読むだけ）
     *   よっしー11/10「実際の1レース分の送信全文・両AIの回答・補正前後と検査結果」を、なるさんへ渡すためのものです。
     *   置き場所：~/baganriki_export/<race_id>/（DBは変えません。検査は保存済みの返事をもう一度読むだけで、AIへは送りません）
     */
    private function runPredictionExpectedExport(): void
    {
        foreach (['BAGANRIKI_PREDICTION_EXPECTED' => '1'] as $k => $v) { putenv("{$k}={$v}"); $_ENV[$k] = $v; $_SERVER[$k] = $v; }
        $NS = '\\App\\Http\\Controllers\\Api\\';
        $c = app($NS . 'AiController');
        $root = rtrim((string) (getenv('HOME') ?: '/tmp'), '/') . '/baganriki_export';
        $json = static fn($v) => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION);
        $snaps = \DB::table('t_horse_odds_finder_snapshots')->where('generation', 900)->orderBy('id')->get();
        if (count($snaps) === 0) { $this->error('世代900の記録がありません（先に --prediction-expected-private を動かしてください）'); return; }
        foreach ($snaps as $snap) {
            $dir = $root . '/' . $snap->race_id;
            if (!is_dir($dir) && !@mkdir($dir, 0755, true)) { $this->error("書き出し先を作れません: {$dir}"); continue; }
            $files = [];
            $put = static function (string $name, string $body) use ($dir, &$files) { file_put_contents($dir . '/' . $name, $body); $files[] = $name . '（' . strlen($body) . 'バイト）'; };
            $put('00_frozen_input_1st.json', (string) $snap->input_json_1st);
            $put('00_frozen_input_2nd.json', (string) $snap->input_json_2nd);
            $put('00_snapshot.json', $json(['race_id' => $snap->race_id, 'release_version' => $snap->release_version, 'snapshot_hash' => $snap->snapshot_hash,
                'anchor_at' => $snap->anchor_at, 'cutoff_at' => $snap->cutoff_at, 'input_freeze_at' => $snap->input_freeze_at, 'frozen_at' => $snap->frozen_at,
                'sales_close_at' => $snap->sales_close_at, 'mode' => $snap->mode, 'mode_status' => $snap->mode_status, 'allocation_mode' => $snap->allocation_mode,
                'target_count' => $snap->target_count, 'quota_1st' => $snap->quota_1st, 'quota_2nd' => $snap->quota_2nd,
                'collection_audit' => json_decode((string) $snap->collection_audit, true), 'expected_proof' => json_decode((string) $snap->expected_proof, true)]));
            $insBy = [];
            foreach (['1st' => '1', '2nd' => '2'] as $role => $n) {
                foreach (\DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $snap->id)->where('role', $role)->orderBy('attempt_no')->get() as $a) {
                    $sent = json_decode((string) ($a->sent_request ?? ''), true);
                    $no = (int) $a->attempt_no;
                    $put("{$n}{$no}_{$role}_send_system.txt", (string) ($sent['system_text'] ?? ''));
                    $put("{$n}{$no}_{$role}_send_user.json", (string) ($sent['user_json'] ?? ''));
                    $put("{$n}{$no}_{$role}_send_info.json", $json(['format' => $sent['format'] ?? null, 'attempt_no' => $no, 'status' => $a->status,
                        'reserved_at' => $a->reserved_at, 'received_at' => $a->received_at, 'complete' => (bool) $a->complete,
                        'system_sha256' => $sent['system_sha256'] ?? null, 'user_sha256' => isset($sent['user_json']) ? hash('sha256', (string) $sent['user_json']) : null,
                        'response_hash' => $a->response_hash, 'failure_reason' => $a->failure_reason]));
                    $put("{$n}{$no}_{$role}_reply_raw.txt", (string) ($a->raw_response ?? ''));
                }
                ($NS . 'BaganrikiResponseInspection')::$salvageWhy = [];
                $ins = $c->inspectAiResponse((int) $snap->id, $role, 0);
                $insBy[$role] = $ins;
                if (array_key_exists('reply_json', $ins)) { $put("{$n}0_{$role}_reply_tidied.json", $json($ins['reply_json'])); }
                $put("{$n}0_{$role}_inspection.json", $json(['code' => $ins['code'] ?? null, 'stage' => $ins['stage'] ?? null, 'reason' => $ins['reason'] ?? null,
                    'complete' => $ins['complete'] ?? null, 'tidied' => $ins['tidied'] ?? [], 'findings' => $ins['diag']['findings'] ?? null,
                    'usable_horses' => $ins['normal'] ?? [], 'salvage_detail' => $ins['salvage_detail'] ?? null,
                    'salvage_why' => ($NS . 'BaganrikiResponseInspection')::$salvageWhy]));
            }
            $put('30_publications.json', $json(\DB::table('t_horse_odds_finder_publications')->where('snapshot_id', $snap->id)->orderBy('id')->get()->map(static function ($p) {
                $p = (array) $p; foreach ($p as $k => $v) { if (is_string($v) && $v !== '' && ($v[0] === '{' || $v[0] === '[')) { $d = json_decode($v, true); if ($d !== null) { $p[$k] = $d; } } } return $p; })->all()));
            $usage = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $snap->id)->where('kind', 'R122_USAGE')->orderBy('id')
                    ->get(['related_id', 'diagnostics'])->map(static fn($e) => ['related_id' => $e->related_id, 'diagnostics' => json_decode((string) $e->diagnostics, true)])->all();
            // 精算の行は、この試験の使用量に書かれた予約番号のものだけ（同じレースの本番の行と混ぜない）
            $holds = array_values(array_filter(array_map(static fn($u) => $u['diagnostics']['budget_hold'] ?? null, $usage)));
            $settle = $holds === [] ? [] : \DB::table('t_horse_odds_finder_audit_events')->where('kind', 'R122_BUDGET_SETTLE')->whereIn('related_id', $holds)->orderBy('id')
                    ->get(['related_id', 'diagnostics'])->map(static fn($e) => ['related_id' => $e->related_id, 'diagnostics' => json_decode((string) $e->diagnostics, true)])->all();
            $total = 0.0; foreach ($settle as $st) { $total += (float) ($st['diagnostics']['amount_usd'] ?? 0); }
            $put('40_usage_and_cost.json', $json(['usage' => $usage, 'settle' => $settle, 'total_usd_conservative' => round($total, 6)]));
            // 送り直しで使わなかった返事の原文は、別のファイルにも出します（なる11/10 7章）
            foreach ($usage as $uu) {
                // 送り直しは 1st・2nd の両方にあるので、ファイル名を役ごとに分けます（20261110 夜。旧は 1st の名前だけでした）
                $ur = (strpos((string) ($uu['related_id'] ?? ''), '2nd') === 0) ? '2nd' : '1st';
                foreach ((array) ($uu['diagnostics']['resent']['sends'] ?? []) as $sd) {
                    // if (is_string($sd['raw_unused'] ?? null)) { $put('11_1st_resend_' . (int) $sd['n'] . '_unused_reply_raw.txt', $sd['raw_unused']); }   // 旧
                    if (is_string($sd['raw_unused'] ?? null)) { $put(($ur === '2nd' ? '21' : '11') . '_' . $ur . '_resend_' . (int) $sd['n'] . '_unused_reply_raw.txt', $sd['raw_unused']); }
                }
            }
            $put('50_summary.json', $json($this->predictionExpectedRaceSummary($snap, $insBy)));
            $this->line("==== {$snap->race_id} → {$dir}");
            foreach ($files as $fl) { $this->line('  ' . $fl); }
        }
        $this->info('==== 書き出しました（DBは変えていません）');
    }

    /**
     * @ANCHOR-20261110-PREDICTION-EXPECTED-FAKE  よっしー11/10夜 ③④ の再現試験（AIへは送りません・費用0円）
     *   ~/baganriki_export/<race_id>/ に書き出した返事の原文を、偽のAI（Http::fake）が返します。
     *   凍結し直した世代900で、本番と同じ送信口（sendInitialAiRequest）→ 送り直し → 検査・採否（resumeReceivedRole）→ 公開（publishWhenReady）→ 料金の記録 を通します。
     *     京都11R：2nd の1回目は2頭しか書かない返事 → 送り直しの返事（本物）を使う
     *     京都6R ：2nd の1回目は根拠を5頭だけに残した返事（検査を通る馬あり）→ 送り直しは全頭書くが出典が全部でたらめ（検査で全頭不採用）→ 1回目を使う
     *     東京9R ：1st・2nd とも、1回目も送り直しも読めない返事 → 予想を出せない。途中で「出せない」と決めないこと・記録が1件だけ・画面の文面
     *     福島11R：両方とも本物の返事（送り直しなし）＋「評価は終わったが候補0頭」の記録の分け方（DBを元に戻す）
     */
    private function runPredictionExpectedFake(): void
    {
        foreach (['BAGANRIKI_PREDICTION_EXPECTED' => '1'] as $k => $v) { putenv("{$k}={$v}"); $_ENV[$k] = $v; $_SERVER[$k] = $v; }
        $NS = '\\App\\Http\\Controllers\\Api\\';
        $W = $NS . 'BaganrikiWorker'; $T = $NS . 'BaganrikiTime'; $A = $NS . 'AiController';
        $c = app($A);
        $answer = new \ReflectionMethod($A, 'predictionPublishedAnswer'); $answer->setAccessible(true);
        $screen = new \ReflectionMethod($A, 'predictionAnswerForRace'); $screen->setAccessible(true);
        $record = new \ReflectionMethod($A, 'recordNotPublished'); $record->setAccessible(true);
        $root = rtrim((string) (getenv('HOME') ?: '/tmp'), '/') . '/baganriki_export';
        $races = [
            'K11' => ['2026-11-08', '5', '08', '2', 11],
            'K6'  => ['2026-11-08', '5', '08', '2', 6],
            'T9'  => ['2026-11-08', '5', '05', '2', 9],
            'F11' => ['2026-11-08', '3', '03', '2', 11],
        ];
        $pass = 0; $fail = 0;
        $check = function (string $what, bool $ok, string $got = '') use (&$pass, &$fail) {
            if ($ok) { $pass++; } else { $fail++; }
            $this->line('  ' . ($ok ? '○' : '×') . ' ' . $what . ($got !== '' ? '　［' . $got . '］' : ''));
        };
        // 返事の JSON は、{} と [] の区別を崩さないよう、オブジェクトのまま読み書きします
        $jsonOf = static function (string $raw): ?object {
            $a = strpos($raw, '{'); $b = strrpos($raw, '}');
            if ($a === false || $b === false) { return null; }
            $j = json_decode(substr($raw, $a, $b - $a + 1));
            return is_object($j) ? $j : null;
        };
        $withJson = static function (string $raw, object $j): string {
            $a = strpos($raw, '{'); $b = strrpos($raw, '}');
            return substr($raw, 0, $a) . json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . substr($raw, $b + 1);
        };
        $bogus = function ($v) use (&$bogus) {
            if (is_object($v)) {
                $o = clone $v;
                foreach (get_object_vars($o) as $k => $x) {
                    if ($k === 'source_refs' && is_array($x)) { $o->$k = array_map(static fn() => 'zz_not_in_input', $x); }
                    elseif ($k === 'source_ref' && is_string($x)) { $o->$k = 'zz_not_in_input'; }
                    else { $o->$k = $bogus($x); }
                }
                return $o;
            }
            if (is_array($v)) { return array_map($bogus, $v); }
            return $v;
        };
        // 偽のAI：役ごとに、返す返事を順に並べておきます（送られた回数も数えます）
        $queue = ['1st' => [], '2nd' => []]; $sentCount = ['1st' => 0, '2nd' => 0]; $onSend = ['1st' => [], '2nd' => []];
        $mk = static function (string $role, string $text, string $user): array {
            $in = max(1, intdiv(strlen($user), 3)); $outT = max(1, intdiv(strlen($text), 3));
            return $role === '2nd'
                ? ['id' => 'fake', 'model' => 'deepseek-flash', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
                   'usage' => ['prompt_tokens' => $in, 'completion_tokens' => $outT, 'total_tokens' => $in + $outT, 'prompt_cache_hit_tokens' => 0, 'prompt_cache_miss_tokens' => $in]]
                : ['id' => 'fake', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'stop_reason' => 'end_turn',
                   'content' => [['type' => 'text', 'text' => $text]],
                   'usage' => ['input_tokens' => $in, 'output_tokens' => $outT, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0]];
        };
        $fakeFor = function (string $role) use (&$queue, &$sentCount, &$onSend, $mk) {
            return function ($request) use ($role, &$queue, &$sentCount, &$onSend, $mk) {
                $n = $sentCount[$role]++;
                if (isset($onSend[$role][$n])) { ($onSend[$role][$n])(); }
                $text = $queue[$role][$n] ?? '（偽のAI：用意した返事がありません）';
                $body = $request->data();
                $user = (string) json_encode($body['messages'] ?? []);
                return \Illuminate\Support\Facades\Http::response($mk($role, $text, $user), 200);
            };
        };
        \Illuminate\Support\Facades\Http::fake([
            'api.deepseek.com/*'  => $fakeFor('2nd'),
            'api.anthropic.com/*' => $fakeFor('1st'),
            '*' => \Illuminate\Support\Facades\Http::response(['error' => 'この試験では外へ送りません'], 599),
        ]);
        // 1st を AnthropicService 経由で送る設定（モデル未指定）のときは、偽のAIが効くか確かめていないので動かしません
        if (trim((string) env('BAGANRIKI_PREDICTION_1ST_MODEL', '')) === '') { $this->error('BAGANRIKI_PREDICTION_1ST_MODEL が空なので、この試験は動かしません'); return; }
        ($NS . 'BaganrikiSendConfig')::$promptFileTag = 'private';
        try {
            foreach ($races as $key => [$d, $k, $b, $dy, $rc]) {
                // 料金の歯止め（偽のAIなので実際にはかかりません）：非公開試験と同じく、その時点の記録＋3ドルまで
                $W::setTestNow(null);
                $rid = sprintf('%s-%s-%s-%s-%s', str_replace('-', '', $d), (int) $k, $b, $dy, $rc);
                $dir = $root . '/' . $rid;
                $old = json_decode((string) @file_get_contents($dir . '/00_snapshot.json'), true);
                $raw1 = (string) @file_get_contents($dir . '/10_1st_reply_raw.txt');
                $raw2 = (string) @file_get_contents($dir . '/20_2nd_reply_raw.txt');
                $this->line('');
                if (!is_array($old) || $raw1 === '' || $raw2 === '' || $jsonOf($raw2) === null) { $this->error("==== {$rid}: 書き出した返事がありません（{$dir}）"); $fail++; continue; }
                $rr = \DB::table('t_horse_odds_finder_races')->where('date', $d)->where('kaisuu', $k)->where('basho', $b)->where('day', $dy)->where('race', $rc)->first();
                $st = $T::normalizeRaceStartClock((string) ($rr->start_time ?? ''));
                $anchorUs = (int) $T::us($d . 'T' . $st . '+09:00');
                $freezeClock = $anchorUs + $T::INPUT_FREEZE_OFFSET_SEC * 1000000 + 3000000;
                $W::setTestNow($freezeClock);
                $cap = number_format($A::spentTodayUsd($W::nowUs()) + 3.0, 4, '.', '');
                foreach (['BAGANRIKI_PREDICTION_BUDGET_USD_DAY' => $cap] as $kk => $vv) { putenv("{$kk}={$vv}"); $_ENV[$kk] = $vv; $_SERVER[$kk] = $vv; }
                $f = $c->freezePredictionInput($d, $k, $b, $dy, $rc, [], 'REPLAY');
                $this->line("==== {$rid}（{$key}）凍結: " . ($f['ok'] ? 'OK' : 'NG') . ' ' . ($f['code'] ?? '') . (($f['skipped'] ?? false) ? '（前に作った世代900が残っています。消してから動かしてください）' : ''));
                if (!$f['ok'] || ($f['skipped'] ?? false)) { $fail++; continue; }
                $snap = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', $rid)->where('generation', 900)->first();
                $sid = (int) $snap->id;
                $fix = static fn(string $r) => str_replace((string) $old['snapshot_hash'], (string) $snap->snapshot_hash, $r);
                $r1 = $fix($raw1); $r2 = $fix($raw2);
                $j2 = $jsonOf($r2);
                $sentCount = ['1st' => 0, '2nd' => 0]; $onSend = ['1st' => [], '2nd' => []];
                $probe = [];
                if ($key === 'K11') {
                    $jj = clone $j2; $jj->horses = array_slice((array) $j2->horses, 0, 2);
                    $queue = ['1st' => [$r1], '2nd' => [$withJson($r2, $jj), $r2]];
                } elseif ($key === 'K6') {
                    $jj = clone $j2; $kept = 0; $hs = [];
                    foreach ((array) $j2->horses as $h0) {
                        $h = clone $h0;
                        if (is_array($h->evidence ?? null) && $h->evidence !== [] && $kept < 5) { $kept++; $hs[] = $h; continue; }
                        $h->evidence = [];
                        $hs[] = $h;
                    }
                    $jj->horses = $hs;
                    $queue = ['1st' => [$r1], '2nd' => [$withJson($r2, $jj), $withJson($r2, $bogus($j2))]];
                } elseif ($key === 'T9') {
                    $bad = '申し訳ありません。この入力では評価を作れませんでした。';
                    $queue = ['1st' => [$bad, $bad], '2nd' => [$bad, $bad]];
                    // 2nd の送り直しの最中（2nd がまだ送信中）に、公開の判定と画面の判定を呼びます
                    $onSend['2nd'][1] = function () use ($c, $sid, $W, $A, &$probe) {
                        $p = $c->publishWhenReady($sid, ['now_us' => $W::nowUs()]);
                        $probe['during_2nd_resend'] = ['publish' => (string) ($p['code'] ?? ''), 'both_failed' => $A::predictionBothRolesFailed($sid),
                            'records' => \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $sid)->where('kind', 'PREDICTION_NOT_PUBLISHED')->count()];
                    };
                } else {
                    // $queue = ['1st' => [$r1], '2nd' => [$r2]];   // 旧
                    // @ANCHOR-20261110-PREDICTION-RESEND-LATE  よっしー11/10夜3：2nd の1回目は2頭だけ（期限内）→ 送り直しは正常な全頭（中身は良い）だが、応答期限の5秒後に届く
                    //   → 中身の比べより先に遅着と判定し、期限内の1回目（原文・受領時刻・候補になれる馬）を保つこと
                    $jjF = clone $j2; $jjF->horses = array_slice((array) $j2->horses, 0, 2);
                    $r2first = $withJson($r2, $jjF);
                    $queue = ['1st' => [$r1], '2nd' => [$r2first, $r2]];
                    $onSend['2nd'][1] = function () use ($W, $sid, &$probe) {
                        $sn = \DB::table('t_horse_odds_finder_snapshots')->where('id', $sid)->first();
                        $lv = \DB::table('t_horse_odds_finder_live_states')->where('snapshot_id', $sid)->first();
                        $dl = $W::deadlines($sn, $lv);
                        $probe['reply_deadline_us_2nd'] = (int) ($dl['reply'] ?? 0);
                        $W::setTestNow((int) ($dl['reply'] ?? 0) + 5000000);
                    };
                    // @ANCHOR-20261110-PREDICTION-ARRIVED  よっしー11/10夜2 ①：1st の1回目は期限内に届く（候補になれる馬あり）→ 送り直しの最中に応答期限を過ぎる → 送り直しは読めない返事
                    //   → 1回目を使い、1回目が届いた時刻（期限内）で受領できること
                    $onSend['1st'][1] = function () use ($W, $sid, &$probe) {
                        $sn = \DB::table('t_horse_odds_finder_snapshots')->where('id', $sid)->first();
                        $lv = \DB::table('t_horse_odds_finder_live_states')->where('snapshot_id', $sid)->first();
                        $dl = $W::deadlines($sn, $lv);
                        $probe['reply_deadline_us'] = (int) ($dl['reply'] ?? 0);
                        $W::setTestNow((int) ($dl['reply'] ?? 0) + 5000000);   // 送り直しの返事は、応答期限の5秒後に届く
                    };
                }
                $settle = function (string $role) use ($A, $c, $sid) {
                    if (!$A::roleSettled($sid, $role)['settled']) { $c->resumeReceivedRole($sid, $role); }
                };
                foreach (['1st', '2nd'] as $role) {
                    $W::setTestNow($freezeClock);
                    $fs = $c->sendInitialAiRequest($sid, $role);
                    if ($key === 'F11' && $role === '1st') { $probe['clock_after_1st_us'] = $W::nowUs(); $probe['fs_1st'] = (string) ($fs['code'] ?? '') . ' ' . (string) ($fs['reason'] ?? ''); }
                    if ($key === 'F11' && $role === '2nd') { $probe['clock_after_2nd_us'] = $W::nowUs(); $probe['fs_2nd'] = (string) ($fs['code'] ?? '') . ' ' . (string) ($fs['reason'] ?? ''); }
                    $this->line(sprintf('  %s 送信: %s ／ 偽のAIへ送られた回数 %d', $role, (string) ($fs['code'] ?? ''), $sentCount[$role]));
                    if ($key === 'T9' && $role === '1st') {
                        $settle('1st');
                        $p = $c->publishWhenReady($sid, ['now_us' => $W::nowUs()]);
                        $probe['after_1st_only'] = ['publish' => (string) ($p['code'] ?? ''), 'both_failed' => $A::predictionBothRolesFailed($sid),
                            'records' => \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $sid)->where('kind', 'PREDICTION_NOT_PUBLISHED')->count()];
                    }
                }
                foreach (['1st', '2nd'] as $role) { $settle($role); }
                $lastAt = \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $sid)->where('status', $W::RECEIVED)->max('received_at');
                if ($lastAt !== null) { $W::setTestNow(max($W::nowUs(), (int) $W::dbUs((string) $lastAt) + 1000000)); }
                $pb = $c->publishWhenReady($sid, ['now_us' => $W::nowUs()]);
                $this->line('  公開: ' . (string) ($pb['code'] ?? '') . ' 候補 ' . count((array) ($pb['candidates'] ?? [])) . '頭 ' . mb_substr((string) ($pb['reason'] ?? ''), 0, 160));
                $use = [];
                foreach (['1st', '2nd'] as $role) {
                    $u = json_decode((string) \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $sid)->where('kind', 'R122_USAGE')->where('related_id', $role . '#0')->value('diagnostics'), true);
                    $use[$role] = is_array($u) ? $u : [];
                    $rs = $use[$role]['resent'] ?? null;
                    $ins = $c->inspectAiResponse($sid, $role, 0);
                    $elig = count(array_filter((array) ($ins['normal'] ?? []), static fn($r) => (($r['eligibility'] ?? '') === 'ELIGIBLE')));
                    $this->line(sprintf('  %s 検査: %s ／ 候補になれる馬 %d頭 ／ 採否: %s', $role, (string) ($ins['code'] ?? ''), $elig,
                        json_encode(array_intersect_key($A::roleSettled($sid, $role), ['settled' => 1]), JSON_UNESCAPED_UNICODE)));
                    if (is_array($rs)) {
                        $this->line('    送り直し: 理由=' . (string) ($rs['why'] ?? '') . ' ／ 送った=' . (($rs['done'] ?? false) ? 'はい' : 'いいえ ' . (string) ($rs['skip'] ?? ''))
                            . ' ／ 2回目を使った=' . json_encode($rs['used'] ?? null)
                            . ' ／ 候補になれる馬 1回目=' . json_encode($rs['sends'][0]['eligible'] ?? null) . ' 2回目=' . json_encode($rs['sends'][1]['eligible'] ?? null)
                            . ' ／ 使わなかった返事の原文=' . (isset($rs['sends'][0]['raw_unused']) ? '1回目を保存' : (isset($rs['sends'][1]['raw_unused']) ? '2回目を保存' : 'なし')));
                        $u1 = $rs['sends'][0]['usage'] ?? null; $u2 = $rs['sends'][1]['usage'] ?? null; $ut = $use[$role]['usage'] ?? null;
                        $k1 = $role === '2nd' ? 'completion_tokens' : 'output_tokens';
                        $sumOk = is_array($u1) && is_array($u2) && is_array($ut) && (int) ($ut[$k1] ?? -1) === (int) ($u1[$k1] ?? 0) + (int) ($u2[$k1] ?? 0);
                        $this->line('    使用量: 1回目 ' . json_encode($u1[$k1] ?? null) . ' ＋ 2回目 ' . json_encode($u2[$k1] ?? null) . ' → 記録 ' . json_encode($ut[$k1] ?? null) . '（' . $k1 . '）');
                        $use[$role]['sum_ok'] = $sumOk;
                    }
                }
                $hold = array_values(array_filter([$use['1st']['budget_hold'] ?? null, $use['2nd']['budget_hold'] ?? null]));
                $settleRows = $hold === [] ? collect() : \DB::table('t_horse_odds_finder_audit_events')->where('kind', 'R122_BUDGET_SETTLE')->whereIn('related_id', $hold)->get(['related_id', 'diagnostics']);
                $this->line('  料金の精算: ' . $settleRows->map(static function ($e) { $dj = json_decode((string) $e->diagnostics, true); return (string) $e->related_id . '=' . json_encode($dj['amount_usd'] ?? null); })->implode(' ／ '));
                $rec = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $sid)->where('kind', 'PREDICTION_NOT_PUBLISHED')->get(['related_id', 'diagnostics']);
                $this->line('  出せなかった記録: ' . count($rec) . '件' . (count($rec) > 0 ? ' 種類=' . (string) $rec[0]->related_id : ''));
                // 判定
                if ($key === 'K11') {
                    $rs = $use['2nd']['resent'] ?? [];
                    $check('京都11R：2nd の1回目（2頭だけ）で送り直した', ($rs['done'] ?? false) === true && $sentCount['2nd'] === 2);
                    $check('京都11R：検査を通る馬が多い2回目を使った', ($rs['used'] ?? null) === true && (int) ($rs['sends'][1]['eligible'] ?? 0) > (int) ($rs['sends'][0]['eligible'] ?? 0),
                        '1回目 ' . json_encode($rs['sends'][0]['eligible'] ?? null) . '頭・2回目 ' . json_encode($rs['sends'][1]['eligible'] ?? null) . '頭');
                    $check('京都11R：公開した', in_array((string) ($pb['code'] ?? ''), ['PUBLISHED', 'ALREADY'], true) && count((array) ($pb['candidates'] ?? [])) > 0);
                    $check('京都11R：使用量は2回分を1回ずつ足した', ($use['2nd']['sum_ok'] ?? false) === true);
                    $check('京都11R：料金の精算が両AIぶんある', count($settleRows) === 2);
                    $check('京都11R：出せなかった記録は無い', count($rec) === 0);
                } elseif ($key === 'K6') {
                    $rs = $use['2nd']['resent'] ?? [];
                    $check('京都6R：2nd の1回目（根拠5頭）で送り直した', ($rs['done'] ?? false) === true && $sentCount['2nd'] === 2);
                    $check('京都6R：2回目は全頭書いたが検査で全頭不採用（0頭）', ($rs['sends'][1]['eligible'] ?? null) === 0 && (int) ($rs['sends'][1]['quality']['evidence_horses'] ?? 0) > (int) ($rs['sends'][0]['quality']['evidence_horses'] ?? 0),
                        '根拠を書いた馬 1回目 ' . json_encode($rs['sends'][0]['quality']['evidence_horses'] ?? null) . '頭・2回目 ' . json_encode($rs['sends'][1]['quality']['evidence_horses'] ?? null) . '頭');
                    $check('京都6R：検査を通る馬がいる1回目を残した（2回目は使わない）', ($rs['used'] ?? null) === false && (int) ($rs['sends'][0]['eligible'] ?? 0) > 0,
                        '1回目 ' . json_encode($rs['sends'][0]['eligible'] ?? null) . '頭');
                    $ins2 = $c->inspectAiResponse($sid, '2nd', 0);
                    $check('京都6R：保存・検査されたのは1回目の返事（2nd の候補になれる馬が1頭以上）', count(array_filter((array) ($ins2['normal'] ?? []), static fn($r) => (($r['eligibility'] ?? '') === 'ELIGIBLE'))) > 0);
                    $check('京都6R：公開した', in_array((string) ($pb['code'] ?? ''), ['PUBLISHED', 'ALREADY'], true) && count((array) ($pb['candidates'] ?? [])) > 0);
                    $check('京都6R：使用量は2回分を1回ずつ足した', ($use['2nd']['sum_ok'] ?? false) === true);
                } elseif ($key === 'T9') {
                    $this->line('  途中の判定: ' . json_encode($probe, JSON_UNESCAPED_UNICODE));
                    $check('東京9R：1st だけ終わった時点では「出せない」と決めない', ($probe['after_1st_only']['publish'] ?? '') === 'WAITING' && ($probe['after_1st_only']['both_failed'] ?? true) === false && ($probe['after_1st_only']['records'] ?? 1) === 0);
                    $check('東京9R：2nd の送り直しの最中も「出せない」と決めない', ($probe['during_2nd_resend']['publish'] ?? '') === 'WAITING' && ($probe['during_2nd_resend']['both_failed'] ?? true) === false && ($probe['during_2nd_resend']['records'] ?? 1) === 0);
                    $check('東京9R：両方とも送り直した（各2回）', $sentCount['1st'] === 2 && $sentCount['2nd'] === 2);
                    $check('東京9R：両方の評価がそろわず、公開しない（NO_RESPONSE）', (string) ($pb['code'] ?? '') === 'NO_RESPONSE');
                    $check('東京9R：画面を開く前に、出せなかった記録が1件ある（種類＝AIの評価を確認できない）', count($rec) === 1 && (string) $rec[0]->related_id === 'AI_EVALUATION_UNCONFIRMED');
                    $rd = json_decode((string) ($rec[0]->diagnostics ?? ''), true);
                    $this->line('  記録の中身: ' . mb_substr(json_encode($rd, JSON_UNESCAPED_UNICODE), 0, 700));
                    $check('東京9R：記録に AIごとの状態・検査の判定・送り直しが入っている', is_array($rd['roles']['1st'] ?? null) && array_key_exists('inspection_code', $rd['roles']['1st']) && is_array($rd['roles']['2nd']['resent'] ?? null));
                    $c->publishWhenReady($sid, ['now_us' => $W::nowUs()]);
                    $A::$answerTestGeneration = 900;
                    $s1 = $screen->invoke($c, $rid, $rr, $d, $k, $b, $dy, $rc);
                    $s2 = $screen->invoke($c, $rid, $rr, $d, $k, $b, $dy, $rc);
                    $A::$answerTestGeneration = null;
                    $txt = (string) json_encode($s1, JSON_UNESCAPED_UNICODE);
                    $this->line('  画面に返す中身: ' . mb_substr($txt, 0, 400));
                    $check('東京9R：画面の文面が「AIの評価を確認できなかったため、予想は出せませんでした」', strpos($txt, 'AIの評価を確認できなかったため、予想は出せませんでした') !== false);
                    $fillA = $answer->invoke($c, \DB::table('t_horse_odds_finder_snapshots')->where('id', $sid)->first(), null, [], $d, $k, $b, $dy, $rc);
                    $check('東京9R：馬で埋めない（埋める処理の結果が0頭）', (array) ($fillA['second']['merged_horses'] ?? ['x']) === [] && strpos($txt, '"merged_horses":[{') === false);
                    $check('東京9R：公開の判定2回・画面2回のあとも記録は1件だけ', \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $sid)->where('kind', 'PREDICTION_NOT_PUBLISHED')->count() === 1 && json_encode($s1) === json_encode($s2));
                } else {
                    // $check('福島11R：両方とも1回で使える返事（送り直しなし）', $sentCount['1st'] === 1 && $sentCount['2nd'] === 1);   // 旧（試験の期待の誤り：今夜の 1st の返事は波乱度が null なので、1st は送り直しになる）
                    $a1 = \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $sid)->where('role', '1st')->where('attempt_no', 0)->first(['status', 'received_at']);
                    $recUs = $a1 ? $W::dbUs((string) $a1->received_at) : null;
                    $this->line('  期限の確認: 応答期限 ' . $T::toJst((int) ($probe['reply_deadline_us'] ?? 0)) . ' ／ 1st の処理が終わった時刻 ' . $T::toJst((int) ($probe['clock_after_1st_us'] ?? 0))
                        . ' ／ 1st の受領時刻 ' . ($recUs === null ? 'なし' : $T::toJst((int) $recUs)) . ' ／ 1st 送信の結果 ' . (string) ($probe['fs_1st'] ?? ''));
                    $check('福島11R：1st の処理が終わった時点では応答期限を過ぎていた（送り直しの返事が期限後に届いた）', (int) ($probe['clock_after_1st_us'] ?? 0) > (int) ($probe['reply_deadline_us'] ?? PHP_INT_MAX));
                    $check('福島11R：それでも、期限内に届いた1回目（候補になれる馬あり）を、1回目が届いた時刻で受領した', $a1 !== null && (string) $a1->status === $W::RECEIVED && $recUs !== null && $recUs <= (int) ($probe['reply_deadline_us'] ?? 0) && (($use['1st']['resent']['used'] ?? null) === false));
                    // $check('福島11R：2nd は1回で使える返事（送り直しなし）', $sentCount['2nd'] === 1 && empty($use['2nd']['resent']));   // 旧（2nd は遅着の場面に変えました）
                    $a2 = \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $sid)->where('role', '2nd')->where('attempt_no', 0)->first(['status', 'received_at', 'raw_response', 'response_hash']);
                    $rec2 = $a2 ? $W::dbUs((string) $a2->received_at) : null;
                    $rs2 = $use['2nd']['resent'] ?? [];
                    $ins2F = $c->inspectAiResponse($sid, '2nd', 0);
                    $el2F = count(array_filter((array) ($ins2F['normal'] ?? []), static fn($r) => (($r['eligibility'] ?? '') === 'ELIGIBLE')));
                    $this->line('  2nd の遅着の確認: 応答期限 ' . $T::toJst((int) ($probe['reply_deadline_us_2nd'] ?? 0)) . ' ／ 2nd の処理が終わった時刻 ' . $T::toJst((int) ($probe['clock_after_2nd_us'] ?? 0))
                        . ' ／ 2nd の受領時刻 ' . ($rec2 === null ? 'なし' : $T::toJst((int) $rec2)) . ' ／ 候補になれる馬 1回目 ' . json_encode($rs2['sends'][0]['eligible'] ?? null) . '・2回目 ' . json_encode($rs2['sends'][1]['eligible'] ?? null)
                        . ' ／ 2回目の遅着 ' . json_encode($rs2['sends'][1]['late'] ?? null) . ' ／ 2nd 送信の結果 ' . (string) ($probe['fs_2nd'] ?? ''));
                    $check('福島11R：2nd の送り直し（全頭・中身は良い）は応答期限の後に届いた', $sentCount['2nd'] === 2 && ($rs2['sends'][1]['late'] ?? null) === true
                        && (int) ($rs2['sends'][1]['eligible'] ?? 0) > (int) ($rs2['sends'][0]['eligible'] ?? 0) && (int) ($probe['clock_after_2nd_us'] ?? 0) > (int) ($probe['reply_deadline_us_2nd'] ?? PHP_INT_MAX));
                    $check('福島11R：遅着の2回目は使わず、期限内の1回目を保った（原文・受領時刻・候補になれる馬）', ($rs2['used'] ?? null) === false && $a2 !== null && (string) $a2->status === $W::RECEIVED
                        && $rec2 !== null && $rec2 <= (int) ($probe['reply_deadline_us_2nd'] ?? 0)
                        && hash_equals((string) $a2->response_hash, hash('sha256', $r2first)) && $el2F === (int) ($rs2['sends'][0]['eligible'] ?? -1) && $el2F > 0,
                        '保存した原文＝1回目・候補になれる馬 ' . $el2F . '頭');
                    $check('福島11R：1st は波乱度なしで送り直し、2回目が読めないので1回目（候補になれる馬あり）を使った', $sentCount['1st'] === 2 && (($use['1st']['resent']['used'] ?? null) === false) && (int) ($use['1st']['resent']['sends'][0]['eligible'] ?? 0) > 0);
                    $check('福島11R：公開した', in_array((string) ($pb['code'] ?? ''), ['PUBLISHED', 'ALREADY'], true) && count((array) ($pb['candidates'] ?? [])) > 0);
                    $check('福島11R：出せなかった記録は無い', count($rec) === 0);
                    // 「評価は終わったが候補0頭」の記録の分け方（記録する関数に、候補0頭の公開の結果を渡して確かめ、DBを元に戻します）
                    \DB::beginTransaction();
                    try {
                        \DB::table('t_horse_odds_finder_publications')->where('snapshot_id', $sid)->count();
                        $record->invoke(null, $sid, ['ok' => true, 'code' => 'PUBLISHED', 'candidates' => [], 'reason' => '試験：候補0頭の公開']);
                        $z = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $sid)->where('kind', 'PREDICTION_NOT_PUBLISHED')->get(['related_id']);
                        $record->invoke(null, $sid, ['ok' => false, 'code' => 'DEADLINE_PASSED', 'reason' => '試験：公開済みのあとの期限切れ']);
                        $z2 = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $sid)->where('kind', 'PREDICTION_NOT_PUBLISHED')->count();
                    } finally {
                        \DB::rollBack();
                    }
                    $check('福島11R：候補0頭の公開は「評価は終わったが候補0頭」として記録する（DBは元に戻した）', count($z) === 1 && (string) $z[0]->related_id === 'EVALUATED_NO_ELIGIBLE');
                    // 候補0頭で公開したときの画面（公開の候補を0頭に書き換えて画面の中身を作り、DBを元に戻します）
                    $txt0 = ''; $txtN = '';
                    $A::$answerTestGeneration = 900;
                    try {
                        $txtN = (string) json_encode($screen->invoke($c, $rid, $rr, $d, $k, $b, $dy, $rc), JSON_UNESCAPED_UNICODE);
                        \DB::beginTransaction();
                        try {
                            \DB::table('t_horse_odds_finder_publications')->where('snapshot_id', $sid)->update(['candidates' => '[]']);
                            $txt0 = (string) json_encode($screen->invoke($c, $rid, $rr, $d, $k, $b, $dy, $rc), JSON_UNESCAPED_UNICODE);
                        } finally {
                            \DB::rollBack();
                        }
                    } finally {
                        $A::$answerTestGeneration = null;
                    }
                    $this->line('  候補0頭の公開の画面: ' . mb_substr($txt0, 0, 300));
                    $check('福島11R：候補0頭で公開したときは「AIの評価で根拠を確かめられた馬がいなかったため、予想は出せませんでした」', strpos($txt0, 'AIの評価で根拠を確かめられた馬がいなかったため、予想は出せませんでした') !== false && strpos($txt0, '"merged_horses":[{') === false);
                    $check('福島11R：ふつうの公開では、その文面は出ず、候補の馬が出る', strpos($txtN, '根拠を確かめられた馬がいなかった') === false && strpos($txtN, '"merged_horses":[{') !== false);
                    $check('福島11R：記録は1件だけ（そのあと期限切れを渡しても増えない）', $z2 === 1);
                    // @ANCHOR-20261110-PREDICTION-NOTPUBLISHED-LOCK  よっしー11/10夜2 ②：2つの接続から同時に記録しても1件になること
                    //   A（この処理）がロックの中で「まだ無い」と確かめた直後に、B（別プロセス・別の接続）に同じ記録をさせます。
                    //   B がロック待ち（LOCK WAIT）になったのを接続 C で確かめてから A を確定させ、B の終了後に件数を数えます。最後に、この試験で入れた記録を id で消します。
                    $cidFile = sys_get_temp_dir() . '/baganriki_np_' . getmypid() . '_' . $sid . '.txt';
                    @unlink($cidFile);
                    $codeB = '\\DB::statement("SET SESSION innodb_lock_wait_timeout = 30");'
                           . 'file_put_contents(' . var_export($cidFile, true) . ', (string) \\DB::selectOne("SELECT CONNECTION_ID() c")->c);'
                           . '$m = new \\ReflectionMethod(\\App\\Http\\Controllers\\Api\\AiController::class, "recordNotPublished"); $m->setAccessible(true);'
                           . '$t0 = microtime(true); $m->invoke(null, ' . $sid . ', ["ok" => true, "code" => "PUBLISHED", "candidates" => [], "reason" => "試験B：同時の記録"]);'
                           . 'echo "BRESULT" . json_encode(["sec" => round(microtime(true) - $t0, 2)]) . PHP_EOL;';
                    $cmdB = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(base_path('artisan')) . ' tinker --execute=' . escapeshellarg($codeB);
                    $def = (string) config('database.default');
                    config(['database.connections.baganriki_np_c' => config('database.connections.' . $def)]);
                    $C = \DB::connection('baganriki_np_c');
                    $procB = null; $pipesB = []; $bCid = null; $waitSeen = false;
                    $A::$testAfterNotPublishedCheck = function () use (&$procB, &$pipesB, $cmdB, $cidFile, &$bCid, &$waitSeen, $C) {
                        $procB = proc_open($cmdB, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesB, base_path());
                        for ($i = 0; $i < 300 && $bCid === null; $i++) {
                            if (is_file($cidFile) && trim((string) file_get_contents($cidFile)) !== '') { $bCid = (int) trim((string) file_get_contents($cidFile)); break; }
                            usleep(100000);
                        }
                        if ($bCid !== null) {
                            for ($i = 0; $i < 200; $i++) {
                                $r = $C->selectOne("SELECT trx_mysql_thread_id FROM information_schema.innodb_trx WHERE trx_mysql_thread_id = ? AND trx_state = 'LOCK WAIT'", [$bCid]);
                                if ($r !== null) { $waitSeen = true; break; }
                                usleep(100000);
                            }
                        }
                        usleep(500000);
                    };
                    try {
                        $record->invoke(null, $sid, ['ok' => true, 'code' => 'PUBLISHED', 'candidates' => [], 'reason' => '試験A：同時の記録']);
                    } finally {
                        $A::$testAfterNotPublishedCheck = null;
                    }
                    $bOut = '';
                    if (is_resource($procB)) { $bOut = (string) stream_get_contents($pipesB[1]); stream_get_contents($pipesB[2]); fclose($pipesB[1]); fclose($pipesB[2]); proc_close($procB); }
                    $bRes = preg_match('/BRESULT(\{.*\})/u', $bOut, $mm) ? json_decode($mm[1], true) : null;
                    $npRows = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $sid)->where('kind', 'PREDICTION_NOT_PUBLISHED')->get(['id', 'diagnostics']);
                    $this->line('  同時の記録: B の接続ID ' . json_encode($bCid) . ' ／ B のロック待ちを確認 ' . json_encode($waitSeen) . ' ／ B の所要 ' . json_encode($bRes['sec'] ?? null) . '秒 ／ 記録 ' . count($npRows) . '件');
                    $check('福島11R：2つの接続から同時に記録しても1件（B はロック待ちのあと追加しなかった）', $bCid !== null && $waitSeen && is_array($bRes) && count($npRows) === 1
                        && strpos((string) $npRows[0]->diagnostics, '試験A') !== false);
                    foreach ($npRows as $nr) { \DB::table('t_horse_odds_finder_audit_events')->where('id', $nr->id)->delete(); }   // この試験で入れた記録だけを消します
                    @unlink($cidFile);
                }
                $W::setTestNow(null);
            }
        } catch (\Throwable $e) {
            $fail++;
            $this->error('例外: ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
        } finally {
            $W::setTestNow(null);
            $A::$answerTestGeneration = null;
            ($NS . 'BaganrikiSendConfig')::$promptFileTag = null;
        }
        $this->line('');
        $this->info('==== 判定 ' . ($pass + $fail) . '件／合格 ' . $pass . '／不合格 ' . $fail . '（AIへは送っていません。記録は世代900としてDBに残しています。お客様の画面には出ません）');
    }

    private function runPredictionExpectedPrivate(): void
    {
        // 1回目（18:05）で使った東京6R・京都8Rは、1stの枠を使い切ったので、2回目は別の2レースにします
        // 18:16 の2回目（東京7R・京都9R）は、1stのモデル設定の読み違いで止まったので、3回目はさらに別の2レース
        // 19:10 の3回目（東京8R・京都10R）は、断層の材料（隣接2頭の比）が入力に無かったので、材料を足して4回目はさらに別の2レース
        // 19:20 の4回目（東京9R・京都11R）は、過去走が補足（CONTEXT）扱いで能力の根拠が通らなかったので、直して5回目はさらに別の2レース
        // $races = [['2026-11-08', '5', '05', '2', 10], ['2026-11-08', '5', '08', '2', 12]];
        // 19:40：根拠の一部だけ不正な馬を組み直す処理を足したので、これまでの3回分（すべて送信済み＝AIには送らない・0円）を判定し直します
        // 19:45：切り替え前の最終確認。今日の修正を全部入れた状態で、まだ使っていない2レース（東京11R・東京12R）を本番と同じ流れで通します
        // $races = [['2026-11-08', '5', '05', '2', 11], ['2026-11-08', '5', '05', '2', 12]];
        // 20:05：レース指標（1stの race_metrics）の書き方の補足を足したので、まだ使っていない2レース（京都7R・東京5R）で確かめます
        // $races = [['2026-11-08', '5', '08', '2', 7], ['2026-11-08', '5', '05', '2', 5]];
        // 20:15：京都7R・東京5R は送信済み（判定し直すだけ・0円）、京都6R・東京4R は新しく送る（目印の読み方・指標の参照・全頭を書く指示を直した後の確認）
        // $races = [['2026-11-08', '5', '08', '2', 7], ['2026-11-08', '5', '05', '2', 5], ['2026-11-08', '5', '08', '2', 6], ['2026-11-08', '5', '05', '2', 4]];
        // 20:30：指標を整えた後の返事から読むよう直したので京都7R（送信済み・0円）を判定し直し、人気順・過去走なしの補足を足した後の確認で東京3R・京都5Rを新しく送る
        // $races = [['2026-11-08', '5', '08', '2', 7], ['2026-11-08', '5', '05', '2', 3], ['2026-11-08', '5', '08', '2', 5]];
        // 11/10 10:30：2nd の書き損じ（余計な "）を取り除いて読み直す処理と、1st が途中でやめたときの送り直しを足したので、
        //   京都7R・東京3R・京都5R（送信済み・0円）を判定し直し、まだ使っていない2レース（京都3R・東京2R）を新しく送る
        // $races = [['2026-11-08', '5', '08', '2', 7], ['2026-11-08', '5', '05', '2', 3], ['2026-11-08', '5', '08', '2', 5],
        //           ['2026-11-08', '5', '08', '2', 3], ['2026-11-08', '5', '05', '2', 2]];
        // 11/10 12時：よっしー11/10「実際の1レース分の送信全文・両AIの回答・補正前後と検査結果」用に、まだ使っていない京都4R（14頭）を1レースだけ新しく送る
        // $races = [['2026-11-08', '5', '08', '2', 4]];
        // 11/10 12時半：1st が途中でやめたレース（京都7R・京都5R。世代900は消し済み）と、まだ使っていない3レース（京都2R・京都1R・東京1R）で、
        //   1st への「書ききれる量・短く書く」と、読めない返事の送り直しを確かめる
        // $races = [['2026-11-08', '5', '08', '2', 7], ['2026-11-08', '5', '08', '2', 5], ['2026-11-08', '5', '08', '2', 2],
        //           ['2026-11-08', '5', '08', '2', 1], ['2026-11-08', '5', '05', '2', 1]];
        // 11/10 13時：組み直しの抜けと、1st の余計な } を直したあとの、端から端までの確認（世代900を消してある3レース：東京6R・京都6R・京都8R）
        // $races = [['2026-11-08', '5', '05', '2', 6], ['2026-11-08', '5', '08', '2', 6], ['2026-11-08', '5', '08', '2', 8]];
        // 11/10 夕方：なる11/10 の指摘を直した最終版で、送信から公開まで通す（まだ使っていない6レース。世代900は消してから）
        // $races = [['2026-11-08', '5', '05', '2', 9], ['2026-11-08', '5', '08', '2', 9], ['2026-11-08', '3', '03', '2', 10],
        //           ['2026-11-08', '5', '05', '2', 11], ['2026-11-08', '5', '08', '2', 11], ['2026-11-08', '3', '03', '2', 11]];
        // 11/10 夜：2nd の送り直しと、予想を出せなかった記録の確認（世代900は消してある。午後に 2nd が使えなかった東京9R・福島11R を含む4レース）
        // $races = [['2026-11-08', '5', '05', '2', 9], ['2026-11-08', '3', '03', '2', 11], ['2026-11-08', '5', '08', '2', 11], ['2026-11-08', '5', '08', '2', 6]];
        // 11/25：E5専用・8項目の版（よっしー 11/25 R5）を本番へ入れる前の確認。11/8 のオッズは土曜の整理で消えているので、11/23 の2レース（福島12R 16頭・東京11R 12頭）
        // $races = [['2026-11-23', '3', '03', '6', 12], ['2026-11-23', '5', '05', '6', 11]];   // 11/25 朝の試験（世代900が固定済み。PDFから取り出した本文・E3付きの行）
        // 11/25：なるの元ファイル（ZIP）そのものにした後の確認。まだ世代900を作っていない 11/23 の2レース（東京12R 18頭・東京7R 16頭）
        $races = [['2026-11-23', '5', '05', '6', 12], ['2026-11-23', '5', '05', '6', 7]];
        foreach (['BAGANRIKI_PREDICTION_EXPECTED' => '1'] as $k => $v) { putenv("{$k}={$v}"); $_ENV[$k] = $v; $_SERVER[$k] = $v; }
        $NS = '\\App\\Http\\Controllers\\Api\\';
        $W = $NS . 'BaganrikiWorker'; $T = $NS . 'BaganrikiTime'; $A = $NS . 'AiController';
        $c = app($A);
        $answer = new \ReflectionMethod($A, 'predictionPublishedAnswer'); $answer->setAccessible(true);
        ($NS . 'BaganrikiSendConfig')::$promptFileTag = 'private';
        try {
            foreach ($races as [$d, $k, $b, $dy, $rc]) {
                $rr = \DB::table('t_horse_odds_finder_races')->where('date', $d)->where('kaisuu', $k)->where('basho', $b)
                        ->where('day', $dy)->where('race', $rc)->first();
                $st = $T::normalizeRaceStartClock((string) ($rr->start_time ?? ''));
                $anchorUs = (int) $T::us($d . 'T' . $st . '+09:00');
                $W::setTestNow($anchorUs + $T::INPUT_FREEZE_OFFSET_SEC * 1000000 + 3000000);
                // 料金の歯止め：この試験で新しく使えるのは、そのときの記録＋3ドルまで（この処理の中だけ。.env は変えない）
                $cap = number_format($A::spentTodayUsd($W::nowUs()) + 3.0, 4, '.', '');
                foreach (['BAGANRIKI_PREDICTION_BUDGET_USD_DAY' => $cap] as $kk => $vv) { putenv("{$kk}={$vv}"); $_ENV[$kk] = $vv; $_SERVER[$kk] = $vv; }
                $this->line('  （この試験の料金の上限：記録上 ' . $cap . 'ドルまで）');
                $t0 = microtime(true);
                $f = $c->freezePredictionInput($d, $k, $b, $dy, $rc, [], 'REPLAY');
                $this->line('');
                $this->line("==== {$f['race_id']} 凍結: " . ($f['ok'] ? 'OK' : 'NG') . ' ' . ($f['code'] ?? '') . ' ' . ($f['reason'] ?? '')
                            . (($f['skipped'] ?? false) ? '（前に作った世代900を使います）' : ''));
                if (!$f['ok']) { continue; }
                $snap = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', $f['race_id'])->where('generation', 900)->first();
                $sid = (int) $snap->id;
                $freezeClock = $anchorUs + $T::INPUT_FREEZE_OFFSET_SEC * 1000000 + 3000000;
                foreach (['1st', '2nd'] as $role) {
                    // 本番は 1st と 2nd を同時に送るので、試験でも2nd を送る前に時計を凍結直後へ戻します
                    $W::setTestNow($freezeClock);
                    $s0 = microtime(true);
                    $fs = $c->sendInitialAiRequest($sid, $role);
                    $this->line(sprintf('  %s 初回: %s %s（%.0f秒）', $role, (string) ($fs['code'] ?? ''), (string) ($fs['reason'] ?? ''), microtime(true) - $s0));
                }
                foreach (['1st', '2nd'] as $role) {
                    if (!$A::roleSettled($sid, $role)['settled']) {
                        $s0 = microtime(true);
                        $rv = $c->resumeReceivedRole($sid, $role);
                        $this->line(sprintf('  %s 検査・訂正: %s %s（%.0f秒）', $role, (string) ($rv['code'] ?? ''), (string) ($rv['reason'] ?? ''), microtime(true) - $s0));
                    }
                    $at = \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $sid)->where('role', $role)->orderBy('attempt_no')->get();
                    foreach (\DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $sid)->where('kind', 'R122_USAGE')->where('related_id', $role . '#0')->get(['diagnostics']) as $ue) {
                        $ud = json_decode((string) $ue->diagnostics, true);
                        if (!empty($ud['resent'])) {
                            $rs = $ud['resent']; foreach ((array) ($rs['sends'] ?? []) as $ri => $sd) { unset($rs['sends'][$ri]['raw_unused'], $rs['sends'][$ri]['usage']); }
                            $this->line('    送り直し: ' . json_encode($rs, JSON_UNESCAPED_UNICODE));
                        }
                    }
                    foreach ($at as $x) {
                        $sent = json_decode((string) ($x->sent_request ?? ''), true);
                        $this->line(sprintf('    %s 回%d: %s 形式=%s 送信=%sバイト 受信=%sバイト', $role, (int) $x->attempt_no, (string) $x->status,
                            (string) ($sent['format'] ?? '-'), is_array($sent) ? strlen((string) ($sent['user_json'] ?? '')) : '-', strlen((string) ($x->raw_response ?? ''))));
                    }
                }
                // 2回目以降（送信済みで送らなかったとき）でも同じ条件で公開を判定できるよう、時計を「最後の返事が届いた1秒後」に合わせます（AIには送りません）
                $lastAt = \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $sid)->where('status', $W::RECEIVED)->max('received_at');
                if ($lastAt !== null) { $W::setTestNow(max($W::nowUs(), (int) $W::dbUs((string) $lastAt) + 1000000)); }
                $pb = $c->publishWhenReady($sid, ['now_us' => $W::nowUs()]);
                $this->line('  公開: ' . (($pb['ok'] ?? false) ? 'OK' : 'NG') . ' ' . (string) ($pb['code'] ?? '') . ' ' . (string) ($pb['reason'] ?? ''));
                // 返事の検査の中身（馬ごとの指摘・整えた内容）を短く出します。料金はかかりません
                $insBy = [];
                foreach (['1st', '2nd'] as $role) {
                    ($NS . 'BaganrikiResponseInspection')::$salvageWhy = [];
                    $ins = $c->inspectAiResponse($sid, $role, 0);
                    $insBy[$role] = $ins;
                    $per = [];
                    foreach ((array) ($ins['diag']['findings'] ?? []) as $fd) {
                        $per[(string) ($fd['target'] ?? '?')][(string) ($fd['code'] ?? '')] = (string) ($fd['scope'] ?? '');
                    }
                    $elig = count(array_filter((array) ($ins['normal'] ?? []), static fn($r) => (($r['eligibility'] ?? '') === 'ELIGIBLE')));
                    $this->line(sprintf('  検査 %s: %s 整え=%d件 使える馬=%d頭（うち候補になれる馬=%d頭、根拠を組み直した馬=%d頭）', $role, (string) ($ins['code'] ?? ''),
                        count((array) ($ins['tidied'] ?? [])), count((array) ($ins['normal'] ?? [])), $elig,
                        count(array_filter((array) ($ins['salvage_detail'] ?? []), static fn($x) => !empty($x['rebuilt'])))));
                    foreach (array_slice((array) ($ins['tidied'] ?? []), 0, 3) as $tn) { $this->line('    整え: ' . $tn); }
                    foreach (array_slice(($NS . 'BaganrikiResponseInspection')::$salvageWhy, 0, 4, true) as $wn => $wy) { $this->line('    組み直せない ' . $wn . '番: ' . mb_substr((string) $wy, 0, 400)); }
                    foreach (array_slice($per, 0, 3, true) as $tg => $codes) {
                        $this->line('    指摘 ' . $tg . ': ' . implode(',', array_map(static fn($k, $v) => $k . '(' . $v . ')', array_keys($codes), $codes)));
                    }
                }
                $pub = \DB::table('t_horse_odds_finder_publications')->where('snapshot_id', $sid)->orderByDesc('id')->first();
                $ans = $answer->invoke($c, \DB::table('t_horse_odds_finder_snapshots')->where('id', $sid)->first(), $pub, [], $d, $k, $b, $dy, $rc);
                $first = $ans['first'] ?? [];
                $this->line('  画面用: 状態=' . (string) ($ans['state'] ?? '') . ' 指標=' . json_encode($first['race_metrics'] ?? null, JSON_UNESCAPED_UNICODE));
                $this->line('  画面用の先頭: ' . mb_substr(str_replace("\n", ' / ', (string) ($first['analysis_text'] ?? '')), 0, 200));
                // @ANCHOR-20261110-PREDICTION-EXPECTED-SUMMARY  段階ごとの数（なる11/10）
                $sm = $this->predictionExpectedRaceSummary(\DB::table('t_horse_odds_finder_snapshots')->where('id', $sid)->first(), $insBy);
                foreach (['1st', '2nd'] as $role) {
                    $rr = $sm['roles'][$role];
                    $this->line(sprintf('  段階 %s: 返事の行 %d／根拠を書いた馬 %d／検査を通った %d／選出資格 %d／順位の採用元 %s／E判定のずれ %d帯', $role,
                        $rr['rows_returned'], $rr['rows_with_evidence'], $rr['rows_passed_inspection'], $rr['eligible'],
                        json_encode($rr['rank_source'], JSON_UNESCAPED_UNICODE), count(array_filter($rr['expected_reviews'], static fn($x) => $x['mismatch']))));
                }
                $np = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $sid)->where('kind', 'PREDICTION_NOT_PUBLISHED')->value('diagnostics');
                if ($np !== null) { $this->line('  予想を出せなかった記録: ' . mb_substr((string) $np, 0, 600)); }
                $this->line('  段階 公開: 最終候補 ' . count($sm['final_candidates']) . '頭 ／ 指標 '
                    . implode(' ', array_map(static fn($k, $v) => $k . '=' . ($v['published'] ?? 'null') . ($v['why_null'] !== 'OK' ? '(' . $v['why_null'] . ')' : ''), array_keys($sm['race_metrics']), $sm['race_metrics'])));
                $cost = 0.0;
                foreach (\DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $sid)->where('kind', 'like', '%BUDGET_SETTLE%')->get(['diagnostics']) as $e) {
                    $dj = json_decode((string) $e->diagnostics, true); $cost += (float) ($dj['amount_usd'] ?? $dj['actual_usd'] ?? 0);
                }
                $this->line(sprintf('  かかった時間: %.0f秒 ／ 料金の記録: %.4fドル', microtime(true) - $t0, $cost));
                $W::setTestNow(null);
            }
        } catch (\Throwable $e) {
            $this->error('例外: ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
        } finally {
            $W::setTestNow(null);
            ($NS . 'BaganrikiSendConfig')::$promptFileTag = null;
        }
        $this->line('');
        $this->info('==== 終わりました（記録は世代900としてDBに残しています。お客様の画面には出ません）');
    }
    /**
     * @ANCHOR-20261206-R24-YELLOW-CHECK  第24稿（黄色期待値数・強化版）としての凍結と、送る原文の準備を試します。
     *   ・この実行の中だけ、設定の置き場を一時フォルダ（本番の置き場の写し＋版だけ第24稿にした contract.json）に向け、
     *     第24稿のスイッチ（SEVEN_ITEMS_YELLOW_ENABLED）を試験用に通します。本番の contract.json・スイッチは変えません。
     *   ・AIへは送りません（費用0円）。トランザクションの中で行い、レースごとに必ず元に戻します。
     *   ・見るもの：凍結できるか／補正OPI・推定最終オッズ・補正係数・E5 の資料が入っていないか／黄色の資料（方式・件数）／
     *     1st は名前で引ける形、2nd は表の形で、元に戻すと1バイトも違わないか／送る本文の大きさ
     */
    /** @ANCHOR-20261214-BANDS621  試し（yellowTrialBegin）を第6.2.1版で行うか。値の後ろに「:bands621」を付けたときだけ true */
    public static bool $trialBands621 = false;

    private function runPredictionYellowCheckDay(string $date): void
    {
        // @ANCHOR-20261214-BANDS621  「2026-12-13:bands621」で、第6.2.1版（新しい人気帯・全頭計算）として試す
        self::$trialBands621 = false;
        if (substr($date, -9) === ':bands621') { self::$trialBands621 = true; $date = substr($date, 0, -9); }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) { $this->error('日付は 2026-12-06 の形で指定してください'); return; }
        $NS = '\\App\\Http\\Controllers\\Api\\';
        $A = $NS . 'AiController'; $T = $NS . 'BaganrikiTime'; $W = $NS . 'BaganrikiWorker'; $S = $NS . 'BaganrikiCandidateSelection';
        $YI = $NS . 'BaganrikiYellowInput'; $D = $NS . 'BaganrikiDispatch';
        // $rev = $S::TEXT_REVISION_SCORE7_YELLOW;   // 旧（〜20261214）
        $rev = self::$trialBands621 ? $S::TEXT_REVISION_BANDS621 : $S::TEXT_REVISION_SCORE7_YELLOW;
        $ver = self::$trialBands621 ? $S::VERSION_BANDS621 : $S::VERSION_SEVEN_ITEMS_YELLOW_BOUNDARY;
        $verName = self::$trialBands621 ? '第6.2.1版' : '第24稿';
        $bandsCheck = ['pair_plain' => [], 'pair_sent' => []];   // Bands621（なるさんの検査）の結果：理由 => 件数
        $tmp = ''; $made = [];
        try {
            [$tmp, $made] = self::yellowTrialBegin();
            $c = app($A);
            $prep = new \ReflectionMethod($A, 'expectedPrepare'); $prep->setAccessible(true);
            $races = \DB::table('t_horse_odds_finder_races')->where('date', $date)
                       ->orderBy('basho')->orderBy('race')->get(['kaisuu', 'basho', 'day', 'race', 'start_time']);
            $this->line("==== {$date} の全レース（" . count($races) . 'レース）で、' . $verName . 'の凍結と送る原文の準備を試します（AIへは送りません・0円・本番の設定は変えません）');
            $sum = ['races' => 0, 'freeze_ok' => 0, 'prep_ok' => ['1st' => 0, '2nd' => 0], 'ng' => [], 'horses' => 0,
                    'bytes' => ['1st' => [0, 0], '2nd' => [0, 0]], 'system' => ['1st' => 0, '2nd' => 0], 'method' => [], 'valid' => ['A' => 0, 'B' => 0, 'D' => 0],
                    'members' => ['A' => 0, 'B' => 0, 'D' => 0], 'no_median' => 0, 'rows_md5' => [], 'freeze_sec' => [], 'removed' => 0];
            foreach ($races as $r) {
                $sum['races']++;
                $st = $T::normalizeRaceStartClock((string) ($r->start_time ?? ''));
                $anchorUs = (int) $T::us($date . 'T' . $st . '+09:00');
                \DB::beginTransaction();
                $line = '';
                try {
                    self::hideGen900InTransaction(AiController::buildPredictionRaceId($date, (string) $r->kaisuu, (string) $r->basho, (string) $r->day, (int) $r->race));
                    $W::setTestNow($anchorUs + $T::INPUT_FREEZE_OFFSET_SEC * 1000000 + 3000000);
                    $tFreeze = microtime(true);
                    $f = $c->freezePredictionInput($date, (string) $r->kaisuu, (string) $r->basho, (string) $r->day, (int) $r->race, [], 'REPLAY');
                    $sum['freeze_sec'][] = round(microtime(true) - $tFreeze, 2);
                    $line = sprintf('%-20s ', (string) ($f['race_id'] ?? ($r->basho . '-' . $r->race)));
                    if (!$f['ok']) {
                        $line .= '凍結: NG ' . ($f['code'] ?? '') . ' ' . mb_substr((string) ($f['reason'] ?? ''), 0, 120);
                        $sum['ng'][] = $line;
                    } else {
                        $snap = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', $f['race_id'])->where('generation', 900)->first();
                        if ($snap === null) { throw new \RuntimeException('凍結の行がありません'); }
                        if ((string) ($snap->release_version ?? '') !== $ver) { throw new \RuntimeException('凍結の版が' . $verName . 'ではありません：' . (string) ($snap->release_version ?? '')); }
                        $in = json_decode((string) $snap->input_json_1st, true);
                        if (!is_array($in) || !is_array($in['runners'] ?? null)) { throw new \RuntimeException('凍結した入力を読めません'); }
                        if (($in['prompt_version'] ?? null) !== $ver || ($in['prompt_text_revision'] ?? null) !== $rev) { throw new \RuntimeException('入力の版が' . $verName . 'ではありません'); }
                        $YI::assertStripped($in);   // 補正OPI・推定最終オッズ・補正係数・E5 の資料が残っていたら例外
                        $y = $in['yellow_expected_v2'] ?? null;
                        if (!is_array($y) || !is_array($y['rows'] ?? null) || count($y['rows']) !== count($in['runners'])) { throw new \RuntimeException('黄色の資料（yellow_expected_v2）の頭数が出走馬と一致しません'); }
                        $sum['freeze_ok']++;
                        $sum['horses'] += count($y['rows']);
                        $sum['rows_md5'][(string) $f['race_id']] = md5(json_encode($y, JSON_UNESCAPED_UNICODE));
                        $mk = implode('/', array_map(static fn ($b) => $b . '=' . (string) ($y['method_by_band'][$b] ?? '?'), ['A', 'B', 'D']));
                        $sum['method'][$mk] = ($sum['method'][$mk] ?? 0) + 1;
                        $members = ['A' => 0, 'B' => 0, 'D' => 0];
                        if (self::$trialBands621) { $bandsCheck['freeze'][(string) $A::$bands621FreezeCheckLast] = ($bandsCheck['freeze'][(string) $A::$bands621FreezeCheckLast] ?? 0) + 1; }
                        if (self::$trialBands621) { $line .= ' 枠1st ' . json_encode($in['role_quota'] ?? null) . ' 枠2nd ' . (string) ($snap->quota_2nd ?? ''); }
                        foreach ($in['runners'] as $h) { $members[(string) ($h['band'] ?? '?')] = ($members[(string) ($h['band'] ?? '?')] ?? 0) + 1; }
                        $screenMissing = false;
                        foreach (['A', 'B', 'D'] as $b) {
                            $sum['valid'][$b] += (int) ($y['valid_counts'][$b] ?? 0); $sum['members'][$b] += (int) ($members[$b] ?? 0);
                            if (($members[$b] ?? 0) > 0 && (int) ($y['valid_counts'][$b] ?? 0) === 0) { $screenMissing = true; }
                        }
                        if ($screenMissing) { $sum['no_median']++; }
                        $au = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $snap->id)->where('kind', 'PREDICTION_EXPECTED_AUDIT')->first();
                        $aj = $au ? json_decode((string) $au->diagnostics, true) : null;
                        $removed = is_array($aj) ? (int) (($aj['yellow_removed']['source_refs'] ?? ($aj['packet']['yellow_removed']['source_refs'] ?? 0))) : 0;
                        $sum['removed'] += $removed;
                        $nAct = (int) ($in['N'] ?? 0);
                        $line .= ' 出走' . $nAct . '頭 凍結: OK 黄色 ' . json_encode($y['valid_counts']) . '／' . json_encode($members) . ($screenMissing ? '（使えない帯あり）' : '') . ' 外した値 ' . $removed;
                        $A::$testExpectedNowUs = (int) $T::us((string) $in['input_freeze_at']) + 5000000;
                        $sentJson = [];
                        foreach (['1st', '2nd'] as $role) {
                            $p = $prep->invoke(null, $snap, $role, null);
                            if (!$p['ok']) { $line .= " {$role}: NG " . mb_substr((string) $p['reason'], 0, 120); $sum['ng'][] = $line; continue; }
                            $pr = $p['prepared'];
                            if (preg_match('/estimated_opi|estimated_final|corr_rank|corr_avg|expected_v01/', (string) $pr['user_json']) === 1) { $line .= " {$role}: NG 送る本文に外したはずの項目があります"; $sum['ng'][] = $line; continue; }
                            if (strpos((string) $pr['user_json'], 'yellow_expected_v2') === false) { $line .= " {$role}: NG 送る本文に黄色の資料がありません"; $sum['ng'][] = $line; continue; }
                            $sum['prep_ok'][$role]++;
                            $sum['bytes'][$role][0] += strlen($pr['user_json']);
                            $sum['bytes'][$role][1] += strlen((string) $snap->{'input_json_' . $role});
                            $sum['system'][$role] = strlen((string) ($pr['system'] ?? $D::system($role, (string) $pr['format'])));
                            $line .= " {$role}: OK {$pr['format']}";
                            // @ANCHOR-20261214-PREPARE-TIMING
                            foreach ((array) $A::$expectedPrepareTimesLast as $tk => $tv) { $bandsCheck['prep_' . $role][$tk] = ($bandsCheck['prep_' . $role][$tk] ?? 0) + $tv; }
                            $line .= ' ' . json_encode($A::$expectedPrepareTimesLast);
                            $sentJson[$role] = (string) $pr['user_json'];
                        }
                        // @ANCHOR-20261214-BANDS621  なるさんの検査（Bands621::checkFrozenPair）に、凍結した入力（そのまま）と、AIへ送る形（圧縮後）をかけてみる。結果は数えるだけ（合否には入れない）
                        if (self::$trialBands621 && class_exists('\\App\\Support\\Baganriki\\Bands621')) {
                            $B6 = '\\App\\Support\\Baganriki\\Bands621';
                            $try = static function (callable $f): string { try { $f(); return 'OK'; } catch (\Throwable $e) { return mb_substr($e->getMessage(), 0, 80); } };
                            $plain1 = $in; $plain2 = json_decode((string) $snap->input_json_2nd, true);
                            $r1 = $try(static fn () => $B6::checkFrozenPair($plain1, (array) $plain2, true));
                            $bandsCheck['pair_plain'][$r1] = ($bandsCheck['pair_plain'][$r1] ?? 0) + 1;
                            if (isset($sentJson['1st'], $sentJson['2nd'])) {
                                $s1 = json_decode($sentJson['1st'], true); $s2 = json_decode($sentJson['2nd'], true);
                                $r2 = $try(static fn () => $B6::checkFrozenPair((array) $s1, (array) $s2, true));
                                $bandsCheck['pair_sent'][$r2] = ($bandsCheck['pair_sent'][$r2] ?? 0) + 1;
                                $line .= ' なる検査 そのまま:' . $r1 . ' 送る形:' . $r2;
                            }
                        }
                        $A::$testExpectedNowUs = null;
                    }
                } catch (\Throwable $e) {
                    $line .= ' 例外: ' . mb_substr($e->getMessage(), 0, 160) . ' @' . basename($e->getFile()) . ':' . $e->getLine();
                    $sum['ng'][] = $line;
                } finally {
                    \DB::rollBack();
                    $A::$testExpectedNowUs = null;
                    $W::setTestNow(null);
                }
                $this->line($line);
            }
            $this->line('');
            $this->line('==== まとめ（' . $verName . '）');
            foreach (['1st', '2nd'] as $prepRole) { if (isset($bandsCheck['prep_' . $prepRole])) { $this->line('  送信の準備の秒数の合計（' . $prepRole . '）：' . json_encode($bandsCheck['prep_' . $prepRole])); } }
            if (self::$trialBands621) { $this->line('  なるさんの検査（Bands621::checkFrozenPair・結果＝レース数）　凍結した入力そのまま ' . json_encode($bandsCheck['pair_plain'], JSON_UNESCAPED_UNICODE) . '　AIへ送る形 ' . json_encode($bandsCheck['pair_sent'], JSON_UNESCAPED_UNICODE) . '　凍結のときの検査（黄色の入力も） ' . json_encode($bandsCheck['freeze'] ?? [], JSON_UNESCAPED_UNICODE)); }
            $this->line("  レース数 {$sum['races']} ／ 凍結できた {$sum['freeze_ok']} ／ 1stの準備OK {$sum['prep_ok']['1st']} ／ 2ndの準備OK {$sum['prep_ok']['2nd']}");
            foreach (['1st', '2nd'] as $role) {
                [$w, $o] = $sum['bytes'][$role];
                $this->line(sprintf('  %s：送る本文の合計 %d バイト（元 %d バイト、%.1f%%）／指示文 %d バイト（1レースごとに付く）', $role, $w, $o, $o > 0 ? $w * 100 / $o : 0, $sum['system'][$role]));
            }
            $this->line('  黄色の資料の照合値（全レース） ' . md5(json_encode($sum['rows_md5'])) . '　レース数 ' . count($sum['rows_md5']) . '　頭数 ' . $sum['horses']);
            $this->line('  黄色の方式（レース数） ' . json_encode($sum['method'], JSON_UNESCAPED_UNICODE));
            $this->line('  黄色が使える頭数／その帯の頭数　A ' . $sum['valid']['A'] . '/' . $sum['members']['A'] . '　B ' . $sum['valid']['B'] . '/' . $sum['members']['B'] . '　D ' . $sum['valid']['D'] . '/' . $sum['members']['D'] . '　使えない帯があったレース ' . $sum['no_median']);
            $this->line('  入力から外した値（補正OPI・推定最終オッズ・補正係数）の合計 ' . $sum['removed'] . ' 個');
            $fs = $sum['freeze_sec'];
            $this->line('  凍結1回の秒数 1レース目 ' . ($fs[0] ?? '-') . '秒／2レース目以降の平均 ' . (count($fs) > 1 ? round(array_sum(array_slice($fs, 1)) / (count($fs) - 1), 2) : '-') . '秒　PHPのメモリの最大 ' . (int) round(memory_get_peak_usage(true) / 1048576) . 'MB');
            $allOk = $sum['races'] > 0 && $sum['ng'] === [] && $sum['freeze_ok'] === $sum['races'] && $sum['prep_ok']['1st'] === $sum['races'] && $sum['prep_ok']['2nd'] === $sum['races'];
            if ($allOk) { $this->info('==== 結果: すべてOK（' . $verName . '・対象 ' . $sum['races'] . 'レース。DBはレースごとに元に戻しました。本番の設定は変えていません）'); }
            else {
                $this->error('==== 結果: 不合格（' . $verName . '・対象 ' . $sum['races'] . 'レース・NG ' . count($sum['ng']) . '件。DBはレースごとに元に戻しました。本番の設定は変えていません）');
                foreach ($sum['ng'] as $n) { $this->line('  ' . $n); }
            }
        } catch (\Throwable $e) {
            $this->error('第24稿の確認を始められませんでした：' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
        } finally {
            self::yellowTrialEnd($tmp, $made);
            self::$trialBands621 = false;
        }
    }
    /**
     * @ANCHOR-20261206-R24-YELLOW-CHECK  第24稿の試し用：この実行の中だけ、設定の置き場を一時フォルダに向け、第24稿のスイッチを試験用に通す。
     *   一時フォルダ＝本番の置き場の写し＋版だけ第24稿にした contract.json。本番の置き場・contract.json・スイッチは変えない。
     * @return array [一時フォルダ, この実行で作ったファイルの一覧]（yellowTrialEnd に渡して片付ける）
     */
    private static function yellowTrialBegin(): array
    {
        $NS = '\\App\\Http\\Controllers\\Api\\';
        $S = $NS . 'BaganrikiCandidateSelection'; $D = $NS . 'BaganrikiDispatch';
        $src = rtrim(storage_path('app/baganriki/prompts/expected'), '/');
        // $rev = $S::TEXT_REVISION_SCORE7_YELLOW;   // 旧（〜20261214）
        // @ANCHOR-20261214-BANDS621  $trialBands621 のときは、第6.2.1版の版・設定・本文で試す
        $rev = self::$trialBands621 ? $S::TEXT_REVISION_BANDS621 : $S::TEXT_REVISION_SCORE7_YELLOW;
        $trialVersion = self::$trialBands621 ? $S::VERSION_BANDS621 : $S::VERSION_SEVEN_ITEMS_YELLOW_BOUNDARY;
        $trialSchema = self::$trialBands621 ? $S::SCHEMA_BANDS621 : $S::SCHEMA_SEVEN_ITEMS_YELLOW_BOUNDARY;
        $tmp = rtrim(sys_get_temp_dir(), '/') . '/baganriki_yellow_check_' . getmypid();
        $made = [];
        $put = static function (string $rel, string $body) use ($tmp, &$made): void {
            $path = $tmp . '/' . $rel;
            if (!is_dir(dirname($path))) { mkdir(dirname($path), 0700, true); }
            file_put_contents($path, $body); $made[] = $path;
        };
        try {
            $contract = json_decode((string) file_get_contents($src . '/config/contract.json'), true, 512, JSON_THROW_ON_ERROR);
            $p1 = (string) file_get_contents($src . '/prompts/versions/' . $rev . '/prompt_1st.txt');
            $p2 = (string) file_get_contents($src . '/prompts/versions/' . $rev . '/prompt_2nd.txt');
            if ($p1 === '' || $p2 === '') { throw new \RuntimeException('第24稿の指示文がありません（prompts/versions/' . $rev . '）'); }
            // $contract['prompt_version'] = $S::VERSION_SEVEN_ITEMS_YELLOW_BOUNDARY;
            // $contract['schema_version'] = $S::SCHEMA_SEVEN_ITEMS_YELLOW_BOUNDARY;   // 旧（〜20261214）
            // 本番で今使っている本文版は「過去の本文版」に足す（その版で凍結済みのレースを読めるように。本文は versions/ にある前提）
            $curRev = (string) ($contract['active_text_revision'] ?? '');
            if ($curRev !== '' && $curRev !== $rev && is_file($src . '/prompts/versions/' . $curRev . '/prompt_1st.txt')) { $contract['archived_text_revisions'][$curRev] = $contract['system_file_sha256']; }
            $contract['prompt_version'] = $trialVersion;
            $contract['schema_version'] = $trialSchema;
            $contract['active_text_revision'] = $rev;
            $contract['system_file_sha256'] = ['prompt_1st.txt' => hash('sha256', $p1), 'prompt_2nd.txt' => hash('sha256', $p2)];
            $put('config/contract.json', json_encode($contract, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $put('prompts/prompt_1st.txt', $p1); $put('prompts/prompt_2nd.txt', $p2);
            foreach (['output_schema.json', 'recovery_schema.json', 'input_schema.json'] as $f) {
                $put('schemas/score7_yellow_v2/' . $f, (string) file_get_contents($src . '/schemas/score7_yellow_v2/' . $f));
            }
            // 古い本文版（保存済みの予想の再現用）と、そのほかの定義は、本番の置き場のものをそのまま写す
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                $rel = ltrim(substr((string) $file->getPathname(), strlen($src)), '/');
                if (!$file->isFile() || is_file($tmp . '/' . $rel) || substr($rel, -9) === '.DS_Store') { continue; }
                $put($rel, (string) file_get_contents((string) $file->getPathname()));
            }
            foreach (['BAGANRIKI_PREDICTION_EXPECTED' => '1', 'BAGANRIKI_PREDICTION_EXPECTED_DIR' => $tmp] as $k => $v) { putenv("{$k}={$v}"); $_ENV[$k] = $v; $_SERVER[$k] = $v; }
            $S::$allowUnfinishedVersions = true;
            if ($S::activeVersion() !== $trialVersion || $D::activeRevision() !== $rev) {
                throw new \RuntimeException('この実行の中で第24稿の設定に切り替えられませんでした（先に本番の設定が読まれています）');
            }
        } catch (\Throwable $e) {
            self::yellowTrialEnd($tmp, $made);
            throw $e;
        }
        return [$tmp, $made];
    }

    /** この実行で作った一時ファイルだけを消します（本番の置き場には触りません） */
    private static function yellowTrialEnd(string $tmp, array $made): void
    {
        ('\\App\\Http\\Controllers\\Api\\BaganrikiCandidateSelection')::$allowUnfinishedVersions = null;
        foreach (array_reverse($made) as $path) { @unlink($path); }
        if ($tmp !== '' && is_dir($tmp)) {
            $dirs = [];
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $d) { if ($d->isDir()) { $dirs[] = (string) $d->getPathname(); } }
            foreach ($dirs as $d) { @rmdir($d); }
            @rmdir($tmp);
        }
    }

    /**
     * @ANCHOR-20261214-RECOVERY-TRIAL  【0円・保存しない】復旧の形（修正版48 の recovery_schema）を、サーバーの検査を通った行から組み立てて、検査にかける試し
     *   値：日付:bands621[:shadow=名前][:owneritem][:gaprule]　（例 2026-12-13:bands621）
     *   ・対象：その日の第6.2.1版の試験（世代900）の凍結と、保存済みの返事（:shadow=名前 のときは 1st だけ控えの試験の返事）
     *   ・馬の行：検査の後に残った行（normal_kept）から公開用の2欄を除いた18欄。行が無い馬は「未確認」の置き行（評価は足さない）
     *   ・基礎順位（base_ranks）：その帯の適格馬が全頭7項目そろい → 得点順（決まりどおり）。そろわない → AI の根拠順位（evidence_band_ranks）が適格馬を全部含むときだけそれを使う。含まないときは null（未解決）
     *   ・かける検査：スキーマ（recovery）と、なるさんの checkRecovery（requireFull=true・言葉を読み替えた写し）。DB・本番の設定は変えない
     *   ・通った数は「復旧の形として検査を通った数」。通常の形へ戻した後の checkReply・統合はまだ（次の段）
     */
    private function runPredictionRecoveryTrial(string $arg): void
    {
        $shadow = ''; $owner = false; $gapRule = false;
        if (preg_match('/^(.*):gaprule$/', $arg, $gm) === 1) { $arg = $gm[1]; $gapRule = true; }
        if (preg_match('/^(.*):owneritem$/', $arg, $om) === 1) { $arg = $om[1]; $owner = true; }
        if (preg_match('/^(.*):shadow=([A-Za-z0-9_]+)$/', $arg, $sm) === 1) { $arg = $sm[1]; $shadow = $sm[2]; }
        if (preg_match('/^(\d{4}-\d{2}-\d{2}):bands621$/', $arg, $m) !== 1) { $this->error('値は 2026-12-13:bands621[:shadow=名前][:owneritem] の形で指定してください'); return; }
        $date = $m[1];
        $NS = '\\App\\Http\\Controllers\\Api\\';
        $A = $NS . 'AiController'; $S = $NS . 'BaganrikiCandidateSelection'; $SE = $NS . 'BaganrikiSourceEvidence';
        self::$trialBands621 = true;
        $tmp = ''; $made = [];
        try {
            [$tmp, $made] = self::yellowTrialBegin();
            if ($owner) { $SE::$refOwnerPerItem = true; }
            $c = app($A);
            $A::$validationSaveOff = true;
            $fams = ['ability', 'market', 'gap', 'win_place', 'similar_value'];
            $fields = ['horse_no', 'band', 'tier', 'eligibility', 'family_review', 'evidence', 'counterevidence', 'scores', 'score_evidence', 'score_status', 'total_score', 'observed_sum', 'observed_cap', 'rank_basis', 'rank_reason', 'evidence_rank_evidence_ids', 'evidence_rank_reason', 'explanation'];
            $this->line('==== 復旧の形の試し：' . $date . '（第6.2.1版・世代900' . ($shadow !== '' ? '・1st は控えの試験 ' . $shadow : '') . ($owner ? '・持ち主違いは項目だけの扱い' : '') . '。0円・保存しない）');
            $sum = []; $sumLink = []; $sumWhy = []; $sumGap = [];
            foreach (\DB::table('t_horse_odds_finder_snapshots')->where('race_id', 'like', str_replace('-', '', $date) . '-%')->where('generation', 900)
                ->where('release_version', 'like', '%bands621%')->orderBy('id')->get() as $snap) {
                foreach (['1st', '2nd'] as $role) {
                    $label = (string) $snap->race_id . ' ' . $role;
                    try {
                        $types = null;
                        $in = \App\Http\Controllers\Api\BaganrikiFrozenInput::forInspection($snap, $role, $types);
                        $att = \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $snap->id)->where('role', $role)->where('attempt_no', 0)->where('status', 'RECEIVED')->first();
                        if ($att === null) { $this->line('  ' . $label . ': 保存済みの返事なし'); continue; }
                        $raw = (string) $att->raw_response; $hash = (string) $att->response_hash; $useShadow = ($shadow !== '' && $role === '1st');
                        if ($useShadow) {
                            $sf = storage_path('app/baganriki/bands621_shadow/' . $shadow . '/' . (string) $snap->race_id . '.json');
                            if (!is_file($sf)) { $this->line('  ' . $label . ': 控えの返事なし'); continue; }
                            $raw = (string) (json_decode((string) file_get_contents($sf), true)['raw'] ?? ''); $hash = hash('sha256', $raw);
                        }
                        $kept = [];
                        if ($useShadow) { $dry = $c->dryInspectResult((int) $snap->id, $role, $raw); $kept = is_array($dry['normal_kept'] ?? null) ? $dry['normal_kept'] : []; }
                        else { $acc = $c->acceptedHorsesOf((int) $snap->id, $role); $kept = is_array($acc['merged'] ?? null) ? $acc['merged'] : []; }
                        $reply = (preg_match('/<<<BAGANRIKI_V041_R8_BEGIN>>>(.*)<<<BAGANRIKI_V041_R8_END>>>/s', $raw, $mm) === 1) ? json_decode(trim($mm[1]), true) : null;
                        $caps = $S::scoreCaps();
                        $horses = []; $placeholders = []; $elig = ['A' => [], 'B' => [], 'D' => []]; $rowSources = [];
                        $linkOk = []; $linkNg = []; $linkWhy = [];
                        // 断層の決まり用：馬ごとに「本人が上側の固定隣接ペア（6分前）の W・P の参照」。両方とも有効で2未満のものだけ
                        $gapFixed = []; $gapPairOf = [];
                        if ($gapRule) {
                            $rankOf = []; foreach ((array) $in['runners'] as $r1) { $rankOf[(int) $r1['win_rank']] = (int) $r1['horse_no']; }
                            $numOf = static fn($v) => (is_object($v) && method_exists($v, 'decimal')) ? (float) $v->decimal() : (is_numeric($v) ? (float) $v : null);
                            foreach ($rankOf as $rk1 => $up) {
                                $dn = $rankOf[$rk1 + 1] ?? null; if ($dn === null) { continue; }
                                $w = null; $pp = null;
                                foreach ((array) $in['source_registry'] as $rid => $re) {
                                    if (($re['scope'] ?? null) !== 'PAIR' || ($re['slot_offset'] ?? null) !== 6 || (array) ($re['horse_nos'] ?? []) !== [$up, $dn]) { continue; }
                                    $val = $numOf($re['value'] ?? null); if ($val === null || $val <= 0) { continue; }
                                    if (($re['field'] ?? null) === 'fixed_gap_win_ratio') { $w = [(string) $rid, $val]; }
                                    if (($re['field'] ?? null) === 'fixed_gap_place_ratio') { $pp = [(string) $rid, $val]; }
                                }
                                if ($w !== null && $pp !== null && $w[1] < 2 && $pp[1] < 2) { $gapPairOf[$up] = [$w[0], $pp[0]]; }
                            }
                        }
                        foreach ((array) $in['runners'] as $r0) {
                            $n = (int) $r0['horse_no']; $band = (string) $r0['band'];
                            if (is_array($kept[$n] ?? null)) {
                                $row = [];
                                foreach ($fields as $fk) { if (array_key_exists($fk, $kept[$n])) { $row[$fk] = $kept[$n][$fk]; } }
                                $rowSources[(string) $n] = [$hash];
                                // @ANCHOR-20261214-RECOVERY-GAP-RULE  なる 12/14 指示書 2-3 のとおり：本人が上側の、同じ固定隣接ペアの W・P が両方とも有効で2未満のときだけ、断層は「支持なし」・H3＝0 と確かめられる。
                                //   片方が不明・2以上・最下位（下の馬がいない）は直さない。直した行は数えて表示する（:gaprule を付けたときだけ）
                                if ($gapRule && isset($gapPairOf[$n]) && is_array($row['family_review']['gap'] ?? null) && array_key_exists('H3', (array) ($row['scores'] ?? []))) {
                                    [$wRef, $pRef] = $gapPairOf[$n];
                                    $gst = $row['family_review']['gap']['status'] ?? null; $h3 = $row['scores']['H3'];
                                    $hasGapEvidence = false;
                                    foreach ((array) ($row['evidence'] ?? []) as $ev0) { if (is_array($ev0) && ($ev0['family'] ?? null) === 'gap') { $hasGapEvidence = true; } }
                                    if ($gst === 'NO_SUPPORT' && !$hasGapEvidence) {
                                        $kindFix = $h3 === 0 ? '参照をW・Pの両方にそろえた（点は0のまま）' : ($h3 === null ? '空欄だった点を0にした' : '0でなかった点（' . $h3 . '）を0にした');
                                        $row['scores']['H3'] = 0;
                                        $row['score_evidence']['H3'] = ['source_refs' => [$wRef, $pRef], 'reason' => '同じ固定隣接ペアの単勝比・複勝比がどちらも2未満のため断層なし'];
                                        $row['family_review']['gap'] = ['status' => 'NO_SUPPORT', 'source_refs' => [$wRef, $pRef], 'evidence_ids' => [], 'reason' => '同じ固定隣接ペアの単勝比・複勝比がどちらも2未満のため断層の支持なし'];
                                        $sumK = 0; $capK = 0; $allK = true;
                                        foreach ($caps as $ck => $cv) { $pv = $row['scores'][$ck] ?? null; if (is_int($pv)) { $sumK += $pv; $capK += (int) $cv; } else { $allK = false; } }
                                        $row['observed_sum'] = $sumK; $row['observed_cap'] = $capK; $row['score_status'] = $allK ? 'complete' : 'partial'; $row['total_score'] = $allK ? $sumK : null;
                                        $gapFixed[$kindFix] = ($gapFixed[$kindFix] ?? 0) + 1;
                                    } elseif ($gst === 'SUPPORTED' || $hasGapEvidence) { $gapFixed['直さない：W・Pとも2未満なのに断層の支持ありと書いている（AIの再評価が要る）'] = ($gapFixed['直さない：W・Pとも2未満なのに断層の支持ありと書いている（AIの再評価が要る）'] ?? 0) + 1; }
                                }
                            } else {
                                // 行が無い馬：評価を足さず「未確認」の置き行にする
                                $fr = []; foreach ($fams as $f0) { $fr[$f0] = ['status' => 'DATA_MISSING', 'source_refs' => [], 'evidence_ids' => [], 'reason' => '回答に行が無く未確認']; }
                                $sc = []; $se = []; foreach ($caps as $ck => $cv) { $sc[$ck] = null; $se[$ck] = ['source_refs' => [], 'reason' => '回答に行が無く未算出']; }
                                $row = ['horse_no' => $n, 'band' => $band, 'tier' => 'UNVERIFIED', 'eligibility' => 'UNVERIFIED', 'family_review' => $fr, 'evidence' => [], 'counterevidence' => [],
                                    'scores' => $sc, 'score_evidence' => $se, 'score_status' => 'partial', 'total_score' => null, 'observed_sum' => 0, 'observed_cap' => 0, 'rank_basis' => ($band === 'REF' ? 'NOT_RANKED' : 'EVIDENCE'),
                                    'rank_reason' => '回答に行が無く順位なし', 'evidence_rank_evidence_ids' => [], 'evidence_rank_reason' => '回答に行が無く根拠順位なし', 'explanation' => '回答に行が無く未確認'];
                                $placeholders[] = $n; $rowSources[(string) $n] = [];
                            }
                            $horses[] = $row;
                            if (($row['eligibility'] ?? null) === 'ELIGIBLE' && isset($elig[$band])) { $elig[$band][$n] = $row; }
                            // 系統の状態と点のつながり（修正版48 checkFamilyScores と同じ決まり）を、馬ごとに全部調べる（最初の1つで止めない）
                            $viol = [];
                            foreach (['ability' => 'H1', 'market' => 'H2', 'gap' => 'H3', 'win_place' => 'H5'] as $fn => $sk) {
                                $stt = $row['family_review'][$fn]['status'] ?? null; $pt = $row['scores'][$sk] ?? null;
                                if ($stt === 'DATA_MISSING' && $pt !== null) { $viol[] = $sk . '：系統は資料なしなのに点がある'; }
                                elseif ($stt !== 'DATA_MISSING' && $pt === null) { $viol[] = $sk . '：系統は' . ($stt === 'SUPPORTED' ? '支持あり' : '支持なし') . 'なのに点が空欄'; }
                                elseif ($stt === 'NO_SUPPORT' && $pt !== 0) { $viol[] = $sk . '：系統は支持なしなのに点が0でない'; }
                            }
                            if (($row['scores']['H1'] ?? null) === null && ($row['scores']['V2'] ?? null) !== null) { $viol[] = 'V2：H1 が空欄なのに点がある'; }
                            if (($row['scores']['H4'] ?? null) !== null) {
                                if (($row['family_review']['similar_value']['status'] ?? null) === 'DATA_MISSING') { $viol[] = 'H4：点があるのに類似の系統は資料なし'; }
                                if (($row['scores']['V5'] ?? null) === null) { $viol[] = 'H4：点があるのに V5 が空欄'; }
                            }
                            $rowKind = in_array($n, $placeholders, true) ? '置き行' : (string) ($row['eligibility'] ?? '?');
                            if ($viol === []) { $linkOk[$rowKind] = ($linkOk[$rowKind] ?? 0) + 1; }
                            else { $linkNg[$rowKind] = ($linkNg[$rowKind] ?? 0) + 1; foreach ($viol as $vv) { $linkWhy[$vv] = ($linkWhy[$vv] ?? 0) + 1; } }
                        }
                        $base = []; $rankSrc = []; $how = [];
                        foreach (['A', 'B', 'D'] as $b) {
                            $set = $elig[$b];
                            if ($set === []) { $base[$b] = []; $rankSrc[$b] = null; $how[$b] = '適格なし'; continue; }
                            $order = $S::scoreOrder(array_values($set));
                            if (is_array($order)) { $base[$b] = array_values($order); $rankSrc[$b] = null; $how[$b] = '得点順'; $basisWant = 'SCORE'; }
                            else {
                                $decl = is_array($reply['evidence_band_ranks'][$b] ?? null) ? array_values(array_filter($reply['evidence_band_ranks'][$b], static fn($x) => is_int($x) && isset($set[$x]))) : [];
                                if (count($decl) === count($set) && count(array_unique($decl)) === count($decl)) { $base[$b] = $decl; $rankSrc[$b] = $hash; $how[$b] = 'AIの根拠順'; }
                                else { $base[$b] = null; $rankSrc[$b] = null; $how[$b] = '未解決（根拠順位が適格馬をそろえていない）'; }
                                $basisWant = 'EVIDENCE';
                            }
                            // 帯の決め方は決まりどおりにそろえる（全頭そろえば SCORE、そろわなければ EVIDENCE）
                            foreach ($horses as $hi => $hr) { if (($hr['band'] ?? null) === $b && ($hr['eligibility'] ?? null) === 'ELIGIBLE') { $horses[$hi]['rank_basis'] = $basisWant; } }
                        }
                        $doc = ['schema_version' => $in['schema_version'], 'prompt_version' => $in['prompt_version'], 'race_id' => $in['race_id'], 'snapshot_hash' => $in['snapshot_hash'], 'ai_role' => $role,
                            'horses' => $horses, 'base_ranks' => $base, 'row_sources' => (object) $rowSources, 'rank_sources' => $rankSrc];
                        $json = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
                        $schema = 'OK';
                        try { $parsed = \App\Http\Controllers\Api\BaganrikiJson::decode($json); if (!($parsed['ok'] ?? false)) { $schema = '読めない'; } else { \App\Http\Controllers\Api\BaganrikiOutputSchema::validate('recovery', $parsed['value'], $parsed['map']); } }
                        catch (\Throwable $e) { $schema = mb_substr($e->getMessage(), 0, 90); }
                        $naru = 'OK';
                        try { \App\Support\Baganriki\Bands621::checkRecovery($A::bands621CheckerView((array) $in), json_decode($json, true), true); }
                        catch (\Throwable $e) { $naru = mb_substr($e->getMessage(), 0, 70) . ' @' . $e->getLine(); }
                        $nElig = count($elig['A']) + count($elig['B']) + count($elig['D']);
                        $this->line(sprintf('  %s: 馬 %d頭（適格 %d・置き行 %d）／基礎順位 A=%s B=%s D=%s／スキーマ %s／checkRecovery %s', $label, count($horses), $nElig, count($placeholders), $how['A'], $how['B'], $how['D'], $schema, $naru));
                        $key = $role . ($useShadow ? '（控え）' : '');
                        arsort($linkWhy);
                        if ($gapRule) { $this->line('      断層の決まりで直した行：' . json_encode($gapFixed, JSON_UNESCAPED_UNICODE) . '（W・Pとも2未満の上側の馬 ' . count($gapPairOf) . '頭）'); foreach ($gapFixed as $gk => $gv) { $sumGap[$key][$gk] = ($sumGap[$key][$gk] ?? 0) + $gv; } }
                        $this->line('      状態と点のつながり：合う行 ' . json_encode($linkOk, JSON_UNESCAPED_UNICODE) . '／合わない行 ' . json_encode($linkNg, JSON_UNESCAPED_UNICODE) . '／理由（行数）' . json_encode($linkWhy, JSON_UNESCAPED_UNICODE));
                        foreach ($linkOk as $lk => $lv) { $sumLink[$key]['合う'][$lk] = ($sumLink[$key]['合う'][$lk] ?? 0) + $lv; }
                        foreach ($linkNg as $lk => $lv) { $sumLink[$key]['合わない'][$lk] = ($sumLink[$key]['合わない'][$lk] ?? 0) + $lv; }
                        foreach ($linkWhy as $lk => $lv) { $sumWhy[$key][$lk] = ($sumWhy[$key][$lk] ?? 0) + $lv; }
                        $sum[$key]['スキーマ ' . ($schema === 'OK' ? 'OK' : 'NG')] = ($sum[$key]['スキーマ ' . ($schema === 'OK' ? 'OK' : 'NG')] ?? 0) + 1;
                        $nk = 'checkRecovery ' . preg_replace('/ @\d+$/', '', $naru);
                        $sum[$key][$nk] = ($sum[$key][$nk] ?? 0) + 1;
                    } catch (\Throwable $e) {
                        $this->line('  ' . $label . ': 組み立てで例外 ' . mb_substr($e->getMessage(), 0, 160) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
                        $sum[$role]['組み立てで例外'] = ($sum[$role]['組み立てで例外'] ?? 0) + 1;
                    }
                }
            }
            $this->line('==== まとめ（役：結果＝件数）：' . json_encode($sum, JSON_UNESCAPED_UNICODE));
            if ($gapRule) { $this->line('==== 断層の決まりで直した行（役：直し方＝行数）：' . json_encode($sumGap, JSON_UNESCAPED_UNICODE)); }
            $this->line('==== 状態と点のつながり（役：合う・合わない＝行数）：' . json_encode($sumLink, JSON_UNESCAPED_UNICODE));
            foreach ($sumWhy as $wk => $wv) { arsort($wv); $this->line('==== 合わない理由 ' . $wk . '（理由＝行数。1行に複数あり）：' . json_encode($wv, JSON_UNESCAPED_UNICODE)); }
        } catch (\Throwable $e) {
            $this->error('例外: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
        } finally {
            $A::$validationSaveOff = false;
            $SE::$refOwnerPerItem = false;
            self::yellowTrialEnd($tmp, $made);
            self::$trialBands621 = false;
        }
    }

    /**
     * @ANCHOR-20261217-SIMILAR-WHY  なる 12/17：類似成績の新条件（率と正の母数の組）の試験。0円・読むだけ
     *   ・新条件の前と後で、役ごとの採否・残った行・適格が変わったレースと、増えた馬の「前は外された理由」を出す
     *   ・凍結資料の類似成績を馬ごとに分ける：組あり（母数が正）・母数0だけ・率だけ／母数だけ・資料なし。率0％で母数が正の数も数える
     *   ・AIが類似の系統を「支持あり」（別の有効な支持）と書いて検査を通った行の数
     */
    private function runPredictionSimilarWhy(string $arg): void
    {
        $dates = array_values(array_filter(array_map('trim', explode(',', $arg))));
        $NS = '\\App\\Http\\Controllers\\Api\\';
        $A = $NS . 'AiController'; $I = $NS . 'BaganrikiResponseInspection';
        $c = app($A); $keep = $I::$similarRequirePositiveSample;
        $A::$validationSaveOff = true;
        $num = static fn($v) => (is_object($v) && method_exists($v, 'decimal')) ? (float) $v->decimal() : (is_numeric($v) ? (float) $v : null);
        $kind = []; $supported = ['前' => 0, '後' => 0]; $changed = 0;
        $this->line('==== 類似成績の新条件の試験（' . implode('・', $dates) . '・本番の答え 世代0・0円）');
        try {
            foreach ($dates as $date) {
                foreach (\DB::table('t_horse_odds_finder_snapshots')->where('race_id', 'like', str_replace('-', '', $date) . '-%')->where('generation', 0)->orderBy('race_id')->get() as $snap) {
                    foreach (['1st', '2nd'] as $role) {
                        $types = null;
                        $in = \App\Http\Controllers\Api\BaganrikiFrozenInput::forInspection($snap, $role, $types);
                        if ($role === '2nd') {
                            foreach ((array) ($in['runners'] ?? []) as $r0) {
                                $n = (int) $r0['horse_no']; $pairs = [];
                                foreach ((array) ($in['source_registry'] ?? []) as $id => $e) {
                                    $name = (string) $id;
                                    if (!str_starts_with($name, 'similar_') || ($e['scope'] ?? '') !== 'COHORT' || !in_array($n, (array) ($e['applicable_horse_nos'] ?? []), true) || ($e['value'] ?? null) === null) { continue; }
                                    if (str_ends_with($name, '_top3_rate')) { $pairs[substr($name, 0, -10)]['rate'] = $num($e['value']); }
                                    if (str_ends_with($name, '_sample_count')) { $pairs[substr($name, 0, -13)]['count'] = $num($e['value']); }
                                }
                                $k = '資料なし';
                                foreach ($pairs as $pr) {
                                    if (isset($pr['rate'], $pr['count']) && $pr['count'] > 0) { $k = '組あり（母数が正）'; if ($pr['rate'] == 0.0) { $kind['うち率0％・母数が正'] = ($kind['うち率0％・母数が正'] ?? 0) + 1; } break; }
                                    if (isset($pr['count']) && $pr['count'] == 0.0) { $k = '母数0だけ'; }
                                    elseif ($k === '資料なし') { $k = '率だけ／母数だけ'; }
                                }
                                $kind[$k] = ($kind[$k] ?? 0) + 1;
                            }
                        }
                        $res = [];
                        foreach (['前' => false, '後' => true] as $lb => $on) {
                            $I::$similarRequirePositiveSample = $on; $I::$salvageWhy = [];
                            try { $acc = $c->acceptedHorsesOf((int) $snap->id, $role); } catch (\Throwable $e) { $acc = ['code' => '例外 ' . mb_substr($e->getMessage(), 0, 50), 'merged' => []]; }
                            $m = is_array($acc['merged'] ?? null) ? $acc['merged'] : [];
                            $el = []; foreach ($m as $n => $h) { if (is_array($h) && ($h['eligibility'] ?? null) === 'ELIGIBLE') { $el[] = (int) $n; } if (is_array($h) && ($h['family_review']['similar_value']['status'] ?? null) === 'SUPPORTED') { $supported[$lb]++; } }
                            sort($el);
                            $res[$lb] = ['code' => (string) ($acc['code'] ?? '?'), 'ok' => (bool) ($acc['ok'] ?? false), 'rows' => array_map('intval', array_keys($m)), 'elig' => $el, 'why' => $I::$salvageWhy];
                        }
                        if ($res['前']['rows'] !== $res['後']['rows'] || $res['前']['elig'] !== $res['後']['elig'] || $res['前']['code'] !== $res['後']['code']) {
                            $changed++;
                            $plus = array_values(array_diff($res['後']['rows'], $res['前']['rows']));
                            $this->line(sprintf('  %s %s：前 %s（行 %d・適格 %d）→ 後 %s（行 %d・適格 %d）・増えた行 %s', $snap->race_id, $role,
                                $res['前']['code'], count($res['前']['rows']), count($res['前']['elig']), $res['後']['code'], count($res['後']['rows']), count($res['後']['elig']), json_encode($plus)));
                            foreach (array_slice($plus, 0, 5) as $n) { $this->line('      ' . $n . '番の前の外された理由：' . mb_substr((string) ($res['前']['why'][$n] ?? '（記録なし）'), 0, 220)); }
                        }
                    }
                }
            }
            $this->line('==== 役の結果が変わった数：' . $changed);
            $this->line('==== 凍結資料の類似成績（2nd の入力・馬ごと）：' . json_encode($kind, JSON_UNESCAPED_UNICODE));
            $this->line('==== 類似の系統が「支持あり」で検査を通った行（別の有効な支持・新条件では書き換えない）：' . json_encode($supported, JSON_UNESCAPED_UNICODE));
        } finally {
            $I::$similarRequirePositiveSample = $keep; $A::$validationSaveOff = false;
        }
    }

    /**
     * @ANCHOR-20261217-WEEKEND-JUDGE  なる 12/17「技術面の完成判定」の5項目を、記録から数える（0円・AIへは送らない・DBは読むだけ）
     *   値：日付をカンマでつなぐ（例 2026-12-19,2026-12-20）
     *   ①公開馬の採点・選出根拠を凍結資料と照合できない（参照が凍結入力に無い）／②誤った根拠（他馬の参照・事実の値が凍結資料と違う）
     *   ③参考馬（17・18番人気）・公開時点で取消済みの馬の選出／④障害による未公開／⑤発走3分前までの初回公開（分母＝その日の全レース）
     *   ①②は、公開した馬の行（サーバーの検査を通って選出に使われた行）の根拠・点の参照を、凍結入力の資料と1つずつ照合する
     *   段階の時刻（入力確定・送信・返事・役の確定・初回公開・取消の反映・再公開）は監査の記録（audit_events）から出す
     */
    private function runPredictionWeekendJudge(string $arg): void
    {
        $dates = array_values(array_filter(array_map('trim', explode(',', $arg))));
        foreach ($dates as $d) { if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) !== 1) { $this->error('日付は 2026-12-19,2026-12-20 の形で'); return; } }
        $A = \App\Http\Controllers\Api\AiController::class;
        $c = app($A);
        $A::$validationSaveOff = true;
        $num = static fn($v) => (is_object($v) && method_exists($v, 'decimal')) ? (string) $v->decimal() : (is_scalar($v) ? (string) $v : json_encode($v));
        $applies = static function (array $e, int $n): bool {
            $scope = (string) ($e['scope'] ?? '');
            if ($scope === 'HORSE' || $scope === 'PAIR') { return in_array($n, array_map('intval', (array) ($e['horse_nos'] ?? [])), true); }
            if ($scope === 'COHORT') { return in_array($n, array_map('intval', (array) ($e['applicable_horse_nos'] ?? [])), true); }
            return true;   // レース全体の資料
        };
        $tot = ['races' => 0, 'published' => 0, 'in3min' => 0, 'unpub' => 0, 'unpub_system' => 0, 'c1' => 0, 'c2' => 0, 'c3' => 0, 'unchecked' => 0, 'cand' => 0, 'refs' => 0];
        $this->line('==== 技術面の完成判定（' . implode('・', $dates) . '・0円・読むだけ）');
        try {
            foreach ($dates as $date) {
                foreach (\DB::table('t_horse_odds_finder_races')->where('date', $date)->orderBy('basho')->orderBy('race')->get() as $race) {
                    $raceId = str_replace('-', '', $date) . '-' . $race->kaisuu . '-' . $race->basho . '-' . $race->day . '-' . $race->race;
                    $tot['races']++;
                    $startUs = \App\Http\Controllers\Api\BaganrikiTime::us($date . 'T' . substr((string) $race->start_time, 0, 8) . '+09:00');
                    $snap = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', $raceId)->where('generation', 0)->first();   // 凍結入力の本文も要る（検査の読み直しに使う。12/17 1回目は欄を絞って EXPECTED_STORED_JSON）
                    $ev = $snap === null ? collect() : \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $snap->id)->orderBy('id')->get(['kind', 'happened_at', 'diagnostics']);
                    $rel = function ($at) use ($startUs) { $u = \App\Http\Controllers\Api\BaganrikiWorker::dbUs($at); return ($u === null || $startUs === null) ? null : round(($u - $startUs) / 1000000, 1); };
                    $pubs = []; $applied = []; $times = [];
                    foreach ($ev as $e) {
                        $dg = json_decode((string) $e->diagnostics, true) ?: [];
                        if ($e->kind === 'PUBLISHED') { $pubs[] = ['at' => $rel($e->happened_at), 'cands' => array_map('intval', (array) ($dg['candidates'] ?? []))]; }
                        if ($e->kind === 'R122_LIVE_APPLIED') { $applied[] = ['at' => $rel($e->happened_at), 'after' => array_map('intval', (array) ($dg['cancellations']['後'] ?? []))]; }
                        if (in_array($e->kind, ['QUEUE_SENT', 'QUEUE_RECEIVED', 'R122_ROLE_SETTLED'], true)) { $times[$e->kind . ' ' . ($dg['role'] ?? '?')] ??= $rel($e->happened_at); }
                    }
                    $label = $raceId . '（発走 ' . substr((string) $race->start_time, 0, 5) . '）';
                    if ($pubs === []) {
                        $tot['unpub']++;
                        $np = $ev->firstWhere('kind', 'PREDICTION_NOT_PUBLISHED');
                        $cat = $np ? (string) ((json_decode((string) $np->diagnostics, true) ?: [])['category'] ?? '?') : ($snap === null ? '凍結なし' : '記録なし');
                        $sys = !in_array($cat, ['NO_CANDIDATE', 'SELECTION_EMPTY', 'MANUAL_HOLD'], true);
                        if ($sys) { $tot['unpub_system']++; }
                        $this->line('  ' . $label . '：未公開（' . $cat . ($sys ? '・障害として数える' : '') . '）');
                        continue;
                    }
                    $tot['published']++;
                    $first = $pubs[0];
                    if ($first['at'] !== null && $first['at'] <= -180) { $tot['in3min']++; }
                    // ③ 参考馬・公開時点で取消済みの馬
                    $in = \App\Http\Controllers\Api\BaganrikiFrozenInput::forInspection($snap, '1st', $types0);
                    $rankOf = []; $ref = [];
                    foreach ((array) ($in['runners'] ?? []) as $r0) { $rankOf[(int) $r0['horse_no']] = (int) $r0['win_rank']; if ((int) $r0['win_rank'] >= 17 || ($r0['band'] ?? null) === 'REF') { $ref[] = (int) $r0['horse_no']; } }
                    $bad3 = [];
                    foreach ($pubs as $p) {
                        $cancelAt = []; foreach ($applied as $ap) { if ($ap['at'] !== null && $p['at'] !== null && $ap['at'] <= $p['at']) { $cancelAt = $ap['after']; } }
                        foreach ($p['cands'] as $n) {
                            if (in_array($n, $ref, true)) { $bad3[] = $n . '番（参考馬）@' . $p['at']; }
                            if (in_array($n, $cancelAt, true)) { $bad3[] = $n . '番（取消済み）@' . $p['at']; }
                        }
                    }
                    $tot['c3'] += count($bad3);
                    // ①② 最後の公開の馬の行を、凍結資料と照合
                    $last = end($pubs)['cands']; $c1 = []; $c2 = []; $checked = 0; $refsN = 0;
                    foreach (['1st', '2nd'] as $role) {
                        $types = null;
                        $inR = \App\Http\Controllers\Api\BaganrikiFrozenInput::forInspection($snap, $role, $types);
                        $reg = (array) ($inR['source_registry'] ?? []);
                        try { $acc = $c->acceptedHorsesOf((int) $snap->id, $role); } catch (\Throwable $e) { $acc = []; }
                        $merged = is_array($acc['merged'] ?? null) ? $acc['merged'] : [];
                        foreach ($last as $n) {
                            $row = $merged[$n] ?? null;
                            if (!is_array($row)) { continue; }
                            $checked++;
                            $refs = [];
                            foreach ((array) ($row['evidence'] ?? []) as $e) {
                                foreach ((array) ($e['source_refs'] ?? []) as $r) { $refs[] = (string) $r; }
                                foreach ((array) ($e['facts'] ?? []) as $f) {
                                    $r = (string) ($f['source_ref'] ?? ''); $refs[] = $r;
                                    if (isset($reg[$r]) && array_key_exists('value', $f) && $num($f['value']) !== $num($reg[$r]['value'] ?? null)
                                        && !(is_numeric($num($f['value'])) && is_numeric($num($reg[$r]['value'] ?? null)) && abs((float) $num($f['value']) - (float) $num($reg[$r]['value'])) < 1e-9)) {
                                        $c2[] = $role . ' ' . $n . '番 ' . $r . '（値 ' . $num($f['value']) . '≠' . $num($reg[$r]['value'] ?? null) . '）';
                                    }
                                }
                            }
                            foreach ((array) ($row['score_evidence'] ?? []) as $k => $se) {
                                if (($row['scores'][$k] ?? null) === null) { continue; }   // 空欄の点は採点に使っていない
                                foreach ((array) ($se['source_refs'] ?? []) as $r) { $refs[] = (string) $r; }
                            }
                            foreach (array_unique($refs) as $r) {
                                if ($r === '') { continue; }
                                $refsN++;
                                if (!isset($reg[$r])) { $c1[] = $role . ' ' . $n . '番 ' . $r; continue; }
                                if (!$applies((array) $reg[$r], (int) $n)) { $c2[] = $role . ' ' . $n . '番 ' . $r . '（他馬の資料）'; }
                            }
                        }
                    }
                    $tot['c1'] += count($c1); $tot['c2'] += count($c2); $tot['cand'] += count($last); $tot['refs'] += $refsN;
                    if ($checked === 0) { $tot['unchecked']++; }
                    $this->line(sprintf('  %s：初回公開 %s秒・公開 %d回・最後の候補 %s・照合した行 %d・参照 %d ／ ①%d ②%d ③%d ／ 時刻 %s%s',
                        $label, json_encode($first['at']), count($pubs), json_encode($last), $checked, $refsN, count($c1), count($c2), count($bad3),
                        json_encode($times, JSON_UNESCAPED_UNICODE), $applied ? ' ／ 取消の反映 ' . json_encode($applied, JSON_UNESCAPED_UNICODE) : ''));
                    foreach (array_slice(array_merge($c1, $c2, $bad3), 0, 10) as $x) { $this->line('      ' . $x); }
                }
            }
            $rate = $tot['races'] > 0 ? sprintf('%.1f％', 100 * $tot['in3min'] / $tot['races']) : '-';
            $this->line('==== 判定');
            $this->line(sprintf('  ① 根拠を凍結資料と照合できない：%d件（照合した参照 %d・公開馬 %d頭・照合できなかったレース %d）', $tot['c1'], $tot['refs'], $tot['cand'], $tot['unchecked']));
            $this->line(sprintf('  ② 誤った根拠（他馬の資料・値の違い）：%d件', $tot['c2']));
            $this->line(sprintf('  ③ 参考馬・取消済みの馬の選出：%d件', $tot['c3']));
            $this->line(sprintf('  ④ 障害による未公開：%d件（未公開 全部で %d）', $tot['unpub_system'], $tot['unpub']));
            $this->line(sprintf('  ⑤ 発走3分前までの初回公開：%d／%dレース（%s）', $tot['in3min'], $tot['races'], $rate));
            $pass = $tot['c1'] === 0 && $tot['c2'] === 0 && $tot['c3'] === 0 && $tot['unpub_system'] === 0 && $tot['unchecked'] === 0 && $tot['races'] > 0 && $tot['in3min'] * 100 >= $tot['races'] * 95;
            $this->line('==== 技術面：' . ($pass ? '合格' : '不合格または判定できない項目あり'));
        } finally {
            $A::$validationSaveOff = false;
        }
    }

    /**
     * @ANCHOR-20261217-MANUAL-HOLD  レース単位の手動の公開停止・解除（なる 12/17）
     *   値：レースID:on:理由（止める）／レースID:off:理由（外す）／レースID:status（今の状態と履歴）
     *   ・明確な誤選出が分かったときだけ使う。予想の作り方・採点・選び方は変えない。指定したレースだけに効く
     *   ・止めているあいだは、画面へ予想を返さず、自動の公開・再公開もしない。外せば、保存済みの公開がそのまま出る
     */
    private function runPredictionHold(string $arg): void
    {
        $A = \App\Http\Controllers\Api\AiController::class;
        $parts = explode(':', $arg, 3);
        $raceId = $parts[0] ?? ''; $act = $parts[1] ?? 'status'; $reason = trim((string) ($parts[2] ?? ''));
        if (preg_match('/^\d{8}-\d+-\d+-\d+-\d+$/', $raceId) !== 1) { $this->error('レースIDは 20261219-5-06-5-1 の形で指定してください'); return; }
        if (!in_array($act, ['on', 'off', 'status'], true)) { $this->error('2つ目は on・off・status のどれかです'); return; }
        if ($act !== 'status') {
            if ($reason === '') { $this->error('理由を書いてください（例 ' . $raceId . ':' . $act . ':参考馬を選んでいた）'); return; }
            $A::manualHoldSet($raceId, $act === 'on', $reason);
            $this->info(($act === 'on' ? '公開を止めました' : '止めを外しました') . '：' . $raceId . '（理由：' . $reason . '）');
        }
        $h = $A::manualHoldOf($raceId);
        $this->line('今の状態：' . ($h === null ? '公開している（止めていない）' : '止めている（' . ($h['at'] ?? '日時不明') . '・' . ($h['reason'] ?? '') . '）'));
        $p = $A::manualHoldPath($raceId);
        if (is_file($p)) {
            foreach ((array) (json_decode((string) file_get_contents($p), true)['history'] ?? []) as $r) { $this->line('  履歴：' . ($r['at'] ?? '') . ' ' . ($r['action'] ?? '') . ' ' . ($r['reason'] ?? '')); }
        }
    }

    /**
     * @ANCHOR-20261217-MANUAL-HOLD  手動の公開停止の試験（0円・AIへは送らない）。値は過去のレースID（世代0の凍結と公開があるもの）
     *   止める → 画面に返す答えが「止めています」になる・自動の公開が MANUAL_HOLD で断られる → 外す → 元の答えに戻る → 試験のファイルを片付ける
     */
    private function runPredictionHoldTest(string $raceId): void
    {
        $A = \App\Http\Controllers\Api\AiController::class;
        $c = app($A);
        $p = $A::manualHoldPath($raceId);
        $before = is_file($p) ? (string) file_get_contents($p) : null;
        $snap = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', $raceId)->where('generation', 0)->first(['id']);
        $race = \DB::table('t_horse_odds_finder_races')->get(['date', 'kaisuu', 'basho', 'day', 'race'])
            ->first(static fn($r) => str_replace('-', '', substr((string) $r->date, 0, 10)) . '-' . $r->kaisuu . '-' . $r->basho . '-' . $r->day . '-' . $r->race === $raceId);
        if ($snap === null || $race === null) { $this->error('そのレースの凍結（世代0）か出馬表がありません'); return; }
        $date = substr((string) $race->date, 0, 10);
        $show = function (string $label) use ($c, $date, $race): ?array {
            $ans = $c->predictionAnswerForPastRace($date, $race->kaisuu, $race->basho, $race->day, (int) $race->race);
            $sec = $ans['second'] ?? null;
            $nums = is_array($sec['merged_horses'] ?? null) ? array_map(static fn($h) => (int) ($h['num'] ?? 0), $sec['merged_horses']) : [];
            $this->line(sprintf('  %s：状態 %s・候補 %s・理由 %s', $label, (string) ($ans['state'] ?? '?'), json_encode($nums), (string) ($sec['status_reason'] ?? '')));
            return $ans;
        };
        $ok = true;
        try {
            $this->line('==== 手動の公開停止の試験：' . $raceId . '（0円・AIへは送らない）');
            $a0 = $show('止める前');
            $A::manualHoldSet($raceId, true, '試験');
            $a1 = $show('止めた後');
            if (($a1['state'] ?? null) !== 'UNAVAILABLE' || ($a1['second']['merged_horses'] ?? null) !== []) { $ok = false; $this->error('  止めたのに予想が返っています'); }
            if ($A::manualHoldOf($raceId) === null) { throw new \RuntimeException('止めたはずの状態が読めません（自動公開の試験は行いません）'); }   // 止まっていないのに公開処理を呼ばない
            $pub = $c->publishPrediction((int) $snap->id);
            $this->line('  止めた後の自動公開：' . ($pub['code'] ?? '?') . '（' . ($pub['reason'] ?? '') . '）');
            if (($pub['code'] ?? null) !== 'MANUAL_HOLD') { $ok = false; $this->error('  自動公開が断られていません'); }
            $A::manualHoldSet($raceId, false, '試験');
            $a2 = $show('外した後');
            if (json_encode($a2['second']['merged_horses'] ?? null) !== json_encode($a0['second']['merged_horses'] ?? null)) { $ok = false; $this->error('  外した後の答えが、止める前と違います'); }
            // @ANCHOR-20261217-MANUAL-HOLD-CANCEL  なる 12/17 ①：止めている間に取消が起きても自動で再公開しない／外した後も取消馬が戻らない（DB は1つの取引の中で動かして必ず巻き戻す）
            $nums0 = array_map(static fn($h) => (int) ($h['num'] ?? 0), (array) ($a0['second']['merged_horses'] ?? []));
            if ($nums0 !== []) {
                $victim = $nums0[0];
                $pubCount0 = \DB::table('t_horse_odds_finder_publications')->where('snapshot_id', $snap->id)->count();
                \DB::beginTransaction();
                try {
                    $A::manualHoldSet($raceId, true, '試験（取消）');
                    $chg = $c->applyLiveChange((int) $snap->id, ['cancellations' => [$victim]]);
                    $this->line('  止めている間に ' . $victim . '番を取消にした：' . ($chg['code'] ?? '?') . '（' . mb_substr((string) ($chg['reason'] ?? ''), 0, 80) . '）');
                    if ($A::manualHoldOf($raceId) === null) { throw new \RuntimeException('止めたはずの状態が読めません'); }
                    $pubC = $c->publishPrediction((int) $snap->id);
                    $this->line('  取消の後の自動公開：' . ($pubC['code'] ?? '?'));
                    if (($pubC['code'] ?? null) !== 'MANUAL_HOLD') { $ok = false; $this->error('  止めている間に自動公開が断られていません'); }
                    $pubCount1 = \DB::table('t_horse_odds_finder_publications')->where('snapshot_id', $snap->id)->count();
                    $this->line('  公開の記録の数：' . $pubCount0 . ' → ' . $pubCount1 . '（増えていなければ再公開していない）');
                    if ($pubCount1 !== $pubCount0) { $ok = false; $this->error('  止めている間に公開の記録が増えました'); }
                    $A::manualHoldSet($raceId, false, '試験（取消）');
                    $a3 = $show('取消のあと外した後');
                    $nums3 = array_map(static fn($h) => (int) ($h['num'] ?? 0), (array) ($a3['second']['merged_horses'] ?? []));
                    if (str_starts_with((string) ($chg['code'] ?? ''), 'APPLIED') || ($chg['ok'] ?? false)) {
                        if (in_array($victim, $nums3, true)) { $ok = false; $this->error('  外した後に取消馬 ' . $victim . '番が戻っています'); }
                        else { $this->line('  外した後も取消馬 ' . $victim . '番は出ていない'); }
                    } else { $this->line('  （過去のレースのため取消を入れられなかったので、外した後の取消馬の確認はできませんでした）'); }
                } finally {
                    \DB::rollBack();
                    $this->line('  DB を巻き戻した（公開の記録 ' . \DB::table('t_horse_odds_finder_publications')->where('snapshot_id', $snap->id)->count() . '件・試験の前は ' . $pubCount0 . '件）');
                }
            }
        } catch (\Throwable $e) {
            $ok = false; $this->error('例外: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
        } finally {
            if ($before === null) { @unlink($p); } else { file_put_contents($p, $before); }   // 試験の前の状態に戻す
        }
        $this->line('==== 結果: ' . ($ok ? 'OK（止める・自動公開を断る・外すと元に戻る）' : 'NG'));
    }

    /**
     * @ANCHOR-20261216-VERSION-RESULTS  なる 12/16「週末の比較でそろえるもの」：版ごとの成績を同じ決まりで数える（0円・DBは読むだけ）
     *   値：日付をカンマでつなぐ（例 2026-12-19,2026-12-20）
     *   ・1頭あたり複勝100円。選出数／的中数／有効額（取消・除外の馬は返還なので除く）／払戻／回収率／未公開数
     *   ・全レースを主の集計にし、払戻が最も大きかった1レースを除いた数字も並べる（同じ版の比べでは同じレースを除く）
     *   ・実配信（世代0）と、試験・再構成（世代900）は分けて数える。入力確定の時刻（input_freeze_at）も版ごとに表示する
     */
    private function runPredictionVersionResults(string $arg): void
    {
        $dates = array_values(array_filter(array_map('trim', explode(',', $arg))));
        foreach ($dates as $d) { if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) !== 1) { $this->error('日付は 2026-12-19,2026-12-20 の形で指定してください'); return; } }
        $fuku = function (string $date, string $basho, int $race): ?array {
            $pay = \DB::table('t_horse_odds_finder_race_result_payout')->where('date', $date)->where('basho_code', $basho)->where('race', $race)->value('fuku');
            if ($pay === null || trim((string) $pay) === '') { return null; }
            $o = [];
            foreach (explode('/', (string) $pay) as $part) { $x = explode('|', $part); if (count($x) === 2 && ctype_digit(trim($x[0]))) { $o[(int) trim($x[0])] = (int) preg_replace('/\D/', '', $x[1]); } }
            return $o;
        };
        $stat = []; $perRace = []; $byBand = [];
        foreach ($dates as $date) {
            foreach (\DB::table('t_horse_odds_finder_snapshots')->where('race_id', 'like', str_replace('-', '', $date) . '-%')->orderBy('race_id')->orderBy('generation')->get(['id', 'race_id', 'generation', 'release_version', 'input_freeze_at']) as $snap) {   // 入力の本文は読まない（12/16 1回目：全部読んでメモリ不足）
                $g = (int) $snap->generation;
                $kind = $g === 0 ? '実配信' : '試験・再構成（世代' . $g . '）';
                $ver = (string) $snap->release_version;
                $key = $kind . '｜' . $ver;
                $p = explode('-', (string) $snap->race_id);
                $stat[$key]['レース'] = ($stat[$key]['レース'] ?? 0) + 1;
                $stat[$key]['入力確定'][(string) substr((string) $snap->input_freeze_at, 11, 8)] = true;
                $pub = \DB::table('t_horse_odds_finder_publications')->where('snapshot_id', $snap->id)->orderByDesc('id')->first();
                if ($pub === null) { $stat[$key]['未公開'] = ($stat[$key]['未公開'] ?? 0) + 1; continue; }
                $cands = array_map(static fn($c) => (int) ($c['horse_no'] ?? 0), (array) json_decode((string) $pub->candidates, true));
                $bandOfC = []; foreach ((array) json_decode((string) $pub->candidates, true) as $cc) { $bandOfC[(int) ($cc['horse_no'] ?? 0)] = (string) ($cc['band'] ?? '?'); }   // @ANCHOR-20261217-BAND-RESULTS
                $live = \DB::table('t_horse_odds_finder_live_states')->where('snapshot_id', $snap->id)->value('cancellations');
                $cancel = array_map('intval', (array) json_decode((string) $live, true));
                $pay = $fuku($date, $p[2], (int) $p[4]);
                if ($pay === null) { $stat[$key]['払戻なし（未確定）'] = ($stat[$key]['払戻なし（未確定）'] ?? 0) + 1; continue; }
                $sel = count($cands); $valid = 0; $hit = 0; $ret = 0;
                foreach ($cands as $n) {
                    if (in_array($n, $cancel, true)) { continue; }   // 取消・除外は返還
                    $valid++;
                    if (isset($pay[$n])) { $hit++; $ret += $pay[$n]; }
                    // @ANCHOR-20261217-BAND-RESULTS  なる 12/17 ③：帯（A・B・D）別の的中率と回収率
                    $bd = $bandOfC[$n] ?? '?';
                    $byBand[$key][$bd]['選出'] = ($byBand[$key][$bd]['選出'] ?? 0) + 1;
                    $byBand[$key][$bd]['的中'] = ($byBand[$key][$bd]['的中'] ?? 0) + (isset($pay[$n]) ? 1 : 0);
                    $byBand[$key][$bd]['払戻'] = ($byBand[$key][$bd]['払戻'] ?? 0) + ($pay[$n] ?? 0);
                }
                foreach (['選出' => $sel, '的中' => $hit, '有効額' => $valid * 100, '払戻' => $ret] as $k => $v) { $stat[$key][$k] = ($stat[$key][$k] ?? 0) + $v; }
                $perRace[$key][(string) $snap->race_id] = ['有効額' => $valid * 100, '払戻' => $ret, '的中' => $hit, '選出' => $sel];
            }
        }
        $this->line('==== 版ごとの成績：' . implode('・', $dates) . '（1頭複勝100円。0円・読むだけ）');
        foreach ($stat as $key => $s) {
            $rate = ($s['有効額'] ?? 0) > 0 ? sprintf('%.1f％', 100 * $s['払戻'] / $s['有効額']) : '-';
            $this->line(sprintf('  %s', $key));
            $this->line(sprintf('    全レース：レース %d・未公開 %d・選出 %d・的中 %d・有効額 %d円・払戻 %d円・回収率 %s・入力確定の時刻 %d通り',
                $s['レース'], $s['未公開'] ?? 0, $s['選出'] ?? 0, $s['的中'] ?? 0, $s['有効額'] ?? 0, $s['払戻'] ?? 0, $rate, count($s['入力確定'] ?? [])));
            $rows = $perRace[$key] ?? [];
            if ($rows !== []) {
                uasort($rows, static fn($a, $b) => $b['払戻'] <=> $a['払戻']);
                $topId = (string) array_key_first($rows); $top = $rows[$topId];
                $inv = ($s['有効額'] ?? 0) - $top['有効額']; $ret = ($s['払戻'] ?? 0) - $top['払戻'];
                $this->line(sprintf('    払戻が最も大きい1レース（%s・%d円）を除く：有効額 %d円・払戻 %d円・回収率 %s', $topId, $top['払戻'], $inv, $ret, $inv > 0 ? sprintf('%.1f％', 100 * $ret / $inv) : '-'));
            }
            if (($s['払戻なし（未確定）'] ?? 0) > 0) { $this->line('    払戻がまだ無いレース：' . $s['払戻なし（未確定）']); }
            foreach (($byBand[$key] ?? []) as $bd => $x) {   // @ANCHOR-20261217-BAND-RESULTS（取消・除外の馬は返還なので数えない）
                $this->line(sprintf('    %s帯：選出 %d・的中 %d（的中率 %.1f％）・有効額 %d円・払戻 %d円・回収率 %.1f％', $bd, $x['選出'], $x['的中'], 100 * $x['的中'] / max(1, $x['選出']), $x['選出'] * 100, $x['払戻'], 100 * $x['払戻'] / max(1, $x['選出'] * 100)));
            }
        }
        $this->line('==== 終わり（世代0＝お客様に出した予想。世代900＝試験・再構成で、実配信には数えない）');
    }

    /**
     * @ANCHOR-20261216-SAME-CONDITION  なる 12/16 ⑬A：同じ条件（平地芝・平地ダート・障害の別＋距離mが完全一致）の成績を、サーバーで別に集計する
     *   【0円・AIへは送らない・DBは読むだけ】結果は storage/app/baganriki/same_condition/日付.json に書き出す（本番の入力・配点には入れない）
     *   ・窓：凍結時点（input_freeze_at）までに手に入れていた過去走を新しい順に最大10走。取消・除外（距離が空の行）は飛ばす
     *   ・着順の無い走（距離はある）：中止か結果未確認かを表から区別できないので、窓と同条件の出走数には入れ、n と x には入れない。数は unknown_result に残す
     *   ・障害：レース名に「障害」があるもの。今回の条件は、レース名に「障害」があるか、コースに「→」があるもの
     */
    private function runPredictionSameCondition(string $date): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) { $this->error('日付は 2026-12-13 の形で指定してください'); return; }
        $T = \App\Http\Controllers\Api\BaganrikiTime::class;
        $kindOfPast = static function (string $raceName, string $dist): ?array {
            if (preg_match('/^(\d+)/', $dist, $m) !== 1) { return null; }
            if (mb_strpos($raceName, '障害') !== false) { return ['障害', (int) $m[1]]; }
            if (str_ends_with($dist, '芝')) { return ['平地芝', (int) $m[1]]; }
            if (str_ends_with($dist, 'ダ')) { return ['平地ダート', (int) $m[1]]; }
            return null;
        };
        $out = ['date' => $date, 'rule' => 'SAME_CONDITION_V1_20261216', 'races' => []];
        $tot = ['races' => 0, 'horses' => 0, 'n0_history_short' => 0, 'n0_none_in_window' => 0, 'n_pos' => 0, 'unknown_result_runs' => 0, 'window_lt10' => 0, 'no_kind' => 0];
        $this->line('==== 同条件成績の別集計：' . $date . '（0円・読むだけ。本番の入力・配点には入れない）');
        foreach (\DB::table('t_horse_odds_finder_races')->where('date', $date)->orderBy('basho')->orderBy('race')->get() as $race) {
            $raceId = str_replace('-', '', $date) . '-' . $race->kaisuu . '-' . $race->basho . '-' . $race->day . '-' . $race->race;
            $snap = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', $raceId)->orderBy('generation')->first();
            if ($snap === null) { $this->line('  ' . $raceId . '：凍結なし（飛ばす）'); continue; }
            $in = json_decode((string) $snap->input_json_1st, true);
            $freezeAt = (string) ($in['input_freeze_at'] ?? $snap->input_freeze_at);
            $freezeUs = $T::us($freezeAt);
            $nos = array_map(static fn($r) => (int) $r['horse_no'], (array) ($in['runners'] ?? []));
            $jump = mb_strpos((string) $race->race_name, '障害') !== false || mb_strpos((string) $race->course, '→') !== false;
            $nowKind = $jump ? '障害' : ((string) $race->course === '芝' ? '平地芝' : ((string) $race->course === 'ダート' ? '平地ダート' : null));
            $nowDist = (int) $race->dist;
            $names = [];
            foreach (\DB::table('t_horse_odds_finder_horses')->where('date', $date)->where('kaisuu', $race->kaisuu)->where('basho', $race->basho)->where('day', $race->day)->where('race', $race->race)->get(['num', 'name']) as $h) {
                $names[(int) ltrim((string) $h->num, '0')] = trim((string) $h->name);
            }
            $rows = [];
            $hist = \DB::table('t_horse_odds_finder_shutsuba_history')->whereIn('name', array_values(array_filter($names)))->where('date', '<', $date)
                ->orderBy('name')->orderByDesc('date')->orderBy('race')->get(['id', 'name', 'date', 'race_name', 'dist', 'finishing_position', 'created_at', 'updated_at']);
            $byName = []; foreach ($hist as $r) { $byName[(string) $r->name][] = $r; }
            $tot['races']++;
            $line = [];
            foreach ($nos as $no) {
                $nm = $names[$no] ?? '';
                $win = 0; $starts = 0; $n = 0; $x = 0; $best = null; $unknown = 0; $noKind = 0; $ids = [];
                foreach ($byName[$nm] ?? [] as $r) {
                    if ($win >= 10) { break; }
                    $av = max((string) $r->created_at, (string) $r->updated_at);
                    $avUs = $T::us(str_replace(' ', 'T', $av) . '+09:00');
                    if ($freezeUs !== null && ($avUs === null || $avUs > $freezeUs)) { continue; }   // 凍結の後に手に入れた行は使わない
                    if (trim((string) $r->dist) === '') { continue; }                               // 取消・除外
                    $win++;
                    $k = $kindOfPast((string) $r->race_name, (string) $r->dist);
                    if ($k === null) { $noKind++; continue; }                                        // 条件不明（古い走で埋めない）
                    if ($nowKind === null || $k[0] !== $nowKind || $k[1] !== $nowDist) { continue; }
                    $starts++; $ids[] = (int) $r->id;
                    $f = $r->finishing_position;
                    if ($f === null) { $unknown++; continue; }                                       // 中止か結果未確認（区別できない）
                    $n++; if ((int) $f <= 3) { $x++; } $best = $best === null ? (int) $f : min($best, (int) $f);
                }
                $row = ['horse_no' => $no, 'past_window_runs' => $win, 'same_condition_starts' => $starts, 'same_condition_evaluated' => $n,
                    'same_condition_top3_count' => $x, 'same_condition_top3_rate' => $n > 0 ? round($x / $n, 4) : null, 'same_condition_best_finish' => $best,
                    'unknown_result' => $unknown, 'condition_unknown' => $noKind, 'source_ids' => $ids,
                    'zero_reason' => $starts > 0 ? null : ($win < 10 ? 'HISTORY_SHORT' : 'NONE_IN_WINDOW')];
                $rows[] = $row;
                $tot['horses']++; $tot['unknown_result_runs'] += $unknown; $tot['no_kind'] += $noKind;
                if ($win < 10) { $tot['window_lt10']++; }
                if ($starts === 0) { $tot[$win < 10 ? 'n0_history_short' : 'n0_none_in_window']++; }
                if ($n > 0) { $tot['n_pos']++; }
                $line[] = $no . ':' . $starts . '走' . ($n > 0 ? '(' . $x . '/' . $n . ')' : '');
            }
            $out['races'][$raceId] = ['condition' => [$nowKind, $nowDist], 'input_freeze_at' => $freezeAt, 'horses' => $rows];
            $this->line(sprintf('  %s %s%dm：%s', $raceId, (string) $nowKind, $nowDist, implode(' ', $line)));
        }
        $this->line('==== まとめ：' . json_encode($tot, JSON_UNESCAPED_UNICODE));
        $this->line('     （馬番:同条件の出走数(3着内/結果のある走)。n0_history_short＝履歴が10走に満たず該当0、n0_none_in_window＝10走の中に該当0）');
        // 置き場が作れない・書けないときは、まとめは出したうえで書き出しだけ失敗を表示する（12/16 1回目：storage の権限で止まった）
        $dir = storage_path('app/baganriki/same_condition');
        $ok = is_dir($dir) || @mkdir($dir, 0775, true);
        $ok = $ok && @file_put_contents($dir . '/' . $date . '.json', json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) !== false;
        $this->line('==== 書き出し：' . $dir . '/' . $date . '.json' . ($ok ? '' : '（書けませんでした。置き場の権限を確かめてください）'));
    }

    /**
     * @ANCHOR-20261216-REPLY-TABLE  なる 12/16（報告⑧への回答・週末前の確認 1・2）
     *   保存済みの18の答え（原文1st 6・原文2nd 6・追記つき1st 6）ごとに、checkReply の結果、サーバーの検査の結果（検査の直し2つ なし／あり）、
     *   公開候補（原文1st＋2nd／追記つき1st＋2nd）を並べる。【0円・AIへは送らない・DBは読むだけ・保存しない】
     *   値：日付（例 2026-12-13。世代900・第6.2.1版の有料の試しの答え）
     *   ・訂正（修正後）は設定 never のため送っていない＝未評価。checkRecovery の 0／18 は別の数字（ここでは出さない）
     */
    private function runPredictionReplyTable(string $date): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) { $this->error('日付は 2026-12-13 の形で指定してください'); return; }
        $NS = '\\App\\Http\\Controllers\\Api\\';
        $A = $NS . 'AiController'; $S = $NS . 'BaganrikiCandidateSelection'; $SE = $NS . 'BaganrikiSourceEvidence'; $I = $NS . 'BaganrikiResponseInspection';
        $keepOwner = $SE::$refOwnerPerItem; $keepSim = $I::$similarNoSupportFromOwnStats;
        self::$trialBands621 = true;
        $tmp = ''; $made = [];
        $c = app($A);
        // 控えの返事（DBに無い返事）を、本番と同じ検査・採否・公開の組み立てに通すための口（保存しない）
        $setDry = \Closure::bind(function (?string $v): void { $this->dryInspectRaw = $v; }, $c, ltrim($A, '\\'));
        $readReply = static function (?string $raw): ?array {
            if ($raw === null || preg_match('/<<<BAGANRIKI_V041_R8_BEGIN>>>(.*)<<<BAGANRIKI_V041_R8_END>>>/s', $raw, $mm) !== 1) { return null; }
            $j = json_decode(trim($mm[1]), true);
            return (is_array($j) && is_array($j['horses'] ?? null)) ? $j : null;
        };
        $eligOf = static function (array $kept): array {
            $o = []; foreach ($kept as $n => $h) { if (is_array($h) && ($h['eligibility'] ?? null) === 'ELIGIBLE') { $o[] = (int) $n; } } sort($o); return $o;
        };
        $diff = static function (array $before, array $after): string {
            $plus = array_values(array_diff($after, $before)); $minus = array_values(array_diff($before, $after));
            if ($plus === [] && $minus === []) { return '変化なし'; }
            return ($plus !== [] ? '増 ' . json_encode($plus) : '') . ($plus !== [] && $minus !== [] ? '・' : '') . ($minus !== [] ? '減 ' . json_encode($minus) : '');
        };
        $sum = []; $why = []; $blankStat = []; $diagByHorse = []; $diagAbort = []; $impact = [];
        try {
            [$tmp, $made] = self::yellowTrialBegin();
            $A::$validationSaveOff = true;
            $this->line('==== 保存済みの答えの表：' . $date . '（第6.2.1版の有料の試し・世代900。0円・AIへは送らない・保存しない）');
            $this->line('     検査の直し2つ＝①参照の持ち主違いはその項目だけ空欄 ②類似成績は本人の率と母数があり支持が確認できないとき「支持なし」。本番は今「あり」');
            $this->line('     訂正（修正後）：設定 never のため送っていない＝未評価');
            $snaps = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', 'like', str_replace('-', '', $date) . '-%')->where('generation', 900)
                ->where('release_version', 'like', '%bands621%')->orderBy('race_id')->get();
            foreach ($snaps as $snap) {
                $raceId = (string) $snap->race_id;
                $active = json_decode((string) $snap->frozen_nums, true) ?: [];
                $raws = []; $diagByHorse = []; $diagAbort = [];   // @ANCHOR-20261217-CANDIDATE-ROW-CHECK レースごとに数え直す
                foreach (['1st', '2nd'] as $role) {
                    $att = \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $snap->id)->where('role', $role)->where('attempt_no', 0)->where('status', 'RECEIVED')->first();
                    $raws[$role] = $att !== null ? (string) $att->raw_response : null;
                }
                $sf = storage_path('app/baganriki/bands621_shadow/addendum/' . $raceId . '.json');
                $raws['1st+'] = is_file($sf) ? (string) (json_decode((string) file_get_contents($sf), true)['raw'] ?? '') : null;
                $this->line('');
                $this->line('==== ' . $raceId . '（' . count($active) . '頭）');
                $cases = ['原文1st' => ['1st', '1st'], '原文2nd' => ['2nd', '2nd'], '追記つき1st' => ['1st', '1st+']];
                foreach ($cases as $cn => [$role, $rk]) {
                    $raw = $raws[$rk];
                    if ($raw === null || $raw === '') { $this->line('  ' . $cn . '：保存済みの返事なし'); $sum[$cn]['返事なし'] = ($sum[$cn]['返事なし'] ?? 0) + 1; continue; }
                    $types = null;
                    $in = \App\Http\Controllers\Api\BaganrikiFrozenInput::forInspection($snap, $role, $types);
                    $reply = $readReply($raw);
                    if ($reply === null) { $cr = '未評価（返事が読めない）'; }
                    else {
                        try { \App\Support\Baganriki\Bands621::checkReply($A::bands621CheckerView((array) $in), $reply, true); $cr = '合格'; }
                        catch (\Throwable $e) { $cr = '不合格（' . mb_substr($e->getMessage(), 0, 70) . '）'; }
                    }
                    $sum[$cn]['checkReply ' . preg_replace('/（.*$/u', '', $cr)] = ($sum[$cn]['checkReply ' . preg_replace('/（.*$/u', '', $cr)] ?? 0) + 1;
                    // @ANCHOR-20261217-CHECKREPLY-ALL  なる 12/16 確認②A：最初の1つで止めずに、不一致を全部（馬番つき）数える。かかった時間も測る
                    if ($reply !== null && method_exists(\App\Support\Baganriki\Bands621::class, 'diagnoseReply')) {
                        $t9 = microtime(true);
                        $all = \App\Support\Baganriki\Bands621::diagnoseReply($A::bands621CheckerView((array) $in), $reply, true);
                        $ms9 = (int) round((microtime(true) - $t9) * 1000);
                        $byCode = []; $horses9 = []; $whole = 0; $abort = false;
                        foreach ($all as $r9) {
                            if ($r9['horse_no'] !== null) { $diagByHorse[$cn][(int) $r9['horse_no']][$r9['code']] = true; }   // @ANCHOR-20261217-CANDIDATE-ROW-CHECK
                            $byCode[$r9['code']] = ($byCode[$r9['code']] ?? 0) + 1;
                            if ($r9['code'] === 'BANDS621_CHECK_ABORTED') { $abort = true; }
                            if ($r9['horse_no'] === null) { $whole++; } else { $horses9[$r9['horse_no']] = true; }
                        }
                        arsort($byCode);
                        $diagAbort[$cn] = $abort;   // @ANCHOR-20261217-IMPACT-CLASS
                        $kind9 = static fn(string $code): string => in_array($code, $A::BANDS621_NOTATION_CODES, true) ? '表記' : '影響しうる';
                        $notation = 0; $affect = 0; foreach ($all as $r9) { if ($r9['code'] === 'BANDS621_CHECK_ABORTED') { continue; } $kind9($r9['code']) === '表記' ? $notation++ : $affect++; }
                        $first9 = (string) (strtok(preg_replace('/^不合格（|）$/u', '', $cr), ' :：') ?: '');
                        $this->line(sprintf('      全件の診断：不一致 %d件（表記 %d・影響しうる %d）・馬の行 %d頭・回答全体 %d件%s・%dミリ秒 → %s',
                            count($all) - ($abort ? 1 : 0), $notation, $affect, count($horses9), $whole, $abort ? '・途中で検査不能' : '', $ms9, json_encode($byCode, JSON_UNESCAPED_UNICODE)));
                        $sum[$cn]['全件 不一致'] = ($sum[$cn]['全件 不一致'] ?? 0) + count($all) - ($abort ? 1 : 0);
                        $sum[$cn]['全件 影響しうる'] = ($sum[$cn]['全件 影響しうる'] ?? 0) + $affect;
                        if ($abort) { $sum[$cn]['全件 検査不能'] = ($sum[$cn]['全件 検査不能'] ?? 0) + 1; }
                        $sum[$cn]['診断の最大ミリ秒'] = max($sum[$cn]['診断の最大ミリ秒'] ?? 0, $ms9);
                        if (in_array($first9, $A::BANDS621_NOTATION_CODES, true)) {
                            $sum['先頭が表記の答え']['件数'] = ($sum['先頭が表記の答え']['件数'] ?? 0) + 1;
                            if ($affect > 0) { $sum['先頭が表記の答え']['ほかに影響しうる不一致あり'] = ($sum['先頭が表記の答え']['ほかに影響しうる不一致あり'] ?? 0) + 1; }
                        }
                    }
                    $res = [];
                    foreach (['直しなし' => false, '直しあり' => true] as $fx => $on) {
                        $SE::$refOwnerPerItem = $on; $I::$similarNoSupportFromOwnStats = $on;
                        $I::$salvageWhy = [];
                        try {
                            $d = $c->dryInspectResult((int) $snap->id, $role, $raw);
                            $kept = is_array($d['normal_kept'] ?? null) ? $d['normal_kept'] : [];
                            $res[$fx] = ['code' => (string) ($d['code'] ?? '?'), 'rows' => count($kept), 'elig' => $eligOf($kept),
                                'complete' => count(array_filter($kept, static fn($h) => is_array($h) && ($h['score_status'] ?? null) === 'complete'))];
                            if ($on) {
                                foreach ($I::$salvageWhy as $text) {
                                    if (preg_match_all('/EXPECTED_[A-Z0-9_]+/', (string) $text, $mm)) { foreach (array_unique($mm[0]) as $code) { $why[$cn][$code] = ($why[$cn][$code] ?? 0) + 1; } }
                                }
                                // @ANCHOR-20261216-BLANK-ROWS  なる 12/16 ⑫：系統は「支持あり／なし」と書いてあるのに点が空欄の行。レース数・頭数と、
                                //   その空欄が埋まれば7項目がそろう頭数、そろえば帯の全適格馬が得点順（SCORE）になる帯の数を数える（点は埋めない・null のまま）
                                $bandOfNo = []; foreach ((array) ($in['runners'] ?? []) as $r9) { $bandOfNo[(int) $r9['horse_no']] = (string) $r9['band']; }
                                $bandNow = []; $bandFill = [];
                                foreach ($kept as $n9 => $h9) {
                                    if (!is_array($h9)) { continue; }
                                    $blank = [];
                                    foreach (['ability' => 'H1', 'market' => 'H2', 'gap' => 'H3', 'win_place' => 'H5'] as $fn9 => $sk9) {
                                        $st9 = $h9['family_review'][$fn9]['status'] ?? null;
                                        if ($st9 !== null && $st9 !== 'DATA_MISSING' && ($h9['scores'][$sk9] ?? null) === null) { $blank[] = $sk9; }
                                    }
                                    $others = true;
                                    foreach (array_keys($S::scoreCaps()) as $ck9) { if (!in_array($ck9, $blank, true) && !is_int($h9['scores'][$ck9] ?? null)) { $others = false; } }
                                    $done9 = ($h9['score_status'] ?? null) === 'complete';
                                    if (($h9['eligibility'] ?? null) === 'ELIGIBLE') { $b9 = $bandOfNo[(int) $n9] ?? '?'; $bandNow[$b9][] = $done9; $bandFill[$b9][] = $done9 || ($blank !== [] && $others); }
                                    if ($blank === []) { continue; }
                                    $blankStat[$cn]['行'] = ($blankStat[$cn]['行'] ?? 0) + 1;
                                    $blankStat[$cn]['レース'][$raceId] = true;
                                    if (($h9['eligibility'] ?? null) === 'ELIGIBLE') { $blankStat[$cn]['うち適格'] = ($blankStat[$cn]['うち適格'] ?? 0) + 1; }
                                    if ($others) { $blankStat[$cn]['埋まれば7項目そろう'] = ($blankStat[$cn]['埋まれば7項目そろう'] ?? 0) + 1; }
                                    foreach ($blank as $bk9) { $blankStat[$cn]['項目'][$bk9] = ($blankStat[$cn]['項目'][$bk9] ?? 0) + 1; }
                                }
                                foreach ($bandNow as $b9 => $list9) {
                                    if (in_array(false, $list9, true) && !in_array(false, $bandFill[$b9], true)) { $blankStat[$cn]['埋まれば得点順になる帯'] = ($blankStat[$cn]['埋まれば得点順になる帯'] ?? 0) + 1; }
                                }
                            }
                        } catch (\Throwable $e) { $res[$fx] = ['code' => '例外 ' . mb_substr($e->getMessage(), 0, 60), 'rows' => 0, 'elig' => [], 'complete' => 0]; }
                    }
                    $a0 = $res['直しなし']; $a1 = $res['直しあり'];
                    $this->line(sprintf('  %s：checkReply %s', $cn, $cr));
                    $this->line(sprintf('      サーバーの検査 直しなし：%s・残った行 %d頭・適格 %s・7項目そろい %d頭', $a0['code'], $a0['rows'], json_encode($a0['elig']), $a0['complete']));
                    $this->line(sprintf('      サーバーの検査 直しあり：%s・残った行 %d頭・適格 %s・7項目そろい %d頭（適格の変化：%s）', $a1['code'], $a1['rows'], json_encode($a1['elig']), $a1['complete'], $diff($a0['elig'], $a1['elig'])));
                    $sum[$cn]['適格 直しなし'] = ($sum[$cn]['適格 直しなし'] ?? 0) + count($a0['elig']);
                    $sum[$cn]['適格 直しあり'] = ($sum[$cn]['適格 直しあり'] ?? 0) + count($a1['elig']);
                }
                foreach (['原文1st＋2nd' => '1st', '追記つき1st＋2nd' => '1st+'] as $pn => $k1) {
                    if (($raws[$k1] ?? '') === '' || ($raws['2nd'] ?? '') === '') { $this->line('  公開候補 ' . $pn . '：返事が足りない'); continue; }
                    $pc = []; $usedRows = []; $stripped = [];
                    // @ANCHOR-20261217-IMPACT-RESELECT  原文の組だけ、なるさんの指摘が当たった点の項目を空欄にして選出を組み直す（最も厳しく外した場合）
                    $fxList = ['直しなし' => false, '直しあり' => true] + ($k1 === '1st' ? ['指摘の点を外す' => true] : []);
                    $itemOfR = static function (string $code): ?string {
                        if (preg_match('/_(H[1-5]|V2|V5)$/', $code, $mm) === 1) { return $mm[1]; }
                        if ($code === 'BANDS621_SCORE_MATERIAL_SIMILAR') { return 'H4'; }
                        if (str_starts_with($code, 'BANDS621_GAP_')) { return 'H3'; }
                        if (str_starts_with($code, 'BANDS621_MARKET_')) { return 'H2'; }
                        return null;
                    };
                    foreach ($fxList as $fx => $on) {
                        $SE::$refOwnerPerItem = $on; $I::$similarNoSupportFromOwnStats = $on;
                        $raw1 = $k1 === '1st+' ? $raws['1st+'] : null;   // 原文の 1st は保存済みの返事をそのまま読む
                        try {
                            $sel = $S::submittedPublication($snap, $active, function ($role) use ($c, $snap, $setDry, $raw1, &$usedRows, $fx, $diagByHorse, $itemOfR, &$stripped) {
                                $setDry($role === '1st' ? $raw1 : null);
                                try {
                                    $acc = $c->acceptedHorsesOf((int) $snap->id, $role);
                                    if ($fx === '直しあり') { $usedRows[$role] = is_array($acc['merged'] ?? null) ? $acc['merged'] : []; }   // @ANCHOR-20261217-IMPACT-CLASS
                                    if ($fx === '指摘の点を外す' && is_array($acc['merged'] ?? null)) {
                                        $cnR = $role === '1st' ? '原文1st' : '原文2nd';
                                        foreach ($acc['merged'] as $nR => $rowR) {
                                            if (!is_array($rowR)) { continue; }
                                            $hit = false;
                                            foreach (array_keys($diagByHorse[$cnR][(int) $nR] ?? []) as $cdR) {
                                                $itR = $itemOfR($cdR);
                                                if ($itR !== null && is_int($rowR['scores'][$itR] ?? null)) { $rowR['scores'][$itR] = null; $hit = true; $stripped[$role . ' ' . $nR][] = $itR; }
                                            }
                                            if ($hit) {
                                                $sumR = 0; foreach ((array) $rowR['scores'] as $vR) { if (is_int($vR)) { $sumR += $vR; } }
                                                $rowR['observed_sum'] = $sumR; $rowR['score_status'] = 'partial'; $rowR['total_score'] = null;
                                                $acc['merged'][$nR] = $rowR;
                                            }
                                        }
                                    }
                                    $rk = (($acc['ok'] ?? false) && ($acc['complete'] ?? false) === true) ? $c->markResponseUsed((int) $snap->id, $role, $acc) : null;
                                } finally { $setDry(null); }
                                return [$acc, $rk];
                            });
                            $pc[$fx] = array_map('intval', array_column((array) ($sel['candidates'] ?? []), 'horse_no'));
                        } catch (\Throwable $e) {
                            $pc[$fx] = '公開できない（' . mb_substr($e->getMessage(), 0, 60) . '）';
                        }
                    }
                    // @ANCHOR-20261217-CANDIDATE-ROW-CHECK  なる 12/17：公開予定馬に、なるさんの検査で不一致のある行が使われていないか（馬別。直しありの候補で見る）
                    if (is_array($pc['直しあり'] ?? null)) {
                        $c1 = $k1 === '1st+' ? '追記つき1st' : '原文1st';
                        $parts9 = [];
                        foreach ($pc['直しあり'] as $hn) {
                            $n1 = count($diagByHorse[$c1][$hn] ?? []); $n2 = count($diagByHorse['原文2nd'][$hn] ?? []);
                            $parts9[] = $hn . '番(1st ' . $n1 . '種・2nd ' . $n2 . '種)';
                            $sum[$pn]['候補の馬'] = ($sum[$pn]['候補の馬'] ?? 0) + 1;
                            if ($n1 + $n2 > 0) { $sum[$pn]['候補のうち不一致のある行'] = ($sum[$pn]['候補のうち不一致のある行'] ?? 0) + 1; }
                            if ($n1 === 0 && $n2 === 0) { $sum[$pn]['候補のうち両役とも不一致なし'] = ($sum[$pn]['候補のうち両役とも不一致なし'] ?? 0) + 1; }
                        }
                        $this->line('  公開予定馬の行の不一致（なるさんの検査・種類の数）' . $pn . '：' . implode(' ', $parts9));
                    }
                    // @ANCHOR-20261217-IMPACT-CLASS  なる 12/17：公開予定馬の不一致を「影響なし／影響あり／確認不能」に分ける（原文の組・直しあり）
                    //   影響あり＝不一致の指摘が点の項目（H1〜H5・V2・V5）に当たり、その点を実際に採点に使っている（点の合計が変わる）
                    //   影響なし＝指摘の当たった項目は、サーバーの検査ですでに空欄にしていて採点に使っていない
                    //   確認不能＝根拠・区分・順位など点の項目に結びつかない不一致がある、または診断が途中で止まり見られていない
                    if ($k1 === '1st' && is_array($pc['直しあり'] ?? null)) {
                        $itemOf = static function (string $code): ?string {
                            if (preg_match('/_(H[1-5]|V2|V5)$/', $code, $mm) === 1) { return $mm[1]; }
                            if ($code === 'BANDS621_SCORE_MATERIAL_SIMILAR') { return 'H4'; }
                            if (str_starts_with($code, 'BANDS621_GAP_')) { return 'H3'; }
                            if (str_starts_with($code, 'BANDS621_MARKET_')) { return 'H2'; }
                            return null;
                        };
                        $rank9 = ['影響なし' => 0, '確認不能' => 1, '影響あり' => 2];
                        $parts8 = [];
                        foreach ($pc['直しあり'] as $hn) {
                            $worst = '影響なし'; $det = [];
                            foreach (['1st' => '原文1st', '2nd' => '原文2nd'] as $rl => $cn8) {
                                $row = $usedRows[$rl][$hn] ?? null;
                                if (!is_array($row)) { continue; }
                                $codes = array_keys($diagByHorse[$cn8][$hn] ?? []);
                                $k8 = '影響なし'; $usedItems = []; $unmapped = 0;
                                foreach ($codes as $cd) {
                                    $it = $itemOf($cd);
                                    if ($it === null) { $unmapped++; continue; }
                                    if (is_int($row['scores'][$it] ?? null)) { $usedItems[$it] = (int) $row['scores'][$it]; }
                                }
                                if ($usedItems !== []) { $k8 = '影響あり'; }
                                elseif ($unmapped > 0 || ($codes === [] && ($diagAbort[$cn8] ?? false))) { $k8 = '確認不能'; }
                                if ($rank9[$k8] > $rank9[$worst]) { $worst = $k8; }
                                $det[] = $rl . ' ' . $k8 . ($usedItems ? '（' . implode('・', array_map(static fn($k, $v) => $k . '=' . $v . '点', array_keys($usedItems), $usedItems)) . '）' : '');
                            }
                            $impact[$worst] = ($impact[$worst] ?? 0) + 1;
                            $parts8[] = $hn . '番 ' . $worst . ' [' . implode(' / ', $det) . ']';
                        }
                        $this->line('  公開予定馬の影響の区分（原文の組）：' . implode(' ', $parts8));
                    }
                    $line = '  公開候補 ' . $pn . '：直しなし ' . (is_array($pc['直しなし']) ? json_encode($pc['直しなし']) : $pc['直しなし'])
                          . ' → 直しあり ' . (is_array($pc['直しあり']) ? json_encode($pc['直しあり']) : $pc['直しあり']);
                    if (is_array($pc['直しなし']) && is_array($pc['直しあり'])) {
                        $same = ($pc['直しなし'] === $pc['直しあり']);
                        $line .= '（' . ($same ? '変化なし' : (count(array_diff($pc['直しなし'], $pc['直しあり'])) === 0 && count(array_diff($pc['直しあり'], $pc['直しなし'])) === 0 ? '順番だけ' : $diff($pc['直しなし'], $pc['直しあり']))) . '）';
                        $sum[$pn][$same ? '公開候補 変化なし' : '公開候補 変化あり'] = ($sum[$pn][$same ? '公開候補 変化なし' : '公開候補 変化あり'] ?? 0) + 1;
                    } else { $sum[$pn]['公開できない'] = ($sum[$pn]['公開できない'] ?? 0) + 1; }
                    $this->line($line);
                    if (array_key_exists('指摘の点を外す', $pc)) {
                        $x = $pc['指摘の点を外す']; $y = $pc['直しあり'];
                        if (is_array($x) && is_array($y)) {
                            $plus = array_values(array_diff($x, $y)); $minus = array_values(array_diff($y, $x));
                            $kindR = ($x === $y) ? '変化なし' : (($plus === [] && $minus === []) ? '順番だけ' : '入れ替わりあり');
                            $sum['指摘の点を外した組み直し'][$kindR] = ($sum['指摘の点を外した組み直し'][$kindR] ?? 0) + 1;
                            $this->line('  指摘の点を外して組み直し：' . json_encode($x) . '（今 ' . json_encode($y) . '）→ ' . $kindR . ($plus ? '・入った ' . json_encode($plus) : '') . ($minus ? '・外れた ' . json_encode($minus) : '') . '・外した項目 ' . count($stripped) . '行');
                        } else { $this->line('  指摘の点を外して組み直し：' . (is_array($x) ? '' : $x)); $sum['指摘の点を外した組み直し']['組み立てできない'] = ($sum['指摘の点を外した組み直し']['組み立てできない'] ?? 0) + 1; }
                    }
                }
            }
            $this->line('');
            $this->line('==== まとめ（答え：結果＝件数・頭数）：' . json_encode($sum, JSON_UNESCAPED_UNICODE));
            foreach ($why as $cn => $list) { arsort($list); $this->line('==== 直しありで行・項目を外した理由 ' . $cn . '（種類＝頭数）：' . json_encode($list, JSON_UNESCAPED_UNICODE)); }
            $this->line('==== 公開予定馬の影響の区分（原文の組・6レース）：' . json_encode($impact ?? [], JSON_UNESCAPED_UNICODE));
            foreach ($blankStat as $cn => $bs) { $bs['レース'] = count($bs['レース'] ?? []); $this->line('==== ⑫ 系統は書いてあるのに点が空欄の行 ' . $cn . '（直しあり）：' . json_encode($bs, JSON_UNESCAPED_UNICODE)); }
            $this->line('==== 終わり（DBは変えていません）');
        } catch (\Throwable $e) {
            $this->error('例外: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
        } finally {
            $setDry(null);
            $A::$validationSaveOff = false;
            $SE::$refOwnerPerItem = $keepOwner; $I::$similarNoSupportFromOwnStats = $keepSim;
            self::yellowTrialEnd($tmp, $made);
            self::$trialBands621 = false;
        }
    }

    /**
     * @ANCHOR-20261214-CORRECTION-MOCK  【0円・外部へ送らない】訂正の道すじの模擬の試験（なる 12/14 指示書 第9節）
     *   値：レース:bands621:場面　（例 20261213-5-06-4-8:bands621:good）
     *   場面：off＝訂正の設定が「切」／good＝サーバーが整えた行を訂正として返す模擬／full＝2nd の検査済みの行を借りて全項目をそろえた模擬（1st の訂正として返す。実際のAIの訂正ではない）／outscope＝good に加えて許可の範囲の外の馬も書き換えた模擬／
     *         broken＝読めない模擬の訂正／timeout＝訂正が返らない（通信の失敗の模擬）／notime＝訂正を送る時間が残っていない／onerole＝1st の初回が読めない（片役だけで統合）
     *   ・初回の返事は、今朝の有料の試験（世代900）で保存した返事をそのまま差し込む。訂正の返事は模擬。外部のAIへは1回も送らない（AiController::$trialReplyProvider）
     *   ・123 の .env の訂正の設定（never）は変えない。この実行の中だけ BaganrikiSendConfig::$trialFixPolicy で切り替える
     *   ・DB は1つのトランザクションの中で動かし、最後に必ず巻き戻す（世代900の記録は元のまま残る）
     *   ・模擬が通っても「実際のAIが訂正できた」実績には数えない
     */
    private function runPredictionCorrectionMock(string $arg): void
    {
        if (preg_match('/^(\d{8}-\d+-\d+-\d+-\d+):bands621:(off|good|full|outscope|broken|timeout|notime|onerole)$/', $arg, $m) !== 1) {
            $this->error('値は 20261213-5-06-4-8:bands621:good の形で指定してください（場面：off／good／full／outscope／broken／timeout／notime／onerole）'); return;
        }
        $raceId = $m[1]; $case = $m[2];
        $p = explode('-', $raceId);
        $d = substr($p[0], 0, 4) . '-' . substr($p[0], 4, 2) . '-' . substr($p[0], 6, 2); $k = $p[1]; $b = $p[2]; $dy = $p[3]; $rc = (int) $p[4];
        $NS = '\\App\\Http\\Controllers\\Api\\';
        $W = $NS . 'BaganrikiWorker'; $T = $NS . 'BaganrikiTime'; $A = $NS . 'AiController'; $S = $NS . 'BaganrikiCandidateSelection'; $SC = $NS . 'BaganrikiSendConfig';
        self::$trialBands621 = true;
        $tmp = ''; $made = []; $inTx = false;
        try {
            [$tmp, $made] = self::yellowTrialBegin();
            $c = app($A);
            $SC::$promptFileTag = 'private';
            $old = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', $raceId)->where('generation', 900)->first();
            if ($old === null || (string) ($old->release_version ?? '') !== $S::VERSION_BANDS621) { throw new \RuntimeException('このレースには、第6.2.1版の試験の記録（世代900）がありません'); }
            $stored = []; $dur = []; $replyDeadlineUs = null;
            foreach (['1st', '2nd'] as $role) {
                $a0 = \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $old->id)->where('role', $role)->where('attempt_no', 0)->where('status', $W::RECEIVED)->first();
                if ($a0 === null) { throw new \RuntimeException($role . ' の保存済みの返事がありません'); }
                $stored[$role] = (string) $a0->raw_response;
                $dur[$role] = ($a0->reserved_at !== null && $a0->received_at !== null) ? max(1000000, (int) $W::dbUs((string) $a0->received_at) - (int) $W::dbUs((string) $a0->reserved_at)) : 40000000;   // 今朝の実際の「送ってから返るまで」
            }
            $oldHash = (string) $old->snapshot_hash;
            $rr = \DB::table('t_horse_odds_finder_races')->where('date', $d)->where('kaisuu', $k)->where('basho', $b)->where('day', $dy)->where('race', $rc)->first();
            if ($rr === null) { throw new \RuntimeException('レースが見つかりません：' . $raceId); }
            $this->line('==== 訂正の模擬の試験：' . $raceId . ' 場面=' . $case . '（外部のAIへは送りません・0円・DBは最後に巻き戻します）');
            \DB::beginTransaction(); $inTx = true;
            // self::hideGen900InTransaction($raceId);   // 旧（12/14 13:36）凍結し直すと指紋が毎回変わり、保存済みの返事と合わなかった
            // 凍結（世代900）はそのまま使い、送信より後にできた記録だけをトランザクションの中で外す（最後に巻き戻すので元に戻る）
            $oid = (int) $old->id;
            $aids = \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $oid)->pluck('id')->all();
            if ($aids !== []) { \DB::table('t_horse_odds_finder_validation_results')->whereIn('attempt_id', $aids)->delete(); }
            foreach (['t_horse_odds_finder_publications', 't_horse_odds_finder_publication_intents', 't_horse_odds_finder_ai_attempts', 't_horse_odds_finder_medium_selections'] as $tb) { \DB::table($tb)->where('snapshot_id', $oid)->delete(); }
            \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $oid)->whereNotIn('kind', ['PREDICTION_EXPECTED_AUDIT', 'METRICS_SELECTION_SPEC', 'SALES_CLOSE_SOURCE'])->delete();
            \DB::table('t_horse_odds_finder_live_states')->where('snapshot_id', $oid)->update(['response_revision' => 0, 'publication_revision' => 0, 'latest_publication_id' => null]);
            $SC::$trialFixPolicy = ($case === 'off') ? 'never' : 'contract';
            $A::$trialReplyCalls = 0;
            $log = [];
            $mockOk = static fn(string $raw): array => ['ok' => true, 'raw' => $raw, 'complete' => true, 'code' => null, 'reason' => null,
                'usage' => null, 'model' => 'trial-mock', 'stop' => 'end_turn', 'wire_encoding' => null, 'wire_bytes' => null, 'wire_sha256' => null];
            $A::$trialReplyProvider = function (string $role, string $system, string $user, ?int $sid) use (&$log, $stored, $case, $c, $mockOk, $dur, &$replyDeadlineUs, $W): ?array {
                $isFix = (strpos($user, 'fix_request') !== false);
                if (!$isFix) {
                    // 試しの時計を、今朝の実際の返事までの時間だけ進める（notime のときは応答期限の10秒前まで進める）
                    $W::setTestNow(($case === 'notime' && is_int($replyDeadlineUs)) ? $replyDeadlineUs - 10 * 1000000 : $W::nowUs() + (int) $dur[$role]);
                    $log[] = $role . ' 初回：保存済みの返事を差し込み' . (($case === 'onerole' && $role === '1st') ? '（この場面では読めない返事に差し替え）' : '');
                    if ($case === 'onerole' && $role === '1st') { return $mockOk('これは模擬の読めない返事です'); }
                    return $mockOk($stored[$role]);
                }
                $log[] = $role . ' 訂正の依頼が来た（依頼の本文 ' . strlen($user) . ' バイト）';
                $W::setTestNow($W::nowUs() + 30 * 1000000);   // 訂正の返事は30秒かかった、という模擬
                if ($case === 'timeout') {
                    $log[] = $role . ' 訂正：返らない模擬（通信の失敗）';
                    return ['ok' => false, 'raw' => '', 'complete' => false, 'code' => 'CONNECTION', 'reason' => '模擬：訂正が返りませんでした', 'usage' => null, 'model' => null, 'stop' => null];
                }
                if ($case === 'broken') { $log[] = $role . ' 訂正：読めない模擬'; return $mockOk('これは模擬の読めない訂正です'); }
                // good／outscope：初回の返事のうち、許可の範囲（repair_scope）の馬の行を、サーバーが整えた行（normal_kept）に置き換えて返す
                $raw = $stored[$role];
                if (preg_match('/^(.*<<<BAGANRIKI_V041_R8_BEGIN>>>\s*)(.*?)(\s*<<<BAGANRIKI_V041_R8_END>>>.*)$/s', $raw, $mm) !== 1) { $log[] = $role . ' 訂正：初回の返事の枠が読めないので、そのまま返す'; return $mockOk($raw); }
                $j = json_decode($mm[2]);
                if (!is_object($j) || !is_array($j->horses ?? null)) { $log[] = $role . ' 訂正：初回の返事が読めないので、そのまま返す'; return $mockOk($raw); }
                $ins = $c->inspectAiResponse((int) $sid, $role, 0);
                $scope = (array) ($ins['repair_scope'] ?? []);
                $scopeNos = [];
                foreach (['horses', 'summary_horses', 'presentation_horses'] as $sk) { foreach ((array) ($scope[$sk] ?? []) as $n0) { $scopeNos[(int) $n0] = true; } }
                $kept = (array) ($ins['normal_kept'] ?? []);
                $borrow = [];
                if ($case === 'full' && $role === '1st') {
                    // 2nd の、検査を通った行（7項目そろい）を借りる。公開の欄（public_candidate・nonselect_reason）は 1st の元の行のまま
                    $ins2 = $c->inspectAiResponse((int) $sid, '2nd', 0);
                    foreach ((array) ($ins2['normal_kept'] ?? []) as $bn => $brow) { if (is_array($brow)) { unset($brow['public_candidate'], $brow['nonselect_reason']); $borrow[(int) $bn] = $brow; } }
                    $j2 = (preg_match('/<<<BAGANRIKI_V041_R8_BEGIN>>>\s*(.*?)\s*<<<BAGANRIKI_V041_R8_END>>>/s', $stored['2nd'], $m2) === 1) ? json_decode($m2[1]) : null;
                    if (is_object($j2)) { foreach (['band_ranks', 'evidence_band_ranks', 'selection_ranks'] as $rk) { if (isset($j2->$rk)) { $j->$rk = $j2->$rk; } } }
                    $kept = $borrow + $kept;
                    $log[] = '1st 訂正：2nd の検査済みの行を ' . count($borrow) . '頭ぶん借りた（順位表3つも 2nd のものに置き換え）';
                }
                $replaced = []; $noKept = []; $outside = null;
                foreach ($j->horses as $i => $row) {
                    if (!is_object($row) || !is_int($row->horse_no ?? null)) { continue; }
                    $n = $row->horse_no;
                    if (isset($scopeNos[$n])) {
                        if (is_array($kept[$n] ?? null)) {
                            $new = new \stdClass();
                            foreach (get_object_vars($row) as $kk => $vv) { $new->$kk = array_key_exists($kk, $kept[$n]) ? $kept[$n][$kk] : $vv; }
                            $j->horses[$i] = $new; $replaced[] = $n;
                        } else { $noKept[] = $n; }
                    } elseif ($case === 'outscope' && $outside === null && is_string($row->explanation ?? null)) {
                        $row->explanation = $row->explanation . '（模擬：許可の範囲の外の書き換え）'; $outside = $n;
                    }
                }
                if ($case === 'outscope' && $outside === null) {
                    // 全頭が許可の範囲に入っているとき：許可されていない欄（公開候補の一覧）を書き換える
                    if (empty($scope['public_candidates']) && is_array($j->public_candidates ?? null)) { $j->public_candidates = array_reverse($j->public_candidates); $j->public_candidates[] = 99; $outside = 'public_candidates（並びを逆にして99番を足した）'; }
                }
                $log[] = $role . ' 訂正：模擬を作った（許可の範囲 ' . json_encode($scope, JSON_UNESCAPED_UNICODE) . '／整えた行に置き換えた馬 ' . json_encode($replaced) . '／整えた行が無い馬 ' . json_encode($noKept)
                       . ($case === 'outscope' ? '／範囲の外で書き換えた馬 ' . json_encode($outside) : '') . '）';
                return $mockOk($mm[1] . json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . $mm[3]);
            };
            $st = $T::normalizeRaceStartClock((string) ($rr->start_time ?? ''));
            $anchorUs = (int) $T::us($d . 'T' . $st . '+09:00');
            $freezeClock = $anchorUs + $T::INPUT_FREEZE_OFFSET_SEC * 1000000 + 3000000;
            $W::setTestNow($freezeClock);
            // 凍結し直さない（今朝の世代900の凍結をそのまま使う）
            $snap = \DB::table('t_horse_odds_finder_snapshots')->where('id', $oid)->first();
            $sid = $oid;
            $this->line('  凍結：今朝の試験のものをそのまま使います（id=' . $sid . '・指紋 ' . substr((string) $snap->snapshot_hash, 0, 12) . '）');
            $frozenFn = new \ReflectionMethod($A, 'expectedFrozen'); $frozenFn->setAccessible(true);
            $sendClock = $freezeClock;
            foreach (['1st', '2nd'] as $role) {
                $ready = $frozenFn->invoke(null, $snap, $role)->readyAt();
                $sendClock = max($sendClock, (int) $ready->format('U') * 1000000 + (int) $ready->format('u') + 2000000);
            }
            $live0 = \DB::table('t_horse_odds_finder_live_states')->where('snapshot_id', $sid)->first();
            $dl0 = $W::deadlines($snap, $live0);
            if (($dl0['ok'] ?? false) && is_int($dl0['reply'] ?? null)) { $replyDeadlineUs = $dl0['reply']; }
            $this->line('  応答期限まで（送信の時刻から）: ' . ($replyDeadlineUs === null ? '読めません' : round(($replyDeadlineUs - $sendClock) / 1000000) . '秒') . '／今朝の返事までの時間 1st ' . round($dur['1st'] / 1000000) . '秒・2nd ' . round($dur['2nd'] / 1000000) . '秒');
            foreach (($case === 'full' ? ['2nd', '1st'] : ['1st', '2nd']) as $role) {   // full は 2nd の行を借りるので 2nd を先に
                $W::setTestNow($sendClock);
                $fs = $c->sendInitialAiRequest($sid, $role);
                $this->line(sprintf('  %s 初回: %s %s', $role, (string) ($fs['code'] ?? ''), mb_substr((string) ($fs['reason'] ?? ''), 0, 220)));
                if (is_array($fs['fix'] ?? null)) { $this->line('    訂正: ' . json_encode(array_intersect_key($fs['fix'], ['sent' => 1, 'ok' => 1, 'code' => 1, 'reason' => 1]), JSON_UNESCAPED_UNICODE)); }
            }
            foreach (['1st', '2nd'] as $role) {
                if (!$A::roleSettled($sid, $role)['settled']) {
                    $rv = $c->resumeReceivedRole($sid, $role);
                    $this->line(sprintf('  %s 検査・訂正: %s %s', $role, (string) ($rv['code'] ?? ''), mb_substr((string) ($rv['reason'] ?? ''), 0, 220)));
                    if (is_array($rv['fix'] ?? null)) { $this->line('    訂正: ' . json_encode(array_intersect_key($rv['fix'], ['sent' => 1, 'ok' => 1, 'code' => 1, 'reason' => 1]), JSON_UNESCAPED_UNICODE)); }
                }
                foreach (\DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $sid)->where('role', $role)->orderBy('attempt_no')->get() as $x) {
                    $this->line(sprintf('    %s 回%d（0＝初回・1＝訂正）: %s 受信=%sバイト %s', $role, (int) $x->attempt_no, (string) $x->status, strlen((string) ($x->raw_response ?? '')), mb_substr((string) ($x->failure_reason ?? ''), 0, 160)));
                    if ((int) $x->attempt_no === 0 && $x->received_at !== null && is_int($replyDeadlineUs)) {
                        $leftSec = (int) floor(($replyDeadlineUs - (int) $W::dbUs((string) $x->received_at)) / 1000000);
                        $this->line(sprintf('    %s 初回の返事が届いた時点の、応答期限までの残り: %d秒（訂正を送るには最低 %d秒）→ %s', $role, $leftSec, $A::CORRECTION_MIN_SEC, $leftSec >= $A::CORRECTION_MIN_SEC ? '訂正を送れる' : '時間が足りず訂正を送れない'));
                    }
                }
                try {
                    $acc = $c->acceptedHorsesOf($sid, $role);
                    $elig = count(array_filter((array) ($acc['merged'] ?? []), static fn($r0) => is_array($r0) && (($r0['eligibility'] ?? '') === 'ELIGIBLE')));
                    $full = count(array_filter((array) ($acc['merged'] ?? []), static fn($r0) => is_array($r0) && (($r0['eligibility'] ?? '') === 'ELIGIBLE') && (($r0['score_status'] ?? '') === 'complete')));
                    $this->line(sprintf('    %s 採否: %s %s ／使える馬 %d頭（候補になれる馬 %d頭・うち7項目そろう %d頭）／訂正を反映 %s・救済 %s・飛ばし %s', $role, (string) ($acc['code'] ?? ''), mb_substr((string) ($acc['reason'] ?? ''), 0, 200),
                        count((array) ($acc['merged'] ?? [])), $elig, $full, json_encode($acc['applied'] ?? []), json_encode($acc['rescued'] ?? []), json_encode($acc['skipped'] ?? [])));
                } catch (\Throwable $e) { $this->line('    ' . $role . ' 採否: 例外 ' . mb_substr($e->getMessage(), 0, 200) . ' @' . basename($e->getFile()) . ':' . $e->getLine()); }
                foreach (\DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $sid)->where('kind', 'R122_ROLE_SETTLED')->get(['diagnostics', 'related_id']) as $ev) {
                    $dj = json_decode((string) $ev->diagnostics, true);
                    if (strpos((string) ($ev->related_id ?? '') . json_encode($dj), $role) === false) { continue; }
                    if (is_array($dj)) { $this->line('    ' . $role . ' 採否確定の記録（' . (string) ($ev->related_id ?? '') . '）: ' . json_encode(array_intersect_key($dj, ['resolve_code' => 1, 'merged' => 1, 'fix_sent' => 1, 'inspect_code' => 1, 'fix_policy' => 1, 'fix_policy_reason' => 1, 'fix_skipped' => 1]), JSON_UNESCAPED_UNICODE)); }
                }
            }
            $lastAt = \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $sid)->where('status', $W::RECEIVED)->max('received_at');
            if ($lastAt !== null) { $W::setTestNow(max($W::nowUs(), (int) $W::dbUs((string) $lastAt) + 1000000)); }
            $pb = $c->publishWhenReady($sid, ['now_us' => $W::nowUs()]);
            $this->line('  公開の判定: ' . (($pb['ok'] ?? false) ? 'OK' : 'NG') . ' ' . (string) ($pb['code'] ?? '') . ' ' . mb_substr((string) ($pb['reason'] ?? ''), 0, 300));
            $this->line('  なるさんの検査（統合 checkMerge・復旧 checkRecovery）: ' . json_encode($S::$lastBands621Checks, JSON_UNESCAPED_UNICODE));
            $pub = \DB::table('t_horse_odds_finder_publications')->where('snapshot_id', $sid)->orderByDesc('id')->first();
            if ($pub !== null) { $this->line('  公開の候補: ' . mb_substr((string) ($pub->candidates ?? ''), 0, 400)); }
            $np = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $sid)->where('kind', 'PREDICTION_NOT_PUBLISHED')->value('diagnostics');
            if ($np !== null) { $this->line('  予想を出せなかった記録: ' . mb_substr((string) $np, 0, 400)); }
            foreach ($log as $ln) { $this->line('  差し込みの記録: ' . $ln); }
            $this->line('  差し込んだ返事の回数: ' . $A::$trialReplyCalls . '（外部のAIへ送った回数は0。差し込み口で必ず戻るため）');
            $this->info('==== 終わりました（DBは巻き戻します。本番の設定は変えていません）');
        } catch (\Throwable $e) {
            $this->error('例外: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
        } finally {
            if ($inTx) { try { while (\DB::transactionLevel() > 0) { \DB::rollBack(); } } catch (\Throwable $e) { $this->error('巻き戻しで例外: ' . $e->getMessage()); } }
            $A::$trialReplyProvider = null;
            $SC::$trialFixPolicy = null;
            $W::setTestNow(null);
            $SC::$promptFileTag = null;
            self::yellowTrialEnd($tmp, $made);
            self::$trialBands621 = false;
            $left = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', $raceId)->where('generation', 900)->first();
            $this->line('  巻き戻しの確認: 世代900の凍結 ' . ($left === null ? '無い（異常）' : ('id=' . $left->id . ' 指紋 ' . substr((string) $left->snapshot_hash, 0, 12)))
                . '／訂正の枠 ' . ($left === null ? '-' : \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $left->id)->where('attempt_no', 1)->count()) . '件（0なら元のまま）');
        }
    }

    /**
     * @ANCHOR-20261206-R24-YELLOW-PRIVATE  【課金あり】第24稿（黄色期待値数・強化版）で、指定した1レースを実際に両AIへ送り、検査・訂正・公開の判定まで通します。
     *   ・この実行の中だけ第24稿にします（yellowTrialBegin）。本番の contract.json・スイッチは変えません。
     *   ・記録は試験の世代（900）として DB に残します。お客様の画面（世代0）には出ません。前からある非公開試験（--prediction-expected-private）と同じ流れです。
     *   ・料金の歯止め：この実行で新しく使えるのは、そのときの記録＋3ドルまで。
     *   ・見るもの：1st・2nd それぞれ、送ってから返事が届くまでの秒数（3分に収まるか）／検査を通る馬の数／公開できるか／最後の1枠の判定
     */
    private function runPredictionYellowPrivate(string $raceId): void
    {
        // @ANCHOR-20261214-BANDS621  「20261213-5-06-4-1:bands621」で、第6.2.1版（新しい人気帯・全頭計算）として試す
        self::$trialBands621 = false;
        if (substr($raceId, -9) === ':bands621') { self::$trialBands621 = true; $raceId = substr($raceId, 0, -9); }
        $p = explode('-', $raceId);
        if (count($p) !== 5 || preg_match('/^\d{8}$/', $p[0]) !== 1) { $this->error('レースは 20261206-4-07-2-11 の形（race_id）で指定してください'); return; }
        $d = substr($p[0], 0, 4) . '-' . substr($p[0], 4, 2) . '-' . substr($p[0], 6, 2); $k = $p[1]; $b = $p[2]; $dy = $p[3]; $rc = (int) $p[4];
        $NS = '\\App\\Http\\Controllers\\Api\\';
        $W = $NS . 'BaganrikiWorker'; $T = $NS . 'BaganrikiTime'; $A = $NS . 'AiController'; $S = $NS . 'BaganrikiCandidateSelection';
        $ver = self::$trialBands621 ? $S::VERSION_BANDS621 : $S::VERSION_SEVEN_ITEMS_YELLOW_BOUNDARY;
        $verName = self::$trialBands621 ? '第6.2.1版（新しい人気帯・全頭計算）' : '第24稿（黄色期待値数・強化版）';
        $tmp = ''; $made = [];
        try {
            [$tmp, $made] = self::yellowTrialBegin();
            $c = app($A);
            ($NS . 'BaganrikiSendConfig')::$promptFileTag = 'private';
            $rr = \DB::table('t_horse_odds_finder_races')->where('date', $d)->where('kaisuu', $k)->where('basho', $b)->where('day', $dy)->where('race', $rc)->first();
            if ($rr === null) { throw new \RuntimeException('レースが見つかりません：' . $raceId); }
            $old = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', $raceId)->where('generation', 900)->first();
            if ($old !== null && (string) ($old->release_version ?? '') !== $ver) {
                throw new \RuntimeException('このレースには、別の版で作った試験の記録（世代900）が残っています。別のレースを指定してください');
            }
            $st = $T::normalizeRaceStartClock((string) ($rr->start_time ?? ''));
            $anchorUs = (int) $T::us($d . 'T' . $st . '+09:00');
            $freezeClock = $anchorUs + $T::INPUT_FREEZE_OFFSET_SEC * 1000000 + 3000000;
            $W::setTestNow($freezeClock);
            $cap = number_format($A::spentTodayUsd($W::nowUs()) + 3.0, 4, '.', '');
            foreach (['BAGANRIKI_PREDICTION_BUDGET_USD_DAY' => $cap] as $kk => $vv) { putenv("{$kk}={$vv}"); $_ENV[$kk] = $vv; $_SERVER[$kk] = $vv; }
            $this->line('==== ' . $verName . 'の有料の試し：' . $raceId . '（料金の上限：記録上 ' . $cap . 'ドルまで。本番の設定は変えません）');
            $t0 = microtime(true);
            $f = $c->freezePredictionInput($d, $k, $b, $dy, $rc, [], 'REPLAY');
            $this->line('  凍結: ' . ($f['ok'] ? 'OK' : 'NG') . ' ' . ($f['code'] ?? '') . ' ' . ($f['reason'] ?? '') . (($f['skipped'] ?? false) ? '（前に作った世代900を使います）' : ''));
            if (!$f['ok']) { return; }
            $snap = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', $f['race_id'])->where('generation', 900)->first();
            if ($snap === null || (string) ($snap->release_version ?? '') !== $ver) { throw new \RuntimeException('凍結の版が' . $verName . 'ではありません'); }
            $sid = (int) $snap->id;
            if (self::$trialBands621) { $this->line('  なるさんの検査（凍結のとき：checkYellowInput・checkFrozenPair）: ' . (string) ($A::$bands621FreezeCheckLast ?? '（前に作った凍結を使ったので、今回はかけていません）')); }
            $in1 = json_decode((string) $snap->input_json_1st, true);
            $this->line('  出走 ' . (int) ($in1['N'] ?? 0) . '頭 枠 1st=' . (string) $snap->quota_1st . ' 2nd=' . (string) $snap->quota_2nd
                        . ' 黄色 方式=' . json_encode($in1['yellow_expected_v2']['method_by_band'] ?? null) . ' 使える頭数=' . json_encode($in1['yellow_expected_v2']['valid_counts'] ?? null));
            // 送ってよい時刻（凍結した資料のうち一番遅く手に入ったものの時刻）より前だと、送信の窓の検査（EXPECTED_SEND_WINDOW）で止まります。
            //   本番では時計が自然に進んでいるので起きません。試しでは、凍結直後と「送ってよい時刻の2秒後」の遅い方を送信の時刻にします
            $frozenFn = new \ReflectionMethod($A, 'expectedFrozen'); $frozenFn->setAccessible(true);
            $sendClock = $freezeClock;
            foreach (['1st', '2nd'] as $role) {
                $ready = $frozenFn->invoke(null, $snap, $role)->readyAt();
                $readyUs = (int) $ready->format('U') * 1000000 + (int) $ready->format('u');
                $sendClock = max($sendClock, $readyUs + 2000000);
            }
            $this->line('  送信の時刻（試しの時計）：発走の ' . round(($anchorUs - $sendClock) / 1000000) . '秒前（凍結は ' . round(($anchorUs - $freezeClock) / 1000000) . '秒前）');
            foreach (['1st', '2nd'] as $role) {
                // 本番は 1st と 2nd を同時に送るので、試しでも 2nd を送る前に時計を送信の時刻へ戻します
                $W::setTestNow($sendClock);
                $s0 = microtime(true);
                $fs = $c->sendInitialAiRequest($sid, $role);
                $this->line(sprintf('  %s 初回: %s %s（送ってから返るまで %.0f秒）', $role, (string) ($fs['code'] ?? ''), mb_substr((string) ($fs['reason'] ?? ''), 0, 200), microtime(true) - $s0));
            }
            foreach (['1st', '2nd'] as $role) {
                if (!$A::roleSettled($sid, $role)['settled']) {
                    $s0 = microtime(true);
                    $rv = $c->resumeReceivedRole($sid, $role);
                    $this->line(sprintf('  %s 検査・訂正: %s %s（%.0f秒）', $role, (string) ($rv['code'] ?? ''), mb_substr((string) ($rv['reason'] ?? ''), 0, 200), microtime(true) - $s0));
                }
                foreach (\DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $sid)->where('role', $role)->orderBy('attempt_no')->get() as $x) {
                    $sent = json_decode((string) ($x->sent_request ?? ''), true);
                    $sec = ($x->reserved_at !== null && $x->received_at !== null) ? round(((int) $W::dbUs((string) $x->received_at) - (int) $W::dbUs((string) $x->reserved_at)) / 1000000, 1) : null;
                    $this->line(sprintf('    %s 回%d: %s 形式=%s 送信=%sバイト 受信=%sバイト 記録上の秒数=%s %s', $role, (int) $x->attempt_no, (string) $x->status,
                        (string) ($sent['format'] ?? '-'), is_array($sent) ? strlen((string) ($sent['user_json'] ?? '')) : '-', strlen((string) ($x->raw_response ?? '')),
                        $sec === null ? '-' : (string) $sec, mb_substr((string) ($x->failure_reason ?? ''), 0, 120)));
                }
            }
            $lastAt = \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $sid)->where('status', $W::RECEIVED)->max('received_at');
            if ($lastAt !== null) { $W::setTestNow(max($W::nowUs(), (int) $W::dbUs((string) $lastAt) + 1000000)); }
            $pb = $c->publishWhenReady($sid, ['now_us' => $W::nowUs()]);
            $this->line('  公開の判定: ' . (($pb['ok'] ?? false) ? 'OK' : 'NG') . ' ' . (string) ($pb['code'] ?? '') . ' ' . mb_substr((string) ($pb['reason'] ?? ''), 0, 300));
            if (self::$trialBands621) { $this->line('  なるさんの検査（統合 checkMerge・復旧 checkRecovery）: ' . json_encode($S::$lastBands621Checks, JSON_UNESCAPED_UNICODE)); }
            foreach (['1st', '2nd'] as $role) {
                try {
                    ($NS . 'BaganrikiResponseInspection')::$salvageWhy = [];
                    $ins = $c->inspectAiResponse($sid, $role, 0);
                    $codes = [];
                    foreach ((array) ($ins['diag']['findings'] ?? []) as $fd) { $cd = (string) ($fd['code'] ?? ''); $codes[$cd] = ($codes[$cd] ?? 0) + 1; }
                    ksort($codes);
                    $elig = count(array_filter((array) ($ins['normal'] ?? []), static fn($r) => (($r['eligibility'] ?? '') === 'ELIGIBLE')));
                    $this->line(sprintf('  検査 %s: %s %s 整え=%d件 使える馬=%d頭（うち候補になれる馬=%d頭、根拠を組み直した馬=%d頭）', $role, (string) ($ins['code'] ?? ''), mb_substr((string) ($ins['reason'] ?? ''), 0, 160),
                        count((array) ($ins['tidied'] ?? [])), count((array) ($ins['normal'] ?? [])), $elig,
                        count(array_filter((array) ($ins['salvage_detail'] ?? []), static fn($x) => !empty($x['rebuilt'])))));
                    $this->line('    指摘の種類と数: ' . json_encode($codes, JSON_UNESCAPED_UNICODE));
                    if (self::$trialBands621) {
                        $this->line('    なるさんの検査（答え checkReply）: ' . (string) ($ins['diag']['bands621_check'] ?? '（かけていません）'));
                        $refRows = array_values(array_filter((array) ($ins['reply_json']['horses'] ?? []), static fn($h) => is_array($h) && (($h['band'] ?? '') === 'REF')));
                        $this->line('    参考（REF）の馬の行: ' . count($refRows) . '頭 ' . mb_substr(json_encode(array_map(static fn($h) => ['horse_no' => $h['horse_no'] ?? null, 'rank_basis' => $h['rank_basis'] ?? null, 'public_candidate' => $h['public_candidate'] ?? null, 'nonselect_reason' => $h['nonselect_reason'] ?? null], $refRows), JSON_UNESCAPED_UNICODE), 0, 300));
                    }
                    foreach (array_slice((array) ($ins['tidied'] ?? []), 0, 3) as $tn) { $this->line('    整え: ' . mb_substr((string) $tn, 0, 200)); }
                    foreach (array_slice(($NS . 'BaganrikiResponseInspection')::$salvageWhy, 0, 3, true) as $wn => $wy) { $this->line('    組み直せない ' . $wn . '番: ' . mb_substr((string) $wy, 0, 300)); }
                    $rj = is_array($ins['reply_json'] ?? null) ? $ins['reply_json'] : [];
                    $this->line('    AI の書いた最後の1枠の判定（yellow_reviews）: ' . mb_substr(json_encode($rj['yellow_reviews'] ?? null, JSON_UNESCAPED_UNICODE), 0, 400));
                    $this->line('    AI の書いた公開候補: ' . json_encode($rj['public_candidates'] ?? null) . '／3指標を書いてきたか: ' . (array_key_exists('race_metrics', $rj) ? 'はい' : 'いいえ') . '／V1 を書いてきた馬: '
                        . count(array_filter((array) ($rj['horses'] ?? []), static fn($h) => is_array($h) && is_array($h['scores'] ?? null) && array_key_exists('V1', $h['scores']))));
                } catch (\Throwable $e) {
                    $this->line('  検査 ' . $role . ': 表示できません ' . mb_substr($e->getMessage(), 0, 200) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
                }
            }
            $pub = \DB::table('t_horse_odds_finder_publications')->where('snapshot_id', $sid)->orderByDesc('id')->first();
            if ($pub !== null) {
                $this->line('  公開の記録: ' . mb_substr((string) json_encode($pub, JSON_UNESCAPED_UNICODE), 0, 500));
            }
            $np = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $sid)->where('kind', 'PREDICTION_NOT_PUBLISHED')->value('diagnostics');
            if ($np !== null) { $this->line('  予想を出せなかった記録: ' . mb_substr((string) $np, 0, 600)); }
            $cost = 0.0;
            foreach (\DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $sid)->where('kind', 'like', '%BUDGET_SETTLE%')->get(['diagnostics']) as $e) {
                $dj = json_decode((string) $e->diagnostics, true); $cost += (float) ($dj['amount_usd'] ?? $dj['actual_usd'] ?? 0);
            }
            $this->line(sprintf('  かかった時間: %.0f秒 ／ 料金の記録: %.4fドル ／ 記録の場所: snapshot_id=%d（世代900）', microtime(true) - $t0, $cost, $sid));
            $this->info('==== 終わりました（記録は世代900としてDBに残しています。お客様の画面には出ません。本番の設定は変えていません）');
        } catch (\Throwable $e) {
            $this->error('例外: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
        } finally {
            $W::setTestNow(null);
            ($NS . 'BaganrikiSendConfig')::$promptFileTag = null;
            self::yellowTrialEnd($tmp, $made);
            self::$trialBands621 = false;
        }
    }
    /**
     * @ANCHOR-20261207-R24-SWITCH-CHECK  切り替えの途中（版が混ざった状態）で、送信の準備と返事の検査が通るかを試します（AIへは送りません・0円）。
     *   値は「モード:日付」。本番の contract.json・本文・スイッチは変えません（この実行の中だけ一時フォルダに向けます）。
     *   ・to24:2026-12-06 … 切り替えた直後を再現。設定は第24稿、今の本文版（E5_SCORE8_R5_20261130_03）は「過去の本文版」へ。
     *                        その日の本番の予想（世代0・今の版で凍結済み）で、送信の準備と返事の検査が通るか
     *   ・back:2026-12-06 … 戻した直後を再現。設定は今の版、第24稿の本文版は「過去の本文版」へ。
     *                        その日の第24稿の試し（世代900・第24稿で凍結済み）で、送信の準備と返事の検査が通るか
     *   ここで作る2つの設定は、木曜の切り替え・12/12 の戻しで使う設定と同じ作り方です（yellowSwitchContract）。
     */
    private function runPredictionYellowSwitchCheck(string $arg): void
    {
        if (preg_match('/^(to24|back):(\d{4}-\d{2}-\d{2})$/', $arg, $m) !== 1) { $this->error('値は to24:2026-12-06 か back:2026-12-06 の形で指定してください'); return; }
        [$all, $mode, $date] = $m;
        $NS = '\\App\\Http\\Controllers\\Api\\';
        $A = $NS . 'AiController'; $T = $NS . 'BaganrikiTime'; $S = $NS . 'BaganrikiCandidateSelection'; $D = $NS . 'BaganrikiDispatch';
        $src = rtrim(storage_path('app/baganriki/prompts/expected'), '/');
        $tmp = rtrim(sys_get_temp_dir(), '/') . '/baganriki_switch_check_' . getmypid();
        $made = [];
        try {
            $made = self::yellowSwitchContract($src, $tmp, $mode);
            foreach (['BAGANRIKI_PREDICTION_EXPECTED' => '1', 'BAGANRIKI_PREDICTION_EXPECTED_DIR' => $tmp] as $k => $v) { putenv("{$k}={$v}"); $_ENV[$k] = $v; $_SERVER[$k] = $v; }
            $S::$allowUnfinishedVersions = true;
            $want = $mode === 'to24' ? $S::VERSION_SEVEN_ITEMS_YELLOW_BOUNDARY : $S::VERSION_EIGHT_ITEMS_TOP5_SWAP;
            if ($S::activeVersion() !== $want) { throw new \RuntimeException('この実行の中で設定を切り替えられませんでした'); }
            $gen = $mode === 'to24' ? 0 : 900;
            $snaps = \DB::table('t_horse_odds_finder_snapshots')->where('race_id', 'like', str_replace('-', '', $date) . '-%')->where('generation', $gen)
                       ->orderBy('race_id')->get();
            $this->line('==== 版が混ざった状態の確認：' . ($mode === 'to24' ? '第24稿に切り替えた直後（今の版で凍結したレース）' : '今の版に戻した直後（第24稿で凍結したレース）')
                        . '　設定の版 ' . $S::activeVersion() . '・本文版 ' . $D::activeRevision() . '　対象 ' . count($snaps) . 'レース（世代' . $gen . '）　AIへは送りません・0円');
            $prep = new \ReflectionMethod($A, 'expectedPrepare'); $prep->setAccessible(true);
            $c = app($A);
            $sum = ['races' => 0, 'prep' => 0, 'inspect' => 0, 'ng' => [], 'versions' => []];
            foreach ($snaps as $snap) {
                $sum['races']++;
                $v = (string) ($snap->release_version ?? '');
                $sum['versions'][$v] = ($sum['versions'][$v] ?? 0) + 1;
                $line = sprintf('%-20s 凍結の版 %s ', (string) $snap->race_id, $v === $S::VERSION_SEVEN_ITEMS_YELLOW_BOUNDARY ? '第24稿' : ($v === $S::VERSION_EIGHT_ITEMS_TOP5_SWAP ? '今の版' : $v));
                \DB::beginTransaction();
                try {
                    $in = json_decode((string) $snap->input_json_1st, true);
                    $A::$testExpectedNowUs = (int) $T::us((string) ($in['input_freeze_at'] ?? '')) + 5000000;
                    foreach (['1st', '2nd'] as $role) {
                        $p = $prep->invoke(null, $snap, $role, null);
                        if (!$p['ok']) { $line .= " {$role}準備: NG " . mb_substr((string) $p['reason'], 0, 120); $sum['ng'][] = $line; continue; }
                        $sum['prep']++;
                        $line .= " {$role}準備: OK";
                        $has = \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $snap->id)->where('role', $role)->where('attempt_no', 0)->whereNotNull('raw_response')->exists();
                        if (!$has) { $line .= '（返事なし）'; continue; }
                        $ins = $c->inspectAiResponse((int) $snap->id, $role, 0);
                        $code = (string) ($ins['code'] ?? '');
                        if (in_array($code, ['OK', 'REPAIRABLE', 'VALID'], true) || (($ins['ok'] ?? false) === true)) { $sum['inspect']++; $line .= " 検査: {$code}"; }
                        else { $line .= " 検査: NG {$code} " . mb_substr((string) ($ins['reason'] ?? ''), 0, 120); $sum['ng'][] = $line; }
                    }
                } catch (\Throwable $e) {
                    $line .= ' 例外: ' . mb_substr($e->getMessage(), 0, 160) . ' @' . basename($e->getFile()) . ':' . $e->getLine();
                    $sum['ng'][] = $line;
                } finally {
                    \DB::rollBack();
                    $A::$testExpectedNowUs = null;
                }
                $this->line($line);
            }
            $this->line('');
            $this->line('==== まとめ　レース ' . $sum['races'] . '（凍結の版 ' . json_encode($sum['versions'], JSON_UNESCAPED_UNICODE) . '）／送信の準備 OK ' . $sum['prep'] . '／返事の検査 OK ' . $sum['inspect']);
            if ($sum['races'] > 0 && $sum['ng'] === []) { $this->info('==== 結果: すべてOK（DBは元に戻しました。本番の設定は変えていません）'); }
            else { $this->error('==== 結果: 不合格（NG ' . count($sum['ng']) . '件。DBは元に戻しました。本番の設定は変えていません）'); foreach ($sum['ng'] as $n) { $this->line('  ' . $n); } }
        } catch (\Throwable $e) {
            $this->error('確認を始められませんでした：' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
        } finally {
            self::yellowTrialEnd($tmp, $made);
        }
    }

    /**
     * @ANCHOR-20261207-R24-SWITCH-CHECK  切り替え用（to24）・戻す用（back）の設定一式を、$dst に作ります。$src（本番の置き場）は読むだけ。
     *   to24：contract.json の版・本文版・本文の指紋を第24稿に。今の本文版を「過去の本文版」に足し、今の本文を versions/<今の本文版>/ に写す。prompts/ の本文2つは第24稿に
     *   back：contract.json は今のまま。第24稿の本文版を「過去の本文版」に足す（第24稿の本文は versions/ にもうある）
     * @return array 作ったファイルの一覧
     */
    private static function yellowSwitchContract(string $src, string $dst, string $mode): array
    {
        $S = '\\App\\Http\\Controllers\\Api\\BaganrikiCandidateSelection';
        // $rev = $S::TEXT_REVISION_SCORE7_YELLOW;   // 旧（〜20261214）
        // @ANCHOR-20261214-BANDS621  $trialBands621 のときは、切り替え先を第6.2.1版にする（mode は 'back' 以外が切り替え用）
        $rev = self::$trialBands621 ? $S::TEXT_REVISION_BANDS621 : $S::TEXT_REVISION_SCORE7_YELLOW;
        $toVersion = self::$trialBands621 ? $S::VERSION_BANDS621 : $S::VERSION_SEVEN_ITEMS_YELLOW_BOUNDARY;
        $toSchema = self::$trialBands621 ? $S::SCHEMA_BANDS621 : $S::SCHEMA_SEVEN_ITEMS_YELLOW_BOUNDARY;
        $made = [];
        $put = static function (string $rel, string $body) use ($dst, &$made): void {
            $path = $dst . '/' . $rel;
            if (!is_dir(dirname($path))) { mkdir(dirname($path), 0700, true); }
            file_put_contents($path, $body); $made[] = $path;
        };
        $c = json_decode((string) file_get_contents($src . '/config/contract.json'), true, 512, JSON_THROW_ON_ERROR);
        $cur = (string) $c['active_text_revision'];
        $p1 = (string) file_get_contents($src . '/prompts/versions/' . $rev . '/prompt_1st.txt');
        $p2 = (string) file_get_contents($src . '/prompts/versions/' . $rev . '/prompt_2nd.txt');
        $r24Hashes = ['prompt_1st.txt' => hash('sha256', $p1), 'prompt_2nd.txt' => hash('sha256', $p2)];
        if ($mode !== 'back') {
            if ($cur === $rev) { throw new \RuntimeException('本番の設定がもう切り替え先の版です'); }
            foreach ((array) $c['system_file_sha256'] as $name => $h) {
                $body = (string) file_get_contents($src . '/prompts/' . $name);
                if (hash('sha256', $body) !== $h) { throw new \RuntimeException('本番の本文が設定の指紋と違います：' . $name); }
                $put('prompts/versions/' . $cur . '/' . $name, $body);
            }
            $c['archived_text_revisions'][$cur] = $c['system_file_sha256'];
            // $c['prompt_version'] = $S::VERSION_SEVEN_ITEMS_YELLOW_BOUNDARY; $c['schema_version'] = $S::SCHEMA_SEVEN_ITEMS_YELLOW_BOUNDARY;   // 旧（〜20261214）
            $c['prompt_version'] = $toVersion; $c['schema_version'] = $toSchema;
            $c['active_text_revision'] = $rev; $c['system_file_sha256'] = $r24Hashes;
            $put('prompts/prompt_1st.txt', $p1); $put('prompts/prompt_2nd.txt', $p2);
        } else {
            if ($cur === $rev) { throw new \RuntimeException('本番の設定が切り替え先の版です（戻す用はいまの版から作ります）'); }
            $c['archived_text_revisions'][$rev] = $r24Hashes;
        }
        $put('config/contract.json', json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $rel = ltrim(substr((string) $file->getPathname(), strlen($src)), '/');
            if (!$file->isFile() || is_file($dst . '/' . $rel) || substr($rel, -9) === '.DS_Store') { continue; }
            $put($rel, (string) file_get_contents((string) $file->getPathname()));
        }
        return $made;
    }
    /**
     * @ANCHOR-20261207-R24-ANSWER-CHECK  第24稿で公開した記録（世代900）を、お客様に返すのと同じ組み立て（predictionAnswerForRace）で読んでみます。
     *   0円（AIへは送らない）・DBは読むだけ・答えの保存（キャッシュ）もしない（世代900を読むときは保存しない作り）。
     *   prediction_timing.log には「live」の行が1レース1行入る（害はない）。
     *   使い方：--prediction-yellow-answer-check=2026-12-06
     */
    /**
     * @ANCHOR-20261214-BANDS621-SHADOW  【課金あり】第6.2.1版の有料の試し（世代900）で 1st に送ったのと同じ入力を、指示文だけ変えて 1st のAIへ送り直し、答えをファイルに残す（控えの試験）。
     *   ・DBの予想の記録（ai_attempts・公開）には何も書かない。本番の設定・指示文も変えない。答えは storage/app/baganriki/bands621_shadow/<名前>/<レース>.json
     *   ・値：「2026-12-13:addendum」＝指示文の後ろに追記文（prompts/trial/addendum_1st_20261214.txt）を足す
     *         「2026-12-13:think」＝指示文はそのまま、考える時間あり（thinking=adaptive）
     *         「2026-12-13:addendum_think」＝両方
     *   ・送るのは 1st だけ・1レース1回・やり直しなし。もう答えのファイルがあるレースは送らない
     *   ・数えるとき：--prediction-score-gap-check=2026-12-13:bands621:shadow=<名前>
     */
    private function runPredictionBands621Shadow(string $arg): void
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2}):(addendum|think|addendum_think)$/', $arg, $m) !== 1) { $this->error('値は 2026-12-13:addendum／:think／:addendum_think の形で指定してください'); return; }
        [$all, $date, $kind] = $m;
        $dir = storage_path('app/baganriki/bands621_shadow/' . $kind);
        if (!is_dir($dir)) { mkdir($dir, 0750, true); }
        $addendum = '';
        if (strpos($kind, 'addendum') !== false) {
            $addFile = storage_path('app/baganriki/prompts/expected/prompts/trial/addendum_1st_20261214.txt');
            if (!is_file($addFile)) { $this->error('追記文のファイルがありません：' . $addFile); return; }
            $addendum = trim((string) file_get_contents($addFile));
        }
        $snaps = \DB::table('t_horse_odds_finder_snapshots')->where('generation', 900)->where('race_id', 'like', str_replace('-', '', $date) . '-%')
            ->where('release_version', 'like', '%bands621%')->orderBy('id')->get(['id', 'race_id']);
        $this->line('==== 控えの試験（1st だけ・' . $kind . '）：' . count($snaps) . 'レース。追記文 ' . strlen($addendum) . 'バイト（指紋 ' . substr(hash('sha256', $addendum), 0, 12) . '）');
        $totalIn = 0; $totalOut = 0;
        foreach ($snaps as $snap) {
            $out = $dir . '/' . (string) $snap->race_id . '.json';
            if (is_file($out)) { $this->line('  ' . $snap->race_id . ' もう答えがあります（送りません）'); continue; }
            $att = \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $snap->id)->where('role', '1st')->where('attempt_no', 0)->first();
            $sent = $att === null ? null : json_decode((string) $att->sent_request, true);
            if (!is_array($sent) || !is_string($sent['system_text'] ?? null) || !is_string($sent['user_json'] ?? null)) { $this->line('  ' . $snap->race_id . ' もとの送信の記録がありません'); continue; }
            $usage = \DB::table('t_horse_odds_finder_audit_events')->where('snapshot_id', $snap->id)->where('kind', 'R122_USAGE')->get(['diagnostics']);
            $model = ''; $maxTokens = 65536;
            foreach ($usage as $u) { $dj = json_decode((string) $u->diagnostics, true); if (($dj['role'] ?? '') === '1st') { $model = (string) ($dj['settings']['model'] ?? ''); $maxTokens = (int) ($dj['settings']['max_tokens'] ?? 65536); } }
            if ($model === '') { $this->line('  ' . $snap->race_id . ' もとの送信の設定が分かりません'); continue; }
            $system = $sent['system_text'] . ($addendum === '' ? '' : "\n\n" . $addendum);
            $t0 = microtime(true);
            try {
                $res = \Illuminate\Support\Facades\Http::withHeaders(['x-api-key' => config('services.anthropic.api_key'), 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json'])
                    ->timeout(240)->post('https://api.anthropic.com/v1/messages', [
                        'model' => $model, 'max_tokens' => $maxTokens,
                        'system' => [['type' => 'text', 'text' => $system, 'cache_control' => ['type' => 'ephemeral']]],
                        'messages' => [['role' => 'user', 'content' => $sent['user_json']]],
                        'thinking' => ['type' => strpos($kind, 'think') !== false ? 'adaptive' : 'disabled'],
                    ]);
            } catch (\Throwable $e) { $this->line('  ' . $snap->race_id . ' 送れませんでした：' . mb_substr($e->getMessage(), 0, 160)); continue; }
            $sec = round(microtime(true) - $t0, 1);
            $j = $res->json();
            if ($res->failed() || !is_array($j)) { $this->line('  ' . $snap->race_id . ' AIがエラーを返しました：' . $res->status() . ' ' . mb_substr((string) $res->body(), 0, 200)); continue; }
            $raw = '';
            foreach ((array) ($j['content'] ?? []) as $blk) { if (($blk['type'] ?? '') === 'text') { $raw .= (string) ($blk['text'] ?? ''); } }
            file_put_contents($out, json_encode(['race_id' => (string) $snap->race_id, 'kind' => $kind, 'model' => $model, 'seconds' => $sec, 'stop' => $j['stop_reason'] ?? null,
                'usage' => $j['usage'] ?? null, 'system_sha256' => hash('sha256', $system), 'original_system_sha256' => hash('sha256', $sent['system_text']), 'user_sha256' => hash('sha256', $sent['user_json']),
                'addendum_sha256' => hash('sha256', $addendum), 'thinking' => strpos($kind, 'think') !== false ? 'adaptive' : 'disabled', 'max_tokens' => $maxTokens, 'snapshot_id' => (int) $snap->id, 'sent_at' => date('c'), 'raw' => $raw], JSON_UNESCAPED_UNICODE));
            $in = (int) ($j['usage']['input_tokens'] ?? 0) + (int) ($j['usage']['cache_creation_input_tokens'] ?? 0) + (int) ($j['usage']['cache_read_input_tokens'] ?? 0);
            $ot = (int) ($j['usage']['output_tokens'] ?? 0); $totalIn += $in; $totalOut += $ot;
            $this->line(sprintf('  %s 返事まで %.1f秒 ／ 入力 %d・出力 %d トークン ／ 答え %d バイト ／ 終わり方 %s', (string) $snap->race_id, $sec, $in, $ot, strlen($raw), (string) ($j['stop_reason'] ?? '')));
        }
        $this->line('==== 終わりました（入力 ' . $totalIn . '・出力 ' . $totalOut . ' トークン）。数えるとき：--prediction-score-gap-check=' . $date . ':bands621:shadow=' . $kind);
    }

    /**
     * @ANCHOR-20261211-SCORE-GAP-CHECK  なる 12/11【2】B の調べ：7項目ごとの採点漏れを3つに分けて数えます（0円・DBは読むだけ・保存しない）。
     *   ① 入力に資料がない（その項目に使う参照がその馬の入力に1つも無い。参照の名前で見分ける目安）
     *   ② 資料があるのに、AIが採点していない（AIの返事で null）
     *   ③ AIは採点したが、サーバの検査で無効（AIの返事では数字、検査後の行で null）
     *   対象：AIが ELIGIBLE とした馬。役（1st／2nd）・帯（A／B／D）ごと。あわせて「帯の適格馬が全頭 complete（＝SCORE の帯）」の数も出します
     */
    private function runPredictionScoreGapCheck(string $date): void
    {
        // @ANCHOR-20261214-BANDS621  「2026-12-13:bands621」で、第6.2.1版の有料の試し（世代900）の答えを数える（この実行の中だけ第6.2.1版の設定にする）
        $gapBands621 = false; $gapTmp = ''; $gapMade = []; $gapShadow = '';
        // 「2026-12-13:bands621:shadow=名前」で、1st の答えを、控えの試験（--prediction-bands621-shadow-1st）のファイルから読む
        $gapDetail = ''; $dryStage = []; $codesOf = [];   // @ANCHOR-20261214-BANDS621-SHADOW-FIX
        if (preg_match('/^(.*):owneritem$/', $date, $om) === 1) { $date = $om[1]; \App\Http\Controllers\Api\BaganrikiSourceEvidence::$refOwnerPerItem = true; $this->line('==== 試験：参照の持ち主違いを「その項目だけ」の扱いにして数えます（本番の決まりは変えません）'); }   // @ANCHOR-20261214-REF-OWNER-PER-ITEM
        if (preg_match('/^(.*):detail=([0-9\-]+)$/', $date, $dm) === 1) { $date = $dm[1]; $gapDetail = $dm[2]; }
        if (preg_match('/^(.*):shadow=([A-Za-z0-9_]+)$/', $date, $sm) === 1) { $date = $sm[1]; $gapShadow = $sm[2]; }
        if (substr($date, -9) === ':bands621') { $gapBands621 = true; $date = substr($date, 0, -9); }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) { $this->error('日付は 2026-12-06 の形で指定してください'); return; }
        if ($gapBands621) {
            self::$trialBands621 = true;
            try { [$gapTmp, $gapMade] = self::yellowTrialBegin(); }
            catch (\Throwable $e) { self::$trialBands621 = false; $this->error('第6.2.1版の設定にできません：' . $e->getMessage()); return; }
            register_shutdown_function(static function () use ($gapTmp, $gapMade) { self::yellowTrialEnd($gapTmp, $gapMade); });
        }
        $c = app(\App\Http\Controllers\Api\AiController::class);
        // $ids = \DB::table('t_horse_odds_finder_snapshots')->where('generation', 900)
        //     ->where('race_id', 'like', str_replace('-', '', $date) . '-%')
        //     ->where('release_version', 'like', '%score7-yellow%')
        //     ->selectRaw('max(id) id')->groupBy('race_id')->pluck('id')->all();   // 旧（〜20261214）試験の世代900だけ
        // @ANCHOR-20261214-SCORE-GAP-CHECK-GEN0  本番の世代0があればそれ、無ければ世代900（なる 12/14【2】【3】）
        $pick = [];
        foreach (\DB::table('t_horse_odds_finder_snapshots')->where('race_id', 'like', str_replace('-', '', $date) . '-%')
            ->where('release_version', 'like', '%score7-yellow%')->orderBy('id')->get(['id', 'race_id', 'generation', 'release_version']) as $r0) {
            if ($gapBands621 !== (strpos((string) $r0->release_version, 'bands621') !== false)) { continue; }   // @ANCHOR-20261214-BANDS621  版を混ぜない
            if ($gapBands621 && (int) $r0->generation !== 900) { continue; }
            $k0 = (string) $r0->race_id; $g0 = (int) $r0->generation;
            if (!isset($pick[$k0]) || ($g0 === 0 && $pick[$k0]['g'] !== 0) || $g0 === $pick[$k0]['g']) { $pick[$k0] = ['id' => (int) $r0->id, 'g' => $g0]; }
        }
        $ids = array_map(static fn($p0) => $p0['id'], array_values($pick));
        sort($ids);
        $items = ['H1', 'H2', 'H3', 'H4', 'H5', 'V2', 'V5'];
        $cross = []; $rankBugs = []; $verdict = [];   // @ANCHOR-20261214-SCORE-GAP-CHECK-GEN0
        \App\Http\Controllers\Api\AiController::$validationSaveOff = true;   // 本番の世代0を読むので、検証結果は書かない
        // その項目に使う参照（名前の目安）。{n} は馬番
        $needs = [
            'H1' => ['/^h{n}_past_/'],
            'H2' => ['/^h{n}_win_odds_/', '/^h{n}_place_/'],
            'H3' => ['/^g/'],
            'H4' => ['/^similar_/'],
            'H5' => ['/^h{n}_place_/'],
            'V2' => ['/^h{n}_past_/'],
            'V5' => ['/^h{n}_place_/'],
        ];
        $t = []; $bands = []; $partialNoNull = []; $reasons = []; $issueCount = [];
        foreach ($ids as $id) {
            $snap = \DB::table('t_horse_odds_finder_snapshots')->where('id', $id)->first();
            foreach (['1st', '2nd'] as $role) {
                $types = null;
                try { $in = \App\Http\Controllers\Api\BaganrikiFrozenInput::forInspection($snap, $role, $types); } catch (\Throwable $e) { continue; }
                $att = \DB::table('t_horse_odds_finder_ai_attempts')->where('snapshot_id', $id)->where('role', $role)
                    ->where('attempt_no', 0)->where('status', 'RECEIVED')->first();
                if ($att === null) { continue; }
                $raw = (string) $att->raw_response;
                if ($gapShadow !== '' && $role === '1st') {
                    $shadowFile = storage_path('app/baganriki/bands621_shadow/' . $gapShadow . '/' . (string) $snap->race_id . '.json');
                    if (!is_file($shadowFile)) { continue; }
                    $raw = (string) (json_decode((string) file_get_contents($shadowFile), true)['raw'] ?? '');
                }
                $rawWhole = $raw;   // @ANCHOR-20261214-BANDS621-SHADOW-FIX  検査にかける返事（控えの試験のときは控えの返事）。目印つきの全文
                $useShadow = ($gapShadow !== '' && $role === '1st');
                if (preg_match('/<<<BAGANRIKI_V041_R8_BEGIN>>>(.*)<<<BAGANRIKI_V041_R8_END>>>/s', $raw, $m)) { $raw = $m[1]; }
                $reply = json_decode(trim($raw), true);
                if (!is_array($reply) || !is_array($reply['horses'] ?? null)) { $reasons[$role]['返事が読めない'] = ($reasons[$role]['返事が読めない'] ?? 0) + 1; continue; }
                // @ANCHOR-20261214-BANDS621  なるさんの答えの検査（checkReply）を、言葉を読み替えた写しでかけた結果を数える（AIの返事そのまま・整える前）
                if ($gapBands621) {
                    try { \App\Support\Baganriki\Bands621::checkReply(\App\Http\Controllers\Api\AiController::bands621CheckerView((array) $in), $reply, true); $bk = 'OK'; }
                    catch (\Throwable $be) { $bk = mb_substr($be->getMessage(), 0, 60); }
                    $bandsReply[$role][$bk] = ($bandsReply[$role][$bk] ?? 0) + 1;
                }
                // 検査がどこで引っかかったか（AIの返事の行そのものを、サーバの検査にかけた結果の種類）
                $parsedOrig = null;
                // try { $parsedOrig = \App\Http\Controllers\Api\BaganrikiCandidateSelection::parseOriginal((string) $att->raw_response, (string) $att->response_hash); } catch (\Throwable $e) { $parsedOrig = null; }   // 旧（〜20261214）控えの試験でも保存済みの答えを数えていた
                // @ANCHOR-20261214-BANDS621-SHADOW-FIX  控えの試験のときは、控えの返事を数える
                try { $parsedOrig = $useShadow ? \App\Http\Controllers\Api\BaganrikiCandidateSelection::parseOriginal($rawWhole, hash('sha256', $rawWhole)) : \App\Http\Controllers\Api\BaganrikiCandidateSelection::parseOriginal((string) $att->raw_response, (string) $att->response_hash); } catch (\Throwable $e) { $parsedOrig = null; }
                if (is_array($parsedOrig) && is_array($parsedOrig['json']['horses'] ?? null)) {
                    $icache = [];
                    foreach ($parsedOrig['json']['horses'] as $i => $row) {
                        if (!is_array($row) || ($row['eligibility'] ?? null) !== 'ELIGIBLE' || !is_int($row['horse_no'] ?? null)) { continue; }
                        try { $codes = \App\Http\Controllers\Api\BaganrikiSourceEvidence::inspectIssues($in, $row, (int) $i, (array) $types, (array) $parsedOrig['map'], $icache, []); }
                        catch (\Throwable $e) { $codes = ['（検査が例外）' . mb_substr($e->getMessage(), 0, 40)]; }
                        if ($codes === []) { $codes = ['（指摘なし）']; }
                        foreach ($codes as $code) { $issueCount[$role][$code] = ($issueCount[$role][$code] ?? 0) + 1; }
                        $codesOf[$role][(int) $id][(int) $row['horse_no']] = $codes;   // @ANCHOR-20261214-BANDS621-SHADOW-FIX
                    }
                }
                $merged = [];
                // try { $acc = $c->acceptedHorsesOf((int) $id, $role); $merged = is_array($acc['merged'] ?? null) ? $acc['merged'] : []; } catch (\Throwable $e) { $merged = []; }   // 旧（〜20261214）控えの試験でも保存済みの答えの検査結果と比べていた
                // @ANCHOR-20261214-BANDS621-SHADOW-FIX  控えの試験のときは、控えの返事を本番と同じ検査に通した結果（保存しない）と比べる
                try {
                    if ($useShadow) { $dry = $c->dryInspectResult((int) $id, $role, $rawWhole); $merged = is_array($dry['normal_kept'] ?? null) ? $dry['normal_kept'] : []; $dryStage[$role][(string) ($dry['stage'] ?? '?') . '/' . (string) ($dry['code'] ?? '')] = ($dryStage[$role][(string) ($dry['stage'] ?? '?') . '/' . (string) ($dry['code'] ?? '')] ?? 0) + 1; }
                    else { $acc = $c->acceptedHorsesOf((int) $id, $role); $merged = is_array($acc['merged'] ?? null) ? $acc['merged'] : []; }
                } catch (\Throwable $e) { $merged = []; $dryStage[$role]['例外 ' . mb_substr($e->getMessage(), 0, 50)] = ($dryStage[$role]['例外 ' . mb_substr($e->getMessage(), 0, 50)] ?? 0) + 1; }
                // 1頭ずつの表（--prediction-score-gap-check=…:detail=レース番号 を付けたとき）
                if ($gapDetail !== '' && (string) $snap->race_id === $gapDetail) {
                    foreach ($reply['horses'] as $h9) {
                        if (!is_array($h9) || ($h9['eligibility'] ?? null) !== 'ELIGIBLE' || !is_int($h9['horse_no'] ?? null)) { continue; }
                        $n9 = $h9['horse_no']; $cells = [];
                        foreach ($items as $k9) {
                            $cells[] = $k9 . '=' . json_encode($h9['scores'][$k9] ?? null) . '→' . (isset($merged[$n9]) ? json_encode($merged[$n9]['scores'][$k9] ?? null) : '行なし') . ' 参照' . json_encode($h9['score_evidence'][$k9]['source_refs'] ?? null);
                        }
                        $this->line('  [' . $role . '] 馬' . $n9 . '（' . ($h9['band'] ?? '?') . '帯）AI ' . ($h9['score_status'] ?? '?') . '・合計' . json_encode($h9['total_score'] ?? null) . ' → 検査後 ' . (isset($merged[$n9]) ? (($merged[$n9]['eligibility'] ?? '?') . '・' . ($merged[$n9]['score_status'] ?? '?') . '・合計' . json_encode($merged[$n9]['total_score'] ?? null)) : '行なし') . ' ｜ 指摘 ' . json_encode($codesOf[$role][(int) $id][$n9] ?? [], JSON_UNESCAPED_UNICODE) . ' ｜ ' . implode(' ／ ', $cells));
                    }
                }
                $complete = [];
                // @ANCHOR-20261214-SCORE-GAP-CHECK-GEN0  なる 12/14【3】：AIの順位表の不具合（非適格の混入・適格の漏れ・重複・他の帯の混入）
                $eligBand = []; $bandOf = [];
                foreach ($reply['horses'] as $h0) {
                    if (!is_array($h0) || !is_int($h0['horse_no'] ?? null)) { continue; }
                    $bandOf[$h0['horse_no']] = (string) ($h0['band'] ?? '?');
                    if (($h0['eligibility'] ?? null) === 'ELIGIBLE') { $eligBand[(string) ($h0['band'] ?? '?')][] = $h0['horse_no']; }
                }
                foreach (['band_ranks', 'evidence_band_ranks', 'selection_ranks'] as $tbl) {
                    foreach (['A', 'B', 'D'] as $bb) {
                        $list0 = $reply[$tbl][$bb] ?? null;
                        if (!is_array($list0)) { continue; }
                        $el = $eligBand[$bb] ?? [];
                        foreach ($list0 as $n0) { if (is_int($n0) && !in_array($n0, $el, true) && ($bandOf[$n0] ?? null) === $bb) { $rankBugs[$role]['非適格馬の混入'][$tbl] = ($rankBugs[$role]['非適格馬の混入'][$tbl] ?? 0) + 1; } }
                        foreach ($el as $n0) { if (!in_array($n0, $list0, true)) { $rankBugs[$role]['適格馬の漏れ'][$tbl] = ($rankBugs[$role]['適格馬の漏れ'][$tbl] ?? 0) + 1; } }
                        if (count($list0) !== count(array_unique($list0, SORT_REGULAR))) { $rankBugs[$role]['馬番の重複'][$tbl] = ($rankBugs[$role]['馬番の重複'][$tbl] ?? 0) + 1; }
                        foreach ($list0 as $n0) { if (is_int($n0) && isset($bandOf[$n0]) && $bandOf[$n0] !== $bb) { $rankBugs[$role]['他の帯の混入'][$tbl] = ($rankBugs[$role]['他の帯の混入'][$tbl] ?? 0) + 1; } }
                    }
                }
                // 非適格馬の採点不足で、全適格馬がそろっているのに AI が EVIDENCE とした帯
                foreach (['A', 'B', 'D'] as $bb) {
                    $el = $eligBand[$bb] ?? [];
                    if (!$el) { continue; }
                    $allOk = true; $aiEvidence = false;
                    foreach ($reply['horses'] as $h0) {
                        if (!is_array($h0) || !in_array($h0['horse_no'] ?? null, $el, true)) { continue; }
                        if (($merged[$h0['horse_no']]['score_status'] ?? null) !== 'complete') { $allOk = false; }
                        if (($h0['rank_basis'] ?? null) === 'EVIDENCE') { $aiEvidence = true; }
                    }
                    if ($allOk && $aiEvidence) { $rankBugs[$role]['適格馬はそろっているのにAIがEVIDENCE'][$bb] = ($rankBugs[$role]['適格馬はそろっているのにAIがEVIDENCE'][$bb] ?? 0) + 1; }
                }
                foreach ($reply['horses'] as $h) {
                    if (!is_array($h) || ($h['eligibility'] ?? null) !== 'ELIGIBLE' || !is_int($h['horse_no'] ?? null)) { continue; }
                    $n = $h['horse_no']; $b = (string) ($h['band'] ?? '?');
                    $refs = \App\Http\Controllers\Api\BaganrikiSourceEvidence::availableRefs($in, $n);
                    $anyNull = false;
                    foreach ($items as $k) {
                        $ai = $h['scores'][$k] ?? null;
                        $mg = $merged[$n]['scores'][$k] ?? null;
                        $has = false;
                        foreach ($needs[$k] as $pat) {
                            $re = str_replace('{n}', (string) $n, $pat);
                            foreach ($refs as $r) { if (preg_match($re, $r) === 1) { $has = true; break 2; } }
                        }
                        // if ($ai === null) { $anyNull = true; $kind = $has ? '②AI未採点' : '①資料なし'; }
                        // elseif (isset($merged[$n]) && $mg === null) { $kind = '③検査で無効'; }
                        // elseif (!isset($merged[$n])) { $kind = '（検査後の行なし）'; }
                        // else { $kind = '採点あり'; }   // 旧（〜20261214）検査後の行が無い馬が、項目によって「①資料なし」と「行なし」に分かれて数えられていた（195頭／194頭の食い違い）
                        // @ANCHOR-20261214-GAP-CHECK-ORDER  数える順番を1つに決める：①検査後の行が無い → ②AIが空欄（資料なし／未採点）→ ③検査で無効 → ④採点あり。1頭・1項目は必ず1つだけに入る
                        if ($ai === null) { $anyNull = true; }
                        if (!isset($merged[$n])) { $kind = '（検査後の行なし）'; }
                        elseif ($ai === null) { $kind = $has ? '②AI未採点' : '①資料なし'; }
                        elseif ($mg === null) { $kind = '③検査で無効'; }
                        else { $kind = '採点あり'; }
                        $t[$role][$b][$k][$kind] = ($t[$role][$b][$k][$kind] ?? 0) + 1;
                        $verdict[$id][$n][$k][$role] = $kind;   // @ANCHOR-20261214-SCORE-GAP-CHECK-GEN0  1st と 2nd を同じ馬・同じ項目で比べる
                    }
                    if (($h['score_status'] ?? null) !== 'complete' && !$anyNull) { $partialNoNull[$role] = ($partialNoNull[$role] ?? 0) + 1; }
                    $mgComplete = isset($merged[$n]) && ($merged[$n]['score_status'] ?? null) === 'complete';
                    $complete[$b][] = $mgComplete;
                    // @ANCHOR-20261216-HORSE-COMPLETE  なる 12/16：馬ごとに7項目すべてそろった頭数（役・帯ごと。AIが ELIGIBLE とした馬が分母）
                    $horseAll7[$role][$b]['適格'] = ($horseAll7[$role][$b]['適格'] ?? 0) + 1;
                    if ($mgComplete) { $horseAll7[$role][$b]['7項目そろい'] = ($horseAll7[$role][$b]['7項目そろい'] ?? 0) + 1; }
                }
                foreach ($complete as $b => $list) {
                    $key = in_array(false, $list, true) ? 'EVIDENCE（採点がそろわない）' : 'SCORE（全頭そろう）';
                    $bands[$role][$b][$key] = ($bands[$role][$b][$key] ?? 0) + 1;
                }
            }
        }
        $this->line('==== ' . $date . ' 保存済みの答え ' . count($ids) . 'レース（世代: ' . json_encode(array_count_values(array_map(static fn($p0) => $p0['g'], $pick))) . '）：AIが ELIGIBLE とした馬の、7項目ごとの採点（検査は今の本番の決まり・0円・保存しない）');
        foreach (['1st', '2nd'] as $role) foreach (['A', 'B', 'D'] as $b) {
            if (!isset($t[$role][$b])) { continue; }
            $parts = [];
            foreach ($items as $k) {
                $x = $t[$role][$b][$k] ?? [];
                $parts[] = sprintf('%s 採点%d・①%d・②%d・③%d', $k, $x['採点あり'] ?? 0, $x['①資料なし'] ?? 0, $x['②AI未採点'] ?? 0, $x['③検査で無効'] ?? 0)
                         . (isset($x['（検査後の行なし）']) ? '・行なし' . $x['（検査後の行なし）'] : '')
                         . '＝計' . array_sum($x);   // @ANCHOR-20261214-GAP-CHECK-ORDER  5つの合計（その役・その帯で AI が適格とした頭数と同じになる）
            }
            $this->line(sprintf('==== %s %s帯：%s', $role, $b, implode(' ／ ', $parts)));
        }
        $this->line('==== 帯の順位の決め方（検査後）：' . json_encode($bands, JSON_UNESCAPED_UNICODE));
        foreach (($horseAll7 ?? []) as $r7 => $bb7) foreach ($bb7 as $b7 => $x7) { $this->line(sprintf('==== 馬ごとの7項目そろい %s %s帯：%d／%d頭（%.1f％）', $r7, $b7, $x7['7項目そろい'] ?? 0, $x7['適格'], 100 * ($x7['7項目そろい'] ?? 0) / max(1, $x7['適格']))); }
        if ($dryStage !== []) { $this->line('==== 控えの返事を本番と同じ検査に通した結果（役：段階/結果＝レース数）：' . json_encode($dryStage, JSON_UNESCAPED_UNICODE)); }   // @ANCHOR-20261214-BANDS621-SHADOW-FIX
        // @ANCHOR-20261214-SCORE-GAP-CHECK-GEN0  同じ馬・同じ項目で、2nd は採点が通ったのに 1st は通らなかった数（1st の種類別）
        foreach ($verdict as $vid => $hs) foreach ($hs as $vn => $ks) foreach ($ks as $vk => $rr) {
            if (($rr['2nd'] ?? null) === '採点あり' && isset($rr['1st']) && $rr['1st'] !== '採点あり') { $cross[$vk][$rr['1st']] = ($cross[$vk][$rr['1st']] ?? 0) + 1; }
        }
        $this->line('==== 2nd は通ったのに 1st は通らなかった（項目：1st の種類＝件数。両方が ELIGIBLE とした馬だけ）：' . json_encode($cross, JSON_UNESCAPED_UNICODE));
        $this->line('==== AIの順位表の不具合（役：種類：表＝件数）：' . json_encode($rankBugs, JSON_UNESCAPED_UNICODE));
        \App\Http\Controllers\Api\AiController::$validationSaveOff = false;
        $this->line('==== AIが complete と書かず、でも null の項目も無い馬：' . json_encode($partialNoNull, JSON_UNESCAPED_UNICODE));
        foreach ($issueCount as $role => $list) { arsort($list); $this->line('==== ' . $role . ' のAIが ELIGIBLE とした馬の行の検査の指摘（種類＝頭数）：' . json_encode($list, JSON_UNESCAPED_UNICODE)); }
        if ($reasons) { $this->line('==== 読めなかった返事：' . json_encode($reasons, JSON_UNESCAPED_UNICODE)); }
        if ($gapBands621) { $this->line('==== なるさんの答えの検査（checkReply・言葉を読み替えた後［' . \App\Http\Controllers\Api\AiController::BANDS621_CHECKER_VIEW_VERSION . '］・AIの返事そのまま・役：結果＝レース数）：' . json_encode($bandsReply ?? [], JSON_UNESCAPED_UNICODE)); }
    }

    /**
     * @ANCHOR-20261211-RANK-SERVER-ADJUST  サーバー補正（なる 12/10 質問1＝A）の前と後を、保存済みの答えで比べます（0円・DBは読むだけ・保存しない）。
     *   対象：指定した日の第24稿の世代900（同じレースが何件もあれば一番新しいもの）。取消は見ず、凍結した全頭を出走扱いにします（前と後で同じ条件）。
     *   数えるもの：役（1st／2nd）・帯ごとの順位の出どころ、根拠順位で決めた帯の数、黄色の比べ（比べた・入れ替わった・比べられなかった理由）、最終候補が変わったレース
     */
    private function runPredictionServerAdjustCheck(string $date): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) { $this->error('日付は 2026-12-06 の形で指定してください'); return; }
        $A = \App\Http\Controllers\Api\AiController::class;
        $S = \App\Http\Controllers\Api\BaganrikiCandidateSelection::class;
        $c = app($A);
        $ids = \DB::table('t_horse_odds_finder_snapshots')->where('generation', 900)
            ->where('race_id', 'like', str_replace('-', '', $date) . '-%')
            ->where('release_version', 'like', '%score7-yellow%')
            ->selectRaw('max(id) id')->groupBy('race_id')->pluck('id')->all();
        sort($ids);
        $this->line('==== ' . $date . ' 第24稿の保存済みの答え ' . count($ids) . 'レースで、サーバー補正の前と後を比べます（0円・保存しない）');
        $run = function (object $snap, bool $on, bool $wide = false) use ($A, $S, $c): array {
            $A::$serverAdjustTest = $on;
            $A::$serverAdjustDropAiIneligible = $wide;
            $ranks = [];
            try {
                $active = json_decode((string) $snap->frozen_nums, true) ?: [];
                $sel = $S::submittedPublication($snap, $active, function ($role) use ($c, $snap, &$ranks) {
                    $acc = $c->acceptedHorsesOf((int) $snap->id, $role);
                    $rk = (($acc['ok'] ?? false) && ($acc['complete'] ?? false) === true) ? $c->markResponseUsed((int) $snap->id, $role, $acc) : null;
                    $ranks[$role] = $rk;
                    return [$acc, $rk];
                });
                return ['ok' => true, 'cands' => $sel['candidates'] ?? null, 'ranks' => $ranks,
                        'notes' => (array) ($sel['rank_notes'] ?? []), 'issues' => $S::$lastRoleIssues['issues'] ?? []];
            } catch (\Throwable $e) {
                return ['ok' => false, 'error' => $e->getMessage(), 'ranks' => $ranks, 'issues' => $S::$lastRoleIssues['issues'] ?? []];
            } finally {
                $A::$serverAdjustTest = false;
                $A::$serverAdjustDropAiIneligible = false;
            }
        };
        $wideSrc = []; $wideLost = 0; $wideAdj = 0; $wideAdjRaces = 0; $wideChanged = 0; $wideFail = 0; $wideYellow = [];
        $A::$serverAdjustTrace = [];
        $src = ['before' => [], 'after' => []]; $yellow = []; $changed = 0; $adjBands = 0; $adjRaces = 0; $firstLost = ['before' => 0, 'after' => 0]; $fail = ['before' => 0, 'after' => 0];
        foreach ($ids as $id) {
            $snap = \DB::table('t_horse_odds_finder_snapshots')->where('id', $id)->first();
            $b = $run($snap, false); $a = $run($snap, true);
            foreach (['before' => $b, 'after' => $a] as $k => $r) {
                if (!$r['ok']) { $fail[$k]++; }
                $lost = false;
                foreach (['1st', '2nd'] as $role) foreach (['A', 'B', 'D'] as $band) {
                    $s = $r['ranks'][$role]['rank_source'][$band] ?? '（役なし）';
                    $src[$k][$role][$band][$s] = ($src[$k][$role][$band][$s] ?? 0) + 1;
                    if ($role === '1st' && !in_array($s, ['RESPONSE', 'NONE', '（役なし）'], true)) { $lost = true; }
                }
                if ($lost) { $firstLost[$k]++; }
            }
            $adj = [];
            foreach (['1st', '2nd'] as $role) foreach (['A', 'B', 'D'] as $band) {
                if (($a['ranks'][$role]['rank_source'][$band] ?? null) === 'SERVER_ADJUSTED') { $adj[] = $role . $band; }
            }
            $adjBands += count($adj); if ($adj) { $adjRaces++; }
            foreach ((array) ($a['notes'] ?? []) as $note) {
                if (preg_match('/^(1st|2nd)：([ABD])帯の枠の境目のサーバ判定 (\S+?)(（|$)/u', $note, $m)) {
                    $yellow[$m[1]][$m[2]][$m[3]] = ($yellow[$m[1]][$m[2]][$m[3]] ?? 0) + 1;
                }
            }
            // 12/11 案（AI自身が適格でないとした馬を先に抜く）でも組み立ててみる
            $traceKeep = $A::$serverAdjustTrace;
            $w = $run($snap, true, true);
            $A::$serverAdjustTrace = $traceKeep;
            if (!$w['ok']) { $wideFail++; }
            $wl = false; $wa = 0;
            foreach (['1st', '2nd'] as $role) foreach (['A', 'B', 'D'] as $band) {
                $ws = $w['ranks'][$role]['rank_source'][$band] ?? '（役なし）';
                $wideSrc[$role][$band][$ws] = ($wideSrc[$role][$band][$ws] ?? 0) + 1;
                if ($role === '1st' && !in_array($ws, ['RESPONSE', 'NONE', '（役なし）'], true) && $ws !== 'SERVER_ADJUSTED') { $wl = true; }
                if ($ws === 'SERVER_ADJUSTED') { $wa++; }
            }
            if ($wl) { $wideLost++; } $wideAdj += $wa; if ($wa) { $wideAdjRaces++; }
            if (json_encode($b['cands'] ?? null) !== json_encode($w['cands'] ?? null)) { $wideChanged++; }
            foreach ((array) ($w['notes'] ?? []) as $note) {
                if (preg_match('/^(1st|2nd)：([ABD])帯の枠の境目のサーバ判定 (\S+?)(（|$)/u', $note, $m)) {
                    $wideYellow[$m[1]][$m[2]][$m[3]] = ($wideYellow[$m[1]][$m[2]][$m[3]] ?? 0) + 1;
                }
            }
            $diff = json_encode($b['cands'] ?? null) !== json_encode($a['cands'] ?? null);
            if ($diff) { $changed++; }
            $this->line(sprintf('%-20s snapshot=%d 前=%s 後=%s 補正した帯=%s 最終候補=%s%s',
                (string) $snap->race_id, (int) $id, $b['ok'] ? 'OK' : 'NG(' . ($b['error'] ?? '') . ')', $a['ok'] ? 'OK' : 'NG(' . ($a['error'] ?? '') . ')',
                $adj ? implode('・', $adj) : 'なし', $diff ? '変わった' : '同じ',
                $diff ? ' 前' . json_encode(array_column((array) ($b['cands'] ?? []), 'horse_no') ?: $b['cands'] ?? null) . ' 後' . json_encode(array_column((array) ($a['cands'] ?? []), 'horse_no') ?: $a['cands'] ?? null) : ''));
            foreach ((array) ($a['issues'] ?? []) as $role => $issue) { $this->line('    後の ' . $role . ' の問題: ' . mb_substr((string) $issue, 0, 160)); }
        }
        $this->line('==== 順位の出どころ（前）：' . json_encode($src['before'], JSON_UNESCAPED_UNICODE));
        $this->line('==== 順位の出どころ（後）：' . json_encode($src['after'], JSON_UNESCAPED_UNICODE));
        $this->line(sprintf('==== 1st の順位がどこかの帯で使われなかったレース：前 %d ／ 後 %d（全 %d）', $firstLost['before'], $firstLost['after'], count($ids)));
        $this->line(sprintf('==== サーバー補正した帯 %d（%dレース）／ 最終候補が変わったレース %d ／ 組み立てに失敗 前 %d・後 %d', $adjBands, $adjRaces, $changed, $fail['before'], $fail['after']));
        // サーバー補正を使わなかった帯の理由（後の組み立てでたまった分。前の組み立ては $serverAdjustTest=false なのでためない）
        $why = [];
        foreach ($A::$serverAdjustTrace as $t) { $k = $t['role'] . $t['band'] . ':' . $t['why']; $why[$k] = ($why[$k] ?? 0) + 1; }
        ksort($why);
        $this->line('==== サーバー補正を使わなかった帯の理由（役・帯：理由＝帯の数）：' . json_encode($why, JSON_UNESCAPED_UNICODE));
        $this->line('==== 【12/11 案】AI自身が適格でないとした馬を先に抜く場合の順位の出どころ：' . json_encode($wideSrc, JSON_UNESCAPED_UNICODE));
        $this->line(sprintf('==== 【12/11 案】1st の順位が（補正でも）使われなかったレース %d ／ サーバー補正した帯 %d（%dレース）／ 最終候補が前と変わったレース %d ／ 組み立てに失敗 %d',
            $wideLost, $wideAdj, $wideAdjRaces, $wideChanged, $wideFail));
        $this->line('==== 【12/11 案】枠の境目の判定：' . json_encode($wideYellow, JSON_UNESCAPED_UNICODE));
        $this->line('==== 枠の境目の判定（後・役・帯ごと。KEEP／SWAP＝黄色で比べた、SWAP＝入れ替わった、EVIDENCE_BASIS＝根拠順位の帯なので比べない、YELLOW_UNAVAILABLE＝黄色が無い、TIER_MISMATCH＝根拠の区分が違う、NO_BOUNDARY＝境目が無い）：'
            . json_encode($yellow, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @ANCHOR-20261214-SCORE-SALVAGE-COMPARE  採点漏れの直し（なる 12/11【1】A・【2】A）の効き目を、保存済みの答えで4通り比べます（0円・DBは読むだけ・保存しない）。
     *   ① 今のまま（どちらもしない） ② 【1】だけ（通らない項目だけを空欄にする） ③ 【2】だけ（H4 に凍結済みの DERIVED の類似成績を認める） ④ 両方
     *   対象：指定した日の第24稿・第26稿（score7-yellow）。同じレースは本番の世代0があればそれ、無ければ世代900の一番新しいもの。
     *   取消は見ず、凍結した全頭を出走扱いにします（4通りとも同じ条件）。サーバー補正などほかの決まりは本番のまま。
     *   数えるもの：適格馬のうち7項目すべて有効の頭数、SCORE／EVIDENCE の帯の数、黄色10％の比較（KEEP／SWAP）と比べなかった理由、
     *   最終候補が①から変わったレース（馬の集合が変わった／順番だけ変わった）、組み立ての失敗、組み直せなかった馬の検査の指摘、参考の複勝の成績
     *   使い方：--prediction-score-salvage-compare=2026-12-12
     */
    private function runPredictionScoreSalvageCompare(string $date): void
    {
        // 12/14 12/12 の結果で ②＝①・④＝③ と分かったので、ふだんは ①と④ だけ流す（半分の時間）。4通り全部は「日付:all」
        $all = str_ends_with($date, ':all');
        if ($all) { $date = substr($date, 0, -4); }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) { $this->error('日付は 2026-12-12 の形で指定してください'); return; }
        $A = \App\Http\Controllers\Api\AiController::class;
        $S = \App\Http\Controllers\Api\BaganrikiCandidateSelection::class;
        $I = \App\Http\Controllers\Api\BaganrikiResponseInspection::class;
        $M = \App\Http\Controllers\Api\BaganrikiScoreMaterials::class;
        $c = app($A);
        $rows = \DB::table('t_horse_odds_finder_snapshots')
            ->where('race_id', 'like', str_replace('-', '', $date) . '-%')
            ->where('release_version', 'like', '%score7-yellow%')
            ->orderBy('id')->get(['id', 'race_id', 'generation']);
        $pick = [];
        foreach ($rows as $r) {
            $k = (string) $r->race_id; $g = (int) $r->generation;
            if (!isset($pick[$k]) || ($g === 0 && $pick[$k]['g'] !== 0) || ($g === $pick[$k]['g'])) { $pick[$k] = ['id' => (int) $r->id, 'g' => $g]; }
        }
        ksort($pick);
        $gens = array_count_values(array_map(static fn($p) => $p['g'], $pick));
        $this->line('==== ' . $date . ' 保存済みの答え ' . count($pick) . 'レース（世代: ' . json_encode($gens) . '）で、採点漏れの直しを4通り比べます（0円・保存しない）');
        $patterns = ['①今のまま' => [false, false], '②【1】だけ' => [true, false], '③【2】だけ' => [false, true], '④両方' => [true, true]];
        if (!$all) { unset($patterns['②【1】だけ'], $patterns['③【2】だけ']); }
        // @ANCHOR-20261214-YELLOW-ZERO-TEST  なる 12/14【4】：直した後のまま、黄色を0％（入れ替えない）にした場合
        $patterns['⑤直した後・黄色0％'] = [true, true];
        $keepI = $I::$salvageScoresPerItem; $keepM = $M::$acceptDerivedSimilarForH4;
        $A::$validationSaveOff = true;
        $sum = []; $base = []; $why = [];
        // 払戻（複勝）を読む。race_id＝日付-回-場コード-日-R
        $fukuOf = function (string $raceId) use ($date): array {
            $p = explode('-', $raceId);
            if (count($p) !== 5) { return []; }
            $pay = \DB::table('t_horse_odds_finder_race_result_payout')->where('date', $date)->where('basho_code', $p[2])->where('race', (int) $p[4])->value('fuku');
            $out = [];
            foreach (explode('/', (string) $pay) as $part) {
                $x = explode('|', $part);
                if (count($x) === 2 && ctype_digit(trim($x[0]))) { $out[(int) trim($x[0])] = (int) preg_replace('/\D/', '', $x[1]); }
            }
            return $out;
        };
        try {
            foreach ($pick as $raceId => $p) {
                $snap = \DB::table('t_horse_odds_finder_snapshots')->where('id', $p['id'])->first();
                $fuku = $fukuOf($raceId);
                $line = [];
                foreach ($patterns as $name => [$perItem, $h4]) {
                    $I::$salvageScoresPerItem = $perItem; $M::$acceptDerivedSimilarForH4 = $h4;
                    $S::$yellowSwapOffForTest = ($name === '⑤直した後・黄色0％');   // @ANCHOR-20261214-YELLOW-ZERO-TEST
                    $I::$salvageWhy = [];
                    $merged = []; $ranks = [];
                    $sum[$name]['races'] = ($sum[$name]['races'] ?? 0) + 1;
                    try {
                        $active = json_decode((string) $snap->frozen_nums, true) ?: [];
                        $sel = $S::submittedPublication($snap, $active, function ($role) use ($c, $snap, &$ranks, &$merged, $I, &$why, $name) {
                            $I::$salvageWhy = [];
                            $acc = $c->acceptedHorsesOf((int) $snap->id, $role);
                            foreach ($I::$salvageWhy as $no => $text) {
                                if (preg_match_all('/EXPECTED_[A-Z0-9_]+/', (string) $text, $mm)) {
                                    foreach (array_unique($mm[0]) as $code) { $why[$name][$role][$code] = ($why[$name][$role][$code] ?? 0) + 1; }
                                }
                            }
                            $merged[$role] = is_array($acc['merged'] ?? null) ? $acc['merged'] : [];
                            $rk = (($acc['ok'] ?? false) && ($acc['complete'] ?? false) === true) ? $c->markResponseUsed((int) $snap->id, $role, $acc) : null;
                            $ranks[$role] = $rk;
                            return [$acc, $rk];
                        });
                        $r = ['ok' => true, 'cands' => array_column((array) ($sel['candidates'] ?? []), 'horse_no'), 'notes' => (array) ($sel['rank_notes'] ?? [])];
                    } catch (\Throwable $e) {
                        $r = ['ok' => false, 'cands' => null, 'notes' => [], 'error' => mb_substr($e->getMessage(), 0, 120)
                            . ' 役ごと=' . mb_substr(json_encode($S::$lastRoleIssues ?? [], JSON_UNESCAPED_UNICODE), 0, 600)];
                        $sum[$name]['fail'] = ($sum[$name]['fail'] ?? 0) + 1;
                    }
                    // 適格馬の採点（役・帯ごと）
                    foreach (['1st', '2nd'] as $role) {
                        $byBand = [];
                        foreach ((array) ($merged[$role] ?? []) as $no => $h) {
                            if (!is_array($h) || ($h['eligibility'] ?? null) !== 'ELIGIBLE' || !in_array($h['band'] ?? null, ['A', 'B', 'D'], true)) { continue; }
                            $ok = ($h['score_status'] ?? null) === 'complete';
                            $sum[$name]['eligible'] = ($sum[$name]['eligible'] ?? 0) + 1;
                            if ($ok) { $sum[$name]['complete'] = ($sum[$name]['complete'] ?? 0) + 1; }
                            $byBand[$h['band']][] = $ok;
                        }
                        foreach ($byBand as $b => $list) {
                            $key = in_array(false, $list, true) ? 'EVIDENCE' : 'SCORE';
                            $sum[$name]['bands'][$key] = ($sum[$name]['bands'][$key] ?? 0) + 1;
                        }
                    }
                    foreach ($r['notes'] as $note) {
                        if (preg_match('/^(1st|2nd)：([ABD])帯の枠の境目のサーバ判定 (\S+?)(（|$)/u', $note, $m)) {
                            $sum[$name]['decision'][$m[3]] = ($sum[$name]['decision'][$m[3]] ?? 0) + 1;
                            $sum[$name]['decision_detail'][$m[1] . $m[2]][$m[3]] = ($sum[$name]['decision_detail'][$m[1] . $m[2]][$m[3]] ?? 0) + 1;
                        }
                    }
                    // 参考の複勝（候補を100円ずつ）
                    if ($r['ok'] && $fuku) {
                        foreach ((array) $r['cands'] as $no) {
                            $sum[$name]['bet'] = ($sum[$name]['bet'] ?? 0) + 100;
                            if (isset($fuku[(int) $no])) { $sum[$name]['hit'] = ($sum[$name]['hit'] ?? 0) + 1; $sum[$name]['ret'] = ($sum[$name]['ret'] ?? 0) + $fuku[(int) $no]; }
                        }
                    }
                    // @ANCHOR-20261214-YELLOW-ZERO-TEST  入れ替えの中身（なる 12/14【4】）：外した馬・入れた馬の人気・着順・複勝払戻・最終候補に入ったか
                    if ($name === '④両方' && $r['ok']) {
                        $pp = explode('-', $raceId);
                        $finish = count($pp) === 5 ? \DB::table('t_horse_odds_finder_race_results')->where('date', $date)->where('basho', $pp[2])->where('race', (int) $pp[4])->pluck('result', 'num')->all() : [];
                        $rankOf = [];
                        try { $in2 = \App\Http\Controllers\Api\BaganrikiFrozenInput::forInspection($snap, '2nd'); $rankOf = array_column((array) ($in2['runners'] ?? []), 'win_rank', 'horse_no'); } catch (\Throwable $e) { $rankOf = []; }
                        foreach ($r['notes'] as $note) {
                            if (preg_match('/^(1st|2nd)：([ABD])帯の枠の境目のサーバ判定 SWAP（枠内最後 (\d+)番・次点 (\d+)番）/u', $note, $m)) {
                                $out = (int) $m[3]; $inn = (int) $m[4];
                                $fmt = function (int $no) use ($rankOf, $finish, $fuku, $r): string {
                                    return sprintf('%d番(%s番人気・%s着・複勝%s・候補%s)', $no, $rankOf[$no] ?? '?', $finish[$no] ?? '?',
                                        isset($fuku[$no]) ? $fuku[$no] . '円' : 'なし', in_array($no, (array) $r['cands'], true) ? 'に入った' : 'に入らず');
                                };
                                $this->line(sprintf('    【入れ替え】%s %s %s帯 外した %s → 入れた %s', $raceId, $m[1], $m[2], $fmt($out), $fmt($inn)));
                            }
                        }
                    }
                    if ($name === '①今のまま') { $base[$raceId] = $r['cands']; }
                    else {
                        $b0 = $base[$raceId] ?? null; $b1 = $r['cands'];
                        if ($b0 !== null && $b1 !== null) {
                            $s0 = $b0; $s1 = $b1; sort($s0); sort($s1);
                            if ($s0 !== $s1) { $sum[$name]['set_changed'] = ($sum[$name]['set_changed'] ?? 0) + 1; }
                            elseif ($b0 !== $b1) { $sum[$name]['order_changed'] = ($sum[$name]['order_changed'] ?? 0) + 1; }
                        }
                    }
                    $line[] = $name . '=' . ($r['ok'] ? json_encode($r['cands']) : 'NG(' . ($r['error'] ?? '') . ')');
                    // 候補が①より減ったときは、役ごとの問題を出す（使える馬が減る変更は受け入れないため）
                    if ($r['ok'] && $name !== '①今のまま' && is_array($base[$raceId] ?? null) && count((array) $r['cands']) < count($base[$raceId])) {
                        $line[] = '【減った】' . mb_substr(json_encode($S::$lastRoleIssues ?? [], JSON_UNESCAPED_UNICODE), 0, 500);
                        $sum[$name]['fewer'] = ($sum[$name]['fewer'] ?? 0) + 1;
                    }
                }
                $this->line(sprintf('%-20s snapshot=%d %s', $raceId, (int) $p['id'], implode(' ', $line)));
            }
        } finally {
            $I::$salvageScoresPerItem = $keepI; $M::$acceptDerivedSimilarForH4 = $keepM;
            $S::$yellowSwapOffForTest = false;
            $A::$validationSaveOff = false;
        }
        foreach ($patterns as $name => $_) {
            $x = $sum[$name] ?? [];
            $el = (int) ($x['eligible'] ?? 0); $co = (int) ($x['complete'] ?? 0);
            $dec = (array) ($x['decision'] ?? []);
            $cmp = (int) ($dec['KEEP'] ?? 0) + (int) ($dec['SWAP'] ?? 0);
            $bet = (int) ($x['bet'] ?? 0);
            $this->line(sprintf('==== %s：7項目すべて有効 %d／適格 %d頭（%s）・SCORE の帯 %d・EVIDENCE の帯 %d・黄色で比べた %d（KEEP %d・SWAP %d）・最終候補が①から変わった %d（順番だけ %d）・組み立て失敗 %d・候補が①より減った %d・複勝 %d／%d頭 回収率 %s',
                $name, $co, $el, $el ? sprintf('%.1f％', $co / $el * 100) : '-', (int) ($x['bands']['SCORE'] ?? 0), (int) ($x['bands']['EVIDENCE'] ?? 0),
                $cmp, (int) ($dec['KEEP'] ?? 0), (int) ($dec['SWAP'] ?? 0), (int) ($x['set_changed'] ?? 0), (int) ($x['order_changed'] ?? 0), (int) ($x['fail'] ?? 0), (int) ($x['fewer'] ?? 0),
                (int) ($x['hit'] ?? 0), intdiv($bet, 100), $bet ? sprintf('%.1f％', ($x['ret'] ?? 0) / $bet * 100) : '-'));
            $this->line('     境目の判定（役・帯ごと）：' . json_encode($x['decision_detail'] ?? [], JSON_UNESCAPED_UNICODE));
            $w = $why[$name] ?? [];
            foreach ($w as $role => $list) { arsort($list); $why[$name][$role] = $list; }
            $this->line('     組み直せなかった馬の検査の指摘（役：指摘＝頭数）：' . json_encode($why[$name] ?? [], JSON_UNESCAPED_UNICODE));
        }
    }

    private function runPredictionYellowAnswerCheck(string $date): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) { $this->error('日付は 2026-12-06 の形で指定してください'); return; }
        $A = \App\Http\Controllers\Api\AiController::class;
        $c = app($A);
        $screen = new \ReflectionMethod($A, 'predictionAnswerForRace'); $screen->setAccessible(true);
        $snaps = \DB::table('t_horse_odds_finder_snapshots')->where('generation', 900)
            ->where('race_id', 'like', str_replace('-', '', $date) . '-%')
            ->where('release_version', 'like', '%score7-yellow%')
            ->orderBy('id')->get(['id', 'race_id', 'anchor_at']);
        $this->line('==== ' . $date . ' の第24稿の公開記録（世代900）を、お客様に返すのと同じ組み立てで読みます（' . count($snaps) . '件・0円・保存しない）');
        $sum = ['ok' => 0, 'ng' => 0, 'empty' => 0, 'metrics_null' => 0];
        foreach ($snaps as $s) {
            $p = explode('-', (string) $s->race_id);
            if (count($p) !== 5) { $this->line(sprintf('%-20s 形が違うので飛ばします', (string) $s->race_id)); continue; }
            [, $k, $b, $d, $r] = $p; $r = (int) $r;
            $row = \DB::table('t_horse_odds_finder_races')->where('date', $date)->where('kaisuu', $k)->where('basho', $b)
                     ->where('day', $d)->where('race', $r)->first(['date', 'kaisuu', 'basho', 'day', 'race', 'start_time']);
            if ($row === null) {
                $row = (object) ['date' => $date, 'kaisuu' => $k, 'basho' => $b, 'day' => $d, 'race' => $r,
                                 'start_time' => date('H:i:s', strtotime((string) $s->anchor_at))];
            }
            $A::$answerTestGeneration = 900;
            try {
                $ans = $screen->invoke($c, (string) $s->race_id, $row, $date, $k, $b, $d, $r);
            } catch (\Throwable $e) {
                $ans = null;
                $this->line(sprintf('%-20s snapshot=%d 例外: %s', (string) $s->race_id, (int) $s->id, mb_substr($e->getMessage(), 0, 200)));
                $sum['ng']++;
                continue;
            } finally {
                $A::$answerTestGeneration = null;
            }
            if (!is_array($ans)) {
                $this->line(sprintf('%-20s snapshot=%d 答えなし（null）', (string) $s->race_id, (int) $s->id));
                $sum['ng']++;
                continue;
            }
            $first = (array) ($ans['first'] ?? []);
            $horses = (array) (($ans['second'] ?? [])['merged_horses'] ?? []);
            $metrics = $first['race_metrics'] ?? null;
            if ($metrics === null) { $sum['metrics_null']++; }
            if ($horses === []) { $sum['empty']++; }
            $sum['ok']++;
            $text = (string) ($first['analysis_text'] ?? '');
            $this->line(sprintf('%-20s snapshot=%d 状態=%s 表示=%d頭 3指標=%s 添え書き=%s 本文の先頭=%s',
                (string) $s->race_id, (int) $s->id, (string) ($ans['state'] ?? '-'), count($horses),
                json_encode($metrics, JSON_UNESCAPED_UNICODE), json_encode($first['race_metric_notes'] ?? null, JSON_UNESCAPED_UNICODE),
                mb_substr(str_replace("\n", ' / ', $text), 0, 80)));
        }
        $this->line(sprintf('==== 結果: 読めた %d件 ／ 読めなかった %d件 ／ 表示0頭 %d件 ／ 3指標が無い %d件',
            $sum['ok'], $sum['ng'], $sum['empty'], $sum['metrics_null']));
    }
    /**
     * @ANCHOR-20261207-R24-SWITCH-FILES  切り替え用（to24）・戻す用（back）のファイル一式を、本番の置き場から作って保存します（本番のファイルは変えません）。
     *   保存先：storage/app/baganriki/switch/<作った日時>/to24/・back/。それぞれ、本番の置き場（prompts/expected/）からの相対パスで並べる。
     *   切り替えるとき：to24/ の中身を本番の置き場へ写す。戻すとき：back/ の中身を本番の置き場へ写す（どちらも上書きだけで、消すファイルは無い）。
     *   作った直後に、2つとも「この設定で版を読めるか・本文の指紋が合うか」を確かめ、各ファイルの md5 を一覧にして出します。
     */
    // private function runPredictionYellowSwitchFiles(): void   // 旧（〜20261214）
    private function runPredictionYellowSwitchFiles(bool $bands621 = false): void
    {
        // @ANCHOR-20261214-BANDS621  $bands621=true（--prediction-bands621-switch-files）で、第6.2.1版への切り替え用（to621）と、今の版へ戻す用（back）を作る
        self::$trialBands621 = $bands621;
        $toName = $bands621 ? 'to621' : 'to24';
        $S = '\\App\\Http\\Controllers\\Api\\BaganrikiCandidateSelection';
        $S::$allowUnfinishedVersions = $bands621 ? true : null;
        $currentVersion = (string) (json_decode((string) @file_get_contents(rtrim(storage_path('app/baganriki/prompts/expected'), '/') . '/config/contract.json'), true)['prompt_version'] ?? '');
        $src = rtrim(storage_path('app/baganriki/prompts/expected'), '/');
        $out = rtrim(storage_path('app/baganriki/switch'), '/') . '/' . date('Ymd_His');
        try {
            $list = [];
            foreach ([$toName, 'back'] as $mode) {
                $tmp = rtrim(sys_get_temp_dir(), '/') . '/baganriki_switch_files_' . getmypid() . '_' . $mode;
                $made = self::yellowSwitchContract($src, $tmp, $mode);
                // 本番の置き場と中身が違うファイルだけを残す（同じものは写す必要がない）
                foreach ($made as $path) {
                    $rel = ltrim(substr($path, strlen($tmp)), '/');
                    $prodPath = $src . '/' . $rel;
                    $body = (string) file_get_contents($path);
                    // 戻す用の本文2つは、今は本番と同じでも残す（切り替えたときに第24稿の本文で上書きされるので、戻すときに要る）
                    $keep = $mode === 'back' && in_array($rel, ['prompts/prompt_1st.txt', 'prompts/prompt_2nd.txt'], true);
                    if (!$keep && is_file($prodPath) && hash_equals(hash('sha256', (string) file_get_contents($prodPath)), hash('sha256', $body))) { continue; }
                    $dst = $out . '/' . $mode . '/' . $rel;
                    if (!is_dir(dirname($dst))) { mkdir(dirname($dst), 0750, true); }
                    file_put_contents($dst, $body);
                    $list[] = [$mode, $rel, md5($body), is_file($prodPath) ? '上書き' : '新しく置く'];
                }
                // その設定で版と本文を読めるかを確かめる（この実行の中だけ）
                // $want = $mode === 'to24' ? $S::VERSION_SEVEN_ITEMS_YELLOW_BOUNDARY : $S::VERSION_EIGHT_ITEMS_TOP5_SWAP;   // 旧（〜20261214）
                $want = $bands621 ? ($mode === 'back' ? $currentVersion : $S::VERSION_BANDS621) : ($mode === 'to24' ? $S::VERSION_SEVEN_ITEMS_YELLOW_BOUNDARY : $S::VERSION_EIGHT_ITEMS_TOP5_SWAP);
                $c = json_decode((string) file_get_contents($tmp . '/config/contract.json'), true, 512, JSON_THROW_ON_ERROR);
                if (($c['prompt_version'] ?? null) !== $want) { throw new \RuntimeException($mode . ' の設定の版が違います'); }
                foreach ((array) $c['system_file_sha256'] as $name => $h) {
                    if (hash('sha256', (string) file_get_contents($tmp . '/prompts/' . $name)) !== $h) { throw new \RuntimeException($mode . ' の本文の指紋が合いません：' . $name); }
                }
                foreach ((array) $c['archived_text_revisions'] as $rv => $hs) {
                    foreach ((array) $hs as $name => $h) {
                        $f = $tmp . '/prompts/versions/' . $rv . '/' . $name;
                        if (!is_file($f) || hash('sha256', (string) file_get_contents($f)) !== $h) { throw new \RuntimeException($mode . ' の過去の本文版の指紋が合いません：' . $rv . '/' . $name); }
                    }
                }
                self::yellowTrialEnd($tmp, $made);
                $S::$allowUnfinishedVersions = $bands621 ? true : null;   // yellowTrialEnd が null に戻すので、次の回のために付け直す
            }
            $this->line('==== 切り替え用・戻す用のファイルを作りました（本番のファイルは変えていません）');
            $this->line('  保存先：' . $out);
            foreach ($list as [$mode, $rel, $md5, $how]) { $this->line(sprintf('  %-5s %s  %s（%s）', $mode, substr($md5, 0, 8), $rel, $how)); }
            $this->info('==== 結果: OK（2つとも、版・本文の指紋・過去の本文版の指紋を確かめました）');
        } catch (\Throwable $e) {
            $this->error('作れませんでした：' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
        } finally {
            self::$trialBands621 = false; $S::$allowUnfinishedVersions = null;
        }
    }
}
