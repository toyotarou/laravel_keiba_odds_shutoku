<?php
// Exercise the submitted acquisition, source registry, real clock checks and frozen runner builder.
namespace App\Http\Controllers { class Controller {} }
namespace App\Constants { class Constants { const ODDS_DB_FIRST = 999; const ODDS_DB_LAST = -999; } }
namespace {
use App\Http\Controllers\Api\{AiController, BaganrikiPrompt, BaganrikiTime, BaganrikiWorker};
function env($key, $default = null) { $value = getenv($key); return $value === false ? $default : $value; }
$submittedW2 = in_array('--submitted-w2', $argv, true);
putenv('BAGANRIKI_PREDICTION_EXPECTED=' . ($submittedW2 ? '1' : '0'));
// The original R24 server registration was not supplied. Only its version constant and matching
// configuration identifier are replaced in this fixture. --submitted-w2 uses both original files.
class R24MarketRegistration { public const VERSION = 'baganriki-v041-r12-2-w2-score7-yellow-v2-20261201-r24'; }
if (!$submittedW2) { class_alias(R24MarketRegistration::class, 'App\\Http\\Controllers\\Api\\BaganrikiCandidateSelection'); }
spl_autoload_register(static function ($class) {
    $path = __DIR__.'/../work/'.basename(str_replace('\\','/', $class)).'.php';
    if (is_file($path)) require_once $path;
});
$config = sys_get_temp_dir().'/baganriki-freeze-'.bin2hex(random_bytes(8));
mkdir($config.'/config', 0700, true);
$contract = json_decode(file_get_contents(__DIR__.'/../work/contract.json'), true, 512, JSON_THROW_ON_ERROR);
if (!$submittedW2) { $contract['prompt_version'] = R24MarketRegistration::VERSION; }
file_put_contents($config.'/config/contract.json',json_encode($contract, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
putenv('BAGANRIKI_PREDICTION_EXPECTED_DIR='.$config);
register_shutdown_function(static function () use ($config) {
    unlink($config.'/config/contract.json'); rmdir($config.'/config'); rmdir($config);
});
class Schema { public static function hasTable($table) { return isset(DB::$data[$table]); } }
class DB {
    public static array $data = [];
    public static function table($name) { return new Query(self::$data[$name] ?? []); }
}
class Query {
    public function __construct(private array $rows) {}
    public function where($key, $value) { return $this->whereIn($key, [$value]); }
    public function whereIn($key, $values) {
        $this->rows = array_values(array_filter($this->rows, static fn($row) => in_array($row->$key ?? null, $values)));
        return $this;
    }
    public function first() { return $this->rows[0] ?? null; }
    public function get($columns = null) { return $this->rows; }
    public function orderBy($key) { usort($this->rows, static fn($a,$b) => $a->$key <=> $b->$key); return $this; }
}
const RACE = '20261128-5-05-7-1';
$anchor = BaganrikiTime::us('2026-11-28T10:00:00+09:00');
$base = ['date'=>'2026-11-28', 'kaisuu'=>5, 'basho'=>'05', 'day'=>7, 'race'=>1];
$verified = 0;
DB::$data['t_horse_odds_finder_races'] = [(object)($base + ['start_time'=>'10:00:00'])];
DB::$data['t_horse_odds_finder_horses'] = array_map(static fn($n) => (object)($base + ['num'=>$n, 'name'=>'H'.$n]), range(1,14));
function batch(int $slot, string $condition, int $delay = 4): object {
    global $anchor;
    $time = $anchor - $slot * 60_000_000;
    $rows = [];
    foreach (array_reverse(range(1,14)) as $n) {
        if (($condition === 'omit' && $n === 4) || ($condition === 'omit-active' && in_array($n,[4,8],true))) continue;
        $odds = in_array($n,[7,8],true) ? '7.0' : sprintf('%.1f', $n + 0.1);
        $withdraw = $n === 4 && in_array($condition,['cancel','exclude','mixed'],true);
        $mark = $condition === 'exclude' ? '除外' : '取消';
        $rows[] = ['num'=>(string)$n,'tan'=>$withdraw ? $mark : $odds,
            'fuku_min'=>$withdraw && $condition !== 'mixed' ? $mark : '1.2','fuku_max'=>$withdraw ? $mark : '2.1'];
    }
    $raw = json_encode($rows, JSON_UNESCAPED_UNICODE);
    return (object)['race_id'=>RACE,'batch_id'=>"$slot-$condition-$delay",'slot'=>$slot,
        'slot_scheduled_at'=>BaganrikiWorker::toDb($time),'request_started_at'=>BaganrikiWorker::toDb($time),
        'response_received_at'=>BaganrikiWorker::toDb($time + ($delay-1)*1_000_000),
        'available_at'=>BaganrikiWorker::toDb($time + $delay*1_000_000),'source_updated_at'=>null,
        'committed'=>1,'payload_hash'=>hash('sha256',$raw),'raw_payload'=>$raw];
}
function receipt(int $offset, ?string $raw = null, int $scheduleShift = 0): object {
    global $anchor;
    $raw ??= '[{"num":4,"tan":"除外"}]';
    return (object)['id'=>1,'race_id'=>RACE,'snapshot_id'=>null,'kind'=>'R122_PRE_FREEZE_WITHDRAWAL',
        'happened_at'=>BaganrikiWorker::toDb($anchor - 360_000_000 + $offset),
        'related_id'=>hash('sha256',$raw),
        'diagnostics'=>json_encode(['race_id'=>RACE,'anchor_us'=>$anchor+$scheduleShift,'raw_payload'=>$raw])];
}
function verify(string $case, array $batches, array $receipts, ?string $chosen, ?int $size,
                array $rejected = [], ?array $withdrawn = null, string $role = '1st', ?int $freezeUs = null,
                ?array $expectedPost = null): array {
    global $anchor, $verified;
    DB::$data['baganriki_acquisition_batches'] = array_merge([batch(12, 'numeric', 2)], $batches);
    DB::$data['baganriki_audit_events'] = $receipts;
    $g = AiController::gatherPredictionContext('2026-11-28',5,'05',7,1,['input_freeze_us'=>$freezeUs ?? ($anchor-300_000_000)]);
    if (!$g['ok']) throw new RuntimeException("$case: ".json_encode($g, JSON_UNESCAPED_UNICODE));
    if ($expectedPost !== null && $g['ctx']['cancelled_post'] !== $expectedPost) {
        throw new RuntimeException("$case: wrong post-freeze withdrawals ".json_encode($g['ctx']['cancelled_post']));
    }
    $six = $g['ctx']['audit'][6];
    $b = BaganrikiPrompt::buildInput($g['ctx'],$role);
    $input = $b['input'] ?? [];
    $denied = array_column($g['acquisition_rejections'], 'batch_id');
    if (($six['batch_id'] ?? null) !== $chosen || ($six['status'] === 'ADOPTED') !== ($chosen !== null)
        || ($b['ok'] ?? false) !== ($size !== null) || ($input['N'] ?? null) !== $size || $denied !== $rejected) {
        throw new RuntimeException("$case: ".json_encode([$six,$b['code']??null,$input['N']??null,$denied],JSON_UNESCAPED_UNICODE));
    }
    if ($size !== null) {
        $ranks = array_column($input['runners'],'win_rank','horse_no');
        $withdrawn ??= $size === 13 ? [4] : [];
        if ($ranks[7] !== count(array_diff(range(1,7),$withdrawn)) || $ranks[8] !== $ranks[7]+1
            || array_values(array_diff(range(1,14),array_keys($ranks))) !== $withdrawn) {
            throw new RuntimeException("$case: wrong roster or tie order");
        }
    }
    foreach ($g['acquisition_rejections'] as $r) {
        if ($r['code'] !== 'CANCEL_CONFLICT' || empty($r['withdrawal_batches'])) throw new RuntimeException("$case: no provenance");
    }
    $verified++;
    return $input;
}
function changedBatch(object $batch, string $id, array $changes): object {
    $copy = clone $batch;
    $rows = [];
    foreach (json_decode($copy->raw_payload, true) as $row) {
        $no = (int)$row['num'];
        if (array_key_exists($no,$changes) && $changes[$no] === null) continue;
        $rows[] = array_replace($row, $changes[$no] ?? []);
    }
    $copy->batch_id = $id;
    $copy->raw_payload = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $copy->payload_hash = hash('sha256', $copy->raw_payload);
    return $copy;
}
$prior = batch(9,'cancel',2);
$omit = batch(6,'omit');
$normal = batch(6,'numeric',5);
$repeat = batch(6,'cancel',8);
verify('omitted earlier withdrawal', [$prior,$omit], [], $omit->batch_id,13);
verify('normal repeated withdrawal', [$prior,$repeat], [], $repeat->batch_id,13);
verify('earlier official exclusion', [batch(9,'exclude',2),$omit], [], $omit->batch_id,13);
verify('earliest valid candidate', [$repeat,$omit,$prior], [], $omit->batch_id,13);
verify('contradiction then correct candidate', [$prior,$normal,$repeat], [], $repeat->batch_id,13,[$normal->batch_id]);
verify('only contradictory candidate', [$prior,$normal], [], null,null,[$normal->batch_id]);
$mixed = batch(6,'mixed',4);
verify('withdrawal with a numeric place quote', [$prior,$mixed,$repeat], [], $repeat->batch_id,13,[$mixed->batch_id]);
verify('other active runner absent', [$prior,batch(6,'omit-active')], [], null,null);
verify('missing without prior confirmation', [$omit], [], null,null);
verify('cancel from other candidate cannot be borrowed', [$omit,$repeat], [], $repeat->batch_id,13);
verify('later candidate alone does not withdraw', [$normal,$repeat], [], $normal->batch_id,14);
$uncommitted = clone $prior; $uncommitted->committed = 0;
verify('uncommitted prior', [$uncommitted,$omit], [], null,null);
verify('alternate in previous slot was never adopted', [batch(9,'numeric',2),batch(9,'cancel',3),$omit], [], null,null);
verify('earlier official evidence', [$omit], [receipt(3_000_000)], $omit->batch_id,13);
verify('official evidence after chosen batch', [$normal], [receipt(10_000_000)], $normal->batch_id,13);
verify('official evidence at freeze', [$normal], [receipt(60_000_000)], $normal->batch_id,13);
verify('after freeze', [$normal], [receipt(60_000_001)], $normal->batch_id,14);
verify('another post schedule', [$normal], [receipt(3_000_000,null,60_000_000)], $normal->batch_id,14);
verify('receipt sourced only from other candidate', [$normal,$repeat], [receipt(8_000_000,$repeat->raw_payload)], $normal->batch_id,14);
verify('confirmed before the identical later request', [$normal,$repeat], [receipt(-20_000_000,$repeat->raw_payload)], $repeat->batch_id,13,[$normal->batch_id]);
verify('confirmed before receipt of later identical response', [$normal,$repeat], [receipt(2_000_000,$repeat->raw_payload)], $repeat->batch_id,13,[$normal->batch_id]);
$future = batch(6,'cancel',61);
verify('future identical payload cannot erase earlier proof', [$normal,$future], [receipt(8_000_000,$future->raw_payload)], $normal->batch_id,13);
$other = clone $repeat;
$other->slot_scheduled_at = BaganrikiWorker::toDb($anchor - 360_000_000 + 60_000_000);
verify('cancel payload from another schedule cannot erase proof', [$normal,$other], [receipt(8_000_000,$other->raw_payload)], $normal->batch_id,13);
$corrupt = clone $repeat;
$corrupt->batch_id = 'inverted-request';
$corrupt->request_started_at = BaganrikiWorker::toDb($anchor - 360_000_000 + 10_000_000);
$corrupt->response_received_at = BaganrikiWorker::toDb($anchor - 360_000_000 - 1_000_000);
$corrupt->available_at = BaganrikiWorker::toDb($anchor - 360_000_000 + 11_000_000);
verify('reversed request clock cannot explain a prior notice', [$normal,$repeat,$corrupt],
    [receipt(1_000_000,$repeat->raw_payload)], $repeat->batch_id,13,[$normal->batch_id]);
$futureSource = clone $repeat;
$futureSource->batch_id = 'impossible-source-time';
$futureSource->response_received_at = BaganrikiWorker::toDb($anchor - 360_000_000 + 1_000_000);
$futureSource->source_updated_at = BaganrikiWorker::toDb($anchor - 360_000_000 + 6_000_000);
verify('future source timestamp cannot explain an earlier official receipt', [$normal,$repeat,$futureSource],
    [receipt(2_000_000,$repeat->raw_payload)], $repeat->batch_id,13,[$normal->batch_id]);
$rows = array_reverse(array_map(static fn($horse) => array_reverse($horse, true), json_decode($repeat->raw_payload, true)));
$formatted = json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
verify('reordered copy of complete market observations', [$normal,$repeat],
    [receipt(8_000_000,$formatted)], $normal->batch_id,14);
verify('separate receipt before a matching formatted response', [$normal,$repeat],
    [receipt(2_000_000,$formatted)], $repeat->batch_id,13,[$normal->batch_id]);
$rows[0]['fuku_max'] = '3.5';
verify('same withdrawal but other observed values differ', [$normal,$repeat],
    [receipt(8_000_000,json_encode($rows))], $normal->batch_id,13);
verify('contradiction within the first withdrawal itself', [$mixed,$normal], [], $normal->batch_id,14,[$mixed->batch_id]);
verify('one contradictory row alone is insufficient', [$mixed], [], null,null,[$mixed->batch_id]);
$tied = clone $normal;
$tied->batch_id = 'earlier-response';
$tied->response_received_at = BaganrikiWorker::toDb($anchor - 360_000_000 + 3_000_000);
verify('tied availability sorts by receipt time', [$normal,$tied], [], $tied->batch_id,14);
$tiedId = clone $tied;
$tiedId->batch_id = 'A-first-in-byte-order';
verify('fully tied times sort by batch ID', [$tied,$tiedId], [], $tiedId->batch_id,14);
$sameMarket = json_decode($repeat->raw_payload, true);
foreach ($sameMarket as &$row) {
    $row['num'] = (int)$row['num'];
    foreach (['tan','fuku_min','fuku_max'] as $field) {
        if (is_numeric($row[$field])) $row[$field] .= '0';
    }
}
unset($row);
verify('same full market with equivalent row numbers and quotation precision', [$normal,$repeat],
    [receipt(8_000_000,json_encode($sameMarket))], $normal->batch_id,14);
verify('same values but confirmed independently before other receipt', [$normal,$repeat],
    [receipt(2_000_000,json_encode($sameMarket))], $repeat->batch_id,13,[$normal->batch_id]);
$sameMarket[0]['tan'] = '14.10000000000000001';
verify('a genuinely different exact quote distinguishes observations', [$normal,$repeat],
    [receipt(8_000_000,json_encode($sameMarket))], $normal->batch_id,13);

$nullable = changedBatch($repeat,'late-withdrawal-with-partial-place',[12=>['fuku_max'=>null]]);
$marketRows = json_decode($nullable->raw_payload,true,512,JSON_THROW_ON_ERROR);
foreach ($marketRows as &$marketRow) {
    if ((int)$marketRow['num'] === 12) { unset($marketRow['fuku_max']); }
}
unset($marketRow);
$omitted = clone $nullable;
$omitted->raw_payload = json_encode($marketRows,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
$omitted->payload_hash = hash('sha256',$omitted->raw_payload);
function verifyPartialRelay(object $normal, object $nullable, object $omitted): void {
    foreach ([[$nullable,$omitted],[$omitted,$nullable]] as [$candidate,$relay]) {
        $chosen = verify('relay of missing optional quotation, null versus omitted', [$candidate,$normal],
            [receipt(8_000_000,$relay->raw_payload)], $normal->batch_id,14);
        if ($chosen['collection_audit'][6]['payload_hash'] !== $normal->payload_hash
            || $chosen['source_registry']['h12_place_max_6']['value'] != 2.1) {
            throw new RuntimeException('Relay changed the earlier adopted batch or its prices');
        }
        verify('earlier independent receipt of the same partial market', [$normal,$candidate],
            [receipt(2_000_000,$relay->raw_payload)], $candidate->batch_id,13,[$normal->batch_id]);
    }
    $newPrice = changedBatch($nullable,'changed-place',[12=>['fuku_max'=>'2.2']]);
    verify('newly observed quotation differs from an omitted quotation', [$normal,$omitted],
        [receipt(8_000_000,$newPrice->raw_payload)], $normal->batch_id,13);
}
verifyPartialRelay($normal,$nullable,$omitted);

$watchCases = static function () use ($base,$normal) {
    $watch = $base + ['num'=>4,'minutes_before_start'=>3,'odds'=>'取消','fuku_min'=>null,'fuku_max'=>null];
    $foreign = clone $normal; $foreign->race_id = '20261128-5-05-7-2'; $foreign->batch_id = 'other-race';
    $old = receipt(-420_000_000,null,-600_000_000);
    $otherHorse = receipt(-420_000_000,'[{"num":8,"tan":"取消"}]',-600_000_000);
    $comparison = clone $old; $comparison->snapshot_id = 90;
    $otherRace = clone $old; $otherRace->race_id = $foreign->race_id;
    $details = json_decode($otherRace->diagnostics,true); $details['race_id'] = $foreign->race_id;
    $otherRace->diagnostics = json_encode($details,JSON_THROW_ON_ERROR);
    foreach ([3,\App\Constants\Constants::ODDS_DB_LAST] as $slot) {
        $watch['minutes_before_start'] = $slot;
        DB::$data['t_horse_odds_finder_odds'] = [(object)$watch,(object)array_replace($watch,['num'=>8,'race'=>2])];
        verify('matching horse on old schedule cannot seed current live roster', [$normal,$foreign], [$old,$old],
            $normal->batch_id,14,[],null,'1st',null,[]);
        verify('foreign comparisons, races and another horse do not exclude a legitimate watch marker', [$foreign,$normal],
            [$otherRace,$comparison,$otherHorse],$normal->batch_id,14,[],null,'2nd',null,[4]);
    }
    unset(DB::$data['t_horse_odds_finder_odds']);
};
$watchCases();

$laterValid = batch(6,'numeric',8);
$tooSmall = changedBatch($normal,'below-one',[1=>['tan'=>0.9999999999999999]]);
$old = verify('submitted positive-value market rule', [$tooSmall,$laterValid], [], $tooSmall->batch_id,14);
if ($old['source_registry']['h1_win_odds_6']['value'] >= 1) throw new RuntimeException('Rounded the original legacy observation');
$oldBounds = changedBatch($normal,'old-place-bounds',[14=>['fuku_min'=>'3.5','fuku_max'=>'1.2']]);
$old = verify('submitted source registry retains both raw values', [$oldBounds,$laterValid], [], $oldBounds->batch_id,14);
if ($old['source_registry']['h14_place_min_6']['value'] != 3.5 || $old['source_registry']['h14_place_max_6']['value'] != 1.2) {
    throw new RuntimeException('Retroactive change to the submitted source registry');
}
$stats = ['start_date'=>'2025-01-01', 'end_date'=>'2026-11-26', 'computed_at'=>'2026-11-27 17:00:00',
    'popularity_rank'=>14, 'odds_average'=>'7.0', 'count'=>10];
DB::$data['t_horse_odds_finder_popularity_rank_average'] = [(object)$stats];
DB::$data['t_horse_odds_finder_fuku_popularity_rank_average'] = [(object)$stats];
DB::$data['t_horse_odds_finder_compute_odds_correction'] = [(object)($stats + ['avg_correction_ratio'=>'1.2'])];
$bad21 = changedBatch(batch(21,'numeric',2),'early-subunit',[14=>['tan'=>'0.9']]);
$derived = ['h14_odds_gap_pct_21_6'=>'gap_history','h14_fuku_opi'=>'OPI','h14_estimated_final_place_min'=>'estimated_odds'];
function verifyDerivations(array $input, array $expected, bool $present): void {
    foreach ($expected as $ref => $group) {
        $record = $input['source_registry'][$ref] ?? null;
        if (($record !== null) !== $present || in_array($ref,$input['coverage'][$group]['source_refs'] ?? [],true) !== $present) {
            throw new RuntimeException('Derived value or its coverage disagrees with the market: '.$ref);
        }
        foreach ($record['parents'] ?? [] as $parent) {
            if (!isset($input['source_registry'][$parent])) throw new RuntimeException("Missing parent $parent for $ref");
        }
    }
}
$old = verify('old market and its original derived chain', [$bad21,$oldBounds], [], $oldBounds->batch_id,14);
verifyDerivations($old, $derived, true);
$unbound = clone $normal;
$unbound->batch_id = 'missing-reservation';
$unbound->slot_scheduled_at = null;
$bound = changedBatch($laterValid, 'current-reservation', [14=>['tan'=>'15.0','fuku_min'=>null]]);
$oldOfficial = receipt(-80_000_000,null,-30_000_000);
verify('legacy missing schedule follows submitted behavior', [$bound,$unbound], [$oldOfficial], $unbound->batch_id,14);
if ($submittedW2) {
    echo "PASS: $verified W2 frozen-batch scenarios, original positive-only acquisition and derived values\n";
    return;
}
putenv('BAGANRIKI_PREDICTION_EXPECTED=1');
verifyPartialRelay($normal,$nullable,$omitted);
$watchCases();
$oldReservation = batch(9,'numeric',2);
$oldReservation->batch_id = 'previous-reservation';
foreach (['slot_scheduled_at','request_started_at','response_received_at','available_at'] as $field) {
    $oldReservation->$field = BaganrikiWorker::toDb(BaganrikiWorker::dbUs($oldReservation->$field) - 30_000_000);
}
foreach ([[$unbound,$bound],[$bound,$unbound]] as $order) {
    foreach (['1st','2nd'] as $role) {
        $input = verify('overlapping recorded schedules use the explicitly current batch', $order, [$oldOfficial],
            $bound->batch_id,14,[],null,$role);
        if ($input['source_registry']['h14_win_odds_6']['value'] != 15
            || isset($input['source_registry']['h14_place_min_6'])
            || !isset($input['source_registry']['h14_place_max_6'])) throw new RuntimeException('Mixed prices from two schedules');
    }
    verify('other committed reservation witnesses the earlier schedule', [...$order,$oldReservation], [], $bound->batch_id,14);
}
verify('unattributable overlap alone', [$unbound], [$oldOfficial], null,null);
verify('confirmed schedule alone does not invalidate a missing declaration', [$unbound], [], $unbound->batch_id,14);
verify('nonoverlapping known schedule', [$unbound], [receipt(-80_000_000,null,-61_000_000)], $unbound->batch_id,14);
$notCommitted = clone $oldReservation; $notCommitted->committed = 0;
verify('uncommitted prior schedule is not evidence', [$unbound,$notCommitted], [], $unbound->batch_id,14);
$badHash = clone $oldReservation; $badHash->payload_hash = hash('sha256','different bytes');
verify('invalid prior acquisition cannot establish another schedule', [$unbound,$badHash], [], $unbound->batch_id,14);
$oldStart = BaganrikiWorker::dbUs($oldReservation->slot_scheduled_at);
$lateOld = clone $oldReservation;
$lateOld->response_received_at = BaganrikiWorker::toDb($oldStart + 119_999_999);
$lateOld->available_at = BaganrikiWorker::toDb($oldStart + 120_000_001);
foreach ([[$lateOld,$unbound,$bound],[$bound,$unbound,$lateOld]] as $order) {
    $input = verify('late old odds retain their confirmed request schedule', $order, [], $bound->batch_id,14);
    if ($input['collection_audit'][9]['status'] !== 'UNAVAILABLE'
        || isset($input['source_registry']['h14_win_odds_9'])
        || $input['source_registry']['h14_win_odds_6']['value'] != 15) {
        throw new RuntimeException('Old odds entered the new schedule');
    }
}
$lateOld->response_received_at = $lateOld->available_at;
verify('prior receipt is late but its request was on schedule', [$unbound,$bound,$lateOld], [], $bound->batch_id,14);
$lateOld->request_started_at = $lateOld->available_at;
verify('request itself is outside old window', [$unbound,$bound,$lateOld], [], $unbound->batch_id,14);
$afterChoice = clone $oldReservation; $afterChoice->available_at = $bound->available_at;
verify('unavailable previous reservation cannot alter the earlier decision', [$unbound,$bound,$afterChoice], [], $unbound->batch_id,14);
$scheduledUs = $anchor - 360_000_000;
$atBoundary = clone $unbound;
$atBoundary->request_started_at = $atBoundary->response_received_at = $atBoundary->available_at = BaganrikiWorker::toDb($scheduledUs + 30_000_000);
verify('last possible old request instant is ambiguous', [$atBoundary], [$oldOfficial], null,null);
$outside = clone $atBoundary;
$outside->request_started_at = $outside->response_received_at = $outside->available_at = BaganrikiWorker::toDb($scheduledUs + 30_000_001);
verify('one microsecond after old window', [$outside], [$oldOfficial], $outside->batch_id,14);
foreach ([[$unbound,$bound],[$bound,$unbound]] as $order) {
    $at = BaganrikiWorker::dbUs($bound->available_at);
    verify('current replacement at exact early freeze', $order, [$oldOfficial], $bound->batch_id,14,[],null,'1st',$at);
    verify('replacement one microsecond after early freeze', $order, [$oldOfficial], null,null,[],null,'1st',$at-1);
}
foreach (['1st', '2nd'] as $role) {
    $strict = verify('R24 prunes only derived values with missing parents', [$bad21,$oldBounds], [], $oldBounds->batch_id,14,[],null,$role);
    verifyDerivations($strict, $derived, false);
    verifyDerivations($strict, ['h13_odds_gap_pct_21_6'=>'gap_history','h14_estimated_final_odds'=>'estimated_odds'], true);
    $validLower = changedBatch($normal, 'valid-lower-only', [14=>['fuku_max'=>null]]);
    $strict = verify('R24 verified lower bound supports place derivatives', [$bad21,$validLower], [], $validLower->batch_id,14,[],null,$role);
    verifyDerivations($strict, ['h14_fuku_opi'=>'OPI','h14_estimated_final_place_min'=>'estimated_odds'], true);
}
verify('sub-unit win price rejects the whole candidate', [$tooSmall,$laterValid], [], $laterValid->batch_id,14);
verify('no replacement for invalid win market', [$tooSmall], [], null,null);
$floor = changedBatch($normal,'exact-floor',[1=>['tan'=>'01.000000000000000000']]);
verify('exact unit win price accepted', [$floor,$laterValid], [], $floor->batch_id,14);
foreach ([
    'only upper' => [null,'2.1',null,2.1],
    'only lower' => ['1.2',null,1.2,null],
    'below unit lower' => ['0.9','2.1',null,2.1],
    'inverted' => ['3.5','1.2',null,null],
    'exact inversion' => ['2.00000000000000001','2.0',null,null],
    'equal' => ['2.0','2.00',2.0,2.0],
] as $label => [$low,$high,$wantedLow,$wantedHigh]) {
    $case = changedBatch($normal, $label, [14=>['fuku_min'=>$low,'fuku_max'=>$high]]);
    $input = verify($label, [$case,$laterValid], [], $case->batch_id,14);
    foreach (['place_min'=>$wantedLow,'place_max'=>$wantedHigh] as $field=>$expected) {
        $value = $input['source_registry']['h14_'.$field.'_6']['value'] ?? null;
        if (($value === null) !== ($expected === null) || ($expected !== null && (float)$value !== $expected))
            throw new RuntimeException("$label $field: ".json_encode($value));
    }
}
$omitTwo = changedBatch($laterValid, 'omit-two', [4=>null,11=>null]);
$twoNotices = [receipt(2_000_000,'[{"num":11,"tan":"取消"}]'),receipt(1_000_000),receipt(3_000_000)];
verify('multiple earlier notices counted once, including an adopted previous-slot notice', [$prior,$normal,$omitTwo],
    $twoNotices, $omitTwo->batch_id,12,[$normal->batch_id],[4,11]);
verify('same-time incomplete candidate cannot borrow another withdrawal', [$omit,$mixed],
    [], null,null,[$mixed->batch_id]);
$notice11 = receipt(3_000_000,'[{"num":11,"tan":"取消"}]');
$notice4 = receipt(3_000_000);
foreach ([[$notice11,$notice4],[$notice4,$notice11]] as $notices) {
    verify('independent simultaneous confirmations for different horses', [$normal,$omitTwo], $notices,
        $omitTwo->batch_id,12,[$normal->batch_id],[4,11]);
}
// A matching acquisition and a notice share a timestamp. The receipt alone supplies no independent source ID.
$simultaneous = receipt(7_000_000, $repeat->raw_payload);
verify('ambiguous timestamp for the same complete observation', [$normal,$repeat], [$simultaneous], $normal->batch_id,14);
verify('separate earlier observation still proves withdrawal', [$normal,$repeat], [$simultaneous,receipt(3_000_000)],
    $repeat->batch_id,13,[$normal->batch_id]);
$monitor = batch(3,'cancel',2);
$monitor->validation_result = 'ADOPTED';
$otherSchedules = [['anchor_us'=>$anchor-60_000_000,'horse_nos'=>[4],'confirmed_us'=>$anchor-240_000_000]];
$at = BaganrikiWorker::dbUs($monitor->available_at);
$watchChecks = 0;
foreach ([
    'current' => [[], $at, [4]], 'future' => [[], $at-1, []],
    'rejected' => [['validation_result'=>'REJECTED'], $at, []],
    'unconfirmed' => [['validation_result'=>null], $at, []],
    'uncommitted' => [['committed'=>0], $at, []], 'digest' => [['payload_hash'=>str_repeat('a',64)], $at, []],
    'source beyond receipt' => [['source_updated_at'=>$monitor->available_at], $at, []],
    'other race' => [['race_id'=>RACE.'-other'], $at, []], 'no reservation' => [['slot_scheduled_at'=>null], $at, []],
    'other reservation' => [['slot_scheduled_at'=>BaganrikiWorker::toDb($anchor-181_000_000)], $at, []],
    'pre-freeze slot' => [['slot'=>6], $at, []],
    'reversed clock' => [['request_started_at'=>$monitor->available_at], $at, []],
] as $label => [$changes,$asOf,$expected]) {
    DB::$data['baganriki_acquisition_batches'] = [(object)array_replace((array)$monitor,$changes)];
    $found = \App\Http\Controllers\Api\BaganrikiAcquisition::reconfirmedWatchWithdrawals(RACE,$anchor,$asOf,$otherSchedules);
    if ($found !== $expected) throw new RuntimeException('Monitoring batch provenance: '.$label);
    $watchChecks++;
}
DB::$data['baganriki_acquisition_batches'] = [$monitor];
$final = batch(0,'cancel',2); $final->validation_result = 'ADOPTED';
DB::$data['baganriki_acquisition_batches'][] = $final;
foreach ([4,11] as $formerlyWithdrawn) {
    $records = [['anchor_us'=>$anchor-60_000_000,'horse_nos'=>[$formerlyWithdrawn],'confirmed_us'=>$anchor-30_000_000]];
    $found = \App\Http\Controllers\Api\BaganrikiAcquisition::reconfirmedWatchWithdrawals(RACE,$anchor,
        BaganrikiWorker::dbUs($final->available_at),$records);
    if ($found !== ($formerlyWithdrawn === 4 ? [4] : [])) throw new RuntimeException('Final watch recovery by affected horse');
    $watchChecks++;
}
foreach ([3,0] as $slot) {
    $scheduled = $anchor - $slot * 60_000_000;
    foreach ([[-29_000_001,false],[-29_000_000,true],[-2_000_000,true],[0,true]] as [$offset,$valid]) {
        $request = $scheduled + $offset;
        // Same second-based slot calculation as ImportKeibaOdds::handle().
        $writerSlot = (int)round((intdiv($anchor,1_000_000)-intdiv($request,1_000_000))/60);
        if (($writerSlot === $slot) !== $valid) throw new RuntimeException('Writer slot boundary');
        $row = changedBatch(batch($slot,'cancel',2),'watch-'.$slot,[5=>['fuku_min'=>null]]);
        $row->validation_result = 'ADOPTED';
        $row->request_started_at = BaganrikiWorker::toDb($request);
        $row->response_received_at = BaganrikiWorker::toDb($request+500_000);
        $row->available_at = BaganrikiWorker::toDb($request+750_000);
        DB::$data['baganriki_acquisition_batches'] = [$row];
        $records = [['anchor_us'=>$anchor-600_000_000,'horse_nos'=>[4],'confirmed_us'=>$scheduled-60_000_000]];
        $found = \App\Http\Controllers\Api\BaganrikiAcquisition::reconfirmedWatchWithdrawals(RACE,$anchor,$request+750_000,$records);
        if ($found !== ($valid ? [4] : [])) throw new RuntimeException('Monitoring request at '.$offset.' under slot '.$slot);
        $watchChecks++;
    }
}
$earlySix = clone $normal;
$earlySix->request_started_at = BaganrikiWorker::toDb($scheduledUs - 1);
verify('watch lead time is not allowed for a six-minute odds request', [$earlySix], [], null,null);
$oldFinal = changedBatch($final, 'old-final-with-4-and-8', [8=>['tan'=>'取消','fuku_min'=>'取消','fuku_max'=>'取消']]);
foreach (['slot_scheduled_at','request_started_at','response_received_at','available_at'] as $field) {
    $oldFinal->$field = BaganrikiWorker::toDb(BaganrikiWorker::dbUs($oldFinal->$field)-600_000_000);
}
$asOf = BaganrikiWorker::dbUs($final->available_at);
foreach ([[4],[8],[4,8],[]] as $nowOut) {
    $changes = [];
    foreach ([4,8] as $no) {
        $changes[$no] = in_array($no,$nowOut,true) ? ['tan'=>'取消','fuku_min'=>'取消','fuku_max'=>'取消']
            : ['tan'=>'5.1','fuku_min'=>'1.2','fuku_max'=>null];
    }
    $three = changedBatch($monitor,'three',$changes);
    $zero = changedBatch($final,'final',$changes);
    foreach ([[$oldFinal,$three,$zero],[$zero,$three,$oldFinal]] as $batches) {
        DB::$data['baganriki_acquisition_batches'] = $batches;
        $oldNumbers = [];
        $found = \App\Http\Controllers\Api\BaganrikiAcquisition::reconfirmedWatchWithdrawals(RACE,$anchor,$asOf,[],$oldNumbers);
        sort($found); sort($oldNumbers);
        if ($oldNumbers !== [4,8] || $found !== $nowOut) throw new RuntimeException('Overlapping watches mixed historical and current horses');
        $watchChecks++;
    }
}
echo "PASS: $watchChecks monitoring batch identity, schedule, time and content checks\n";
echo "PASS: $verified frozen-batch scenarios, simultaneous notices, legacy and R24 market rules, both roles and derived coverage\n";
}
