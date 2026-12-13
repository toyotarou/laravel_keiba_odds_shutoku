<?php
declare(strict_types=1);
use App\Support\Baganriki\Bands621 as C;
require ($argv[1]??'.').'/php/Bands621.php';
$bands=['A','B','D','REF'];
$range=['A'=>range(1,6),'B'=>range(7,12),'D'=>range(13,16),'REF'=>[17,18]];
$runners=[];
foreach ($range as $band=>$list) foreach($list as $h) $runners[]=['horse_no'=>$h,'win_rank'=>$h,'band'=>$band];
$base=[
  4=>['FIRM'=>[3,1,0],'MIXED'=>[2,2,0],'VOLATILE'=>[2,1,1]],
  5=>['FIRM'=>[4,1,0],'MIXED'=>[3,2,0],'VOLATILE'=>[2,2,1]],
  6=>['FIRM'=>[4,2,0],'MIXED'=>[3,2,1],'VOLATILE'=>[3,2,1]],
  7=>['FIRM'=>[5,2,0],'MIXED'=>[3,3,1],'VOLATILE'=>[3,3,1]],
];
$counts=['fixtures'=>0,'explicit'=>0,'legacy'=>0,'fills'=>0,'shortfalls'=>0,'insufficient_nonref'=>0];
foreach (range(0,6) as $a) foreach (range(0,6) as $b) foreach (range(0,4) as $d) foreach (range(0,2) as $ref) {
   $n=$a+$b+$d+$ref;
   $target=match(true){$n<=4=>$n,$n<=8=>4,$n<=13=>5,$n<=15=>6,default=>7};
   $capacity=['A'=>$a,'B'=>$b,'D'=>$d,'REF'=>$ref];
   $active=[];
   foreach ($bands as $band) $active=array_merge($active,array_slice($range[$band],0,$capacity[$band]));
   foreach (['FIRM','MIXED','VOLATILE'] as $mode) {
      $q=array_combine(['A','B','D'],$target<4?[$target,0,0]:$base[$target][$mode]);
      foreach (['D'=>'BA','B'=>'DA','A'=>'BD'] as $from=>$toList) {
        while ($q[$from]>$capacity[$from]) {
          $q[$from]--;
          foreach (str_split($toList) as $to) {
             if ($q[$to]<$capacity[$to]) { ++$q[$to]; break; }
          }
        }
      }
      if(array_sum($q) !== min($target,$a+$b+$d)) throw new Exception('fixture error');
      foreach (range(0,$a) as $ae) foreach (range(0,$b) as $be) foreach (range(0,$d) as $de) {
        $counts['fixtures']++;
        $eligible=['A'=>$ae,'B'=>$be,'D'=>$de];
        $rank=$pool=$short=$fill=$picks=$actual=$remaining=[];
        foreach ($eligible as $band=>$e) {
           $rank[$band]=array_reverse(array_slice($range[$band],0,$e));
           $pool[$band]=$rank[$band];
           $actual[$band]=min($e,$q[$band]);
           $remaining[$band]=$q[$band]-$actual[$band];
           $picks=array_merge($picks,array_splice($pool[$band],0,$q[$band]));
        }
        foreach (['D'=>'B','B'=>'D','A'=>'BD'] as $dest=>$sources) {
           for ($i=0;$i<$remaining[$dest];++$i) {
              foreach (str_split($sources) as $source) {
                if ($pool[$source]) {
                  $h=array_shift($pool[$source]);
                  $picks[]=$h;
                  ++$actual[$source];
                  $fill[]=['requested'=>$dest,'actual'=>$source,'horse_no'=>$h];
                  continue 2;
                }
              }
              $gap=$remaining[$dest]-$i;
              $short[]=['band'=>$dest,'requested'=>$q[$dest],'filled'=>$q[$dest]-$gap,'missing'=>$gap];
              break;
           }
        }
        if ($short) ++$counts['shortfalls'];
        if ($fill) ++$counts['fills'];
        if ($target>array_sum($q)) ++$counts['insufficient_nonref'];
        $result=['band_order'=>$rank,'fill'=>$fill,'shortfalls'=>$short,'actual_quota'=>$actual,'public_candidates'=>array_reverse($picks)];
        try {
           C::checkMerge($runners,$active,$result,$mode);
           ++$counts['explicit'];
           foreach($result['shortfalls'] as &$s)$s=['band'=>$s['band']];
           unset($s);
           C::checkMerge($runners,$active,$result);
           ++$counts['legacy'];
        } catch (Throwable $e) {
           echo json_encode([$e->getMessage(),$mode,$active,$result,$q,$target]),PHP_EOL;
           exit(1);
        }
      }
   }
}
echo json_encode($counts),PHP_EOL;
