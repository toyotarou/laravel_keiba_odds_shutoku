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
    $file = getenv('PREMIUM_AUDIT_PACKAGE') . '/work/'.basename(str_replace('\\', '/', $class)).'.php';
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

\App\Http\Controllers\Api\BaganrikiWorker::setTestNow(\App\Http\Controllers\Api\BaganrikiWorker::dbUs('2099-11-28 09:55:50'));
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

$metricPub->published_at = '9:53:00.123456';
$late->received_at = '2099-11-28 09:53:00.123457';
foreach (['legacy time-only commit', 'missing arrival with signed late audit', 'fully timestamped control'] as $case) {
    if ($case === 'missing arrival with signed late audit') {
        $metricPub->published_at = '2099-11-28 09:53:00.123456';
        DB::$data['baganriki_audit_events'][] = (object) [
            'snapshot_id'=>3, 'race_id'=>$metricSnap->race_id,
            'kind'=>'QUEUE_RECEIVED', 'related_id'=>'1st#1',
            'diagnostics'=>json_encode(['role'=>'1st', 'attempt_no'=>1,'response_hash'=>$late->response_hash,'complete'=>true]),
            'happened_at'=>$late->received_at,
        ];
        $late->received_at = null;
    }
    if ($case === 'fully timestamped control') {
        $late->received_at = '2099-11-28 09:53:00.123457';
    }
    DB::$data['baganriki_ai_attempts'] = [$firstWithoutMetrics,$late];
    Cache::$values = [];
    $detail = checkRead('W1',[1,2,7])['second'];
    $daily = (new \App\Http\Controllers\Api\HistoryController())->getHorseOddsFinderAiAnalysisByDate(new \Illuminate\Http\Request())['data'][0]['second'];
    if (($detail['race_metrics']['波乱度'] ?? null) !== null || ($daily['race_metrics']['波乱度'] ?? null) !== null) {
        throw new RuntimeException('Late correction displayed at publication: ' . $case);
    }
    echo json_encode(['case'=>$case, 'saved_published_at'=>$metricPub->published_at,
        'attempt_received_at'=>$late->received_at, 'audit_at'=>DB::$data['baganriki_audit_events'][0]->happened_at ?? null,
        'detail_wave'=>$detail['race_metrics']['波乱度'] ?? null,'daily_wave'=>$daily['race_metrics']['波乱度'] ?? null,
        'original_choices'=>$detail['prediction']['published_candidate_nos'],'cached_keys'=>count(Cache::$values)],JSON_UNESCAPED_UNICODE)."\n";
}
}
