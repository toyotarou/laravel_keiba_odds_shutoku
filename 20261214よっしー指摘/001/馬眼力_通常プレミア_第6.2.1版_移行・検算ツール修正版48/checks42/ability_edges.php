<?php
declare(strict_types=1);
// php checks42/ability_edges.php .  率・百分率、親の矛盾、実際に6分前の価格がない参考馬の対照。
use App\Support\Baganriki\Bands621 as Guard42;
require_once __DIR__.'/ability.php';
function change42(array &$f, string $ref, array $fields): void {
    if (isset($f['source_dict'])) {
        $f['source_dict']['entries'][$ref]=$fields+$f['source_dict']['entries'][$ref];
        return;
    }
    foreach ($f['source_table']['rows'] as &$row) if ($row[0]===$ref) {
        foreach ($fields as $k=>$value) {
            $i=array_search(["v"=>"value","p"=>"parents","h"=>"horse_nos"][$k]??$k,$f['source_table']['columns'],true);
            if ($i===false) throw new LogicException($k);
            $row[$i]=$value;
        }
        return;
    }
    throw new LogicException($ref);
}
$cases=[
    '正常'=>[true,[]],
    '単位の表記'=>[true,['f7'=>['unit'=>" RATE　"],'w7'=>['unit'=>"　ODDS\t"],'hits7'=>['unit'=>' 件 ']]],
    '百分率'=>[true,['f7'=>['unit'=>'Percent','v'=>50]]],
    '親の順番'=>[true,['f7'=>['p'=>['runs7','hits7']]]],
    '母数0'=>[false,['runs7'=>['v'=>0]]],
    '分子超過'=>[false,['hits7'=>['v'=>11]]],
    '負の分子'=>[false,['hits7'=>['v'=>-1]]],
    '別馬'=>[false,['hits7'=>['h'=>[8]]]],
    '母数の単位'=>[false,['runs7'=>['unit'=>'kg']]],
    '分子の単位'=>[false,['hits7'=>['unit'=>' 秒 ']]],
    '率の単位'=>[false,['f7'=>['unit'=>'kg']]],
];
$counts=['採点受理'=>0,'誤欠測拒否'=>0,'不正資料拒否'=>0,'正当欠測受理'=>0];
$bad=0;
foreach (['3着内率','5着内率'] as $type) foreach ($cases as $name=>[$ok,$changes])
foreach ([true,false] as $missing) foreach (['1st','2nd'] as $role) {
    [$f,$a,$r]=abilityPacket($role,$type,$missing);
    foreach ($changes as $ref=>$fields) change42($f,$ref,$fields);
    foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$reply) {
        if ($name==='百分率') $reply['horses'][6]['evidence'][0]['facts'][0]['value']=50;
        $before=serialize([$f,$reply]);
        try {Guard42::$method($f,$reply,true);$actual='';}
        catch (InvalidArgumentException $e) {$actual=$e->getMessage();}
        $pass=$ok ? $actual===($missing?'BANDS621_FALSE_MISSING_V2':'') : $actual!=='' && $actual!=='BANDS621_FALSE_MISSING_V2';
        if (!$pass || $before!==serialize([$f,$reply])) {
            echo "$name $type $role $method missing=".(int)$missing." actual=$actual\n"; ++$bad;
        }
        ++$counts[!$ok?'不正資料拒否':($missing?'誤欠測拒否':'採点受理')];
    }
}
// 参考馬の過去成績は判明、6分前の価格だけは未収集。H1を採点し、V2の欠測を維持する。
function absent42(array &$row, string $field, array $refs, string $why): void {
    $row['observed_sum']-=$row['scores'][$field];
    $row['observed_cap']-=['H2'=>17,'H3'=>12,'H5'=>6,'V2'=>10][$field];
    $row['scores'][$field]=$row['total_score']=null;
    $row['score_status']='partial';
    $row['score_evidence'][$field]=['source_refs'=>$refs,'reason'=>$why];
    if ($field!=='V2') {
        $family=['H2'=>'market','H3'=>'gap','H5'=>'win_place'][$field];
        $row['family_review'][$family]=['status'=>'DATA_MISSING','evidence_ids'=>[]]+$row['score_evidence'][$field];
    }
}
foreach (['3着内率','5着内率'] as $type) foreach (['1st','2nd'] as $role) {
    [$f,$a,$r]=abilityPacket($role,$type,false);
    $src=abilityPacket('1st',$type,false)[0]['source_dict']['entries'];
    foreach (['p18','u18','P17','w18','W17'] as $k) unset($src[$k]);
    foreach (['hits','runs','f'] as $k) $src[$k.'18']=['h'=>[18]]+$src[$k.'7'];
    $src['f18']['p']=['hits18','runs18'];
    if ($role==='1st') $f['source_dict']['entries']=$src;
    else {
        $f['source_table']['rows']=[];
        foreach ($src as $id=>$s) {
            $line=[$id];
            foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a','formula_id','formula_version'] as $k) $line[]=$s[$k]??null;
            $f['source_table']['rows'][]=$line;
        }
    }
    $h=&$a['horses'][17];
    $h['evidence'][0]['facts'][0]['value']=0.5;
    $h['score_evidence']['H1']['reason']=$h['explanation']=$h['evidence'][0]['observation']=$a['horses'][6]['explanation'];
    $h['score_evidence']['V5']=['source_refs'=>['a18','n18'],'reason'=>'類似成績の母数を確認'];
    absent42($a['horses'][16],'H3',[],'ペアの登録なし');
    absent42($h,'H2',['t18'],'単勝は9分前のみ');
    absent42($h,'V2',['f18'],'6分前の価格なし');
    absent42($h,'H5',['t18'],'複勝なし');
    unset($h);
    foreach ([16,17] as $i) $r['horses'][$i]=array_diff_key($a['horses'][$i],['public_candidate'=>1,'nonselect_reason'=>1]);
    foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$reply) {
        try {Guard42::$method($f,$reply,true);}
        catch (InvalidArgumentException $e) {echo "$type $role $method 価格欠測 ".$e->getMessage()."\n";++$bad;}
        ++$counts['正当欠測受理'];
    }
}
echo '過去成績とV2 ',json_encode($counts,JSON_UNESCAPED_UNICODE),' 判定 ',array_sum($counts),' 不一致 ',$bad,"\n";
exit((int)($bad!==0 || array_sum($counts)!==184));
