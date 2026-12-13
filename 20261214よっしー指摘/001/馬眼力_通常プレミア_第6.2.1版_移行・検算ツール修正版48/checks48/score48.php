<?php
declare(strict_types=1);
// php checks48/score48.php 展開先。過去走・類似集計の転記と親の参照を照合。
use App\Support\Baganriki\Bands621 as Score48;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/checks42/ability.php';

function inputScore48(array $f, array $src): array {
    if (isset($f['source_dict'])) {
        $f['source_dict']['entries']=$src;
        return $f;
    }
    $t=&$f['source_table'];
    $t['columns']=[...$t['columns'],'formula_id','formula_version','dependency_key'];
    $t['rows']=[];
    foreach (array_reverse($src,true) as $ref=>$s) {
        $line=[$ref];
        foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a',
                  'formula_id','formula_version','d'] as $field)
            $line[]=$field==='p'?array_reverse($s['p']):($s[$field]??null);
        $t['rows'][]=$line;
    }
    return $f;
}

function scoreProbe48(array $src, string $path, bool $valid): void {
    global $n,$bad;
    $similar=in_array($path,['H4','H4欠測','V5'],true);
    $missing=str_ends_with($path,'欠測');
    $want=$valid?($missing?'BANDS621_FALSE_MISSING_'.substr($path,0,2):'OK'):
        ($path==='H4欠測'?'OK':'BANDS621_SCORE_MATERIAL_'.($similar?$path:'H1'));
    if ($path==='V5' || $path==='H4') {
        $src['good']=['v'=>0,'source_kind'=>'RAW','p'=>[],'d'=>'independent']+$src['a7'];
        $src['goodN']=['source_kind'=>'RAW','p'=>[],'d'=>'independent']+$src['n7'];
    }
    $pair=[];
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r]=sample37($role,$missing?substr($path,0,2):'complete');
        $h=&$a['horses'][6];
        if ($similar) {
            $refs=$missing?[]:['good','goodN'];
            if ($missing) $h['family_review']['similar_value']['status']='DATA_MISSING';
            $h['family_review']['similar_value']['source_refs']=$h['score_evidence']['H4']['source_refs']=$refs;
            if (!$missing) $h['score_evidence'][$path]['source_refs']=['a7','n7'];
            $h['family_review']['similar_value']['reason']=$h['score_evidence']['H4']['reason']=$missing?'集計保留':'類似実績を照合';
        } else {
            $h['evidence'][0]['facts'][0]['value']=$src['f7']['v'];
            $h['explanation']=$h['evidence'][0]['observation']=$h['score_evidence']['H1']['reason']='過去実績を照合';
        }
        $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
        unset($h);
        $pair[]=[inputScore48($f,$src),$a,$r];
    }
    Score48::checkFrozenPair($pair[0][0],$pair[1][0],true);
    foreach ($pair as [$f,$a,$r]) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$reply) {
        $before=serialize([$f,$reply]);
        try { Score48::$method($f,$reply,true); $got='OK'; }
        catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
        ++$n;
        if ($got!==$want || $before!==serialize([$f,$reply])) ++$bad;
    }
}

$n=$bad=0;
$base=sample37('1st','complete')[0]['source_dict']['entries'];
// 親の重複や種別の変更で、同じ元資料の値を別の値として使えない。
foreach (['past_finish','rank','last_3f'] as $field)
foreach (['DERIVED','RAW',null,'省略','親重複'] as $kind) foreach ([true,false] as $valid) {
    $s=$base;
    $time=$field==='last_3f';
    $s['original']=['f'=>$field,'unit'=>$time?'秒':($field==='rank'?'着順':'rank'),'v'=>$time?36.4:9]+$s['f7'];
    $s['f7']=['source_kind'=>$kind==='親重複'?'DERIVED':$kind,
              'p'=>$kind==='親重複'?['original','original']:['original']]+$s['original'];
    if ($kind==='省略') unset($s['f7']['source_kind']);
    if (!$valid) $s['f7']['v']=$time?33.5:2;
    foreach (['H1','V2欠測'] as $path) scoreProbe48($s,$path,$valid);
}
// 分子・母数ともに調べる。別時点・別集計の行や未使用の資料では停止しない。
foreach ([true,false] as $past) foreach ([3,5] as $event) foreach ([true,false] as $denominator) {
    $rate=$past?'f7':'a7';
    $den=$past?'runs7':'n7';
    $key=$denominator?$den:'hits7';
    $rows=$past?abilityPacket('1st',$event.'着内率',false)[0]['source_dict']['entries']:$base;
    if (!$past) {
        $rows['hits7']=['f'=>"top{$event}_count",'v'=>5]+$rows[$den];
        $rows[$rate]=['f'=>"top{$event}_rate",'source_kind'=>'DERIVED','p'=>['hits7',$den],'v'=>0.5]+$rows[$rate];
    }
    foreach (['一致'=>true,'親の件数違い'=>false,'親の単位違い'=>false,'二段の転記'=>false,
              '親の名前を共通キーに使用'=>false,'別集計'=>true,'別時点'=>true,'未使用'=>true] as $case=>$valid) {
        $s=$rows;
        foreach ([$rate,$den,'hits7'] as $k) $s[$k]['d']=$case==='親の名前を共通キーに使用'?'original':'group7';
        $s['original']=$s[$key];
        if (!$past) $s['original']['f']=$denominator?'denominator':"similar_top{$event}_count";
        if ($case==='親の名前を共通キーに使用') unset($s['original']['d']);
        if ($case==='別時点') $s['original']['o']='2026-12-12T15:06:00+09:00';
        if ($case==='別集計') $s['original']['d']='different';
        if ($case==='親の単位違い') $s['original']=['unit'=>'秒','f'=>$s[$key]['f']]+$s['original'];
        elseif ($case!=='一致') $s['original']['v']=$denominator?3:12;
        if ($case!=='未使用') $s[$key]=['source_kind'=>'DERIVED','p'=>['original']]+$s[$key];
        if ($case==='二段の転記') {
            $s['via']=['source_kind'=>null]+$s[$key];
            $s[$key]['p']=['via'];
        }
        foreach ($past?['H1','V2欠測']:['H4','H4欠測','V5'] as $path) scoreProbe48($s,$path,$valid);
    }
}
// 同値の率の写しも、同じ母数の写しも、元の分子と母数で判定する。
foreach ([true,false] as $past) foreach (['率','母数'] as $target)
foreach ([null,'親重複'] as $kind) foreach ([true,false] as $valid) {
    $rate=$past?'f7':'a7';
    $den=$past?'runs7':'n7';
    $s=$past?abilityPacket('1st','3着内率',false)[0]['source_dict']['entries']:$base;
    if (!$past) {
        $s['hits7']=['f'=>'top3_count','v'=>5]+$s[$den];
        $s[$rate]=['source_kind'=>'DERIVED','p'=>['hits7',$den],'v'=>0.5]+$s[$rate];
    }
    $parents=$kind==='親重複'?['original','original']:['original'];
    $key=$target==='率'?$rate:$den;
    $s['original']=$s[$key];
    $s[$key]=['p'=>$parents,'source_kind'=>$kind===null?null:'DERIVED']+$s[$key];
    if ($target==='率') {
        if (!$valid) $s['hits7']['v']=11;
    } else {
        $s['hits5']=['f'=>$past?'past_top5_count':'top5_count','v'=>$valid?6:4]+$s['hits7'];
        $s['alt']=['f'=>$past?'past_top5_rate':'top5_rate','v'=>$valid?0.6:0.4,
                   'p'=>['hits5','original']]+$s[$rate];
    }
    foreach ($past?['H1','V2欠測']:['H4','H4欠測','V5'] as $path) scoreProbe48($s,$path,$valid);
}
echo "採点根拠 判定 $n 不一致 $bad\n";
exit((int)($bad!==0 || $n!==1040));
