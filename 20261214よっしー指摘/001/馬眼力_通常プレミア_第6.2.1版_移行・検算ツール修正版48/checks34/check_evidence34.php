<?php
declare(strict_types=1);
// PHP 8.0 以上。両役で同じ資料を使う。表の親行番号は出典を並び替えた後に作る。
use App\Support\Baganriki\Bands621 as Evidence34;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks33/check_input33.php';
ob_end_clean();

$counts34 = $miss34 = [];
function wireEvidence34(array $packet, array $records, array $defaults=[], array $omit=[]): array {
    [$f,$a,$r]=$packet;
    $body=['race_id'=>$f['race_id'],'field_defaults'=>$defaults];
    $columns=['field'=>'f','value'=>'v','horse_nos'=>'h','applicable_horse_nos'=>'ah',
              'scope'=>'scope','dependency_role'=>'dependency_role','slot_offset'=>'s',
              'parents'=>'p','unit'=>'unit'];
    foreach ($records as $ref=>$s) {
        $s += ['p'=>[],'unit'=>null];
        $records[$ref]=array_diff_key($s,array_flip($omit));
    }
    if ($f['ai_role']==='1st') {
        $f['source_dict']=$body+['entries'=>$records];
    } else {
        $columns=array_diff($columns,$omit);
        $body['columns']=['source_ref',...array_keys($columns)];
        $records=array_reverse($records,true);
        $rows=array_flip(array_keys($records));
        foreach ($records as $ref=>$s) {
            $row=[$ref];
            foreach ($columns as $key)
                $row[]=$key==='p'?array_map(fn($name)=>$rows[$name],$s['p']):$s[$key];
            $body['rows'][]=$row;
        }
        $f['source_table']=$body;
    }
    foreach ($a['horses'] as $i=>$h)
        $r['horses'][$i]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
    return [$f,$a,$r];
}
function probeEvidence34(array $packet, string $label, string $expected='', bool $input=false): void {
    global $counts34,$miss34;
    [$f,$a,$r]=$packet;
    $checks=['checkReply'=>[$f,$a],'checkRecovery'=>[$f,$r]];
    if ($input) $checks['checkYellowInput']=[$f];
    foreach ($checks as $method=>$arguments) {
        $before=serialize($arguments);
        $actual='';
        try { Evidence34::$method(...$arguments); }
        catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
        if (serialize($arguments)!==$before) throw new RuntimeException('凍結入力または回答が変化');
        $key=$label.($expected===''?'_accept':'_reject');
        $counts34[$key]=($counts34[$key]??0)+1;
        if ($actual!==($expected===''?'':'BANDS621_'.$expected)) {
            $code=$key.'/'.$expected.'/'.($actual?:'受理');
            $miss34[$code]=($miss34[$code]??0)+1;
        }
    }
}

$records34=[];
foreach (range(1,18) as $h34) {
    $records34['h'.$h34.'_rank']=source33([$h34],2);
    $records34['q'.$h34]=source33([$h34],$h34,'win_rank',6);
}
foreach (['1st','2nd'] as $role34) {
    $packet34=packetReply31($role34,'CONFIRMED','MIXED');
    $normal34=wireEvidence34($packet34,$records34);
    probeEvidence34($normal34,'input','',true);
    $normal34[0][$role34==='1st'?'source_dict':'source_table']=null;
    probeEvidence34($normal34,'input','SOURCE_FORMAT',true);
    $meta34=['scope'=>'HORSE','dependency_role'=>'SIGNAL'];
    foreach (['scope','dependency_role'] as $field34) {
        $defaults34=['win_rank'=>$meta34,'rank'=>$meta34];
        probeEvidence34(wireEvidence34($packet34,$records34,$defaults34,[$field34]),'source');
        unset($defaults34['rank'][$field34]);
        probeEvidence34(wireEvidence34($packet34,$records34,$defaults34,[$field34]),'source','SOURCE_SCOPE');
    }
    foreach ([1,7,13,17,18] as $horse34) {
        foreach ([$horse34===18?17:18,(string)$horse34,(float)$horse34,true] as $v34) {
            $one34=$records34;
            $one34['q'.$horse34]['v']=$v34;
            probeEvidence34(wireEvidence34($packet34,$one34),'input','SOURCE_RANK',true);
        }
        // 12→9→6分の実測オッズに単勝人気・着順や別単位の値が混じる例。
        foreach (['win_odds','place_min','place_max'] as $metric34) {
            $series34=[];
            foreach ([6=>6,12=>10,9=>8] as $t34=>$v34)
                $series34['t'.$t34]=source33([$horse34],$v34,$metric34,$t34);
            $claim34=addClaim33($packet34,$horse34,'market',$series34);
            $claim34[1]['horses'][$horse34-1]['evidence'][1]['market_claim']['metric']=$metric34;
            probeEvidence34(wireEvidence34($claim34,$records34+$series34),'market');
            foreach (['rank','win_rank','finish','W','P','past_runs_count','odds_gap_pct_21_6'] as $field34) {
                $wrong34=$series34;
                $wrong34['t9']['f']=$field34;
                probeEvidence34(wireEvidence34($claim34,$records34+$wrong34),'market','MARKET_TIMES');
            }
            foreach (['rank','percent','ratio'] as $unit34) {
                $defaults34=[$metric34=>['unit'=>$unit34]];
                probeEvidence34(wireEvidence34($claim34,$records34+$series34,$defaults34,['unit']),'market','MARKET_TIMES');
                $right34=$series34;
                foreach ($right34 as $ref34=>$s34) $right34[$ref34]['unit']='odds';
                probeEvidence34(wireEvidence34($claim34,$records34+$right34,$defaults34),'market');
            }
        }
    }
    // 添付の18頭の例では最下位は18番。共通だが実体が違う出典と、正しい併記を対照する。
    foreach ([source33([18],2,'rank'),source33([18],18,'finish',6),source33([18],18,'win_odds',6),
              source33([18],18,'win_rank',9),source33([17],18,'rank',6),
              ['scope'=>'RACE']+source33([],18,'rank',6)] as $source34) {
        $bad34=$packet34;
        $list34=$records34+['alt'=>$source34];
        // それぞれに適用可能な資料を含めても、両方に共通する出典は alt のみ。
        $bad34[1]['horses'][17]['score_evidence']['H3']['source_refs']=['alt','h18_rank'];
        $bad34[1]['horses'][17]['family_review']['gap']['source_refs']=['alt','q18'];
        probeEvidence34(wireEvidence34($bad34,$list34),'last','GAP_RANK_REF');
        $bad34[1]['horses'][17]['score_evidence']['H3']['source_refs'][]='q18';
        probeEvidence34(wireEvidence34($bad34,$list34),'last');
    }
    $bad34=$packet34;
    $h34=&$bad34[1]['horses'][17];
    $h34['scores']['H3']=$h34['total_score']=null;
    $h34['score_status']='partial';
    $h34['observed_cap']=74;
    $h34['family_review']['gap']['status']='DATA_MISSING';
    $h34['score_evidence']['H3']['source_refs']=$h34['family_review']['gap']['source_refs']=[];
    unset($h34);
    probeEvidence34(wireEvidence34($bad34,$records34),'last','GAP_RANK_REF');
    $one34=$records34;
    $one34['q18']['s']=9;
    probeEvidence34(wireEvidence34($bad34,$one34),'last');

    // W の単勝、P の複勝下限。2.00表示でも親が2倍に達しない場合を含む。
    foreach ([6,12,16,17] as $upper34) foreach (['W'=>'win_odds','P'=>'place_min'] as $kind34=>$metric34) {
        $lower34=$upper34+1;
        $pair34=['gap'=>['scope'=>'PAIR','dependency_role'=>'CONTEXT','p'=>['below','own']]
                        +source33([$lower34,$upper34],2.0,$kind34,6),
                 'own'=>source33([$upper34],5.1,$metric34,6)];
        $claim34=addClaim33($packet34,$upper34,'gap',$pair34);
        $all34=$records34+$pair34+['below'=>source33([$lower34],10.2,$metric34,6)];
        probeEvidence34(wireEvidence34($claim34,$all34),'gap');
        foreach ([10.1999,10.199,10.18] as $v34) {
            $bad34=$all34;
            $bad34['below']['v']=$v34;
            probeEvidence34(wireEvidence34($claim34,$bad34),'gap','GAP_SUPPORT');
        }
        foreach ([['s'=>9],['f'=>'place_max'],['h'=>[$upper34]]] as $wrong34) {
            $bad34=$all34;
            $bad34['below']=$wrong34+$bad34['below'];
            probeEvidence34(wireEvidence34($claim34,$bad34),'gap','GAP_SUPPORT');
        }
        $bad34=$all34;
        $bad34['parent']=source33([$upper34],5.0,$metric34,6);
        $bad34['gap']['p']=['parent','below'];
        probeEvidence34(wireEvidence34($claim34,$bad34),'gap','GAP_SUPPORT');
        foreach ([1.99,1,0.8] as $v34) {
            $bad34=$pair34;
            $bad34['gap']['v']=$v34;
            $bad34['gap']['p']=[];
            probeEvidence34(wireEvidence34(addClaim33($packet34,$upper34,'gap',$bad34),$records34+$bad34),
                'gap','GAP_SUPPORT');
        }
        foreach (['place_max','rank',$kind34==='W'?'place_min':'win_odds'] as $field34) {
            $bad34=$pair34;
            $bad34['gap']['p']=[];
            $bad34['own']['f']=$field34;
            probeEvidence34(wireEvidence34($claim34,$records34+$bad34),'gap','GAP_SUPPORT');
        }
        // 一方が未達でも、もう一方に正しい根拠がある。
        $pair34['other']=source33([$upper34],6.1,$kind34==='W'?'place_min':'win_odds',6);
        $pair34['weak']=['scope'=>'PAIR','dependency_role'=>'CONTEXT']
            +source33([$upper34,$lower34],1.9,$kind34==='W'?'P':'W',6);
        probeEvidence34(wireEvidence34(addClaim33($packet34,$upper34,'gap',$pair34),$all34+$pair34),'gap');
    }
}
echo '圧縮出典の指標・断層・固定人気 ',json_encode($counts34),' 合計 ',array_sum($counts34),PHP_EOL;
echo '不一致 ',array_sum($miss34),' ',json_encode($miss34,JSON_UNESCAPED_UNICODE),PHP_EOL;
if ($miss34 || array_sum($counts34)!==1524) exit(1);
