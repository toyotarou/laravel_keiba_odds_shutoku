<?php
declare(strict_types=1);
// php checks32/check_evidence32.php 展開先
// 同じ出典を1st辞書と2nd表に圧縮。実回答の代わりに18頭の抜粋に試験対象の明細だけを加える。
use App\Support\Baganriki\Bands621 as Evidence32;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks/check_mode_copy15.php';
ob_end_clean();
$counts32 = $miss32 = [];

function test32(array $f, array $r, string $case, string $expected=''): void {
    global $counts32, $miss32;
    $rec=['ai_role'=>$r['ai_role'],'horses'=>$r['horses'],'base_ranks'=>$r['band_ranks'],
          'rank_sources'=>array_fill_keys(['A','B','D'],null)];
    foreach ($rec['horses'] as &$h) unset($h['public_candidate'],$h['nonselect_reason']);
    unset($h);
    foreach (['checkReply'=>$r,'checkRecovery'=>$rec] as $method=>$value) {
        $before=serialize([$f,$value]);
        $error='';
        try { Evidence32::$method($f,$value); }
        catch (InvalidArgumentException $ex) { $error=$ex->getMessage(); }
        if ($before!==serialize([$f,$value])) throw new RuntimeException('凍結入力または回答が変化');
        $key=$case.($expected===''?'_accept':'_reject');
        $counts32[$key]=1+($counts32[$key]??0);
        if ($error!==($expected===''?'':'BANDS621_'.$expected)) {
            $k=$case.'/'.$expected.'/'.($error?:'受理');
            $miss32[$k]=1+($miss32[$k]??0);
        }
    }
}
function freeze32(array $f, array $entries): array {
    if ($f['ai_role']==='1st') {
        $f['source_dict']=['race_id'=>$f['race_id'],'entries'=>$entries];
    } else {
        $tab=['race_id'=>$f['race_id'],'columns'=>['slot_offset','value','horse_nos','field','source_ref'],
              'rows'=>[]];
        foreach ($entries as $ref=>$e) $tab['rows'][]=[$e['s'],$e['v'],$e['h'],$e['f'],(string)$ref];
        $tab['rows']=array_reverse($tab['rows']);
        $f['source_table']=$tab;
    }
    return $f;
}

foreach (['1st','2nd'] as $role) foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $state) {
    [$f,$r]=modeFixture15($role,$state);
    $f['prompt_text_revision']='SCORE7_YELLOW_BANDS621_20261213';
    $f['input_freeze_at']='2026-12-13T10:00:00+09:00';
    $f['race_id']='R32';
    foreach ($r['yellow_reviews'] as &$review) {
        if ($review['decision']==='KEEP') $review['decision']='YELLOW_UNAVAILABLE';
    }
    unset($review);
    foreach ([1,7,13,17,18] as $h) {
        $i=$h-1;
        $sources=['0'=>['s'=>null,'v'=>3,'h'=>[$h],'f'=>'finish'],
                  '00'=>['s'=>null,'v'=>'0.1','h'=>[],'f'=>'rate'],
                  'q'=>['s'=>6,'v'=>$h,'h'=>[$h],'f'=>'rank'],
                  'm'=>['s'=>null,'v'=>null,'h'=>[],'f'=>'missing']];
        $a=$r;
        $row=&$a['horses'][$i];
        $row['evidence'][0]+=['dependency_group'=>'過去','source_refs'=>['0','00'],
            'facts'=>[['source_ref'=>'00','value'=>'0.1'],['source_ref'=>'0','value'=>3]],
            'observation'=>'前走3着','interpretation'=>'実績を確認'];
        $row['family_review']=array_fill_keys(['ability','market','gap','win_place','similar_value'],
            ['status'=>'NO_SUPPORT','source_refs'=>['q'],'evidence_ids'=>[],'reason'=>'試験用']);
        $row['family_review']['ability']=['status'=>'SUPPORTED','source_refs'=>['00','0'],
            'evidence_ids'=>['e'],'reason'=>'前走実績'];
        $row['score_evidence']=array_fill_keys(array_keys($row['scores']),['source_refs'=>['q'],'reason'=>'試験用']);
        $row['counterevidence']=[['source_refs'=>['0'],'reason'=>'試験用反証']];
        unset($row);
        $frozen=freeze32($f,$sources);
        test32($frozen,$a,'source');
        $bad=$frozen;
        $key=$role==='1st'?'source_dict':'source_table';
        $bad[$key]['race_id']='R31';
        test32($bad,$a,'source','SOURCE_RACE');
        if ($role==='1st') {
            $obj=$frozen;
            $obj[$key]['entries']=(object)array_map(fn($e)=>(object)$e,$sources);
            test32($obj,$a,'source');
            $obj[$key]['entries']=(object)array_slice($sources,0,2,true);
            test32($obj,$a,'source','SOURCE_REF');
        } else {
            $bad=$frozen;
            $bad[$key]['rows'][]=$bad[$key]['rows'][0];
            test32($bad,$a,'source','SOURCE_SET');
            $bad=$frozen;
            $bad[$key]['columns'][0]='value';
            test32($bad,$a,'source','SOURCE_COLUMNS');
            $bad=$frozen;
            array_pop($bad[$key]['rows'][0]);
            test32($bad,$a,'source','SOURCE_ROWS');
        }
        foreach ([['family_review','market'],['score_evidence','H1'],['counterevidence',0]] as [$group,$k]) {
            $bad=$a;
            $bad['horses'][$i][$group][$k]['source_refs']=['unknown'];
            test32($frozen,$bad,'source','SOURCE_REF');
            $bad['horses'][$i][$group][$k]['source_refs']=['m'];
            test32($frozen,$bad,'missing','SOURCE_MISSING');
            foreach ([0,'0',false] as $known) {
                $copy=$sources;
                $copy['m']['v']=$known;
                test32(freeze32($f,$copy),$bad,'missing');
            }
        }
        if ($h>=17) {
            $x=$a;
            $row=&$x['horses'][$i];
            $row['family_review']['market']=['status'=>'DATA_MISSING','source_refs'=>['m'],
                'evidence_ids'=>[],'reason'=>'時点不足'];
            $row['score_evidence']['H2']=['source_refs'=>['m'],'reason'=>'時点不足'];
            $row['scores']['H2']=$row['total_score']=null;
            $row['score_status']='partial';
            $row['observed_cap']=69;
            unset($row);
            test32($frozen,$x,'missing');
        }
        foreach (['0','00'] as $ref) {
            $bad=$sources;
            unset($bad[$ref]);
            test32(freeze32($f,$bad),$a,'facts','SOURCE_REF');
            foreach ([0.1,3.0,'3',false,null,77] as $v) {
                $bad=$sources;
                $bad[$ref]['v']=$v;
                test32(freeze32($f,$bad),$a,'facts','FACT_VALUE');
            }
        }
        foreach (['win_odds','place_min','place_max'] as $metric) {
            // 順不同で引用しても、12→9→6分の組を勝手に並び替えない。
            $series=[];
            $ev=['family'=>'market','evidence_id'=>'e','dependency_group'=>'本人の推移',
                 'market_claim'=>['kind'=>'ACCELERATION','metric'=>$metric],
                 'observation'=>'支持加速（12→9→6分）','interpretation'=>'短縮率が増加'];
            foreach ([6=>6,12=>10,9=>8,15=>5] as $slot=>$price) {
                $ref='h'.$h.'_'.$metric.'_'.$slot;
                $series[$ref]=['s'=>$slot,'v'=>$price,'h'=>[$h],'f'=>$metric];
                $ev['source_refs'][]=$ref;
                $ev['facts'][]=['source_ref'=>$ref,'value'=>$price];
            }
            $ev['facts']=array_reverse($ev['facts']);
            $x=$r;
            $x['horses'][$i]['evidence']=[$ev];
            test32(freeze32($f,$series),$x,'market');
            if ($role==='1st') {
                $auto=array_map(fn($item)=>array_intersect_key($item,['v'=>1,'s'=>1]),$series);
                test32(freeze32($f,$auto),$x,'market');
            }
            $refs=$ev['source_refs'];
            foreach ([[6,12,9],[6,9,12],[9,6,12],[9,12,6],[12,9,6],[12,6,9]] as $slots) {
                $copy=$series;
                foreach ($slots as $k=>$slot) $copy[$refs[$k]]['s']=$slot;
                test32(freeze32($f,$copy),$x,'times',$slots===[6,12,9]?'':'MARKET_TIMES');
            }
            foreach ([0,1,2,3] as $pos) {
                foreach ([['s',3],['s',null],['h',[$h===1?2:1]],['f',$metric==='place_max'?'win_odds':'place_max']] as [$field,$value]) {
                    $copy=$series;
                    $copy[$refs[$pos]][$field]=$value;
                    test32(freeze32($f,$copy),$x,'market',$pos===3?'':'MARKET_TIMES');
                }
            }
        }
    }
}
echo '試験件数 ',json_encode($counts32),' 合計 ',array_sum($counts32),PHP_EOL;
echo '不一致 ',array_sum($miss32),' ',json_encode($miss32,JSON_UNESCAPED_UNICODE),PHP_EOL;
if ($miss32) exit(1);
