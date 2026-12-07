<?php
namespace App\Http\Controllers {class Controller {}}
namespace Illuminate\Http { class Request {function __construct(private array $query=[]){ } function query($key,$default=null){return $this->query[$key]??($key==="date"?"2099-11-28":$default);}} }
namespace {
use App\Http\Controllers\Api\AiController;
function env($key,$default=null){return $GLOBALS['flags'][$key]??['BAGANRIKI_PREDICTION_TARGETS'=>'20991128-5-05-7-1','BAGANRIKI_PREDICTION_QUEUE'=>'on','BAGANRIKI_PREDICTION_PROMPT'=>'on','BAGANRIKI_PREDICTION_PUBLIC'=>'on'][$key]??$default;}
function response(){return new class{function json($body,$status=200){return $body;}};}
class Schema {static function hasTable($table){return true;}}
class DB {static $data=[],$calls=[];static function transaction($read){return $read();}static function table($table){self::$calls[]=$table;return new Query(self::$data[$table]??[]);}}
class StatusRows extends ArrayObject {function isEmpty(){return count($this)===0;}}
class Query {function __construct(public $rows){}
function where($key,$value,$pattern=null){
    $this->rows=array_values(array_filter($this->rows,fn($r)=>$value==='like'
        ? str_contains((string)($r->$key??''),trim($pattern,'%'))
        : ($r->$key??null)==$value));
    return $this;
}
function get($cols=null){return $cols===['status']?new StatusRows($this->rows):$this->rows;}function first($cols=null){$row=$this->rows[0]??null;return $row===null || $cols===null ? $row : (object)array_intersect_key((array)$row,array_flip($cols));}function limit($n){$this->rows=array_slice($this->rows,0,$n);return $this;}function exists(){return (bool)$this->rows;}function orderBy($key){usort($this->rows,static fn($a,$b)=>($a->$key??null)<=>($b->$key??null));return $this;}function orderByDesc($key){return $this;}}
class Cache {static $values=[];static function get($key){return self::$values[$key]??null;}static function put($key,$value,$ttl){self::$values[$key]=$value;}}
class Log {static function error($label,$context){throw new RuntimeException($context['message']??$label);}}
function app($c=null){if ($c===null) return new class {function runningInConsole(){return true;}};return $c === AiController::class ? new HistoryRead() : (new ReflectionClass($c))->newInstanceWithoutConstructor();}
spl_autoload_register(static function(string $class): void {
    $file = dirname(__DIR__).'/work/'.basename(str_replace('\\', '/', $class)).'.php';
    if(is_file($file)) { require_once $file; }
});
class HistoryRead extends AiController {
    public static $fail = false;
    public static $reads = 0;
    public function __construct() {}
    public function acceptedHorsesOf(int $snapshotId, string $role): array {
        ++self::$reads;
        if (self::$fail) throw new RuntimeException('Temporary role read outage');
        return ['ok'=>false];
    }
}

function viewTestRaceAfterPublication() {
    \App\Http\Controllers\Api\BaganrikiWorker::setTestNow(\App\Http\Controllers\Api\BaganrikiWorker::dbUs('2099-11-28 09:55:50'));
}
viewTestRaceAfterPublication();
$r=(object)['date'=>'2099-11-28','kaisuu'=>5,'basho'=>'05','day'=>7,'race'=>1,'start_time'=>'10:00:00'];
DB::$data['t_horse_odds_finder_races']=[$r];
function addPub($id,$numbers,$cancel=[]){
  $runners=[];foreach(range(1,8) as $n)$runners[]=['horse_no'=>$n,'band'=>$n<=6?'A':'B','win_rank'=>$n];
  DB::$data['baganriki_snapshots']=[(object)['id'=>3,'race_id'=>'20991128-5-05-7-1','generation'=>0,'input_invalid_code'=>null,'frozen_nums'=>'[1,2,3,4,5,6,7,8]','sales_close_at'=>'2099-11-28 09:59:00','mode'=>'FIRM','mode_status'=>'FINAL','input_json_1st'=>json_encode(['runners'=>$runners,'source_registry'=>[]]),'quota_1st'=>'{"A":3,"B":1,"D":0}','release_version'=>'old']];
  $common=json_encode(['race_id'=>'20991128-5-05-7-1','prompt_version'=>'old','N'=>count($runners),'runners'=>$runners,'source_registry'=>[]]);
  $snapshot=DB::$data['baganriki_snapshots'][0];
  $snapshot->common_json=$common;
  $snapshot->snapshot_hash=hash('sha256',$common);
  DB::$data['baganriki_live_states']=[(object)['snapshot_id'=>3,'state_revision'=>(int)(bool)$cancel,'cancellations'=>json_encode($cancel),'active_count'=>8-count($cancel),'latest_publication_id'=>$id]];
  $rows=[];foreach($numbers as $i=>$n)$rows[]=['horse_no'=>$n,'band'=>$n<=6?'A':'B','score'=>100-$i*10];
  $pub=(object)['snapshot_id'=>3,'publication_id'=>$id,'published_at'=>$id==='P1'?'09:50:00':'09:51:00','publication_quota'=>'{"A":3,"B":1,"D":0}','candidates'=>json_encode($rows)];
  DB::$data['baganriki_publications']=[$pub]; // only the specified verified head is relevant to this memo test
}

function checkRead($id, $numbers){
    $read=app(AiController::class)->predictionAnswerFor('2099-11-28',5,'05',7,1);
    $rows=$read['second']['merged_horses']??[];
    $regular=array_values(array_column(array_filter($rows,fn($h)=>empty($h['fill_slot'])),'num'));
    $actualId=$read['second']['prediction']['publication_id']??null;
    if ($actualId!==$id || $regular!==$numbers) throw new RuntimeException(json_encode([$read['state'],$actualId,$regular,$id,$numbers]));
    return $read;
}
// Earlier W1 publications read numerical race metrics from the first role. Keep the
// original and correction distinct when one receipt has not yet been restored.
addPub('W1',[1,2,7]);
$metricSnap=DB::$data['baganriki_snapshots'][0];
$metricInput=json_decode($metricSnap->common_json,true);
$metricSnap->release_version=$metricInput['prompt_version']=\App\Http\Controllers\Api\BaganrikiPrompt::PROMPT_VERSION;
$metricInput['schema_version']=\App\Http\Controllers\Api\BaganrikiPrompt::SCHEMA_VERSION;
$metricSnap->common_json=json_encode($metricInput);
$metricSnap->snapshot_hash=hash('sha256',$metricSnap->common_json);
DB::$data['baganriki_live_states'][0]->response_revision=2;
DB::$data['baganriki_publications'][0]->used_response_revision=2;
$metricReceipt=static function(string $role,int $slot,int $level):object {
    $raw="<<<BAGANRIKI_V041_R8_BEGIN>>>\n".json_encode(['race_metrics'=>['wave_level'=>$level,'lower_entry'=>4,'big_gap_entry'=>3]])
        ."\n<<<BAGANRIKI_V041_R8_END>>>";
    return (object)['snapshot_id'=>3,'role'=>$role,'attempt_no'=>$slot,'status'=>'RECEIVED','complete'=>1,
        'raw_response'=>$raw,'response_hash'=>hash('sha256',$raw)];
};
$firstMetric=$metricReceipt('1st',0,5);
$fixMetric=$metricReceipt('1st',1,2);
$peerMetric=$metricReceipt('2nd',0,1);
$badMetric=clone $firstMetric;
$badMetric->raw_response=$peerMetric->raw_response;
$missingBody=clone $firstMetric;
$missingBody->raw_response=null;
$metricRead=static function(bool $dailyFirst,?int $expected):array {
    $detail=static fn()=>checkRead('W1',[1,2,7])['second'];
    $daily=static fn()=>(new \App\Http\Controllers\Api\HistoryController())->getHorseOddsFinderAiAnalysisByDate(new \Illuminate\Http\Request())['data'][0]['second'];
    [$a,$b]=$dailyFirst?[$daily(),$detail()]:[$detail(),$daily()];
    $wanted=$expected===null?null:['波乱度'=>$expected,'下位進入度'=>4,'大穴進入度'=>'対象外'];
    if ($a['race_metrics']!==$wanted || $b['race_metrics']!==$wanted || $a['prediction']['published_candidate_nos']!==[1,2,7]
        || $a['prediction']!==$b['prediction'] || $a['merged_horses']!==$b['merged_horses'] || $a['analysis_text']!==$b['analysis_text']) {
        throw new RuntimeException('Daily/detail W1 metrics, reasons or original candidates diverged: '.json_encode([$expected,$a['race_metrics'],$b['race_metrics']]));
    }
    return $a['merged_horses'];
};
// These original receipts were already available at the time-only 09:51 publication.
$firstMetric->received_at = '2099-11-28 09:50:00';
$fixMetric->received_at = '2099-11-28 09:50:01';
foreach ([false,true] as $dailyFirst) {
    foreach ([[[],null],[[$missingBody],null],[[$badMetric],null],[[$fixMetric],2]] as [$available,$level]) {
        Cache::$values=[];
        DB::$data['baganriki_ai_attempts']=array_merge($available,[$peerMetric]);
        $earlier=$metricRead($dailyFirst,$level);
        if (Cache::$values!==[]) throw new RuntimeException('Missing first-role source poisoned the W1 cache');
        DB::$data['baganriki_ai_attempts']=[$firstMetric,$fixMetric,$peerMetric];
        if ($metricRead(!$dailyFirst,5)!==$earlier || Cache::$values===[]) throw new RuntimeException('Verified legacy receipt did not recover at the same revision');
    }
}
// A hashless early body is readable but cannot remain authoritative if its bound original is restored.
$metricPub=DB::$data['baganriki_publications'][0];
// An undated correction stays unavailable until the historical receipt has been restored.
$missingClock = clone $fixMetric; $missingClock->received_at = null;
Cache::$values=[]; DB::$data['baganriki_ai_attempts']=[$missingClock,$firstMetric];
$metricRead(false,5);
Cache::$values=[]; DB::$data['baganriki_ai_attempts']=[$missingClock];
$metricRead(false,null);
if (Cache::$values!==[]) throw new RuntimeException('Time-only publication cached an undated correction');
DB::$data['baganriki_audit_events']=[(object)[
    'snapshot_id'=>3,'race_id'=>$metricSnap->race_id,'kind'=>'QUEUE_RECEIVED','related_id'=>'1st#1',
    'diagnostics'=>json_encode(['role'=>'1st','attempt_no'=>1,'response_hash'=>$missingClock->response_hash,'complete'=>true]),
    'happened_at'=>'2099-11-28 09:51:00.000001',
]];
$metricRead(true,null);
DB::$data['baganriki_audit_events'][0]->happened_at='2099-11-28 09:51:00.000000';
$metricRead(false,2);
DB::$data['baganriki_audit_events']=[];
// A correction's signed receipt can replace a missing arrival column. Include the commit microsecond.
foreach (['9:53:00.123456', '2099-11-28 09:53:00.123456'] as $publishedAt) {
    $metricPub->published_at = $publishedAt;
    foreach (['123455'=>2, '123456'=>2, '123457'=>null] as $micro => $expected) {
        $when = '2099-11-28 09:53:00.' . $micro;
        foreach (['column', 'audit', 'wrong hash', 'ambiguous'] as $source) {
            $receipt = clone $fixMetric;
            $receipt->received_at = $source === 'column' ? $when : null;
            $event = (object)['snapshot_id'=>3,'race_id'=>$metricSnap->race_id,'kind'=>'QUEUE_RECEIVED','related_id'=>'1st#1',
                'diagnostics'=>json_encode(['role'=>'1st','attempt_no'=>1,'complete'=>true,
                    'response_hash'=>$source === 'wrong hash' ? str_repeat('f',64) : $receipt->response_hash]),'happened_at'=>$when];
            DB::$data['baganriki_audit_events'] = $source === 'column' ? [] : ($source === 'ambiguous' ? [$event,$event] : [$event]);
            DB::$data['baganriki_ai_attempts'] = [$receipt];
            Cache::$values = [];
            $metricRead(false, $source === 'wrong hash' || $source === 'ambiguous' ? null : $expected);
        }
    }
}
DB::$data['baganriki_audit_events']=[];
$metricPub->published_at='2099-11-28 09:53:00.123456';
\App\Http\Controllers\Api\BaganrikiWorker::setTestNow(\App\Http\Controllers\Api\BaganrikiWorker::dbUs('2099-11-28 09:54:00'));
$firstMetric->received_at='2099-11-28 09:52:00'; $fixMetric->received_at=$metricPub->published_at;
$hashless=$metricReceipt('1st',0,1); unset($hashless->response_hash);
$unsealedFix=clone $fixMetric; unset($unsealedFix->response_hash);
$firstWithoutMetrics=clone $firstMetric;
$firstWithoutMetrics->raw_response="<<<BAGANRIKI_V041_R8_BEGIN>>>\n{}\n<<<BAGANRIKI_V041_R8_END>>>";
$firstWithoutMetrics->response_hash=hash('sha256',$firstWithoutMetrics->raw_response);
$incomplete=clone $firstMetric; $incomplete->complete=0;
$late=clone $fixMetric; $late->received_at='2099-11-28 09:53:00.123457';
$badIdentity=[];
foreach (['ai_role'=>'2nd','race_id'=>'20991128-5-05-7-2','prompt_version'=>'different','schema_version'=>'different','snapshot_hash'=>str_repeat('e',64)] as $key=>$foreign) {
    $body=clone $firstMetric;
    $body->raw_response=str_replace('{"race_metrics"','{'.json_encode($key).':'.json_encode($foreign).',"race_metrics"',$body->raw_response);
    $body->response_hash=hash('sha256',$body->raw_response);
    $badIdentity[]=$body;
}
$unsealedPeer=clone $badIdentity[0]; unset($unsealedPeer->response_hash); $badIdentity[]=$unsealedPeer;
$correctIdentity=['ai_role'=>'1st','race_id'=>$metricSnap->race_id,'prompt_version'=>$metricSnap->release_version,
    'schema_version'=>\App\Http\Controllers\Api\BaganrikiPrompt::SCHEMA_VERSION,'snapshot_hash'=>$metricSnap->snapshot_hash];
$firstMetric->raw_response=str_replace('{"race_metrics"',rtrim(json_encode($correctIdentity),'}').',"race_metrics"',$firstMetric->raw_response);
$firstMetric->response_hash=hash('sha256',$firstMetric->raw_response);
foreach ([false,true] as $dailyFirst) {
    $provisional=[[[$hashless],1],[[$unsealedFix,$firstWithoutMetrics],2],[[$incomplete,$fixMetric],2],[[$late],null]];
    foreach ($badIdentity as $body) $provisional[]=[[$body],null];
    foreach ($provisional as [$available,$level]) {
        Cache::$values=[];
        DB::$data['baganriki_ai_attempts']=array_merge([$peerMetric],$available);
        $before=$metricRead($dailyFirst,$level);
        if (Cache::$values!==[]) throw new RuntimeException('Unconfirmed W1 metrics became a durable cache entry');
        DB::$data['baganriki_ai_attempts']=[$fixMetric,$peerMetric,$firstMetric];
        if ($metricRead(!$dailyFirst,5)!==$before || Cache::$values===[]) throw new RuntimeException('Insertion order replaced the earlier verified slot');
    }
    // The sealed initial contains no metrics; its complete correction received at commit may then be cached.
    Cache::$values=[]; DB::$data['baganriki_ai_attempts']=[$fixMetric,$firstWithoutMetrics];
    $metricRead($dailyFirst,2);
    if (Cache::$values===[]) throw new RuntimeException('Genuine complete W1 correction at commit lost cache eligibility');
    // Receipt bytes and publication identity stay fixed throughout this partial restore.
    // The first and corrected slots have independent completion and timestamp fields.
    foreach (['initial','correction'] as $slot) {
        foreach (['received_at'=>'2099-11-28 09:53:00.123457','complete'=>false] as $field=>$rejected) {
            Cache::$values=[];
            $receipt=clone ($slot==='initial' ? $firstMetric : $fixMetric);
            $confirmed=$receipt->$field;
            $receipt->$field=null;
            DB::$data['baganriki_ai_attempts']=$slot==='initial' ? [$fixMetric,$receipt] : [$receipt,$firstWithoutMetrics];
            $confirmedLevel=$slot==='initial'?5:2;
            $provisionalLevel=$slot==='correction' && $field==='received_at' ? null : $confirmedLevel;
            $horses=$metricRead($dailyFirst,$provisionalLevel);
            if (Cache::$values!==[]) throw new RuntimeException('A missing receipt timestamp or completion flag persisted in the W1 cache');
            $receipt->$field=$rejected;
            if ($metricRead(!$dailyFirst,$slot==='initial'?2:null)!==$horses) throw new RuntimeException('Metadata recovery changed formal candidates or horse reasons');
            $receipt->$field=$confirmed;
            if ($metricRead($dailyFirst,$confirmedLevel)!==$horses || Cache::$values===[]) throw new RuntimeException('Confirmed original receipt metadata could not be cached');
        }
    }
}
viewTestRaceAfterPublication();
Cache::$values=[]; DB::$data['baganriki_ai_attempts']=[];
addPub('P1',[2,3,4,8]);
foreach (['1garbled',1.5,true] as $malformed) {
    $invalid=app(AiController::class)->predictionAnswerFor('2099-11-28',5,'05',7,$malformed);
    if ($invalid!==null) throw new RuntimeException('Malformed request displayed 1R');
}
$badRequest=new \Illuminate\Http\Request(['date'=>'2099-11-28','kaisuu'=>5,'basho'=>'05','day'=>7,'race'=>'1garbled']);
foreach (['getHorseOddsFinderAiAnalysis','getHorseOddsFinderSecondAiOpinion'] as $endpoint) {
    $queries=count(DB::$calls);
    $result=app(AiController::class)->$endpoint($badRequest);
    if (!isset($result['error']) || count(DB::$calls)!==$queries) throw new RuntimeException('Invalid race passed to a legacy query');
}
$padded=app(AiController::class)->predictionAnswerFor('2099-11-28',5,'05',7,'01');
if (($padded['second']['prediction']['publication_id']??null)!=='P1') throw new RuntimeException('Padded race number should resolve');
$old=DB::$data['baganriki_publications'][0];
Cache::$values['prediction_answer:v8:3:P1:0']=['state'=>'OLD'];
Cache::$values['prediction_answer:v9:3:P1:0:0']=['state'=>'OLD'];
checkRead('P1',[2,3,4,8]);
addPub('P1',[2,3,4,8],[4]);
checkRead('P1',[2,3,8]);
addPub('P2',[1,5,7]);
array_unshift(DB::$data['baganriki_publications'],$old);
checkRead('P2',[1,5,7]);
$before=count(Cache::$values);
DB::$data['baganriki_live_states'][0]->response_revision=3;
checkRead('P2',[1,5,7]);
if(count(Cache::$values)!==$before+1) throw new RuntimeException('Stale response cache');
DB::$data['baganriki_live_states'][0]->latest_publication_id='P3';
if(checkRead(null,[])['state']!=='PUBLICATION_REFERENCE_MISMATCH')throw new RuntimeException('Missing referenced publication');
DB::$data['baganriki_live_states'][0]->latest_publication_id=null;
if(checkRead(null,[])['state']!=='PUBLICATION_REFERENCE_MISMATCH')throw new RuntimeException('Empty pointer with a recorded publication');
unset(DB::$data['baganriki_live_states'][0]->latest_publication_id);
if(checkRead(null,[])['state']!=='PUBLICATION_REFERENCE_MISMATCH') throw new RuntimeException('Ambiguous historical publication');
array_shift(DB::$data['baganriki_publications']);
checkRead('P2',[1,5,7]);
DB::$data['baganriki_live_states'][0]->response_revision=4;
HistoryRead::$fail=true;
$before=count(Cache::$values);
checkRead('P2',[1,5,7]);
if(count(Cache::$values)!==$before) throw new RuntimeException('Degraded answer persisted');
HistoryRead::$fail=false;
checkRead('P2',[1,5,7]);
if(count(Cache::$values)!==$before+1) throw new RuntimeException('Recovered answer not cached');
$reads=HistoryRead::$reads;
checkRead('P2',[1,5,7]);
if(HistoryRead::$reads!==$reads) throw new RuntimeException('Healthy cache missed');
DB::$data['baganriki_snapshots'] = [];
DB::$data['t_horse_odds_finder_races'][0]->start_time = '';
DB::$data['baganriki_race_runs'] = [(object)['race_id'=>'20991128-5-05-7-1','generation'=>900]];
foreach ([0=>'このレースの予想はありません',900=>'新しい予想の入力を固められなかったため、このレースの予想は出せませんでした'] as $generation=>$message) {
    AiController::$answerTestGeneration = $generation === 0 ? null : $generation;
    $read = checkRead(null, []);
    if (($read['second']['status_reason']??null)!==$message) throw new RuntimeException('Run from another generation used as evidence');
}
AiController::$answerTestGeneration = null;
addPub('P9',[5,2,4],[4]);
$read = checkRead('P9',[5,2]);
$published = $read['second']['prediction'];
if ($published['published_candidate_nos']!==[5,2,4] || $published['active_candidate_nos']!==[5,2]) {
    throw new RuntimeException('Original and current lists must be distinct and retain publication order');
}
$live = DB::$data['baganriki_live_states'][0];
$savedEvents = DB::$data['baganriki_audit_events'] ?? [];
$afterCommit = (object)['snapshot_id'=>3,'race_id'=>'20991128-5-05-7-1','kind'=>'R122_LIVE_APPLIED',
    'old_revision'=>0,'new_revision'=>1,'happened_at'=>'2099-11-28 09:55:00','diagnostics'=>json_encode(['cancellations'=>['前'=>[],'後'=>[4]]])];
\App\Http\Controllers\Api\BaganrikiWorker::setTestNow(\App\Http\Controllers\Api\BaganrikiWorker::dbUs('2099-11-28 09:56:00'));
$live->cancellations='[]'; $live->active_count=8;
foreach (['other_snapshot','other_race','future','matching'] as $source) {
    $event=clone $afterCommit;
    if ($source==='other_snapshot') $event->snapshot_id=4;
    if ($source==='other_race') $event->race_id='20991128-5-08-7-1';
    if ($source==='future') $event->happened_at='2099-11-28 10:02:00';
    DB::$data['baganriki_audit_events']=[$event];
    $current=checkRead('P9',$source==='matching'?[]:[5,2,4]);
    $daily=(new \App\Http\Controllers\Api\HistoryController())->getHorseOddsFinderAiAnalysisByDate(new \Illuminate\Http\Request())['data'][0];
    $expected=$source==='matching'?null:[5,2,4];
    foreach ([$current,$daily] as $view) {
        if ($view['second']['prediction']['active_candidate_nos']!==$expected
            || $view['second']['prediction']['published_candidate_nos']!==[5,2,4]) {
            throw new RuntimeException('W1 detail/daily withdrawal scope: '.$source);
        }
    }
}
DB::$data['baganriki_audit_events']=$savedEvents;
viewTestRaceAfterPublication();
$live->cancellations='[4]'; $live->active_count=7;
foreach (['broken JSON','{}','[4,4]','[15]','[]','[4.5]','{"0":4}'] as $invalid) {
    $live->cancellations=$invalid;
    $partial = checkRead('P9',[]);
    $current = $partial['second']['prediction'];
    if ($partial['state']!=='LIVE_STATE_UNAVAILABLE' || $current['published_candidate_nos']!==[5,2,4]
        || $current['active_candidate_nos']!==null || $current['cancelled']!==null) {
        throw new RuntimeException('Missing current withdrawal must not reinstate a horse');
    }
}
$history = (new \App\Http\Controllers\Api\HistoryController())->getHorseOddsFinderAiAnalysisByDate(new \Illuminate\Http\Request());
$daily = $history['data'][0];
if ($daily['second']['prediction']['published_candidate_nos']!==[5,2,4] || $daily['second']['prediction']['active_candidate_nos']!==null
    || !str_contains($daily['first_analysis_text'],'現在の取消状況は未確認')) throw new RuntimeException('Daily route lost the archived candidates');
$live->cancellations='[4]';
$record=DB::$data['baganriki_publications'][0];
$validCandidates=$record->candidates;
foreach (['{}','[{"horse_no":2,"band":"A"},{"horse_no":2,"band":"A"}]','[{"horse_no":16,"band":"D"}]'] as $corrupt) {
    $record->candidates=$corrupt;
    if (checkRead(null,[])['state']!=='PUBLICATION_DATA_INVALID') throw new RuntimeException('Malformed candidate record was published');
}
$live->cancellations='broken';
$record->candidates='[{"horse_no":16,"band":"D"}]';
if (checkRead(null,[])['state']!=='PUBLICATION_DATA_INVALID') throw new RuntimeException('Outside horse exposed with missing current state');
$live->cancellations='[4]';
$record->candidates=$validCandidates;
// An incomplete W1 timestamp does not invalidate its stored head on either endpoint.
set_error_handler(static function($level,$message) { throw new ErrorException($message,0,$level); });
try {
    foreach (['absent'=>null,'null'=>null,'empty'=>'','invalid'=>'2099-11-31 09:51:00','old-clock'=>'9:51:04.100'] as $case=>$stamp) {
        if ($case==='absent') unset($record->published_at);
        else $record->published_at=$stamp;
        $expected=$case==='old-clock'?$stamp:null;
        $individual=checkRead('P9',[5,2]);
        $dayView=(new \App\Http\Controllers\Api\HistoryController())->getHorseOddsFinderAiAnalysisByDate(new \Illuminate\Http\Request())['data'][0];
        foreach ([$individual,$dayView] as $response) {
            $state=$response['second']['prediction'];
            if ($state['publication_id']!=='P9' || $state['published_at']!==$expected || $state['active_candidate_nos']!==[5,2]) {
                throw new RuntimeException('Original head or undated legacy timestamp changed: '.$case);
            }
        }
    }
} finally { restore_error_handler(); }
$record->published_at='09:51:07';
$repaired=checkRead('P9',[5,2]);
if (($repaired['second']['prediction']['published_at']??null)!=='09:51:07') throw new RuntimeException('Corrected record timestamp did not refresh');
// A repaired frozen record can keep the publication ID and both live revisions.
addPub('P10',[1,2,7]);
$snapshot=DB::$data['baganriki_snapshots'][0];
$verified=$snapshot->common_json;
unset($snapshot->common_json);
$before=count(Cache::$values);
$degraded=checkRead('P10',[1,2,7]);
if (($degraded['second']['merged_horses'][0]['popularity']??null)!==null || count(Cache::$values)!==$before) {
    throw new RuntimeException('Unverified frozen rankings persisted for 30 days');
}
$snapshot->common_json=$verified;
$restored=checkRead('P10',[1,2,7]);
if ($restored['second']['merged_horses'][0]['popularity']!==1) throw new RuntimeException('Restored ranking hidden by cache');
$changed=json_decode($verified,true);
$changed['runners'][0]['win_rank']=2;
$changed['runners'][1]['win_rank']=1;
$snapshot->common_json=json_encode($changed);
$snapshot->snapshot_hash=hash('sha256',$snapshot->common_json);
if (checkRead('P10',[1,2,7])['second']['merged_horses'][0]['popularity']!==2) {
    throw new RuntimeException('Corrected frozen source identity reused stale rankings');
}
addPub('P9',[5,2,4],[4]);
$live=DB::$data['baganriki_live_states'][0];
// The request may pad numeric DB keys differently from the official race row.
Cache::$values=[];
$aliases=app(AiController::class)->predictionAnswerFor('2099-11-28','05',5,'07','01');
$aliasHorses=$aliases['second']['merged_horses']??[];
if (($aliasHorses[0]['popularity']??null)!==5 || ($aliases['second']['prediction']['publication_id']??null)!=='P9') {
    throw new RuntimeException('An equivalent race request lost its verified frozen rankings');
}
$dailyController=new \App\Http\Controllers\Api\HistoryController();
foreach (['2099-02-31', ['2099-11-28'], "2099-11-28\n"] as $badDay) {
    $reads=count(DB::$calls);
    $invalidDay=$dailyController->getHorseOddsFinderAiAnalysisByDate(new \Illuminate\Http\Request(['date'=>$badDay]));
    if (!isset($invalidDay['error']) || count(DB::$calls)!==$reads) throw new RuntimeException('Invalid date used by the daily history');
}
$historicDate='2099-11-28';
$archivedLine=(object)['date'=>$historicDate,'kaisuu'=>5,'basho_code'=>5,'day'=>7,'race'=>1,'analysis_text'=>'LEGACY-1'];
$another=clone $archivedLine; $another->basho_code=8; $another->analysis_text='OTHER-MEETING';
$bad=clone $another; $bad->race='1damaged'; $bad->analysis_text='DAMAGED';
DB::$data['t_horse_odds_finder_ai_analysis']=[$archivedLine,$another,$bad];
$list=(new \App\Http\Controllers\Api\HistoryController())->getHorseOddsFinderAiAnalysisByDate(new \Illuminate\Http\Request());
if (count($list['data'])!==2) throw new RuntimeException('Daily history returned two rows for one race or included malformed keys');
$byVenue=array_column($list['data'],null,'basho_code');
if (($byVenue['05']['second']['prediction']['active_candidate_nos']??null)!==[5,2]
    || str_contains($byVenue['05']['first_analysis_text'],'LEGACY-1')
    || ($byVenue[8]['first_analysis_text']??null)!=='OTHER-MEETING') throw new RuntimeException('A stale or malformed row hid the correct race');
DB::$data['t_horse_odds_finder_ai_analysis']=[];
$flags=['BAGANRIKI_PREDICTION_TARGETS'=>'20991212-5-05-7-1'];
if(app(AiController::class)->predictionAnswerFor('2099-11-28',5,'05',7,1)!==null) throw new RuntimeException('Private history exposed');
$flags['BAGANRIKI_PREDICTION_HISTORY_TARGETS']='20991128-5-05-7-1';
$flags['BAGANRIKI_PREDICTION_QUEUE']='off';
checkRead('P9',[5,2]);
$flags['BAGANRIKI_PREDICTION_PUBLIC']='off';
if(app(AiController::class)->predictionAnswerFor('2099-11-28',5,'05',7,1)!==null) throw new RuntimeException('Public off bypassed');
$flags['BAGANRIKI_PREDICTION_PUBLIC']='on';
$flags['BAGANRIKI_PREDICTION_HISTORY_TARGETS']='ALL';
if(app(AiController::class)->predictionAnswerFor('2099-11-28',5,'05',7,1)!==null) throw new RuntimeException('Archive wildcard opened private history');
$flags['BAGANRIKI_PREDICTION_HISTORY_TARGETS']='20991128-5-05-7-1';
DB::$data['baganriki_snapshots'][0]->generation = 900;
if(app(AiController::class)->predictionAnswerFor('2099-11-28',5,'05',7,1)!==null) throw new RuntimeException('Test generation was shown');
DB::$data['baganriki_snapshots'][0]->generation = 0;
DB::$data['baganriki_publications'] = [];
$live->latest_publication_id=null;
if(app(AiController::class)->predictionAnswerFor('2099-11-28',5,'05',7,1)!==null) throw new RuntimeException('Archive-only access fabricated a forecast');

$flags=[];
DB::$data['t_horse_odds_finder_races'][0]->start_time='10:00:00';
addPub('P10',[1,2,7]);
DB::$data['baganriki_publications']=[];
DB::$data['baganriki_live_states'][0]->latest_publication_id=null;
\App\Http\Controllers\Api\BaganrikiWorker::setTestNow(\App\Http\Controllers\Api\BaganrikiWorker::dbUs('2099-11-28 09:55:00'));
$first=(object)['id'=>1,'snapshot_id'=>3,'role'=>'1st','attempt_no'=>0,'status'=>'RECEIVED','response_hash'=>hash('sha256','initial'),'raw_response'=>'initial','received_at'=>'2099-11-28 09:54:30','complete'=>1];
$other=(object)['id'=>2,'snapshot_id'=>3,'role'=>'2nd','attempt_no'=>0,'status'=>'FAILED','response_hash'=>null,'complete'=>0];
DB::$data['baganriki_ai_attempts']=[$first,$other];
$stamp=['role'=>'1st','version'=>AiController::roleResponseVersion(3,'1st'),'resolve_ok'=>true,'merged'=>0];
$settled=(object)['id'=>1,'snapshot_id'=>3,'kind'=>'R122_ROLE_SETTLED','related_id'=>'1st'];
DB::$data['baganriki_audit_events']=[$settled];
$settled->diagnostics=json_encode($stamp);
if (checkRead(null,[])['state']!=='FILLED') throw new RuntimeException('Confirmed zero failed to start the early reference display');
$fix=clone $first; $fix->id=3; $fix->attempt_no=1; $fix->response_hash=hash('sha256','correction'); $fix->raw_response='correction';
DB::$data['baganriki_ai_attempts'][]=$fix;
if (checkRead(null,[])['state']!=='PREDICTING') throw new RuntimeException('Old zero-horse decision hid an uninspected correction');
$stamp['version']=AiController::roleResponseVersion(3,'1st');
foreach (['merged','resolve_ok'] as $field) {
    $partial=$stamp; unset($partial[$field]); $settled->diagnostics=json_encode($partial);
    if (checkRead(null,[])['state']!=='PREDICTING') throw new RuntimeException('Missing settlement field treated as a completed zero');
}
$stamp['merged']=2; $settled->diagnostics=json_encode($stamp);
if (checkRead(null,[])['state']!=='PREDICTING') throw new RuntimeException('Current usable correction was replaced by references');
$stamp['merged']=0; $settled->diagnostics=json_encode($stamp);
if (checkRead(null,[])['state']!=='FILLED') throw new RuntimeException('Current verified empty correction did not allow references');
$first->status='FAILED'; array_pop(DB::$data['baganriki_ai_attempts']);
if (checkRead(null,[])['state']!=='FILLED') throw new RuntimeException('Two terminal failures should permit references');
$other->status='incomplete record';
if (checkRead(null,[])['state']!=='PREDICTING') throw new RuntimeException('Unreadable attempt state treated as terminal');
// A second pass tests each role independently, including a fully processed failure and an unknown state.
$states=['EMPTY','RESERVED','SENT','FAILED','UNKNOWN_RESULT','UNRECOGNIZED','VERIFIED_ZERO','USABLE','STALE_ZERO','PARTIAL'];
$emptyResult=['FAILED','UNKNOWN_RESULT','VERIFIED_ZERO'];
foreach ($states as $state1) {
    foreach ($states as $state2) {
        DB::$data['baganriki_ai_attempts']=[];
        DB::$data['baganriki_audit_events']=[];
        foreach (['1st'=>$state1,'2nd'=>$state2] as $role=>$state) {
            if ($state==='EMPTY') continue;
            $hasReceipt=in_array($state,['VERIFIED_ZERO','USABLE','STALE_ZERO','PARTIAL'],true);
            $row=(object)['id'=>count(DB::$data['baganriki_ai_attempts'])+1,'snapshot_id'=>3,'role'=>$role,'attempt_no'=>0,
                'status'=>$hasReceipt?'RECEIVED':$state,'response_hash'=>$hasReceipt?hash('sha256',$role):null,'raw_response'=>$hasReceipt?$role:null,
                'received_at'=>$hasReceipt?'2099-11-28 09:54:30':null,'complete'=>$hasReceipt?1:0];
            DB::$data['baganriki_ai_attempts'][]=$row;
            if (!$hasReceipt) continue;
            $version=$state==='STALE_ZERO'?str_repeat('0',64):AiController::roleResponseVersion(3,$role);
            $proof=['role'=>$role,'version'=>$version,'resolve_ok'=>true];
            if ($state!=='PARTIAL') $proof['merged']=$state==='USABLE'?1:0;
            DB::$data['baganriki_audit_events'][]=(object)['id'=>$row->id,'snapshot_id'=>3,'kind'=>'R122_ROLE_SETTLED',
                'related_id'=>$role,'diagnostics'=>json_encode($proof)];
        }
        $expected=in_array($state1,$emptyResult,true) && in_array($state2,$emptyResult,true);
        if (AiController::predictionBothRolesFailed(3)!==$expected) throw new RuntimeException("Early display for $state1 / $state2");
    }
}
\App\Http\Controllers\Api\BaganrikiWorker::setTestNow(null);
echo "PASS: publication identity, cache, transient recovery, archive permissions, original versus active candidates and 100 early-display states\n";
}
