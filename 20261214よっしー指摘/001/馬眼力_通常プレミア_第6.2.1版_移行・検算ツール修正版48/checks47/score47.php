<?php
declare(strict_types=1);
// php checks47/score47.php 展開先。原文照合と採点用の項目識別、実測からの転記を区別する。
use App\Support\Baganriki\Bands621 as Score47;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/checks42/ability.php';

function attach47(array $f, array $src): array {
    if (isset($f['source_dict'])) {
        $f['source_dict']['entries']=$src;
        return $f;
    }
    $t=&$f['source_table'];
    $t['columns']=[...array_slice($t['columns'],0,12),'formula_id','formula_version','dependency_key'];
    $t['rows']=[];
    foreach (array_reverse($src,true) as $ref=>$s) {
        $line=[$ref];
        foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a',
                  'formula_id','formula_version','d'] as $key)
            $line[]=$key==='p'?array_reverse($s[$key]):($s[$key]??null);
        $t['rows'][]=$line;
    }
    return $f;
}

function probe47(array $src, string $name, string $path, bool $ok): void {
    global $n,$errors;
    $ability=in_array($path,['H1','V2欠測'],true);
    $missing=str_ends_with($path,'欠測');
    $id=$missing?substr($path,0,2):$path;
    $want=$ok?($missing?'BANDS621_FALSE_MISSING_'.$id:'OK'):
        ($path==='H4欠測'?'OK':'BANDS621_SCORE_MATERIAL_'.($ability?'H1':$id));
    $pair=[];
    if ($path==='V5' || $path==='H4') {
        $src['normal']=['f'=>'top3_rate','source_kind'=>'RAW','p'=>[],'d'=>'other','v'=>0]+$src['a7'];
        $src['normalN']=['f'=>'sample_size','source_kind'=>'RAW','p'=>[],'d'=>'other','v'=>10]+$src['n7'];
    }
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r]=sample37($role,$missing?$id:'complete');
        $h=&$a['horses'][6];
        if ($ability) {
            $h['evidence'][0]['facts'][0]['value']=$src['f7']['v'];
            $h['explanation']=$h['evidence'][0]['observation']=$h['score_evidence']['H1']['reason']='過去の能力を照合';
        } else {
            $refs=['a7','n7'];
            if ($missing) {
                $refs=[];
                $h['family_review']['similar_value']['status']='DATA_MISSING';
            } elseif ($path==='V5' || $path==='H4') $refs=['normal','normalN'];
            $h['family_review']['similar_value']['source_refs']=$h['score_evidence']['H4']['source_refs']=$refs;
            if (!$missing) $h['score_evidence'][$id==='SIMILAR'?'H4':$id]['source_refs']=['a7','n7'];
            $h['family_review']['similar_value']['reason']=$h['score_evidence']['H4']['reason']=$missing?'集計保留':'類似資料を確認';
        }
        $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
        unset($h);
        $pair[]=[attach47($f,$src),$a,$r];
    }
    Score47::checkFrozenPair($pair[0][0],$pair[1][0],true);
    foreach ($pair as [$f,$a,$r]) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$reply) {
        $before=serialize([$f,$reply]);
        try { Score47::$method($f,$reply,true); $got='OK'; }
        catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
        ++$n;
        if ($got!==$want || $before!==serialize([$f,$reply])) {
            $key="$name $path 期待=$want 実際=$got";
            $errors[$key]=($errors[$key]??0)+1;
        }
    }
}

$n=0;
$errors=[];
$base=sample37('1st','complete')[0]['source_dict']['entries'];
foreach (['past_finish','finish_rank','past_last_3f','last_3f'] as $field) {
    $time=str_ends_with($field,'3f');
    foreach (['実測'=>true,'値が0'=>false,'単位違い'=>false,'別馬の転記'=>false,
              '実測と一致'=>true,'転記時に別の正数'=>false,'途中だけ別の正数'=>false] as $label=>$ok) {
        $s=$base;
        $s['f7']=['f'=>' '.strtoupper($field).'　','v'=>$time?33.5:2,'unit'=>$time?'秒':'着順']+$s['f7'];
        if ($label==='値が0') $s['f7']['v']=0;
        elseif ($label==='単位違い') $s['f7']['unit']='人気';
        elseif ($label!=='実測') {
            $s['raw']=['unit'=>$time?'seconds':'rank']+$s['f7'];
            $s['copy']=['f'=>$field,'source_kind'=>'DERIVED','p'=>['raw']]+$s['f7'];
            $s['f7']=['p'=>['copy']]+$s['copy'];
            if ($label==='別馬の転記') $s['raw']['h']=[8];
            if ($label==='転記時に別の正数') $s['raw']['v']=$time?36.4:9;
            if ($label==='途中だけ別の正数') $s['copy']['v']=$time?36.4:9;
        }
        foreach (['H1','V2欠測'] as $path) probe47($s,"$field $label",$path,$ok);
    }
}
foreach ([' WIN_ODDS ',' WIN_RANK　','　Place_Min',' Horse_No ',' WEIGHT','Top3_count',' W '] as $field) {
    $s=$base;
    $s['f7']['f']=$field;
    probe47($s,$field,'H1',false);
}
foreach ([3,5] as $event) foreach ([true,false] as $past) {
    $prefix=$past?'past_':'similar_';
    $rate=$past?'f7':'a7';
    $den=$past?'runs7':'n7';
    $num='hits7';
    foreach (['原数一致'=>true,'母数超過'=>false,'母数が0'=>false,
              '上位件数の逆転'=>false,'時点違い'=>false] as $label=>$ok) {
        $s=$past?abilityPacket('1st',$event.'着内率',false)[0]['source_dict']['entries']:$base;
        $s[$rate]=['f'=>$prefix."top{$event}_rate",'source_kind'=>'DERIVED','p'=>[$den,$num],'v'=>0.5]+$s[$rate];
        $s[$num]=['f'=>$prefix."top{$event}_count",'v'=>5]+$s[$den];
        foreach ([$rate,$num,$den] as $key) $s[$key]['d']='group7';
        if ($label==='母数超過') $s[$num]['v']=11;
        if ($label==='母数が0') $s[$den]['v']=0;
        if ($label==='時点違い') $s[$num]['o']='2026-12-12T06:06:00Z';
        if ($label==='上位件数の逆転') {
            $s['other']=['f'=>'　'.strtoupper($prefix.'top'.(8-$event).'_count').' ','v'=>$event===3?3:7]+$s[$num];
            $s[$rate]['p'][]='other';
        }
        $keys=match ($label) {
            '原数一致'=>[$rate,$num,$den], '母数が0'=>[$den], '上位件数の逆転'=>[], default=>[$num]
        };
        foreach ($keys as $key) $s[$key]['f']='　'.strtoupper($s[$key]['f']).' ';
        foreach ($past?['H1','V2欠測']:['SIMILAR','H4','H4欠測','V5'] as $path)
            probe47($s,"$prefix $event $label",$path,$ok);
    }
}
// 正式名のままでも、実測を別種の値や途中で変わった値から復元しない。
foreach (['finish','past_last_3f'] as $field) foreach (['元値一致'=>true,'正数が相違'=>false,
          '人気から転記'=>false,'単勝から転記'=>false,'集計率から転記'=>false] as $label=>$ok) {
    $s=$base;
    $time=$field!=='finish';
    $s['raw']=['f'=>$field,'unit'=>$time?'seconds':'rank','v'=>$time?33.5:2]+$s['f7'];
    $parent=match ($label) {
        '人気から転記'=>'r7','単勝から転記'=>'w7','集計率から転記'=>'a7', default=>'raw'
    };
    $s['f7']=['source_kind'=>'DERIVED','p'=>[$parent]]+$s['raw'];
    if ($label==='正数が相違') $s['raw']['v']=$time?36.4:9;
    probe47($s,"$field $label 正式名",'H1',$ok);
}
// 集計キー・対象・時点・事象が明示的に同じ写し。別集計の不一致は混ぜない。
foreach (['n7','num7'] as $what) foreach (['整合'=>true,'異なる件数'=>false,
          '異なる件数が未使用'=>true,'欠測からの転記'=>false] as $label=>$ok) {
    $s=$base;
    $s['n7']['d']='cohort7';
    $s['num7']=['f'=>'top3_count','v'=>5]+$s['n7'];
    $s['a7']=['d'=>'cohort7','v'=>0.5,'source_kind'=>'DERIVED','p'=>['n7','num7']]+$s['a7'];
    $s['root']=$s[$what];
    if ($label!=='異なる件数が未使用') $s[$what]=['source_kind'=>'DERIVED','p'=>['root']]+$s[$what];
    if ($label==='欠測からの転記') $s['root']['v']=null;
    elseif ($label!=='整合') $s['root']['v']=$what==='n7'?3:12;
    foreach (['SIMILAR','H4欠測','V5'] as $path) probe47($s,"$what $label",$path,$ok);
}
// 表示上の同一性だけで凍結原文の差を見逃さない。
$one=attach47(sample37('1st','complete')[0],$base);
$base['f7']['f']=' FINISH　';
$two=attach47(sample37('2nd','complete')[0],$base);
try { Score47::checkFrozenPair($one,$two,true); $got='OK'; }
catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
++$n;
if ($got!=='BANDS621_PAIR_SOURCE_FIELD') $errors["原文の照合 $got"]=1;
foreach ($errors as $why=>$count) echo "$why $count 件\n";
$bad=array_sum($errors);
echo "採点用の項目名と実測値の転記 判定 $n 不一致 $bad\n";
exit((int)($bad!==0 || $n!==629));
