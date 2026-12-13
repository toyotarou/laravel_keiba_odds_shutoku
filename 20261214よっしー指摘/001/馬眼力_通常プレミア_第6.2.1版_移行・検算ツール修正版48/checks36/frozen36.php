<?php
declare(strict_types=1);
// 圧縮した行の出典名・レース・馬番と、両役共通の単勝順の誤り。原本に変更を加えない。
use App\Support\Baganriki\Bands621 as Freeze36;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks31/check_reply31.php';
ob_end_clean();
require_once __DIR__.'/../checks35/fixture35.php';

$counts36=$errors36=[];
function inspect36(string $label, string $method, array $args, string $why=''): void {
    global $counts36,$errors36;
    $args[]=true;
    $before=serialize($args);
    $actual='';
    try { Freeze36::$method(...$args); }
    catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
    if ($before!==serialize($args)) throw new RuntimeException('入力が変化');
    $tag=$label.($why===''?' 受理':' 拒否');
    $counts36[$tag]=1+($counts36[$tag]??0);
    if ($actual!==($why?'BANDS621_'.$why:'')) {
        $fail=$tag.' '.$method.' '.($actual?:'受理');
        $errors36[$fail]=1+($errors36[$fail]??0);
    }
}
function lines36(string $label,array $packet,string $code=''):void {
    [$f,$a,$r]=$packet;
    inspect36($label,'checkYellowInput',[$f],$code);
    inspect36($label,'checkReply',[$f,$a],$code);
    inspect36($label,'checkRecovery',[$f,$r],$code);
}
function encode36(array $packet, array $rows, string $kind):array {
    $role=$packet[0]['ai_role'];
    foreach ($rows as $name=>&$item) $item+=['h'=>[],'ah'=>[],'p'=>[],'s'=>null];
    unset($item);
    $registry=registry35($rows);
    if ($kind==='raw') $packet[0]['source_registry']=$registry;
    elseif ($role==='1st') $packet[0]['source_dict']=['race_id'=>'R31','entries'=>$rows];
    else {
        $cols=['source_ref','field','value','horse_nos','applicable_horse_nos','scope',
            'dependency_role','parents','slot_offset','race_id'];
        $t=['race_id'=>'R31','columns'=>$cols,'rows'=>[]];
        foreach(array_reverse($registry,true) as $key=>$row) {
            $row+=['source_ref'=>$key,'race_id'=>'R31'];
            $t['rows'][]=array_map(fn($c)=>$row[$c]??null,$cols);
        }
        $packet[0]['source_table']=$t;
    }
    return json_decode(json_encode($packet,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION),true,64,JSON_THROW_ON_ERROR);
}
foreach(['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $state36) {
    foreach(['1st','2nd'] as $role36) {
        $rows36=[];
        $base36=packet35($role36,$rows36,$state36);
        foreach (range(1,18) as $h36) {
            $row36=['h'=>[$h36],'scope'=>'HORSE','dependency_role'=>'SIGNAL'];
            $rows36['h'.$h36.'_rank']=['f'=>'rank','v'=>2]+$row36;
            $rows36['q'.$h36]=['f'=>'win_rank','v'=>$h36,'s'=>6]+$row36;
        }
        $rows36['ws7']['race_id']='R31';
        $rows36['ws7']['source_ref']='ws7';
        foreach(['wire','raw'] as $kind36) {
            $p36=encode36($base36,$rows36,$kind36);
            lines36('正常',$p36);
            if ($state36==='CONFIRMED' && $kind36==='raw') $confirmed36[$role36]=$p36[0];
            foreach ([
                ['行レース違い','ws7',['race_id'=>'R32'],'SOURCE_RACE'],
                ['順序逆転','ws7',['v'=>16],'SOURCE_WIN_ORDER'],
                ['同値で馬番昇順','ws7',['v'=>11.0],''],
                ['9分前のみ逆転','ts7',['v'=>110.0],''],
                ['時点不明を混ぜない','other',['f'=>'win_odds','v'=>110.0,'s'=>null],''],
                ['ペア重複','other',['h'=>[2,2],'scope'=>'PAIR'],'SOURCE_SCOPE'],
                ['対象馬が複数','other',['h'=>[1,2]],'SOURCE_SCOPE'],
                ['時点が6分の参考馬','ws18',['v'=>1.1],'SOURCE_WIN_ORDER'],
                ['ペア順序自由','other',['h'=>[18,4],'scope'=>'PAIR'],''],
                ['別馬の過去走','other',['h'=>[17]],''],
            ] as [$label36,$ref36,$diff36,$err36]) {
                $r36=$rows36;
                $r36[$ref36]=$diff36+($r36[$ref36]??$r36['h1_rank']);
                $x36=encode36($base36,$r36,$kind36);
                lines36($label36,$x36,$err36);
                if ($role36==='1st') $left36[$label36][$kind36]=$x36[0];
                else inspect36($label36,'checkFrozenPair',[$left36[$label36][$kind36],$x36[0]],$err36);
            }
            if ($kind36==='raw') continue;
            $x36=$p36;
            if ($role36==='1st') {
                $x36[0]['source_dict']['entries']['ws7']['source_ref']='ws8';
                lines36('辞書と出典名の不一致',$x36,'SOURCE_REF');
                $x36=$p36;
                // 検査対象外の既存ペアには明示した依存キーを残す。
                foreach (range(1,17) as $n36) $x36[0]['source_dict']['entries']['Wg'.$n36]['d']='Wg'.$n36;
                $x36[0]['source_dict']['field_auto']=['W'=>['d'=>'馬{h}']];
                $x36[0]['source_dict']['entries']['gap']=['f'=>'W','h'=>[7,8],'scope'=>'PAIR','s'=>6,'v'=>2];
                lines36('馬番を特定できない依存キー',$x36,'SOURCE_DEPENDENCY');
                $x36[0]['source_dict']['entries']['gap']['d']='7-8';
                lines36('明示した依存キー',$x36);
            } else {
                array_splice($x36[0]['source_table']['columns'],1,1);
                foreach ($x36[0]['source_table']['rows'] as &$entry36) array_splice($entry36,1,1);
                unset($entry36);
                inspect36('表の項目名脱落','checkYellowInput',[$x36[0]],'SOURCE_COLUMNS');
            }
        }
    }
}
$one36=$confirmed36['1st'];
$two36=$confirmed36['2nd'];
foreach ( [[2,2,''],[2,3,'PAIR_S'],[null,2,'PAIR_S']] as [$a36,$b36,$reason36]) {
    $args36=[];
    foreach ([$one36,$two36] as $idx36=>$input36) {
        $input36['S']=$idx36===0?$a36:$b36;
        $args36[]=$input36;
    }
    inspect36('両役で明示したS','checkFrozenPair',$args36,$reason36);
}
echo '凍結入力・両役・通常・復旧 ',json_encode($counts36,JSON_UNESCAPED_UNICODE),' 合計 ',array_sum($counts36),
     ' 不一致 ',array_sum($errors36),' ',json_encode($errors36,JSON_UNESCAPED_UNICODE),PHP_EOL;
exit($errors36?1:0);
