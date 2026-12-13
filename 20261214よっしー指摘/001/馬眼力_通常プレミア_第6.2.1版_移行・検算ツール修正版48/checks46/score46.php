<?php
declare(strict_types=1);
// php checks46/score46.php 展開先。過去走の本人確認と、同じ率・母数の写しを両役で検算。
use App\Support\Baganriki\Bands621 as Score46;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/checks42/ability.php';

function sources46(array $f, array $rows): array {
    if (isset($f['source_dict'])) {
        $f['source_dict']['entries']=$rows;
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
    return $f;
}

function check46(string $label, array $rows, string $path, bool $valid): void {
    global $n,$errors;
    $missing=in_array($path,['V2欠測','H4欠測'],true);
    $similar=in_array($path,['類似確認','H4欠測','V5'],true);
    $want=$valid?($missing?'BANDS621_FALSE_MISSING_'.substr($path,0,2):'OK'):
        ($path==='H4欠測'?'OK':'BANDS621_SCORE_MATERIAL_'.($similar?($path==='V5'?'V5':'SIMILAR'):'H1'));
    $pair=[];
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r]=sample37($role,$missing?substr($path,0,2):'complete');
        $h=&$a['horses'][6];
        if (!$similar) {
            $h['evidence'][0]['facts'][0]['value']=$rows['f7']['v'];
            $h['explanation']=$h['evidence'][0]['observation']=$h['score_evidence']['H1']['reason']='過去実績を照合';
        } else {
            $refs=['a7','n7'];
            if ($path==='H4欠測') {
                $refs=[];
                $h['family_review']['similar_value']['status']='DATA_MISSING';
            } elseif ($path==='V5') {
                $rows['good']=['d'=>'independent','source_kind'=>'RAW','v'=>0,'p'=>[]]+$rows['a7'];
                $rows['goodN']=['d'=>'independent']+$rows['n7'];
                $h['score_evidence']['V5']['source_refs']=$refs;
                $refs=['good','goodN'];
            }
            $h['family_review']['similar_value']['source_refs']=$h['score_evidence']['H4']['source_refs']=$refs;
            $h['family_review']['similar_value']['reason']=$h['score_evidence']['H4']['reason']=$missing?'照合保留':'類似成績を確認';
        }
        $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
        unset($h);
        $pair[]=[sources46($f,$rows),$a,$r];
    }
    Score46::checkFrozenPair($pair[0][0],$pair[1][0],true);
    foreach ($pair as [$f,$a,$r]) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$reply) {
        $before=serialize([$f,$reply]);
        try { Score46::$method($f,$reply,true); $got='OK'; }
        catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
        ++$n;
        if ($got!==$want || $before!==serialize([$f,$reply])) {
            $key="$label $path 期待=$want 実際=$got";
            $errors[$key]=($errors[$key]??0)+1;
        }
    }
}

$n=0;
$errors=[];
foreach (['finish','past_finish','finish_rank','past_rank','last_3f','past_last_3f'] as $field) {
    $time=str_ends_with($field,'3f');
    $cases=['実測'=>true,'本人の写し'=>true,'別馬の写し'=>false,'元値が0'=>false,'元単位が不正'=>false,
            '欠測を転記'=>false,'未使用の不正資料'=>true];
    if ($time) $cases+=['単位なし'=>false,'秒と確認'=>true];
    foreach ($cases as $name=>$valid) {
        $s=sample37('1st','complete')[0]['source_dict']['entries'];
        $s['f7']=['f'=>$field,'v'=>$time?33.5:2,'unit'=>$time?'seconds':'着順']+$s['f7'];
        $s['raw']=$s['f7'];
        if ($name==='単位なし') $s['f7']['unit']=null;
        elseif ($name==='秒と確認') $s['f7']['unit']=" 秒　";
        elseif (!in_array($name,['実測','未使用の不正資料'],true)) {
            $s['copy']=['p'=>['raw'],'source_kind'=>'DERIVED']+$s['f7'];
            $s['f7']=['p'=>['copy']]+$s['copy'];
        }
        if ($name==='別馬の写し') $s['raw']['h']=[8];
        if ($name==='元値が0'||$name==='未使用の不正資料') $s['raw']['v']=0;
        if ($name==='元単位が不正') $s['raw']['unit']='人気';
        if ($name==='欠測を転記') $s['raw']['v']=null;
        foreach (['H1','V2欠測'] as $path) check46("$field $name",$s,$path,$valid);
    }
}

foreach ([true,false] as $past) foreach ([3,5] as $event) {
    $type=$event.'着内率';
    $cases=['率の写し'=>true,'率の写しで母数超過'=>false,'率の写しで分子逆転'=>false,
            '率の写しで別の率と競合'=>false,'写した母数で競合'=>false,
            '元と写しで同数'=>true,'別の母数'=>true];
    foreach ($cases as $name=>$valid) {
        $s=abilityPacket('1st',$type,false)[0]['source_dict']['entries'];
        $r=$past?'f7':'a7';
        $d=$past?'runs7':'n7';
        $h=$past?'hits7':'num7';
        $prefix=$past?'past_':'';
        if (!$past) {
            $s=sample37('1st','complete')[0]['source_dict']['entries'];
            $s[$h]=['f'=>"top{$event}_count",'v'=>5]+$s[$d];
            $s[$r]=['f'=>"top{$event}_rate",'v'=>0.5,'source_kind'=>'DERIVED','p'=>[$h,$d]]+$s[$r];
            foreach ([$h,$r,$d] as $id) $s[$id]['d']='group7';
        }
        if ($name==='率の写しで母数超過') $s[$h]['v']=11;
        if ($name==='率の写しで分子逆転') {
            $other=8-$event;
            $s['other']=['f'=>$prefix."top{$other}_count",'v'=>$event===3?2:8]+$s[$h];
            $s[$r]['p'][]='other';
        }
        if (in_array($name,['率の写しで別の率と競合','写した母数で競合','元と写しで同数','別の母数'],true)) {
            $s['altDen']=$s[$d];
            if ($name!=='別の母数') {
                $s['denCopy']=['source_kind'=>'DERIVED','p'=>[$d]]+$s[$d];
                $s['altDen']=['p'=>['denCopy']]+$s['denCopy'];
            }
            $s['altNum']=['v'=>$name==='元と写しで同数'?5:4]+$s[$h];
            $s['alt']=['v'=>$s['altNum']['v']/10,'p'=>['altNum',$name==='率の写しで別の率と競合'?$d:'altDen']]+$s[$r];
        }
        if (str_starts_with($name,'率の写し')) {
            $s['original']=$s[$r];
            $s['copy']=['p'=>['original']]+$s[$r];
            $s[$r]['p']=['copy'];
        }
        foreach ($past?['H1','V2欠測']:['類似確認','H4欠測','V5'] as $path)
            check46(($past?'過去':'類似')."$type $name",$s,$path,$valid);
    }
}
foreach ($errors as $why=>$count) echo "$why $count 件\n";
$bad=array_sum($errors);
echo "過去走と集計の写し 判定 $n 不一致 $bad\n";
exit((int)($bad!==0 || $n!==648));
