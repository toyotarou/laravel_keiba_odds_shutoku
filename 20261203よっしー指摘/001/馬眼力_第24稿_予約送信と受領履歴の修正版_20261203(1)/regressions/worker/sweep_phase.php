<?php
use App\Http\Controllers\Api\{AiController,BaganrikiTime,BaganrikiWorker};
require __DIR__.'/worker_fixture.php';

class_alias(\App\Jobs\LocalRunRoleJob::class,\App\Jobs\PredictionRunRoleJob::class);
$capture->afterResolution=null;
$beforeRoleReview=serialize(DB::$rows);
$base=new \DateTimeImmutable('2026-11-28 09:55:00',new \DateTimeZone('Asia/Tokyo'));
$pubs=DB::table('baganriki_publications')->where('snapshot_id',$snap->id);
$settled=static fn()=>AiController::roleSettled($snap->id,'2nd')['settled'];
foreach (['job-recovered','sync-available'] as $scenario) {
  if ($scenario==='sync-available') unset($sendSettings['BAGANRIKI_PREDICTION_JOBS']);
  for ($phase=0;$phase<60;$phase++) {
     DB::$rows=unserialize($beforeRoleReview);
     $rcvAt=$base->getTimestamp()*1_000_000+10_000_000;
     $pubAt=null; $last=null; $attempts=[];
     for ($minute=55;$minute<=59;$minute++) {
        $t=$base->getTimestamp()*1_000_000 + (($minute-55)*60+$phase)*1_000_000;
        if ($t<$rcvAt) continue;
        BaganrikiWorker::setTestNow($t);
        $s=$capture->sweepPendingPredictions(['role'=>'2nd','now_us'=>$t]);
        $rows=$s['rows'];
        $last=is_array(end($rows)) ? end($rows)['publish'] : end($rows);
        $attempts[]=[$minute,$phase,$s['published'],$last];
        if ($s['published']>0) { $pubAt=sprintf('09:%02d:%02d',$minute,$phase); break; }
        if ($last==='DEADLINE_PASSED') break;
     }
     $candidates=array_column(json_decode($pubs->first()->candidates ?? '[]',true),'horse_no');
     check([$settled(),$pubs->count(),$candidates],[true,1,[1]],$scenario.' phase '.$phase);
     if (in_array('--json',$argv,true)) {
         echo json_encode(compact('scenario','phase','pubAt','last','candidates','attempts')+['settled'=>$settled(),'pubCount'=>$pubs->count()]),PHP_EOL;
     }
  }
}
if (!in_array('--json',$argv,true)) echo "PASS 120 patrol phase and owner cases\n";
