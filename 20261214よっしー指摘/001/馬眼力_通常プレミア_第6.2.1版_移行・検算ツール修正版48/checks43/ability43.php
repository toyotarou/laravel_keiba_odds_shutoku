<?php
declare(strict_types=1);
// php checks43/ability43.php 展開先
// 同馬の過去走と類似集計の3着内・5着内を取り違えた場合を、通常と復旧の両方で確認する。
use App\Support\Baganriki\Bands621 as Check43;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/checks42/ability.php';

function input43(array $f, array $src): array {
    if (isset($f['source_dict'])) {
        $f['source_dict']['entries'] = $src;
        return $f;
    }
    $t = &$f['source_table'];
    $t['columns'][] = 'applicable_horse_nos';
    $t['rows'] = [];
    foreach ($src as $id=>$s) {
        $line = [$id];
        foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a','formula_id','formula_version'] as $k)
            $line[] = $s[$k] ?? null;
        $line[] = $s['ah'] ?? [];
        $t['rows'][] = $line;
    }
    return $f;
}

function verify43(string $label, array $f, array $a, array $r, array $expected): void {
    global $tests43,$bad43;
    foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$out) {
        $snapshot = serialize([$f,$out]);
        try {Check43::$method($f,$out,true); $actual = 'OK';}
        catch (InvalidArgumentException $e) {$actual = $e->getMessage();}
        ++$tests43;
        if (!in_array($actual,$expected,true) || $snapshot !== serialize([$f,$out])) {
            ++$bad43;
            echo "$label {$f['ai_role']} $method 期待=",implode('/',$expected)," 実際=$actual\n";
        }
    }
}

$tests43 = $bad43 = 0;
$cases = ['正常'=>true,'時差のみ'=>true,'観測日違い'=>false,'時点違い'=>false,'本人以外の集計'=>false,
          '分子が逆の事象'=>false,'両分子あり'=>true,'両分子で逆転'=>false,'両分子で超過'=>false,
          '同じ母数を別の率から参照'=>true,'同じ母数の別の率と逆転'=>false,'別母数の独立した率'=>true,
          '一方の率だけ不正'=>true,'0件'=>true];
foreach ([3,5] as $event) foreach ($cases as $name=>$valid) foreach ([false,true] as $missing) {
    $type = $event.'着内率';
    $s = abilityPacket('1st',$type,$missing)[0]['source_dict']['entries'];
    $other = 8-$event;
    $count = $event===3 ? 7 : 3;
    switch ($name) {
        case '時差のみ': $s['hits7']['o']='2026-12-13T06:06:00.000Z'; break;
        case '観測日違い': $s['hits7']['o']='2026-12-12T15:06:00+09:00'; break;
        case '時点違い': $s['hits7']['s']=6; $s['runs7']['s']=9; break;
        case '本人以外の集計':
            $s['hits7']=['scope'=>'COHORT','ah'=>[8,9],'h'=>[]]+$s['hits7']; break;
        case '分子が逆の事象': $s['hits7']['f']="past_top{$other}_count"; break;
        case '0件': $s['hits7']['v']=$s['f7']['v']=0; break;
        case '両分子あり': case '両分子で逆転': case '両分子で超過':
            $v = $name==='両分子あり' ? $count : ($name==='両分子で逆転' ? 10-$count : 11);
            $s['hits2']=['f'=>"past_top{$other}_count",'v'=>$v]+$s['hits7'];
            $s['f7']['p'][]='hits2';
            break;
        case '同じ母数を別の率から参照': case '同じ母数の別の率と逆転': case '別母数の独立した率': case '一方の率だけ不正':
            $v = $name==='同じ母数を別の率から参照' ? $count : 10-$count;
            $den = $name==='別母数の独立した率' ? 'runs2' : 'runs7';
            if ($den==='runs2') $s[$den]=$s['runs7'];
            $s['hits2']=['f'=>"past_top{$other}_count",'v'=>$v]+$s['hits7'];
            if ($name==='一方の率だけ不正') $s['hits2']['unit']='kg';
            $s['alt7']=['f'=>"past_top{$other}_rate",'v'=>$v/10,'p'=>['hits2',$den]]+$s['f7'];
            break;
    }
    if ($event===5) $s['f7']['p']=array_reverse($s['f7']['p']);
    $pair=[];
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r]=abilityPacket($role,$type,$missing);
        $pair[]=$f=input43($f,$s);
        if ($name==='0件') {
            $a['horses'][6]['evidence'][0]['facts'][0]['value']=0;
            $a['horses'][6]['explanation']=$a['horses'][6]['evidence'][0]['observation']=
                $a['horses'][6]['score_evidence']['H1']['reason']="過去10走中{$event}着内0回";
            $r['horses'][6]=array_diff_key($a['horses'][6],['public_candidate'=>1,'nonselect_reason'=>1]);
        }
        $want=$valid ? ($missing?'BANDS621_FALSE_MISSING_V2':'OK') : 'BANDS621_SCORE_MATERIAL_H1';
        verify43("$type $name V2欠測=".(int)$missing,$f,$a,$r,[$want]);
    }
    Check43::checkFrozenPair($pair[0],$pair[1],true);
}

// 類似集計では直接の分子がない率も正当。別事象の件数で代用する場合と区別する。
foreach ([3,5] as $event) foreach (['正常','率と母数のみ','分子の取り違え','別の有効な組'] as $name)
foreach ([true,false] as $missing) {
    $s=sample37('1st','complete')[0]['source_dict']['entries'];
    $other=8-$event;
    $s['a7']['f']="top{$event}_rate";
    $s['a7']['source_kind']='DERIVED';
    $s['a7']['p']=['n7'];
    if ($name!=='率と母数のみ') {
        $num=$name==='正常'?$event:$other;
        $s['num7']=['f'=>"similar_top{$num}_count",'v'=>0]+$s['n7'];
        $s['a7']['p'][]='num7';
    }
    $refs=['a7','n7'];
    if ($name==='別の有効な組') {
        $s['ok7']=['f'=>"top{$other}_rate"]+$s['a7'];
        $refs[]='ok7';
    }
    $pair=[];
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r]=abilityPacket($role,'着順',$missing);
        [$unused,$a,$r]=sample37($role,$missing?'H4':'complete');
        $pair[]=$f=input43($f,$s);
        $row=&$a['horses'][6];
        if ($missing) $row['family_review']['similar_value']['status']='DATA_MISSING';
        $row['family_review']['similar_value']['source_refs']=$row['score_evidence']['H4']['source_refs']=$refs;
        $row['family_review']['similar_value']['reason']=$row['score_evidence']['H4']['reason']=$missing?'集計要確認':"{$event}着内率を確認";
        $r['horses'][6]=array_diff_key($row,['public_candidate'=>1,'nonselect_reason'=>1]);
        unset($row);
        $want=$name==='分子の取り違え' ? ($missing?'OK':'BANDS621_SCORE_MATERIAL_SIMILAR')
                                        : ($missing?'BANDS621_FALSE_MISSING_H4':'OK');
        verify43("類似{$event}着内 $name H4欠測=".(int)$missing,$f,$a,$r,[$want]);
    }
    Check43::checkFrozenPair($pair[0],$pair[1],true);
}
echo "過去実績と類似成績の照合 $tests43 判定 不一致 $bad43\n";
exit((int)($bad43!==0 || $tests43!==288));
