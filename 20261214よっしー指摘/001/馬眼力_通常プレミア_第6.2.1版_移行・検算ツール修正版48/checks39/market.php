<?php
declare(strict_types=1);
// php checks39/market.php .  同馬・同時点の逆転した複勝で片側だけを引用した場合も検査する。
use App\Support\Baganriki\Bands621 as Market39;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once __DIR__.'/../checks38/regression.php';

function packetMarket39(string $role, string $key, string $case): array
{
    $fixture = $key === '加速' ? 'ACCEL_RAW' : 'complete';
    [$f,$a,$r] = sample37($role,$fixture);
    $s = sample37('1st',$fixture)[0]['source_dict']['entries'];
    $bad = $case === '逆転';
    $ref = $key === '上限' ? 'high' : 'low';
    $s['low'] = ['f'=>'place_min','v'=>16]+$s['t7'];
    $s['high'] = ['f'=>'place_max','v'=>$bad ? 15 : 16]+$s['t7'];
    if ($case === '欠測') $s['high']['v']=null;
    if ($case === '別馬') $s['high']=['h'=>[8],'v'=>14]+$s['high'];
    if ($case === '別時点') $s['high']=['s'=>15,'v'=>14]+$s['high'];
    if ($case === '複数候補') $s['other']=['v'=>14]+$s['high'];
    if ($case === '別資料') $s['high']['v']=14;
    if ($case === '入力の偽フラグ') $s['low']['_inverted']=true;
    if (in_array($case,['頭','件','走'],true)) $s['low']['unit']=$case;
    $row = &$a['horses'][6];
    if ($key === '加速') {
        $s['x7']['f']='place_min';
        $refs=['x7','low','p7'];
        $entry = &$row['evidence'][1];
        $entry['market_claim']['metric']='place_min';
        $entry['interpretation']='複勝下限の短縮率が拡大';
        $entry['facts']=[];
        foreach ($refs as $id) $entry['facts'][]=['source_ref'=>$id,'value'=>$s[$id]['v']];
        $entry['source_refs']=$row['score_evidence']['H2']['source_refs']
            =$row['family_review']['market']['source_refs']=$refs;
        unset($entry);
    } elseif ($key === 'H2') {
        $row['score_evidence']['H2']['source_refs'] = $case==='別資料'
            ? ['low','p7','w7','t7'] : ['low','p7'];
    } elseif ($key === '上限' || $key === 'H5') {
        $row['score_evidence']['H5']['source_refs'] = $case==='別資料'
            ? ['t7','low','w7','p7'] : ['t7',$ref];
    } elseif ($key === 'V5') {
        // 2^53 を超える整数と浮動小数では同値扱いを避ける。
        $s['low']['v']=$bad ? 9007199254740993 : 9007199254740992;
        $s['high']['v']=9007199254740992.0;
        $row['score_evidence']['V5']['source_refs']=['low','high'];
    } elseif ($key === 'H3上' || $key === 'H3下') {
        // P1の親は下限のみ。上限は引用外の凍結出典。
        $s[$key==='H3上'?'u1':'u2']['v']=$bad ? 1.9 : 2;
    } elseif ($key === 'V2' || $key === 'V2親') {
        // 参考馬18の検査に限定。17は複勝比が未登録なのでH3を欠測にし、他の比較には影響させない。
        unset($s['P17']);
        $prev = &$a['horses'][16];
        $prev['scores']['H3']=$prev['total_score']=null;
        $prev['observed_cap']=74;
        $prev['score_status']='partial';
        $prev['family_review']['gap']['status']='DATA_MISSING';
        $prev['family_review']['gap']['source_refs']=$prev['score_evidence']['H3']['source_refs']=['W17'];
        unset($prev);
        $s['u18']['v']=($bad || $case==='別資料') ? 1.9 : 2;
        $s['lo18']=['f'=>'place_min','v'=>2]+$s['t18'];
        $last = &$a['horses'][17];
        $last['family_review']['win_place']['source_refs']=$last['score_evidence']['H5']['source_refs']=['t18','lo18'];
        $last['score_evidence']['V5']['source_refs']=['a18','n18'];
        $price = 'p18';
        if ($key === 'V2親') {
            $price='opi18';
            $s[$price]=['f'=>'raw_opi','source_kind'=>'DERIVED','p'=>['p18'],'v'=>1.5]+$s['p18'];
        }
        $last['score_evidence']['V2']['source_refs']=$case==='別資料'?['f18',$price,'w18']:['f18',$price];
        unset($last);
    }
    unset($row);
    if ($role==='1st') $f['source_dict']['entries']=$s;
    else {
        $f['source_table']['rows']=[];
        foreach ($s as $name=>$line) {
            $out=[$name];
            foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a'] as $k) $out[]=$line[$k];
            $f['source_table']['rows'][]=$out;
        }
    }
    foreach ($a['horses'] as $index=>$horse)
        $r['horses'][$index]=array_diff_key($horse,['public_candidate'=>1,'nonselect_reason'=>1]);
    return [$f,$a,$r];
}

$cases = ['加速'=>'MARKET_TIMES','H2'=>'MARKET_COMPARISON','H3上'=>'SCORE_MATERIAL_H3',
    'H3下'=>'SCORE_MATERIAL_H3','H5'=>'SCORE_MATERIAL_H5','上限'=>'SCORE_MATERIAL_H5','V2'=>'SCORE_MATERIAL_V2','V2親'=>'SCORE_MATERIAL_V2'];
if (PHP_INT_SIZE>=8) $cases['V5']='SCORE_MATERIAL_V5';
$counts=['正常'=>0,'逆転'=>0,'単位'=>0];
$wrong=0;
foreach ($cases as $key=>$code) {
    $list=['同値','逆転'];
    if (in_array($key,['加速','H2','H5'],true)) array_push($list,'別馬','別時点','複数候補','欠測','入力の偽フラグ','頭','件','走');
    if (in_array($key,['H2','H5','V2','V2親'],true)) $list[]='別資料';
    foreach ($list as $case) {
        $one=packetMarket39('1st',$key,$case);
        $two=packetMarket39('2nd',$key,$case);
        Market39::checkFrozenPair($one[0],$two[0],true);
        $type=$case==='逆転'?'逆転':(in_array($case,['頭','件','走'],true)?'単位':'正常');
        $expected = $type==='正常' ? '' : 'BANDS621_'.$code;
        foreach ([$one,$two] as [$f,$a,$r]) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
            $actual='';
            $original=serialize([$f,$answer]);
            try { Market39::$method($f,$answer,true); }
            catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
            if ($original!==serialize([$f,$answer])) throw new RuntimeException('原本が変化');
            ++$counts[$type];
            if ($actual!==$expected) {
                ++$wrong;
                echo $f['ai_role']," $method $key $case 期待=",($expected?:'受理'),' 実際=',($actual?:'受理'),PHP_EOL;
            }
        }
    }
}
echo '複勝・市場資料 ',json_encode($counts,JSON_UNESCAPED_UNICODE),' 合計 ',array_sum($counts),' 不一致 ',$wrong,PHP_EOL;
exit($wrong || array_sum($counts)!==(PHP_INT_SIZE>=8 ? 184 : 176) ? 1 : 0);
