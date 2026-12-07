<?php
// Run as a separate PHP process. Fixtures project the frozen inputs, accepted 2nd rows and formal
// candidates from the 2026-11-08 generation-900 archives. The fixture hash is for the projected input.
namespace App\Http\Controllers { class Controller {} }
namespace {
    final class DB {
        public static object $snapshot;
        public static ?int $revision;
        private string $table;
        public static function table(string $name): self { $q = new self; $q->table = $name; return $q; }
        public function where(...$args): self { return $this; }
        public function first(...$args): ?object {
            if ($this->table === 'baganriki_snapshots') return self::$snapshot;
            throw new RuntimeException('Unexpected first: ' . $this->table);
        }
        public function get(...$args): array { return []; }
        public function value(string $column): int {
            if ($this->table !== 'baganriki_live_states' || $column !== 'response_revision') throw new RuntimeException($column);
            if (self::$revision === null) throw new RuntimeException('Historical revision unavailable');
            return self::$revision;
        }
    }
    spl_autoload_register(static function (string $class): void {
        $prefix = 'App\\Http\\Controllers\\Api\\';
        if (str_starts_with($class, $prefix)) {
            $file = __DIR__ . '/../work/' . substr($class, strlen($prefix)) . '.php';
            if (is_file($file)) require_once $file;
        }
    });
}
namespace App\Http\Controllers\Api {
    final class GapFixtureController extends AiController {
        public array $row;
        public function __construct() {}
        public function acceptedHorsesOf(int $snapshotId, string $role): array {
            return $role === '2nd' ? ['ok'=>true, 'merged'=>[$this->row['horse_no']=>$this->row]] : ['ok'=>false];
        }
    }
    function check(bool $ok, string $label): void { if (!$ok) throw new \RuntimeException($label); }
    function renderGap(array $case, ?int $revisionOffset = 0): array {
        $pub = (object) $case['publication'];
        $pub->evidence = json_encode(['rank_source'=>$case['rank_source']]);
        $pub->candidates = json_encode([$case['candidate']]);
        $pub->publication_quota = json_encode($pub->publication_quota);
        $in = $case['input'];
        $common = json_encode($in, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        \DB::$snapshot = (object)['id'=>$pub->snapshot_id, 'race_id'=>$in['race_id'], 'release_version'=>$in['prompt_version'],
            'snapshot_hash'=>hash('sha256', $common), 'common_json'=>$common, 'quota_1st'=>$pub->publication_quota];
        \DB::$revision = $revisionOffset === null ? null : $pub->used_response_revision + $revisionOffset;
        [$ymd, $meeting, $track, $day, $race] = explode('-', $in['race_id']);
        $date = substr($ymd,0,4) . '-' . substr($ymd,4,2) . '-' . substr($ymd,6,2);
        $controller = new GapFixtureController;
        $controller->row = $case['row'];
        $render = new \ReflectionMethod(AiController::class, 'predictionPublishedAnswer');
        if (PHP_VERSION_ID < 80100) $render->setAccessible(true);
        $view = $render->invoke($controller, \DB::$snapshot, $pub, [], $date, $meeting, $track, $day, $race);
        foreach ($view['second']['merged_horses'] as $row) {
            if ($row['num'] === $case['candidate']['horse_no'] && empty($row['fill_slot'])) return $row;
        }
        throw new \RuntimeException('Lost official candidate');
    }
    $cases = json_decode(file_get_contents(__DIR__ . '/fixtures/gap.json'), true, 512, JSON_THROW_ON_ERROR);
    $kyoto = json_decode(file_get_contents(__DIR__ . '/fixtures/gap_1076.json'), true, 512, JSON_THROW_ON_ERROR);
    $actual = renderGap($kyoto);
    check(str_contains($actual['reason'], 'オッズの断層') && $actual['num'] === 2,
        '1076: upper horse 2, its opponent is the lower horse 9');
    $negative = renderGap($cases[1077]);
    check(!str_contains($negative['reason'], 'オッズの断層') && $negative['score'] === 100, '1077 lower horse');
    $positive = renderGap($cases[1068]);
    check(str_contains($positive['reason'], 'オッズの断層'), '1068 upper horse');
    $stale = renderGap($cases[1068], 1);
    check(!str_contains($stale['reason'], '系統') && str_contains($stale['reason'], '6分前の単勝'), 'unbound newer answer');
    check(!str_contains(renderGap($cases[1068], null)['reason'], '系統'), 'history with no revision evidence');
    $unused = $cases[1068];
    $unused['rank_source']['2nd']['A'] = 'NONE';
    check(!str_contains(renderGap($unused)['reason'], '系統'), 'role not adopted in this band');
    $case = $cases[1068];
    $ref = $case['row']['evidence'][0]['source_refs'][0];
    $parents = $case['input']['source_registry'][$ref]['parents'];
    $case['input']['source_registry'][$parents[1]]['value'] = 1.0;
    check(!str_contains(renderGap($case)['reason'], 'オッズの断層'), 'forged ratio with real pair ID');
    $case = $cases[1068];
    $nine = ['g1_7_win_ratio_9', 'g1_7_place_ratio_9'];
    $case['row']['family_review']['gap']['source_refs'] = $nine;
    $case['row']['evidence'][0]['source_refs'] = $nine;
    $case['row']['evidence'][0]['facts'] = array_map(static fn($key) => ['source_ref'=>$key,
        'value'=>$case['input']['source_registry'][$key]['value']], $nine);
    $review = $case['row']['family_review']['gap'];
    check(BaganrikiGapDisplay::supports($case['input'], $case['row'], $review), 'historic qualifying cited slot');
    $case['input']['schema_version'] = 'baganriki-v041-r12-2-w2-score7-yellow-v2';
    $case['input']['prompt_version'] = 'baganriki-v041-r12-2-w2-score7-yellow-v2-20261201-r24';
    check(!BaganrikiGapDisplay::supports($case['input'], $case['row'], $review), 'R24 requires six minutes');
    $case = $cases[1068];
    $review = $case['row']['family_review']['gap'];
    $case['row']['evidence'][0]['interpretation'] = '本人は断層の下側。';
    check(!BaganrikiGapDisplay::supports($case['input'], $case['row'], $review), 'explicitly adverse interpretation');
    $case['row']['evidence'][0]['interpretation'] = '9分では単勝の断層なし、6分に単勝断層が出現。複勝には断層なし。';
    check(BaganrikiGapDisplay::supports($case['input'], $case['row'], $review), 'different time or market');
    $case['row']['evidence'][0]['facts'][0]['value'] = 2;
    $case['input']['source_registry'][$ref]['value'] = 2;
    $case['input']['source_registry'][$parents[0]]['value'] = 1;
    $case['input']['source_registry'][$parents[1]]['value'] = new BaganrikiDecimal('1.9999999999999', '1.9999999999999');
    check(BaganrikiGapDisplay::supports($case['input'], $case['row'], $review), 'historic registered ratio at threshold');
    $case['input']['schema_version'] = 'baganriki-v041-r12-2-w2-score7-yellow-v2';
    $case['input']['prompt_version'] = 'baganriki-v041-r12-2-w2-score7-yellow-v2-20261201-r24';
    check(!BaganrikiGapDisplay::supports($case['input'], $case['row'], $review), 'R24 unrounded ratio below two');
    $case['input']['source_registry'][$parents[1]]['value'] = 2;
    check(BaganrikiGapDisplay::supports($case['input'], $case['row'], $review), 'R24 exactly two');
    $case['input']['source_registry'][$parents[1]]['value'] = '2';
    check(!BaganrikiGapDisplay::supports($case['input'], $case['row'], $review), 'JSON string is not observed numeric odds');
    $case['input']['source_registry'][$parents[1]]['value'] = new BaganrikiDecimal('2e0', '2');
    check(BaganrikiGapDisplay::supports($case['input'], $case['row'], $review), 'typed JSON decimal');
    $case['input']['collection_audit'][6]['status'] = 'MISSING';
    check(!BaganrikiGapDisplay::supports($case['input'], $case['row'], $review), 'unadopted batch');
    // A real pair above the threshold still needs the citing row to support this horse.
    $case = $cases[1068];
    $case['row']['evidence'][0]['interpretation'] = '7番は断層の下側。1番が上側で優位。';
    check(str_contains(renderGap($case)['reason'], 'オッズの断層'), 'the lower horse is the opponent');
    $case['row']['evidence'][0]['interpretation'] = '⑦は断層の下側。①が上側で優位。';
    check(str_contains(renderGap($case)['reason'], 'オッズの断層'), 'circled horse numbers are distinct from rank');
    $case['row']['evidence'][0]['interpretation'] = '当馬は断層の下側に位置していない。単勝断層の上側にいる。';
    check(str_contains(renderGap($case)['reason'], 'オッズの断層'), 'denial of being on the lower side is not adverse');
    $case['row']['evidence'][0]['interpretation'] = '本人は断層の上側ではない。';
    check(!str_contains(renderGap($case)['reason'], 'オッズの断層'), 'own upper-side claim explicitly denied');

    $case = $cases[1068];
    $case['row']['family_review']['gap']['reason'] = '当馬は断層の下側。';
    check(!str_contains(renderGap($case)['reason'], 'オッズの断層'), 'adverse accepted family review');
    $case['row']['family_review']['gap']['reason'] = '9分時点では断層は確認できない。6分で単勝断層が成立。';
    check(str_contains(renderGap($case)['reason'], 'オッズの断層'), 'earlier negative review does not cancel a six-minute gap');
    $case['row']['family_review']['gap']['reason'] = '6分前の複勝では断層なし。単勝では上位。';
    check(str_contains(renderGap($case)['reason'], 'オッズの断層'), 'negative review for the other market');
    $case['row']['family_review']['gap']['reason'] = '断層はあるが、当馬の支持材料にはならない。';
    check(!str_contains(renderGap($case)['reason'], 'オッズの断層'), 'accepted review explicitly rejects support');
    $case = $cases[1068];
    $case['row']['evidence'][0]['observation'] = '本人は断層の下側。';
    check(!str_contains(renderGap($case)['reason'], 'オッズの断層'), 'adverse accepted observation');
    // Polarity and owner for the same pair. The other end, market and slot retain their own meaning.
    foreach ([
        ['interpretation', '当馬は断層の下側にいます。', false],
        ['reason', '当馬の選出根拠にはならない。', false],
        ['reason', '当馬の選出理由としては扱えません。', false],
        ['interpretation', '⑦は断層の上側に位置しています。', false],
        ['observation', '本人は断層の上側にはいません。', false],
        ['interpretation', '下側の馬との差が開いた。', true],
        ['interpretation', '7番は下側にいます。当馬は上側です。', true],
        ['reason', '相手馬の選出根拠にはならない。', true],
        ['reason', '9分時点では当馬の選出根拠にはならない。6分で上側にいる。', true],
        ['reason', '複勝では当馬の選出根拠にはならない。単勝は上側優位。', true],
    ] as [$field, $statement, $supported]) {
        $case = $cases[1068];
        if ($field === 'reason') {
            $case['row']['family_review']['gap']['reason'] = $statement;
        } else {
            $case['row']['evidence'][0][$field] = $statement;
        }
        $rendered = renderGap($case);
        check(str_contains($rendered['reason'], 'オッズの断層') === $supported
            && $rendered['num'] === 1, 'Scoped historical gap reason: ' . $statement);
    }
    $case = $cases[1068];
    $case['input']['schema_version'] = 'baganriki-v041-r12-2-w2-score7-yellow-v2';
    $case['input']['prompt_version'] = 'baganriki-v041-r12-2-w2-score7-yellow-v2-20261201-r24';
    $case['row']['evidence'][0]['facts'][0]['value'] = 2;
    $case['input']['source_registry'][$ref]['value'] = 2;
    $case['input']['source_registry'][$parents[0]]['value'] = 0.9;
    $case['input']['source_registry'][$parents[1]]['value'] = 1.8;
    check(!BaganrikiGapDisplay::supports($case['input'], $case['row'], $case['row']['family_review']['gap']), 'impossible underlying odds cannot prove a premium gap');
    $case['input']['source_registry'][$parents[0]]['value'] = 1.0;
    $case['input']['source_registry'][$parents[1]]['value'] = 2.0;
    check(BaganrikiGapDisplay::supports($case['input'], $case['row'], $case['row']['family_review']['gap']), 'minimum legal odds and inclusive gap threshold');
    $case = $cases[1068];
    $case['rank_source']['2nd'] = ['A'=>'NONE', 'B'=>'RESPONSE', 'D'=>'NONE'];
    $case['rank_source']['1st'] = ['A'=>'RESPONSE', 'B'=>'NONE', 'D'=>'NONE'];
    check(!str_contains(renderGap($case)['reason'], 'オッズの断層'), 'other-role A and same-role B cannot supply this reason');
    $case['rank_source']['2nd']['A'] = 'RESPONSE';
    check(!str_contains(renderGap($case, -1)['reason'], 'オッズの断層'), 'an older answer revision cannot explain a newer publication');
    echo "gap: publications 1068, 1076, 1077, supported side, role/revision, frozen prices and explicit contradictions passed\n";
}
