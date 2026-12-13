<?php
declare(strict_types=1);
// 1st辞書と2nd表に同一の全18頭を載せ、送信前・通常・復旧を通す。出典名と行番号は別に照合。
use App\Support\Baganriki\Bands621 as Sources32;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks31/check_reply31.php';
ob_end_clean();
$totals = $missed = [];

function probeSources32(array $packet, string $label, string $scope='ok'): void {
    global $totals, $missed;
    [$f,$a,$r]=$packet;
    foreach (['checkYellowInput'=>[$f], 'checkReply'=>[$f,$a], 'checkRecovery'=>[$f,$r]] as $fn=>$args) {
        $before=serialize($args);
        $want=$scope==='ok'||($scope==='answer'&&$fn==='checkYellowInput');
        $valid=true;
        try { Sources32::$fn(...$args); }
        catch (InvalidArgumentException $e) { $valid=false; }
        if ($before!==serialize($args)) throw new RuntimeException('凍結入力または回答が変化');
        $k=$fn.($want?'_accept':'_reject');
        $totals[$k]=($totals[$k]??0)+1;
        if ($valid!==$want) $missed[$label]=($missed[$label]??0)+1;
    }
}
function wire32(array $p, array $records): array {
    $block=['race_id'=>$p[0]['race_id'],'time_dict'=>['09:01','09:02'],
            'field_defaults'=>['rank'=>['scope'=>'HORSE','dependency_role'=>'SIGNAL']]];
    if ($p[0]['ai_role']==='1st') {
        $block['entries']=$records;
        $p[0]['source_dict']=$block;
    } else {
        $names=['field'=>'f','value'=>'v','horse_nos'=>'h','applicable_horse_nos'=>'ah',
                'parents'=>'p','observed_at'=>'o','available_at'=>'a','computed_at'=>'c',
                'dependency_key'=>'d','scope'=>'scope','dependency_role'=>'dependency_role'];
        $block['columns']=['source_ref',...array_keys($names)];
        foreach ($records as $ref=>$entry) {
            $row=[$ref];
            foreach ($names as $short) $row[]=$entry[$short];
            $block['rows'][]=$row;
        }
        $p[0]['source_table']=$block;
    }
    return $p;
}
foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $status) {
    $records=[];
    foreach (range(1,18) as $n) {
        $rec=['v'=>2,'h'=>[$n],'ah'=>[],'f'=>'rank','p'=>[],'o'=>0,'a'=>1,'c'=>null,
              'd'=>'資料','scope'=>'HORSE','dependency_role'=>'SIGNAL'];
        $records['h'.$n.'_rank']=$rec;
        $records['q'.$n]=['v'=>$n,'p'=>['h'.$n.'_rank']]+$rec;
    }
    foreach (['1st','2nd'] as $role) {
        $p=packetReply31($role,$status,'MIXED');
        $first=$role==='1st';
        $name=$first?'source_dict':'source_table';
        $good=wire32($p,$records);
        probeSources32($good,'標準');
        $bad=$good;
        $bad[0][$name]['race_id']='別レース';
        probeSources32($bad,'レースID','all');
        foreach (['h1_rank','h7_rank','h13_rank','h17_rank'] as $ref) {
            foreach ([['h',[19]],['ah',[false]],['o',-1],['a',2],['c',999],['p',[$ref]],
                      ['p',[false]],['d',-1],['d',strlen($ref)+1]] as [$key,$value]) {
                $r=$records;
                $r[$ref][$key]=$value;
                probeSources32(wire32($p,$r),'構造_'.$key,'all');
            }
            foreach ([['scope'=>'RACE'],['scope'=>'COHORT','ah'=>[18]],['h'=>[18]],
                      ['dependency_role'=>'CONTEXT']] as $delta) {
                $r=$records;
                $r[$ref]=$delta+$r[$ref];
                probeSources32(wire32($p,$r),'対象と支持','answer');
            }
            $r=$records;
            $r[$ref]=['scope'=>'COHORT','h'=>[],'ah'=>$r[$ref]['h']]+$r[$ref];
            probeSources32(wire32($p,$r),'集団の対象');
        }
        if ($first) {
            $r=$records;
            unset($r['h1_rank']['scope'],$r['h1_rank']['dependency_role']);
            probeSources32(wire32($p,$r),'既定値');
            $bad=wire32($p,$r);
            $bad[0][$name]['field_defaults']['rank']['dependency_role']='CONTEXT';
            probeSources32($bad,'既定値のみで支持','answer');
        } else {
            foreach ([[0],['h1_rank'],[-1],[36],[1],[0,1]] as $parents) {
                $r=$records;
                $r['q1']['p']=$parents;
                probeSources32(wire32($p,$r),'表の親行',in_array($parents,[[0],['h1_rank']],true)?'ok':'all');
            }
            $r=$records;
            $r['q1']['p']=[2]; $r['h2_rank']['p']=['q1'];
            probeSources32(wire32($p,$r),'名前と行番号の循環','all');
        }
    }
}
echo '圧縮出典の送信前・回答検査 ',json_encode($totals),' 合計 ',array_sum($totals),' 不一致 ',array_sum($missed),' ',json_encode($missed,JSON_UNESCAPED_UNICODE),PHP_EOL;
if ($missed || array_sum($totals)!==1125) exit(1);
