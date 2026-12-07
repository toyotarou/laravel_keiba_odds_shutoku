<?php
namespace Illuminate\Http {
    class Request {
        public function __construct(private array $values) {}
        public function query($key,$default=null) { return $this->values[$key] ?? $default; }
    }
}
namespace App\Http\Controllers\Api {
    function gettimeofday(bool $asFloat=false) { return ['sec'=>1700000000, 'usec'=>0]; }
}
namespace {
use App\Http\Controllers\Api\{AiController,BaganrikiPrompt,BaganrikiCandidateSelection,BaganrikiTime,BaganrikiWorker,HistoryController};
require __DIR__.'/helpers.php';
function check($value, string $message): void {
    if (!$value) throw new \RuntimeException($message);
}
$version = AiController::expectedEnabled() ? BaganrikiCandidateSelection::VERSION : BaganrikiPrompt::PROMPT_VERSION;
setupCase('2.10');
$six = array_shift(DB::$rows['baganriki_acquisition_batches']);
check($six->slot===6,'six-minute fixture');
$r = checkFreeze('09:55:05');
$run = DB::$rows['baganriki_race_runs'][0];
check(!$r['ok'] && $run->release_version === $version && $run->status==='INPUT_INVALID' && !DB::$rows['baganriki_snapshots'],'invalid input release');
$req = new \Illuminate\Http\Request(['date'=>RACE_DATE,'kaisuu'=>5,'basho'=>'05','day'=>7,'race'=>1,'cacheOnly'=>'1']);
$ctrl=app(AiController::class);
$cases = [
    ['09:57:59','10:00:00',true,null], ['09:58:00','10:00:00',true,null],
    ['09:58:00.000001','10:00:00',false,'PUBLICATION_DEADLINE_EXCEEDED'],
    ['09:59:01','10:00',false,'PUBLICATION_DEADLINE_EXCEEDED'],
    ['10:00:00','10:00',false,'RACE_STARTED'], ['09:55:00','XXX',false,'RACE_STARTED'],
    ['10:00:01','?',false,'PUBLICATION_CLOCK_UNAVAILABLE'],
    ['09:56:00','9:59',true,null], ['09:57:00.000001','9:59',false,'PUBLICATION_DEADLINE_EXCEEDED'],
];
foreach ([[$run], [], [(object)['race_id'=>RACE_ID,'generation'=>99,'status'=>'INPUT_INVALID']]] as $runs) {
    DB::$rows['baganriki_race_runs'] = $runs;
    foreach ($cases as [$at,$start,$pending,$code]) {
        DB::$rows['t_horse_odds_finder_races'][0]->start_time = $start;
        BaganrikiWorker::setTestNow(timeUs($at));
        $formal=$ctrl->getBaganrikiPublishedPrediction(RACE_ID);
        $detail=$ctrl->getHorseOddsFinderSecondAiOpinion($req)['data'];
        $day=app(HistoryController::class)->getHorseOddsFinderAiAnalysisByDate($req)['data'][0]['second']??null;
        $anchor=AiController::predictionAnchorUs(RACE_DATE,$start);
        $sales=$anchor===null?null:BaganrikiTime::salesCloseFromPost($anchor);
        $deadlines=$sales===null?[]:BaganrikiTime::effectiveDeadlines($sales,null);
        $key=$version.' '.$at.' '.$start;
        check($formal['state']===($pending?'PENDING':'UNAVAILABLE') && ($formal['publication']??null)===null && ($formal['buy_recommended']??false)===false,$key.' formal');
        check(array_column($formal['diagnostics'],'code')===($code===null?[]:[$code]),$key.' diagnostics');
        check(($formal['input_audit']['sales_close_at']??null)===($sales===null?null:BaganrikiWorker::toDb($sales)),$key.' sales');
        check(($formal['live_state']['effective_publish_deadline']??null)===(isset($deadlines['publish'])?BaganrikiTime::toJst($deadlines['publish']):null),$key.' publication deadline');
        check($detail['prediction_state']===($pending?'FREEZING':'UNAVAILABLE'),$key.' detail');
        check($pending ? $day===null : ($day['prediction_state']??null)==='UNAVAILABLE',$key.' day');
    }
}
DB::$rows['t_horse_odds_finder_races'][0]->start_time='10:00';
DB::$rows['baganriki_acquisition_batches'][]=$six;
$r=checkFreeze('09:55:15');
check($r['ok'] && DB::$rows['baganriki_snapshots'][0]->release_version===$version,'recovery freeze');
foreach ([
    ['09:57:59.999999','10:00','PENDING',null],
    ['09:58:00.000000','10:00','PENDING',null],
    ['09:58:00.000001','10:00','UNAVAILABLE','PUBLICATION_DEADLINE_EXCEEDED'],
    ['09:56:00','XXX','UNAVAILABLE','RACE_STARTED'],
] as [$at,$start,$state,$code]) {
    BaganrikiWorker::setTestNow(timeUs($at));
    DB::$rows['t_horse_odds_finder_races'][0]->start_time=$start;
    $formal=$ctrl->getBaganrikiPublishedPrediction(RACE_ID);
    check($formal['state']===$state && ($formal['publication']??null)===null
          && ($code===null || in_array($code,array_column($formal['diagnostics'],'code'),true)), 'recovered input '.$at.' '.$start.' '.json_encode([$formal['state'],$formal['diagnostics']]));
}
echo "PASS #14/15 $version (27 clock/run combinations and recovery)\n";
}
