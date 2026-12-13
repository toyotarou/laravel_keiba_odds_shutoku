<?php
declare(strict_types=1);
use App\Support\Baganriki\Bands621 as Checker;
require $argv[1].'/php/Bands621.php';
$counts=[];
while(($raw=fgets(STDIN))!==false){
  [$set,$ok,$items,$nos,$mode,$result]=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
  $before=serialize([$items,$nos,$mode,$result]);
  $pass=true;
  try {Checker::checkMerge($items,$nos,$result,$mode);}
  catch (InvalidArgumentException $error){$pass=false;}
  if($before!==serialize([$items,$nos,$mode,$result])) throw new Exception("mutation: ".$raw);
  if($pass!==$ok) throw new Exception("unexpected: ".$raw);
  $counts[$set]=($counts[$set]??0)+1;
}
echo json_encode($counts)."\n";
