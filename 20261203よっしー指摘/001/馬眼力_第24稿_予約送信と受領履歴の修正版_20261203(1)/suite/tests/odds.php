<?php
/** Standalone display check. Run php odds.php [directory containing the submitted PHP files]. */
namespace App\Http\Controllers { class Controller {} }

namespace {
use App\Http\Controllers\Api\AiController;
use App\Http\Controllers\Api\BaganrikiAnswer;
use App\Http\Controllers\Api\BaganrikiPrompt;

$source = $argv[1] ?? dirname(__DIR__) . '/work';
spl_autoload_register(static function (string $class) use ($source) {
    $filename = $source . '/' . substr($class, strrpos($class, '\\') + 1) . '.php';
    if (is_file($filename)) require_once $filename;
});
class Schema { public static function hasTable($name) { return false; } }
class DB {
    public static array $rows = [];
    public static function table($name) { return new Query(self::$rows[$name] ?? []); }
}
class Query {
    public function __construct(private array $rows) {}
    public function where($key, $value) {
        $this->rows = array_values(array_filter($this->rows, fn($r) => ($r->$key ?? null) == $value));
        return $this;
    }
    public function get($columns = null) { return $this->rows; }
    public function first($columns = null) { return $this->rows[0] ?? null; }
    public function orderBy($key) { return $this; }
    public function orderByDesc($key) { return $this; }
}
function env($key, $default = null) { return $default; }
$count = 0;
function verify($label, $actual, $expected) {
    global $count;
    if ($actual !== $expected) throw new \RuntimeException($label . ': ' . json_encode($actual, JSON_UNESCAPED_UNICODE));
    ++$count;
}
$race = '20261128-5-05-7-1';
$time = '2026-11-28T09:54:05.000000+09:00';
$in = ['race_id'=>$race, 'prompt_version'=>'fixture-v1', 'snapshot_hash_version'=>BaganrikiPrompt::HASH_VERSION,
    'input_freeze_at'=>$time, 'N'=>8, 'runners'=>[], 'source_registry'=>[], 'input_indices'=>[],
    'collection_audit'=>[6=>['status'=>'ADOPTED','available_at'=>$time,'response_received_at'=>$time]]];
foreach ([1,2,3,5,6,7,8,9] as $i=>$no) {
    $in['runners'][] = ['horse_no'=>$no,'win_rank'=>$i+1,'band'=>$i<6 ? 'A' : 'B'];
    foreach (['win_odds'=>($no===8 ? 12.3 : 1.0+$no),'place_min'=>2.0,'place_max'=>3.5] as $field=>$value) {
        $ref = "market-sample-$no-$field";
        $in['input_indices']["horse/$no/$field/6"] = [$ref];
        $in['source_registry'][$ref] = ['race_id'=>$race,'source_ref'=>$ref,'scope'=>'HORSE','horse_nos'=>[$no],
            'field'=>$field,'slot_offset'=>6,'unit'=>'odds','source_kind'=>'OBSERVED','observed_at'=>$time,
            'available_at'=>$time,'value'=>$value];
    }
}
$hash = BaganrikiPrompt::commonHash($in);
$snap = (object)['id'=>3,'race_id'=>$race,'common_json'=>$hash['json'],'snapshot_hash'=>$hash['hash'],
    'release_version'=>'fixture-v1','quota_1st'=>'{"A":3,"B":1,"D":0}','mode'=>'FIRM','mode_status'=>'CONFIRMED'];
$legacy = clone $snap;
$legacy->common_json = null;
$legacy->input_json_2nd = json_encode($in+['snapshot_hash'=>$hash['hash'],'ai_role'=>'2nd','role_cap'=>4,'role_quota'=>['A'=>3,'B'=>1,'D'=>0]],JSON_PRESERVE_ZERO_FRACTION);
$pub = (object)['snapshot_id'=>3,'publication_id'=>'odds-fixture','published_at'=>'09:57:00','publication_quota'=>$snap->quota_1st,
    'candidates'=>'[{"horse_no":1,"band":"A","score":100},{"horse_no":2,"band":"A","score":83},{"horse_no":3,"band":"A","score":67},{"horse_no":8,"band":"B","score":100}]'];
function frame(object $snapshot, object $publication, array $cancel = []): array {
    DB::$rows['baganriki_snapshots'] = [$snapshot];
    $cl = new \ReflectionClass(AiController::class);
    $method = $cl->getMethod('predictionPublishedAnswer');
    if (PHP_VERSION_ID < 80100) $method->setAccessible(true);
    return $method->invoke($cl->newInstanceWithoutConstructor(),
        $snapshot,$publication,$cancel,'2026-11-28',5,'05',7,1)['second'];
}
function horseRow(array $frame, int $no): array {
    foreach ($frame['merged_horses'] as $h) if ($h['num'] === $no) return $h;
    throw new \RuntimeException("Missing horse $no");
}
foreach ([$snap,$legacy] as $s) {
    $f = frame($s, $pub, [2]);
    $h = horseRow($f,8);
    verify('verified odds with alternative ID',$h['odds_6'],12.3);
    verify('frozen rank after cancellation',$h['popularity'],7);
    verify('text price',str_contains($f['analysis_text'],'6分前オッズ: 12.3'),true);
    verify('text reason price',str_contains($h['reason'],'6分前の単勝 12.3倍'),true);
    verify('reason place range',str_contains($h['reason'],'複勝 2.0〜3.5倍'),true);
}
$ref = 'market-sample-8-win_odds';
foreach (['race_id'=>'different','source_ref'=>'other','horse_nos'=>[7],'field'=>'place_min','slot_offset'=>9,
          'unit'=>'percent','scope'=>'RACE','source_kind'=>'DERIVED','available_at'=>'2026-11-28T09:54:06.000000+09:00',
          'observed_at'=>[],'value'=>'12.3倍'] as $key=>$bad) {
    $wrong = $in;
    $wrong['source_registry'][$ref][$key] = $bad;
    verify("wrong $key",BaganrikiAnswer::displayOdds($wrong,8)['win_odds_6'],null);
}
$wrong = $in; $wrong['input_indices']['horse/8/win_odds/6'][] = $ref;
verify('ambiguous index',BaganrikiAnswer::displayOdds($wrong,8)['win_odds_6'],null);
$wrong = $in; $wrong['source_registry'][$ref]['value'] = 0.9;
verify('odds below one',BaganrikiAnswer::displayOdds($wrong,8)['win_odds_6'],null);
$classic = $in;
$classic['input_indices']['horse/8/win_odds/6'] = ['h8_win_odds_6'];
$classic['source_registry']['h8_win_odds_6'] = array_merge($classic['source_registry'][$ref],['source_ref'=>'h8_win_odds_6']);
unset($classic['source_registry'][$ref]);
verify('original canonical reference name',BaganrikiAnswer::displayOdds($classic,8)['win_odds_6'],12.3);
unset($classic['input_indices']);
verify('legacy sources without index',BaganrikiAnswer::displayOdds($classic,8)['win_odds_6'],12.3);
$oldDecimal = $in;
$oldDecimal['source_registry'][$ref]['value'] = '12.30000000000000000000000001';
verify('legacy precision-preserving decimal source',BaganrikiAnswer::displayOdds($oldDecimal,8)['win_odds_6'],12.3);
foreach (['missing row', 'duplicate horse', 'duplicate rank', 'wrong band', 'out-of-range rank'] as $error) {
    $wrong = $in;
    if ($error === 'missing row') array_pop($wrong['runners']);
    if ($error === 'duplicate horse') $wrong['runners'][0]['horse_no'] = 8;
    if ($error === 'duplicate rank') $wrong['runners'][0]['win_rank'] = 2;
    if ($error === 'wrong band') $wrong['runners'][0]['band'] = 'D';
    if ($error === 'out-of-range rank') $wrong['runners'][0]['win_rank'] = 9;
    verify('rank roster ' . $error, BaganrikiAnswer::displayRanks($wrong), []);
}
verify('wrong race identity',BaganrikiAnswer::displayInput($snap,'other'),[]);
$snapBad = clone $snap;
$snapBad->common_json .= ' ';
$f = frame($snapBad,$pub);
verify('common digest mismatch',horseRow($f,8)['odds_6'],null);
verify('missing rank',horseRow($f,8)['popularity'],null);
verify('text unknown fields',str_contains($f['analysis_text'],'人気順: 未確認、6分前オッズ: 未確認'),true);
$recoverable = clone $snapBad;
$recoverable->input_json_2nd = $legacy->input_json_2nd;
verify('verified role separately recovers corrupt common',BaganrikiAnswer::displayRanks(BaganrikiAnswer::displayInput($recoverable,$race))[8],7);
$legacy->input_json_2nd = str_replace('12.3','12.4',$legacy->input_json_2nd);
verify('role bytes do not match verified common hash',BaganrikiAnswer::displayInput($legacy,$race),[]);
$missing = $in; unset($missing['source_registry'][$ref]);
$missingHash=BaganrikiPrompt::commonHash($missing);
$snapPartial=clone $snap;$snapPartial->common_json=$missingHash['json'];$snapPartial->snapshot_hash=$missingHash['hash'];
$f=frame($snapPartial,$pub);
verify('only odds missing',[horseRow($f,8)['popularity'],horseRow($f,8)['odds_6']],[7,null]);
$referencePub=clone $pub;$referencePub->candidates='[{"horse_no":1,"band":"A","score":100},{"horse_no":2,"band":"A","score":83},{"horse_no":3,"band":"A","score":67}]';
$h=horseRow(frame($snap,$referencePub),8);
verify('reference horse uses same lookup',[$h['fill_slot'],$h['odds_6'],$h['popularity']],[true,12.3,7]);

function pastReason(array $input, array $results, array $dates, object $snap, object $pub, array $sizes = []): string {
    foreach (['past_finish' => [$results,'rank'], 'past_date' => [$dates,'date'], 'past_num_horses' => [$sizes,'horses']] as $field => [$values,$unit]) {
        foreach ($values as $index => $value) {
            if ($value === null) continue;
            $fieldName = $field . '_' . ($index + 1);
            $key = 'source-' . $fieldName;
            $input['input_indices']['horse/8/' . $fieldName . '/None'] = [$key];
            $input['source_registry'][$key] = ['race_id'=>$input['race_id'],'source_ref'=>$key,'scope'=>'HORSE',
                'horse_nos'=>[8],'field'=>$fieldName,'slot_offset'=>null,'unit'=>$unit,'source_kind'=>'OBSERVED',
                'observed_at'=>$input['input_freeze_at'],'available_at'=>$input['input_freeze_at'],'value'=>$value];
        }
    }
    $hash = BaganrikiPrompt::commonHash($input);
    $snapshot = clone $snap;
    $snapshot->common_json = $hash['json'];
    $snapshot->snapshot_hash = $hash['hash'];
    return horseRow(frame($snapshot,$pub),8)['reason'];
}
$dates = ['2026-10-11','2026-06-30','2026-06-04'];
foreach ([
    [[null,4,2],$dates,'2026-10-11 着順未確認、2026-06-30 4着、2026-06-04 2着'],
    [[1,null,2],$dates,'2026-10-11 1着、2026-06-30 着順未確認、2026-06-04 2着'],
    [[1,4,2],$dates,'近3走 1着・4着・2着'],
    [[null,4,2],[],'履歴1件目 着順未確認、履歴2件目 4着、履歴3件目 2着'],
    [['出走取消',4,2],$dates,'2026-10-11 出走取消、2026-06-30 4着、2026-06-04 2着'],
    [['競走除外',4,2],$dates,'2026-10-11 競走除外、2026-06-30 4着、2026-06-04 2着'],
    [['競走中止',4,2],$dates,'2026-10-11 競走中止、2026-06-30 4着、2026-06-04 2着'],
    [[0,4,2],$dates,'2026-10-11 着順未確認、2026-06-30 4着、2026-06-04 2着'],
] as [$results,$datesForCase,$text]) {
    verify('past record ' . $text,str_contains(pastReason($in,$results,$datesForCase,$snap,$pub),$text),true);
}

$place = $in;
$place['source_registry']['market-sample-8-place_min']['value'] = '2.00000000000000000001';
$place['source_registry']['market-sample-8-place_max']['value'] = '2.00000000000000000000';
$prices = BaganrikiAnswer::displayOdds($place,8);
verify('inverted place bounds before floating-point rounding',[$prices['place_min_6'],$prices['place_max_6']],[null,null]);
verify('no invented place range',str_contains(BaganrikiAnswer::predictionReason($place['source_registry'],8,[],$prices,$place),'複勝'),false);
$place['source_registry']['market-sample-8-place_max']['value'] = '2.00000000000000000002';
$prices = BaganrikiAnswer::displayOdds($place,8);
verify('valid close place bounds remain displayable',[$prices['place_min_6'],$prices['place_max_6']],[2.0,2.0]);
unset($place['source_registry']['market-sample-8-place_min']);
$prices = BaganrikiAnswer::displayOdds($place,8);
verify('only upper place bound available', [$prices['place_min_6'],$prices['place_max_6']], [null,2.0]);
verify('one-sided place quote does not assert a range', str_contains(BaganrikiAnswer::predictionReason($place['source_registry'],8,[],$prices,$place),'複勝'),false);
$wrongRole = clone $snap;
$wrongRole->common_json = null;
$peer = json_encode($in+['snapshot_hash'=>$hash['hash'],'ai_role'=>'2nd','role_cap'=>4,'role_quota'=>['A'=>3,'B'=>1,'D'=>0]],JSON_PRESERVE_ZERO_FRACTION);
$wrongRole->input_json_1st = $peer;
verify('swapped role cannot supply frozen market',BaganrikiAnswer::displayInput($wrongRole,$race),[]);
$wrongRole->input_json_2nd = $peer;
verify('verified peer role after swapped role fails',BaganrikiAnswer::displayRanks(BaganrikiAnswer::displayInput($wrongRole,$race))[8],7);
verify('past placing above confirmed field size',str_contains(pastReason($in,[12,4,2],$dates,$snap,$pub,[10,14,8]),
    '2026-10-11 着順未確認、2026-06-30 4着、2026-06-04 2着'),true);
verify('past larger than current field allowed',str_contains(pastReason($in,[19,4,2],$dates,$snap,$pub,[20,14,8]),
    '近3走 19着・4着・2着'),true);
verify('future race cannot supply a previous result',str_contains(pastReason($in,[3,4,2],['2026-11-29',$dates[1],$dates[2]],$snap,$pub),
    '履歴1件目 着順未確認、2026-06-30 4着、2026-06-04 2着'),true);
verify('out-of-order dated results must not claim recent sequence',str_contains(
    pastReason($in,[3,4,2],['2026-06-30','2026-10-11','2026-06-04'],$snap,$pub),
    '2026-06-30 3着、2026-10-11 4着、2026-06-04 2着'),true);
echo "PASS odds/display ($count checks)\n";
}
