<?php
declare(strict_types=1);
// PHP 8.0以上。1stの辞書、2ndの表で同じ資料を通常回答・復旧回答の双方に渡す。
use App\Support\Baganriki\Bands621 as Input33;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks31/check_reply31.php';
ob_end_clean();

$counts33 = $errors33 = [];
function source33(array $horses, mixed $value, string $field = 'rank', ?int $slot = null): array {
    return ['h'=>$horses,'ah'=>[],'s'=>$slot,'f'=>$field,'v'=>$value,
            'scope'=>'HORSE','dependency_role'=>'SIGNAL'];
}
function testInput33(array $packet, array $sources, string $label, string $expected=''): void {
    global $counts33, $errors33;
    [$f,$a] = $packet;
    $body = ['race_id'=>$f['race_id'],'field_defaults'=>[
        'rank'=>['scope'=>'HORSE','dependency_role'=>'SIGNAL'],
        'win_odds'=>['scope'=>'HORSE','dependency_role'=>'SIGNAL']]];
    if ($f['ai_role']==='1st') {
        $f['source_dict'] = $body + ['entries'=>$sources];
    } else {
        $columns = ['field'=>'f','scope'=>'scope','horse_nos'=>'h','value'=>'v',
                    'dependency_role'=>'dependency_role','slot_offset'=>'s','applicable_horse_nos'=>'ah'];
        $body['columns'] = ['source_ref', ...array_keys($columns)];
        foreach (array_reverse($sources,true) as $ref=>$record) {
            $row = [$ref];
            foreach ($columns as $short) $row[] = $record[$short];
            $body['rows'][] = $row;
        }
        $f['source_table'] = $body;
    }
    $r=$packet[2];
    foreach ($a['horses'] as $i=>$h) {
        $r['horses'][$i] = array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
    }
    foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$value) {
        $before=serialize([$f,$value]);
        $actual='';
        try { Input33::$method($f,$value); }
        catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
        if ($before!==serialize([$f,$value])) throw new RuntimeException('入力または回答が変化');
        $key=$label.($expected===''?'_accept':'_reject');
        $counts33[$key]=1+($counts33[$key]??0);
        if ($actual!==($expected===''?'':'BANDS621_'.$expected)) {
            $code=$key.'/'.$expected.'/'.($actual?:'受理');
            $errors33[$code]=1+($errors33[$code]??0);
        }
    }
}
function addClaim33(array $packet, int $horse, string $family, array $refs): array {
    $entry = ['evidence_id'=>'ex','family'=>$family,'dependency_group'=>'比較',
              'interpretation'=>'検算用','observation'=>'断層を確認','source_refs'=>array_keys($refs)];
    if ($family==='market') {
        $entry['market_claim']=['kind'=>'ACCELERATION','metric'=>'win_odds'];
        $entry['observation']='支持加速（12→9→6分）';
    }
    foreach (array_reverse($refs,true) as $ref=>$src)
        $entry['facts'][]=['source_ref'=>$ref,'value'=>$src['v']];
    $row=&$packet[1]['horses'][$horse-1];
    $row['evidence'][]=$entry;
    $row['family_review'][$family]=['status'=>'SUPPORTED','source_refs'=>array_keys($refs),
        'evidence_ids'=>['ex'],'reason'=>'検算用'];
    return $packet;
}

foreach (['1st','2nd'] as $role) {
    $packet=packetReply31($role,'CONFIRMED','MIXED');
    $records=[];
    foreach (range(1,18) as $h) {
        $records['h'.$h.'_rank']=source33([$h],2);
        $records['q'.$h]=source33([$h],$h,'win_rank',6);
    }
    testInput33($packet,$records,'base');
    foreach ([1,7,13,17] as $horse) {
        $name='h'.$horse.'_rank';
        $other=$horse+1;
        foreach ([['scope'=>null],['scope'=>'無効'],['scope'=>'HORSE','h'=>[$horse,$other]],
                  ['scope'=>'PAIR'],['scope'=>'PAIR','h'=>[$horse,$horse]],
                  ['dependency_role'=>null],['dependency_role'=>'SIGNAL ']] as $change) {
            $bad=$records;
            $bad[$name]=$change+$bad[$name];
            testInput33($packet,$bad,'signal','SOURCE_SCOPE');
        }
        if ($role==='1st') {
            $good=$records;
            unset($good[$name]['scope'],$good[$name]['dependency_role']);
            testInput33($packet,$good,'signal');
        }
        $series=[];
        foreach ([9=>8,6=>6,12=>10,15=>5] as $slot=>$price)
            $series['t'.$slot]=source33([$horse],$price,'win_odds',$slot);
        $market=addClaim33($packet,$horse,'market',$series);
        testInput33($market,$records+$series,'market');
        foreach ($series as $ref=>$src) {
            foreach ([['scope'=>'RACE','h'=>[]],['scope'=>'COHORT','h'=>[],'ah'=>[$other]],
                      ['scope'=>'PAIR','h'=>[$horse,$other]],['scope'=>'HORSE','h'=>[]],
                      ['dependency_role'=>'CONTEXT'],['dependency_role'=>null]] as $change) {
                $bad=$series;
                $bad[$ref]=$change+$src;
                testInput33($market,$records+$bad,'market',$ref==='t15'?'':'MARKET_TIMES');
            }
        }
        // 既知の点数や反証は対象外の既知値と、対象内だが欠測した値だけでは裏付けられない。
        foreach (['score_evidence'=>'H4','family_review'=>'similar_value','counterevidence'=>0] as $group=>$key) {
            $example=$packet;
            $example[1]['horses'][$horse-1][$group][$key]['source_refs']=['m','known'];
            $example[1]['horses'][$horse-1][$group][$key]['reason']='検算用';
            $extra=['m'=>source33([$horse],null),'known'=>source33([$other],0)];
            testInput33($example,$records+$extra,'review','SOURCE_SCOPE');
            $extra['known']=['scope'=>'COHORT','h'=>[],'ah'=>[$horse],'dependency_role'=>'CONTEXT']+$extra['known'];
            testInput33($example,$records+$extra,'review');
            $extra['known']['ah']=[$other];
            testInput33($example,$records+$extra,'review','SOURCE_SCOPE');
        }
    }
    // 馬番順と固定人気順を一致させない。帯境界、D→参考、参考同士も確認。
    foreach ([[6,8,7],[12,14,13],[16,18,17],[18,17,16]] as [$upper,$lower,$wrong]) {
        $base=$packet;
        [$i,$j]=$upper===18 ? [16,17] : [$wrong-1,$lower-1];
        foreach (['runners','yellow'] as $kind) {
            if ($kind==='runners') $rows=&$base[0]['runners'];
            else $rows=&$base[0]['yellow_expected_v2']['rows'];
            [$rows[$i]['win_rank'],$rows[$j]['win_rank']]=[$j+1,$i+1];
            $rows=array_reverse($rows);
            unset($rows);
        }
        $frozenRecords=$records;
        foreach ($base[0]['runners'] as $runner)
            $frozenRecords['q'.$runner['horse_no']]['v']=$runner['win_rank'];
        $pair=['pair'=>['scope'=>'PAIR','dependency_role'=>'CONTEXT']+source33([$lower,$upper],2.3,'W',6),
               'own'=>source33([$upper],5.1,'win_odds',6)];
        $gap=addClaim33($base,$upper,'gap',$pair);
        testInput33($gap,$frozenRecords+$pair,'gap');
        foreach ([['h'=>[$upper,$wrong]],['h'=>[$upper,$upper]],['scope'=>'HORSE','h'=>[$upper]],['s'=>9]] as $change) {
            $bad=$pair;
            $bad['pair']=$change+$bad['pair'];
            testInput33($gap,$frozenRecords+$bad,'gap','GAP_SUPPORT');
        }
        $bad=$pair;
        $bad['pair']['dependency_role']='SIGNAL';
        $bad['own']['dependency_role']='CONTEXT';
        testInput33($gap,$frozenRecords+$bad,'gap','GAP_SUPPORT');
        $bad=$pair+['borrow'=>source33([$lower],9.5,'win_odds',6)];
        testInput33(addClaim33($base,$upper,'gap',$bad),$frozenRecords+$bad,'gap','GAP_SUPPORT');
    }
}
echo '圧縮出典の適用先と固定隣接ペア ',json_encode($counts33),' 合計 ',array_sum($counts33),PHP_EOL;
echo '不一致 ',array_sum($errors33),' ',json_encode($errors33,JSON_UNESCAPED_UNICODE),PHP_EOL;
if ($errors33 || array_sum($counts33)!==780) exit(1);
