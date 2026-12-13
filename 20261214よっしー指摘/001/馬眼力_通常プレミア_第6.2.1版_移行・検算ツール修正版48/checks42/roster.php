<?php
declare(strict_types=1);
// php roster.php 修正版41展開先
use App\Support\Baganriki\Bands621 as B;
if(PHP_SAPI!=='cli'||$argc!==2)exit(2);
require_once $argv[1].'/checks41/h2_raw_cancel.php';
function result($method,...$args) {
    try{B::$method(...$args);return '受理';}catch(InvalidArgumentException $e){return $e->getMessage();}
}
$live=range(1,17);$old=range(1,18);
$diff=$n=0;
foreach ([21,18,15,12] as $earlier) {
 foreach(['整合・全時点'=>[$earlier=>$old,9=>$old,6=>$live],
          '整合・9分省略'=>[$earlier=>$old,6=>$live],
          '矛盾・全時点'=>[$earlier=>$live,9=>$old,6=>$live],
          '矛盾・9分省略'=>[$earlier=>$live,6=>$live]] as $key=>$roster){
    $answers=[];$pair=[];
    foreach(['1st','2nd'] as $role){
        [$f,$a,$r]=makeRaw($role,18,false);
        // 9分前の⑱に有効な単勝が現存し、⑦には同時点の18番人気がある。
        $pair[]=$f;
        $answers[$role.'_送信前']=result('checkYellowInput',$f,true,$roster);
        $answers[$role.'_通常']=result('checkReply',$f,$a,true,$roster);
        $answers[$role.'_復旧']=result('checkRecovery',$f,$r,true,$roster);
    }
    $answers['両役']=result('checkFrozenPair',$pair[0],$pair[1],true,$roster);
    $want=str_starts_with($key,'整合')?'受理':'BANDS621_MARKET_ROSTER';
    $n+=count($answers);$diff+=count(array_filter($answers,fn($v)=>$v!==$want));
    echo "$earlier 分前 $key 期待=$want 実際=",json_encode(array_count_values($answers),JSON_UNESCAPED_UNICODE),"\n";
 }
}
echo "検査 $n 不一致 $diff\n";
exit((int)($diff>0));
