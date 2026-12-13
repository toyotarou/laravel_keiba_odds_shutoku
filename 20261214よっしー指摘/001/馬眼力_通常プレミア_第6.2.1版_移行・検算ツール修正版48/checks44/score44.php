<?php
declare(strict_types=1);
// php checks44/score44.php 展開先。凍結入力の率・実測件数・過去着順を両役の通常・復旧で検査する。
use App\Support\Baganriki\Bands621 as Score44;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/checks42/ability.php';

function inputs44(array $f, array $sources): array {
    if (isset($f['source_dict'])) $f['source_dict']['entries'] = $sources;
    else {
        $f['source_table']['columns'] = [...array_slice($f['source_table']['columns'],0,12),
            'formula_id','formula_version','dependency_key'];
        $f['source_table']['rows'] = [];
        foreach (array_reverse($sources,true) as $ref=>$s) {
            $line = [$ref];
            foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a',
                      'formula_id','formula_version','d'] as $k) {
                $line[] = $k==='p' ? array_reverse($s[$k]) : ($s[$k] ?? null);
            }
            $f['source_table']['rows'][] = $line;
        }
    }
    return $f;
}

function testScore44(string $label, array $pair, string $expected): void {
    global $n,$errors;
    Score44::checkFrozenPair($pair[0][0],$pair[1][0],true);
    foreach ($pair as [$f,$a,$r]) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$reply) {
        $before = serialize([$f,$reply]);
        try { Score44::$method($f,$reply,true); $got='OK'; }
        catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
        ++$n;
        if ($got!==$expected || $before!==serialize([$f,$reply])) {
            $why="$label 期待=$expected 実際=$got";
            $errors[$why]=($errors[$why]??0)+1;
        }
    }
}

$n=0;
$errors=[];
$similar=['正常'=>true,'同数'=>true,'両方0件'=>true,'逆転'=>false,'他方が母数超過'=>false,'他方が別集計'=>false,
          '他方が秒'=>false,'他方の写しと競合'=>false,'同じ件数の写し'=>true,'同じ事象で異なる件数'=>false,
          '同じ事象で別母数'=>true,'別の有効な組'=>true,'0着を元に集計'=>false,'正当な着順を元に集計'=>true,'類似群の他馬の着順'=>true];
foreach ([3,5] as $event) foreach ($similar as $name=>$valid) {
    $s=sample37('1st','complete')[0]['source_dict']['entries'];
    $s['n7']['d']='sample7';
    $s['hits3']=['f'=>'top3_count','v'=>2]+$s['n7'];
    $s['hits5']=['f'=>'similar_top5_count','v'=>4]+$s['n7'];
    $key='hits'.$event;
    $other='hits'.(8-$event);
    $s['a7']=['f'=>"top{$event}_rate",'source_kind'=>'DERIVED','d'=>'sample7','p'=>[$key,'n7',$other]]+$s['a7'];
    $refs=['a7','n7'];
    switch ($name) {
        case '同数': $s['hits3']['v']=4; break;
        case '両方0件': $s['hits3']['v']=$s['hits5']['v']=0; break;
        case '逆転': case '別の有効な組':
            $s['hits3']['v']=6;
            if ($name==='別の有効な組') {
                $s['good']=['source_kind'=>'RAW','p'=>[],'v'=>0,'d'=>'other']+$s['a7'];
                $s['goodN']=['d'=>'other']+$s['n7'];
                array_push($refs,'good','goodN');
            }
            break;
        case '他方が母数超過': $s[$other]['v']=11; break;
        case '他方が別集計': $s[$other]['d']='else'; break;
        case '他方が秒': $s[$other]['unit']='秒'; break;
        case '他方の写しと競合':
            $s['copy']=['v'=>$s[$other]['v']+1]+$s[$other];
            $s['a7']['p'][]='copy';
            break;
        case '同じ件数の写し': case '同じ事象で異なる件数': case '同じ事象で別母数':
            $s['a7']['p']=[$key,'n7'];
            $den=$name==='同じ事象で別母数'?'otherN':'n7';
            if ($den==='otherN') $s[$den]=$s['n7'];
            $s['copy']=['v'=>$s[$key]['v']+(int)($name!=='同じ件数の写し')]+$s[$key];
            $s['alt']=['p'=>['copy',$den],'v'=>$s['copy']['v']/10]+$s['a7'];
            break;
        case '0着を元に集計': case '正当な着順を元に集計': case '類似群の他馬の着順':
            $s['finish7']=['f'=>'past_finish','v'=>$name==='0着を元に集計'?0:2,'unit'=>'rank']+$s['f7'];
            if ($name==='類似群の他馬の着順') $s['finish7']['h']=[8];
            $s[$key]['p']=['finish7'];
            $s[$key]['source_kind']='DERIVED';
            break;
    }
    $s['a7']['v']=$s[$key]['v']/10;
    foreach (['採点','欠測','V5'] as $path) {
        $pair=[];
        foreach (['1st','2nd'] as $role) {
            [$f,$a,$r]=sample37($role,$path==='欠測'?'H4':'complete');
            $rows=$s;
            $h=&$a['horses'][6];
            if ($path==='V5') {
                $rows['rGood']=['d'=>'independent','v'=>0,'source_kind'=>'RAW','p'=>[]]+$s['a7'];
                $rows['nGood']=['d'=>'independent']+$s['n7'];
                $h['family_review']['similar_value']['source_refs']=$h['score_evidence']['H4']['source_refs']=['rGood','nGood'];
                $h['score_evidence']['V5']['source_refs']=$refs;
            } else {
                if ($path==='欠測') $h['family_review']['similar_value']['status']='DATA_MISSING';
                $h['family_review']['similar_value']['source_refs']=$h['score_evidence']['H4']['source_refs']=$path==='欠測'?[]:$refs;
            }
            $h['family_review']['similar_value']['reason']=$h['score_evidence']['H4']['reason']=$path==='欠測'?'集計保留':'類似成績を照合';
            $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
            unset($h);
            $pair[]=[inputs44($f,$rows),$a,$r];
        }
        $want=$path==='欠測'?($valid?'BANDS621_FALSE_MISSING_H4':'OK'):
            ($valid?'OK':'BANDS621_SCORE_MATERIAL_'.($path==='V5'?'V5':'SIMILAR'));
        testScore44("類似{$event}着内 $name $path",$pair,$want);
    }
}

$past=['正常'=>true,'分子が0着由来'=>false,'率が0着由来'=>false,'着順が小数'=>false,'着順が人気単位'=>false,
       '同一事象で競合'=>false,'同一事象で同数'=>true,'別集計'=>true,'独立した0着'=>true,'分子が別馬の着順由来'=>false];
foreach ([3,5] as $event) foreach ($past as $name=>$valid) foreach ([false,true] as $missing) {
    $type=$event.'着内率';
    $s=abilityPacket('1st',$type,$missing)[0]['source_dict']['entries'];
    $s['finish']=['f'=>'past_finish','unit'=>'rank','v'=>2]+$s['hits7'];
    if (in_array($name,['同一事象で競合','同一事象で同数','別集計'],true)) {
        $den=$name==='別集計'?'different':'runs7';
        if ($den==='different') $s[$den]=$s['runs7'];
        $s['copy']=['v'=>$name==='同一事象で同数'?5:4]+$s['hits7'];
        $s['alt']=['p'=>['copy',$den],'v'=>$s['copy']['v']/10]+$s['f7'];
    } else {
        if (str_contains($name,'0着')) $s['finish']['v']=0;
        if ($name==='分子が別馬の着順由来') $s['finish']['h']=[8];
        if ($name==='着順が小数') $s['finish']['v']=2.5;
        if ($name==='着順が人気単位') $s['finish']['unit']='人気';
        if ($name==='率が0着由来') $s['f7']['p'][]='finish';
        elseif ($name!=='独立した0着') $s['hits7']=['source_kind'=>'DERIVED','p'=>['finish']]+$s['hits7'];
    }
    $pair=[];
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r]=abilityPacket($role,$type,$missing);
        $pair[]=[inputs44($f,$s),$a,$r];
    }
    $want=$valid?($missing?'BANDS621_FALSE_MISSING_V2':'OK'):'BANDS621_SCORE_MATERIAL_H1';
    testScore44("過去{$event}着内 $name V2欠測=".(int)$missing,$pair,$want);
}
foreach ($errors as $why=>$count) echo "$why $count 件\n";
$bad=array_sum($errors);
echo "過去着順と集計件数 判定 $n 不一致 $bad\n";
exit((int)($bad!==0 || $n!==count($similar)*2*3*4+count($past)*2*2*4));
