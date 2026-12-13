<?php
declare(strict_types=1);
// php checks31/check_evidence31.php 展開先
// 支持加速の必要条件、根拠の未定義欄、1st辞書の既定値と親子の循環を通常・復旧で照合する。
use App\Support\Baganriki\Bands621 as Check31;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks/check_mode_copy15.php';
ob_end_clean();

$counts31 = $miss31 = [];
function test31(string $name, string $method, array $input, array $value, string $why=''): void {
    global $counts31,$miss31;
    $before = serialize([$input,$value]);
    $actual = '';
    try {
        $res = Check31::$method($input,$value);
        if ($method === 'sourceDictForJson' && $why === '' && $res !== $input) {
            throw new RuntimeException('正常な出典を変更');
        }
    } catch (InvalidArgumentException $e) { $actual = $e->getMessage(); }
    if ($before !== serialize([$input,$value])) throw new RuntimeException('検査で原本を変更');
    $key = $name.($why === '' ? '_accept' : '_reject');
    $counts31[$key] = 1+($counts31[$key] ?? 0);
    if ($actual !== ($why === '' ? '' : 'BANDS621_'.$why)) {
        $label = $key.'/'.$why.'/'.($actual ?: '受理');
        $miss31[$label] = 1+($miss31[$label] ?? 0);
    }
}
function dict31(array $entries, array $extra=[], string $error=''): void {
    $fields = array_fill_keys(array_keys($entries), 'win');
    test31('source','sourceDictForJson',['entries'=>$entries]+$extra,$fields,$error);
}

$root31 = ['v'=>3,'f'=>'win','s'=>6];
$base31 = ['h1_win_6'=>$root31];
foreach ([false,0,null,'誤り'] as $bad31) {
    foreach (['field_auto','field_defaults'] as $key31) {
        dict31($base31,[$key31=>$bad31],'SOURCE_DEFAULTS');
        dict31($base31,[$key31=>['win'=>$bad31]],'SOURCE_DEFAULTS');
        dict31($base31,[$key31=>['他'=>$bad31]]);
    }
    foreach (['os'=>'o','as'=>'a'] as $slots31=>$field31) {
        $auto31=['field_auto'=>['win'=>[$slots31=>$bad31]]];
        dict31($base31,$auto31,'SOURCE_DEFAULTS');
        dict31(['h1_win_6'=>[$field31=>null]+$root31],$auto31);
    }
}
dict31($base31,['field_defaults'=>(object)['win'=>(object)['unit'=>'odds']]]);
dict31($base31,['field_auto'=>['win'=>['os'=>[6=>null],'as'=>[6=>null],'o'=>-1]]]);
dict31(['h1_win_6'=>['p'=>['h1_win_6']]+$root31],[],'SOURCE_CYCLE');
$dag31 = ['0'=>$root31,'00'=>['p'=>['0']]+$root31,'x'=>['p'=>['00','0']]+$root31,
          'y'=>['p'=>['x','00']]+$root31];
foreach ([$dag31,array_reverse($dag31,true)] as $entries31) {
    dict31($entries31);
    foreach (['00','x','y'] as $last31) {
        $entries31['0']['p'] = [$last31];
        dict31($entries31,[],'SOURCE_CYCLE');
    }
}
// 依存関係が長いときも途中や最後の循環を見逃さない。
$chain31 = ['r0'=>$root31];
for ($i31=1; $i31<=1000; ++$i31) $chain31['r'.$i31] = ['p'=>['r'.($i31-1)]]+$root31;
dict31($chain31);
$chain31['r30']['p'][]='r999';
dict31($chain31,[],'SOURCE_CYCLE');

function market31(array $f, array $r, int $i, array $prices, bool $good, string $metric): void {
    $facts = $refs = [];
    foreach ($prices as $k=>$value) {
        $ref = 'ref'.$k;
        $refs[] = $ref;
        $facts[] = ['source_ref'=>$ref,'value'=>$value];
    }
    $r['horses'][$i]['evidence'] = [[
        'evidence_id'=>'e','family'=>'market','dependency_group'=>'price',
        'observation'=>'支持加速（12→9→6分）','interpretation'=>'短縮率が増加',
        'market_claim'=>['kind'=>'ACCELERATION','metric'=>$metric],
        'source_refs'=>$refs,'facts'=>array_reverse($facts)
    ]];
    both31($f,$r,'odds',$good ? '' : 'MARKET_ODDS');
}
function both31(array $f, array $r, string $group, string $why=''): void {
    test31($group,'checkReply',$f,$r,$why);
    $rec=['ai_role'=>$r['ai_role'],'horses'=>$r['horses'],'base_ranks'=>$r['band_ranks'],
          'rank_sources'=>array_fill_keys(['A','B','D'],null)];
    foreach ($rec['horses'] as &$horse) unset($horse['public_candidate'],$horse['nonselect_reason']);
    unset($horse);
    test31($group,'checkRecovery',$f,$rec,$why);
}
// 小数1桁の別計算。並びを全探索し、2区間の差と分母を整数のまま比較する。
function oracle31(array $tenths): bool {
    foreach ($tenths as $a) foreach ($tenths as $b) foreach ($tenths as $c) {
        if ($a > $b && $b > $c && ($a-$b)*$b < ($b-$c)*$a) return true;
    }
    return false;
}
foreach (['1st','2nd'] as $role31) foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $state31) {
    [$f31,$r31]=modeFixture15($role31,$state31);
    $f31['prompt_text_revision']='SCORE7_YELLOW_BANDS621_20261213';
    $f31['input_freeze_at']='2026-12-13T10:00:00+09:00';
    foreach ($r31['yellow_reviews'] as &$review31) {
        if ($review31['decision']==='KEEP') $review31['decision']='YELLOW_UNAVAILABLE';
    }
    unset($review31);
    foreach ([0,6,12,16,17] as $index31) {
        $metric31 = ['win_odds','place_min','place_max'][$index31%3];
        foreach ([
            [[10,8,7],false],[[8,6.4,10],false],[[10,8,6.3999999999999995],true],
            [[10,8,6.400000000000001],false],[[8,6,10],true],[[5,10,20],false],
            [[10,8,7,'注'],false],[[7,10,8,6.4],false],[[20,10,5,5],false],
            [[16,8,4,2],true],[[7,7.0,7],false],[[7,'6',8],false],
            [[1.25,1.5,1.8],false],[[1.25,1.5,1.79],true],
            [[1e120,2e120,4e120],false],[[1e120,2e120,3.9e120],true],
            [[1000000000000000001,1000000000000000000,999999999999999999],true],
        ] as [$odds31,$expected31]) {
            market31($f31,$r31,$index31,$odds31,$expected31,$metric31);
        }
        // 過去の骨組み試験に、対象の馬だけ本文どおりの明細を加える。
        $x31=$r31;
        $horse31=&$x31['horses'][$index31];
        $horse31['evidence'][0]+=['dependency_group'=>'past','source_refs'=>['p'],
            'facts'=>[['source_ref'=>'p','value'=>2]],'observation'=>'前走2着','interpretation'=>'同条件で好走'];
        $horse31['family_review']=array_fill_keys(['ability','market','gap','win_place','similar_value'],
            ['status'=>'NO_SUPPORT','source_refs'=>['q'],'evidence_ids'=>[],'reason'=>'資料を確認']);
        $horse31['family_review']['ability']=['status'=>'SUPPORTED','source_refs'=>['p'],
            'evidence_ids'=>['e'],'reason'=>'同条件実績'];
        $horse31['counterevidence']=[['source_refs'=>['c'],'reason'=>'前々走は着外']];
        unset($horse31);
        both31($f31,$x31,'nested');
        foreach ([
            ['evidence',0,'EVIDENCE_FIELDS'],['family_review','market','FAMILY_REVIEW'],
            ['family_review','ability','FAMILY_REVIEW'],['counterevidence',0,'COUNTER_REFS'],
        ] as [$name31,$key31,$reason31]) {
            $bad31=$x31;
            $bad31['horses'][$index31][$name31][$key31]['extra']=null;
            both31($f31,$bad31,'nested',$reason31);
        }
        $bad31=$x31;
        $bad31['horses'][$index31]['evidence'][0]['facts'][0]['other']=3;
        both31($f31,$bad31,'nested','EVIDENCE_FACTS');
    }
    $set31 = [10,11,12,15,18,20,25,32,40,50];
    foreach ($set31 as $a31) foreach ($set31 as $b31) foreach ($set31 as $c31) {
        if ($a31 >= $b31 || $b31 >= $c31) continue;
        foreach ([[$c31,$a31,$b31],[$c31,14,$a31,$b31]] as $series31) {
            market31($f31,$r31,0,array_map(fn($v)=>$v/10,$series31),oracle31($series31),'win_odds');
        }
    }
}
echo '試験件数 ',json_encode($counts31),' 合計 ',array_sum($counts31),PHP_EOL;
echo '不一致 ',array_sum($miss31),' ',json_encode($miss31,JSON_UNESCAPED_UNICODE),PHP_EOL;
if ($miss31) exit(1);
