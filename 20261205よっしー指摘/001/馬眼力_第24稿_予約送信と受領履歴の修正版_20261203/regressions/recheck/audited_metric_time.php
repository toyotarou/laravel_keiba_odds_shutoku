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
$GLOBALS['sourceDir'] = realpath($argv[1] ?? '');
if (!$GLOBALS['sourceDir']) { throw new RuntimeException('Source directory required'); }
spl_autoload_register(static function(string $class): void {
    $file = $GLOBALS['sourceDir'] . '/'.basename(str_replace('\\', '/', $class)).'.php';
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
    return (object)['snapshot_id'=>3,'role'=>$role,'attempt_no'=>$slot,'status'=>'RECEIVED','complete'=>1,'reserved_at'=>null,'failure_reason'=>null,
        'raw_response'=>$raw,'response_hash'=>hash('sha256',$raw)];
};
$firstMetric=$metricReceipt('1st',0,5);
$fixMetric=$metricReceipt('1st',1,2);
$peerMetric=$metricReceipt('2nd',0,1);
$firstMetric->received_at = '2099-11-28 09:50:00';
$fixMetric->received_at = '2099-11-28 09:50:01';
$pub = DB::$data['baganriki_publications'][0];
$clock = '2099-11-28T09:53:00.123456+09:00';
function auditOf(string $at, string $id='W1'): object {
    global $metricSnap;
    return (object)['snapshot_id'=>$metricSnap->id,'race_id'=>$metricSnap->race_id,'kind'=>'PUBLISHED','related_id'=>$id,
        'happened_at'=>str_replace(['T','+09:00'],[' ',''],$at),
        'diagnostics'=>json_encode(['publication_id'=>$id,'committed_at'=>$at])];
}
$plain = clone $firstMetric;
$plain->raw_response = "<<<BAGANRIKI_V041_R8_BEGIN>>>\n{}\n<<<BAGANRIKI_V041_R8_END>>>";
$plain->response_hash = hash('sha256',$plain->raw_response);
$plain->received_at = '2099-11-28 09:51:00';
$firstMetric->received_at = '2099-11-28 09:53:00.123457';
$fixMetric->received_at = '2099-11-28 09:53:00.123456';
$lateFix = clone $fixMetric;
$lateFix->received_at = '2099-11-28 09:53:00.123457';
$earlyFirst = clone $firstMetric;
$earlyFirst->received_at = '2099-11-28 09:53:00.123455';
$strict = in_array("--check-cache", $argv, true);
$fail = 0;
$checks = 0;
function observe(string $label, bool $dailyFirst, ?int $want, ?string $originalTime): void {
    global $fail,$checks,$metricSnap;
    $detail=static fn()=>checkRead('W1',[1,2,7])['second'];
    $daily=static fn()=>(new \App\Http\Controllers\Api\HistoryController())->getHorseOddsFinderAiAnalysisByDate(new \Illuminate\Http\Request())['data'][0]['second'];
    $formal=app(AiController::class)->getBaganrikiPublishedPrediction($metricSnap->race_id);
    $views=$dailyFirst?[$daily(),$detail()]:[$detail(),$daily()];
    if (($formal['publication']['publication_id']??null)!=='W1'
        || array_column($formal['publication']['candidates']??[],'horse_no')!==[1,2,7]
        || ($formal['publication']['published_at']??null)!==$originalTime) {
        throw new RuntimeException('Formal publication diverged: '.json_encode($formal,JSON_UNESCAPED_UNICODE));
    }
    foreach ($views as $view) {
        if (($view['prediction']['publication_id']??null)!=='W1' || ($view['prediction']['published_candidate_nos']??null)!==[1,2,7]
            || ($view['prediction']['published_at']??null)!==$originalTime) { throw new RuntimeException('History record changed'); }
    }
    $values=array_map(static fn($view)=>$view['race_metrics']['波乱度']??null,$views);
    $ok=$values===[$want,$want];
    printf("%s %s expected=%s read=%s\n",$ok?'PASS':'FAIL',$label,json_encode($want),json_encode($values));
    ++$checks;
    if (!$ok) { ++$fail; }
}
foreach ([false,true] as $firstDaily) {
    foreach ([
        ['missing',null], ['second-only','09:53:00'], ['exact','2099-11-28 09:53:00.123456']
    ] as [$precision,$savedTime]) {
        $pub->published_at=$savedTime;
        foreach ([
            ['after-original',[$firstMetric,$lateFix],null],
            ['at-correction',[$plain,$fixMetric],2],
            ['before-original',[$earlyFirst,$fixMetric],5],
            ['after-correction',[$plain,$lateFix],null]
        ] as [$name,$receipts,$want]) {
            DB::$data['baganriki_ai_attempts']=$receipts;
            DB::$data['baganriki_audit_events']=[auditOf($clock)];
            Cache::$values=[];
            $label=$precision.'/'.$name.'/'.($firstDaily?'daily-first':'detail-first');
            observe($label.'/cold',$firstDaily,$want,$savedTime);
            observe($label.'/warm',!$firstDaily,$want,$savedTime);
        }
    }
    $pub->published_at=null;
    $pub->intent_id=41;
    $intent=(object)['id'=>41,'snapshot_id'=>3,'state'=>'COMMITTED','publication_id'=>'W1','read_publication_revision'=>0,
        'created_at'=>'2099-11-28 09:52:00'];
    DB::$data['baganriki_ai_attempts']=[$plain,$fixMetric];
    DB::$data['baganriki_publication_intents']=[$intent];
    DB::$data['baganriki_audit_events']=[auditOf($clock,'another')];
    Cache::$values=[];
    observe('only-intent-lower-bound-or-unrelated-audit',$firstDaily,null,null);
    $intent->created_at='2099-11-28 09:53:00.123456';
    observe('correction-provably-at-or-before-lower-bound',!$firstDaily,2,null);
    DB::$data['baganriki_ai_attempts']=[$firstMetric,$lateFix];
    observe('original-after-only-lower-bound-remains-provisional',$firstDaily,5,null);
    $intent->created_at='2099-11-28 09:52:00';
    DB::$data['baganriki_ai_attempts']=[$plain,$fixMetric];
    DB::$data['baganriki_audit_events'][]=auditOf($clock);
    observe('restore-own-audit',!$firstDaily,2,null);
    if ($strict && Cache::$values===[]) { throw new RuntimeException('Verified metric must be cacheable'); }
    DB::$data['baganriki_audit_events']=[auditOf('2099-11-28T09:53:00.123455+09:00')];
    $intent->created_at='2099-11-28 09:52:00';
    observe('same-id-and-revision-audit-moves-one-microsecond',$firstDaily,null,null);
    DB::$data['baganriki_audit_events']=[];
    DB::$data['baganriki_publication_intents']=[];
    unset($pub->intent_id);
}
printf("decisions=%d failures=%d\n",$checks,$fail);
exit($fail?1:0);
}
