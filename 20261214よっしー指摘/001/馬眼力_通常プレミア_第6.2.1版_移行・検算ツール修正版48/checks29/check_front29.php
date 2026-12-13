<?php
declare(strict_types=1);
// php checks29/check_front29.php 展開先
// 旧版の抜粋に検査対象だけを加え、同一の試験を通常・復旧で実行する。
use App\Support\Baganriki\Bands621 as Front29;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks/check_mode_copy15.php';
ob_end_clean();

$frontCounts = $frontMissed = [];
function runFront29(string $name, string $method, array $f, array $r, string $expected): void {
    global $frontCounts, $frontMissed;
    $before = serialize([$f,$r]);
    $error = '';
    try {
        $result = Front29::$method($f,$r);
        if ($method === 'sourceDictForJson' && $expected === '' && $result !== $f) {
            throw new RuntimeException('圧縮辞書の値が変化');
        }
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
    if (serialize([$f,$r]) !== $before) throw new RuntimeException('検査で原本が変化');
    $key = $name.($expected === '' ? '_valid' : '_reject');
    $frontCounts[$key] = 1 + ($frontCounts[$key] ?? 0);
    if ($error !== ($expected === '' ? '' : 'BANDS621_'.$expected)) {
        $label = $key.'/'.$expected.'/'.($error ?: 'accepted');
        $frontMissed[$label] = 1 + ($frontMissed[$label] ?? 0);
    }
}
function pairFront29(array $f, array $r, string $group, string $error = ''): void {
    runFront29($group,'checkReply',$f,$r,$error);
    $rec = ['horses'=>$r['horses'],'base_ranks'=>$r['band_ranks'],'ai_role'=>$r['ai_role'],
            'rank_sources'=>array_fill_keys(['A','B','D'],null)];
    foreach ($rec['horses'] as &$h) unset($h['public_candidate'],$h['nonselect_reason']);
    unset($h);
    runFront29($group,'checkRecovery',$f,$rec,$error);
}
function timeFront29(mixed $times, array $auto, array $entry, string $err=''): void {
    $d = ['time_dict'=>$times, 'field_auto'=>['win'=>$auto], 'entries'=>['h1_win_6'=>$entry+['v'=>2.1,'s'=>6]]];
    runFront29('time','sourceDictForJson',$d,['h1_win_6'=>'win'],$err);
}
$times = ['2026-12-13T10:10:00+09:00','2026-12-13T10:10:01+09:00'];
foreach (['o','a','c'] as $key) {
    foreach ([null,0,1,$times[0]] as $good) timeFront29($times,[],[$key=>$good]);
    foreach ([-1,2,0.5,true,[], "　"] as $bad) timeFront29($times,[],[$key=>$bad],'SOURCE_TIME');
    timeFront29([],[],[$key=>0],'SOURCE_TIME');
    timeFront29([null],[],[$key=>0],'SOURCE_TIME');
    timeFront29($times[0],[],[$key=>0],'SOURCE_TIME');
    timeFront29((object)$times,[],[$key=>0]);
}
foreach (['o','a'] as $key) {
    $short = $key.'s';
    $bad = [$short=>[6=>2]];
    timeFront29($times,$bad,[],'SOURCE_TIME');
    timeFront29($times,$bad,[$key=>null]);
    timeFront29($times,$bad,[$key=>0]);
    timeFront29($times,[$short=>[9=>2]],[]);
    timeFront29($times,[$short=>[6=>1]],[]);
}
timeFront29($times,['o'=>2],[],'SOURCE_TIME');
timeFront29($times,['o'=>2,'os'=>[6=>0]],[]);
timeFront29($times,['o'=>2,'os'=>[6=>null]],[]);
timeFront29($times,['o'=>2],['o'=>null]);

foreach (['1st','2nd'] as $role) foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $state) {
    [$f,$r] = modeFixture15($role,$state);
    $f['prompt_text_revision'] = 'SCORE7_YELLOW_BANDS621_20261213';
    $f['model_version'] = null;
    $f['race_id'] = 'R29';
    $f['input_freeze_at'] = $times[1];
    $f['yellow_expected_v2'] = [
        'race_id'=>'R29', 'input_freeze_at'=>$times[1], 'basis'=>'PREMIUM_YELLOW_ROUTED_6M_V2',
        'method_by_band'=>array_fill_keys(['A','B','D'],'CAL_3IN_ALL_V6'),
        'valid_counts'=>['A'=>6,'B'=>6,'D'=>4], 'rows'=>[],
    ];
    foreach (range(1,18) as $h) {
        $f['yellow_expected_v2']['rows'][] = ['horse_no'=>$h,'win_rank'=>$h,
            'status'=>$h>16?'UNAVAILABLE':'READY', 'rank_x2'=>$h>16?null:2*(1+($h-1)%6)];
    }
    if ($state === 'PROVISIONAL') $f['S'] = null;
    pairFront29($f,$r,'identity');
    foreach ([null,'旧版',$f['prompt_text_revision'].' '] as $v) {
        pairFront29(['prompt_text_revision'=>$v]+$f,$r,'identity','PROMPT_TEXT_REVISION');
    }
    runFront29('identity','checkReply',$f,['prompt_text_revision'=>$f['prompt_text_revision']]+$r,'PROMPT_TEXT_REVISION');
    foreach ([false,'学習済み',0] as $v) pairFront29(['model_version'=>$v]+$f,$r,'identity','MODEL_VERSION');
    foreach ([null,0,true,[], 'ACTIVE', 'COLLECT_ONLY '] as $v) {
        $bad=['learning_stage'=>$v];
        pairFront29($bad+$f,$bad+$r,'identity','LEARNING_STAGE');
    }
    if ($state === 'PROVISIONAL') {
        foreach (['FIRM','MIXED','VOLATILE'] as $v) pairFront29(['mode'=>$v]+$f,['mode'=>$v]+$r,'state','MODE');
        foreach ([0,1.0,false] as $v) pairFront29(['S'=>$v]+$f,$r,'state','PROVISIONAL_S');
    }
    if ($f['selection_enabled']) {
        $bad=['mode_status'=>'UNRESOLVED','mode'=>'UNKNOWN'];
        pairFront29($bad+$f,$bad+$r,'state','MODE_STATUS');
    }
    foreach ([0,6,12,16,17] as $ix) {
        $entry = ['family'=>'ability','evidence_id'=>'e','source_refs'=>['a','b'],
                  'facts'=>[['source_ref'=>'b','value'=>3],['source_ref'=>'a','value'=>1]],
                  'interpretation'=>str_repeat('評価',20),'dependency_group'=>'past'];
        foreach (['あ',"\u{20BB7}","a","\n"] as $ch) foreach ([19,20,21] as $size) {
            $x=$r;
            $x['horses'][$ix]['evidence']=[['observation'=>'記'.str_repeat($ch,$size-1)]+$entry];
            pairFront29($f,$x,'observation',$size>20?'OBSERVATION':'');
        }
        $ev=['family'=>'market','evidence_id'=>'e','dependency_group'=>'price','source_refs'=>['o12','o9','o6'],
             'facts'=>[['source_ref'=>'o6','value'=>4.1],['source_ref'=>'o12','value'=>8],['source_ref'=>'o9','value'=>7]],
             'observation'=>'支持加速（12→9→6分）','interpretation'=>'短縮',
             'market_claim'=>['kind'=>'ACCELERATION','metric'=>'win_odds']];
        $x=$r;
        $x['horses'][$ix]['evidence']=[$ev];
        pairFront29($f,$x,'market');
        foreach ([0.9,-1,0,true,'4.1'] as $bad) {
            $x['horses'][$ix]['evidence'][0]['facts'][0]['value']=$bad;
            pairFront29($f,$x,'market','MARKET_ODDS');
        }
        $ev['facts'][]=['source_ref'=>'note','value'=>'情報'];
        $ev['source_refs'][]='note';
        $x['horses'][$ix]['evidence']=[$ev];
        pairFront29($f,$x,'market');
        unset($ev['market_claim']);
        $ev['observation']='任意の市場比較';
        $x['horses'][$ix]['evidence']=[$ev];
        pairFront29($f,$x,'market','MARKET_CLAIM');
        $x=$r;
        $gap=['family'=>'gap','observation'=>'6分前の断層','dependency_group'=>'price']+$entry;
        $x['horses'][$ix]['evidence']=[$gap];
        $x['horses'][$ix]['scores']['H1']=15;
        $x['horses'][$ix]['scores']['H3']=5;
        pairFront29($f,$x,'gap',$ix===17?'GAP_SUPPORT':'');
        $reverse=$f;
        // 17番・18番の馬番は維持し、両馬の人気と入力の行順を変更。
        $reverse['runners'][16]['win_rank']=18;
        $reverse['runners'][17]['win_rank']=17;
        $reverse['yellow_expected_v2']['rows'][16]['win_rank']=18;
        $reverse['yellow_expected_v2']['rows'][17]['win_rank']=17;
        $reverse['runners']=array_reverse($reverse['runners']);
        pairFront29($reverse,$x,'gap',$ix===16?'GAP_SUPPORT':'');
        array_pop($x['horses'][$ix]['evidence'][0]['source_refs']);
        array_shift($x['horses'][$ix]['evidence'][0]['facts']);
        pairFront29($f,$x,'gap','GAP_SUPPORT');
    }
}
echo '判定数 ',json_encode($frontCounts),' 合計 ',array_sum($frontCounts),PHP_EOL;
if ($frontMissed) {
    echo '期待と不一致 ',array_sum($frontMissed),'件 ',json_encode($frontMissed,JSON_UNESCAPED_UNICODE),PHP_EOL;
    exit(1);
}
echo "両役の凍結条件・断層・市場・観測文・時刻索引と原本保持　合格",PHP_EOL;
