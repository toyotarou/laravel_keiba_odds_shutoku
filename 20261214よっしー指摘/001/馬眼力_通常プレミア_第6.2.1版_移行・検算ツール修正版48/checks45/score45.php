<?php
declare(strict_types=1);
// php checks45/score45.php 展開先。⑦の同じ母数で併記された両事象と、別の率の原数を照合。
use App\Support\Baganriki\Bands621 as Score45;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/checks42/ability.php';

function sources45(array $f, array $rows): array {
    if (isset($f['source_dict'])) {
        $f['source_dict']['entries'] = $rows;
        return $f;
    }
    $t=&$f['source_table'];
    $t['columns']=[...array_slice($t['columns'],0,12),'formula_id','formula_version','dependency_key'];
    $t['rows']=[];
    foreach (array_reverse($rows,true) as $key=>$s) {
        $line=[$key];
        foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a',
                  'formula_id','formula_version','d'] as $field)
            $line[]=$field==='p'?array_reverse($s[$field]):($s[$field]??null);
        $t['rows'][]=$line;
    }
    unset($t);
    return $f;
}
function check45(string $label, array $pair, string $expected): void {
    global $total,$errors;
    Score45::checkFrozenPair($pair[0][0],$pair[1][0],true);
    foreach ($pair as [$f,$a,$r]) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$reply) {
        $before=serialize([$f,$reply]);
        try { Score45::$method($f,$reply,true); $got='OK'; }
        catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
        ++$total;
        if ($got!==$expected || $before!==serialize([$f,$reply])) {
            $msg="$label 期待=$expected 実際=$got";
            $errors[$msg]=($errors[$msg]??0)+1;
        }
    }
}

$total=0;
$errors=[];
$cases=['同じ件数'=>true,'同じ母数で食い違い'=>false,'別の母数'=>true,'不正な別資料'=>true,
        '同一事象の率に併記した件数が相違'=>false,'独立した正常な組'=>true];
foreach ([true,false] as $past) foreach ([3,5] as $event) foreach ($cases as $name=>$valid) {
    $other=8-$event;
    $prefix=$past?'past_':'';
    $rate=$past?'f7':'a7';
    $den=$past?'runs7':'n7';
    $src=abilityPacket('1st',$event.'着内率',false)[0]['source_dict']['entries'];
    if (!$past) {
        $src=sample37('1st','complete')[0]['source_dict']['entries'];
        $src['hits7']=['f'=>"top{$event}_count",'v'=>5]+$src[$den];
        $src[$rate]=['source_kind'=>'DERIVED','f'=>"top{$event}_rate",'v'=>0.5]+$src[$rate];
        foreach (['hits7',$den,$rate] as $k) $src[$k]['d']='sample7';
    }
    $v=$event===3?7:3;
    $src['other']=['f'=>$prefix."top{$other}_count",'v'=>$v]+$src['hits7'];
    $src[$rate]['p']=['hits7',$den,'other'];
    $src['different']=['v'=>$name==='同じ件数'?$v:$v+1]+$src['other'];
    if (!$past) $src['different']['f']="similar_top{$other}_count";
    $d2=$den;
    if ($name==='別の母数') {
        $d2='independent';
        $src[$d2]=$src[$den];
    }
    if ($name==='不正な別資料') $src['different']['unit']='kg';
    $src['alt']=['p'=>['different',$d2],'v'=>$src['different']['v']/10,
                 'f'=>$prefix."top{$other}_rate"]+$src[$rate];
    if ($name==='同一事象の率に併記した件数が相違')
        $src['alt']=['p'=>['different',$d2,'hits7']]+$src[$rate];
    if ($name==='独立した正常な組') {
        $src['goodN']=['d'=>'good']+$src[$den];
        $src['goodHits']=['d'=>'good']+$src['hits7'];
        $src['good']=['p'=>['goodHits','goodN'],'d'=>'good']+$src[$rate];
    }
    foreach ($past?['H1','V2欠測']:['類似確認','H4欠測','V5'] as $path) {
        $pair=[];
        foreach (['1st','2nd'] as $role) {
            if ($past) {
                [$f,$a,$r]=abilityPacket($role,$event.'着内率',$path==='V2欠測');
                $h=&$a['horses'][6];
                if ($name==='独立した正常な組') {
                    $h['evidence'][0]['facts'][0]['source_ref']='good';
                    $h['family_review']['ability']['source_refs']=$h['evidence'][0]['source_refs']=
                        $h['score_evidence']['H1']['source_refs']=['good'];
                    $h['score_evidence']['V2']['source_refs']=['good','w7'];
                }
                $want=$valid?($path==='V2欠測'?'BANDS621_FALSE_MISSING_V2':'OK'):'BANDS621_SCORE_MATERIAL_H1';
            } else {
                [$f,$a,$r]=sample37($role,$path==='H4欠測'?'H4':'complete');
                $h=&$a['horses'][6];
                $refs=$name==='独立した正常な組'?['good','goodN']:['a7','n7'];
                if ($path==='V5') {
                    $src['normal']=['d'=>'independent','v'=>0,'source_kind'=>'RAW','p'=>[]]+$src['a7'];
                    $src['normalN']=['d'=>'independent']+$src['n7'];
                    $h['score_evidence']['V5']['source_refs']=$refs;
                    $refs=['normal','normalN'];
                }
                if ($path==='H4欠測') {
                    $h['family_review']['similar_value']['status']='DATA_MISSING';
                    $refs=[];
                }
                $h['family_review']['similar_value']['source_refs']=$h['score_evidence']['H4']['source_refs']=$refs;
                $h['family_review']['similar_value']['reason']=$h['score_evidence']['H4']['reason']=
                    $path==='H4欠測'?'集計の照合保留':'類似成績を確認';
                $want=$path==='H4欠測'?($valid?'BANDS621_FALSE_MISSING_H4':'OK'):
                    ($valid?'OK':'BANDS621_SCORE_MATERIAL_'.($path==='V5'?'V5':'SIMILAR'));
            }
            $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
            unset($h);
            $pair[]=[sources45($f,$src),$a,$r];
        }
        check45("{$event}着内 $name $path",$pair,$want);
    }
}

foreach ([3,5] as $event) foreach (['hits7','runs7'] as $count) foreach ([7,8] as $horse) {
    $pair=[];
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r]=abilityPacket($role,$event.'着内率',false);
        $s=abilityPacket('1st',$event.'着内率',false)[0]['source_dict']['entries'];
        $s['base']=['h'=>[$horse]]+$s[$count];
        $s['copy']=['source_kind'=>'DERIVED','p'=>['base']]+$s[$count];
        $s[$count]=['source_kind'=>'DERIVED','p'=>['copy']]+$s[$count];
        $pair[]=[sources45($f,$s),$a,$r];
    }
    check45("過去{$event}着内 $count 元馬番$horse",$pair,$horse===7?'OK':'BANDS621_SCORE_MATERIAL_H1');
}
foreach ($errors as $why=>$count) echo "$why $count 件\n";
$bad=array_sum($errors);
echo "同一母数の併記件数・過去実績の馬番 判定 $total 不一致 $bad\n";
exit((int)($bad!==0 || $total!==count($cases)*2*5*4+2*2*2*4));
