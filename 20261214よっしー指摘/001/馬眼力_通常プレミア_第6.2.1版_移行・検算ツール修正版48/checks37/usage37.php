<?php
declare(strict_types=1);
// 個々の出典の適用時点、最下位の固定人気、統合後の一致加点を確認する。
// 旧版への実行も可能。php checks37/usage37.php ../rev36
use App\Support\Baganriki\Bands621 as Usage37;
if (PHP_SAPI !== 'cli' || $argc!==2) exit(2);
ob_start();
require $argv[1].'/checks34/check_evidence34.php';
ob_end_clean();
require_once __DIR__.'/../checks35/fixture35.php';

$checked37=$failed37=[];
function check37(string $name, string $method, array $args, string $expected=''):void {
    global $checked37, $failed37;
    $saved=serialize($args);
    $actual='';
    try { Usage37::$method(...$args); }
    catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
    if ($saved!==serialize($args)) throw new RuntimeException('原本が変化');
    $k=$name.'/'.($expected?:'受理');
    $checked37[$k]=1+($checked37[$k]??0);
    if ($actual!==($expected?'BANDS621_'.$expected:'')) {
        $k.='/'.($actual?:'誤受理');
        $failed37[$k]=1+($failed37[$k]??0);
    }
}
function both37(string $label,array $packet,array $rows,string $error=''):void {
    [$f,$a,$r]=wireEvidence34($packet,$rows);
    foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer)
        check37($label,$method,[$f,$answer,true],$error);
}
foreach (['1st','2nd'] as $role37) {
    $src37=$records34;
    $base37=packet35($role37,$src37);
    foreach ([6,9,3,0,-1] as $slot37) {
        $want37=$slot37<6?'SOURCE_LATE_MARKET':'';
        foreach (['win_odds','place_min','place_max','place_rank','win_rank'] as $field37) {
            $s37=$src37;
            $val37=in_array($field37,['win_rank','place_rank'],true)?7:($field37==='win_odds'?12:2);
            $s37['raw']=source33([7],$val37,$field37,$slot37);
            $s37['derived']=['p'=>['raw']]+source33([7],0.15,'change',6);
            $s37['outer']=['p'=>['derived','ws7']]+source33([7],0.15,'comparison',6);
            foreach (['raw','outer'] as $id37) {
                // 正しい2時点が含まれても追加の不正な市場資料は使えない。
                foreach (['score_evidence'=>'H2','family_review'=>'market','counterevidence'=>0] as $g37=>$k37) {
                    $p37=$base37;
                    if ($g37==='counterevidence') {
                        $p37[1]['horses'][6][$g37][]=['source_refs'=>[$id37],'reason'=>'反証用の資料'];
                    } else $p37[1]['horses'][6][$g37][$k37]['source_refs'][]=$id37;
                    both37('市場時点',$p37,$s37,$want37);
                }
            }
        }
    }
    // 使っていない資料と明示した欠測を有効な当該馬の評価に波及させない。
    $s37=$src37;
    $s37['late']=source33([7],12,'win_odds',3);
    $s37['null']=source33([7],null,'win_odds',3);
    both37('未引用',$base37,$s37);
    $p37=$base37;
    $p37[1]['horses'][6]['score_evidence']['H2']['source_refs'][]='null';
    both37('欠測',$p37,$s37);
    foreach ([6,9,null] as $slot37) {
        $s37=$src37;
        $s37['q18']['s']=$slot37;
        both37('最下位',$base37,$s37,$slot37===6?'':'GAP_RANK_REF');
    }
}
// ①～⑱の馬番と人気をずらし、取消後の順位外に残った正の数値文字列も調べる。
foreach (range(0,17) as $shift37) {
    $runners37=$ids37=[];
    foreach (range(1,18) as $rank37) {
        $h37=$ids37[$rank37]=($rank37+$shift37-1)%18+1;
        $runners37[]=['horse_no'=>$h37,'win_rank'=>$rank37,'band'=>$rank37<=6?'A':($rank37<=12?'B':($rank37<=16?'D':'REF'))];
    }
    $nums37=static fn(array $rr):array=>array_map(static fn($i)=>$ids37[$i],$rr);
    $order37=['A'=>$nums37([1,2,3,4]),'B'=>$nums37([7,8,9,10]),'D'=>$nums37([13,14])];
    $result37=['band_order'=>$order37,'allocation_mode'=>'MIXED','public_candidates'=>$nums37([1,2,3,7,8,9,13]),
        'selection_enabled'=>true,'fill'=>[],'shortfalls'=>[]];
    foreach ([1,4,5,11,15] as $rank37) foreach (['0','0.0','0e+1',0,0.0,1,'1','0.50','+1e-3','1e-400'] as $j37=>$score37) {
        $bonus37=['agreement_bonus'=>[$ids37[$rank37]=>$score37]];
        $err37=$rank37>=5 && $j37>=5?'MERGED_BONUS_ORDER':'';
        check37('一致加点','checkMerge',[$runners37,$nums37(range(1,16)),$result37+$bonus37,'MIXED'],$err37);
    }
}
echo '市場の時点・最下位・統合 ',json_encode($checked37,JSON_UNESCAPED_UNICODE),
     ' 合計 ',array_sum($checked37),' 不一致 ',array_sum($failed37),' ',json_encode($failed37,JSON_UNESCAPED_UNICODE),PHP_EOL;
if ($failed37 || array_sum($checked37)!==1520) exit(1);
