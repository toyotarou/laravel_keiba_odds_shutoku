<?php
declare(strict_types=1);
// 既知の有効な資料に、禁止資料や異なる系統のSIGNALを加えた場合も通常・復旧で照合する。
use App\Support\Baganriki\Bands621 as Proof37;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks34/check_evidence34.php';
ob_end_clean();
require_once __DIR__.'/../checks35/fixture35.php';

$counts37=$errors37=[];
function probe37(string $case, array $packet, array $sources, string $code=''): void {
    global $counts37,$errors37;
    [$f,$a,$r]=wireEvidence34($packet,$sources);
    Proof37::checkYellowInput($f,true);
    foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
        $snapshot=serialize([$f,$answer]);
        $actual='';
        try { Proof37::$method($f,$answer,true); }
        catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
        if (serialize([$f,$answer])!==$snapshot) throw new RuntimeException('検査で原本が変化');
        $label=$method.($code===''?'_accept':'_reject');
        $counts37[$label]=($counts37[$label]??0)+1;
        if ($actual!==($code===''?'':'BANDS621_'.$code)) {
            $issue=$case.'/'.$code.'/'.($actual?:'受理');
            $errors37[$issue]=($errors37[$issue]??0)+1;
        }
    }
}
foreach (['1st','2nd'] as $role37) {
    $src37=$records34;
    $base37=packet35($role37,$src37);
    $context37=['dependency_role'=>'CONTEXT'];
    $src37['opi']=source33([7],1.1,'raw_opi',6);
    $src37['ctxOpi']=$context37+['p'=>['ws7']]+$src37['opi'];
    $src37['bad']=source33([7],1.2,'adjusted_opi',6);
    $src37['bad2']=source33([7],1.2,'corrected_opi',6);
    $src37['derived']=['p'=>['bad']]+source33([7],3.6,'price_score',6);
    $src37['indirect']=['p'=>['derived','ws7']]+source33([7],2.0,'summary');
    $src37['clean']=['p'=>['ls7','ws7']]+source33([7],10,'win_place');
    foreach (['ws7','ls7','rts7','ns7','zs7'] as $id37) $src37['c'.$id37]=$context37+$src37[$id37];
    // 禁止指標は登録のみなら影響しない。どの欄でも既知の補正値やその派生値を使えない。
    probe37('未引用',$base37,$src37);
    foreach (['bad','bad2','derived','indirect'] as $id37) {
        foreach (['H1','H2','H3','H4','H5','V2','V5'] as $key37) {
            $pkt37=$base37;
            $pkt37[1]['horses'][6]['score_evidence'][$key37]['source_refs'][]=$id37;
            probe37('採点 '.$key37.' '.$id37,$pkt37,$src37,'SOURCE_OPI');
        }
        foreach (['ability','market','gap','win_place','similar_value'] as $key37) {
            $pkt37=$base37;
            $pkt37[1]['horses'][6]['family_review'][$key37]['source_refs'][]=$id37;
            probe37('確認 '.$key37.' '.$id37,$pkt37,$src37,'SOURCE_OPI');
        }
        $pkt37=$base37;
        $pkt37[1]['horses'][6]['counterevidence'][]=['source_refs'=>[$id37],'reason'=>'検算'];
        probe37('反証 '.$id37,$pkt37,$src37,'SOURCE_OPI');
        $pkt37=addClaim33($base37,7,'similar_value',array_intersect_key($src37,array_flip([$id37,'rts7','ns7'])));
        probe37('根拠 '.$id37,$pkt37,$src37,'SOURCE_OPI');
    }
    foreach (['H1','H2','H3','H4','H5','V2','V5'] as $key37) {
        $pkt37=$base37;
        $pkt37[1]['horses'][6]['score_evidence'][$key37]['source_refs'][]='opi';
        probe37('未補正 '.$key37,$pkt37,$src37,$key37==='V2'?'':'SOURCE_OPI');
    }
    // 欠測の記録は残せる。参照先が禁止資料なら、欠測でも採用しない。
    $few37=$src37;
    unset($few37['ns17']);
    $few37['bad17']=source33([17],1.1,'adjusted_opi',6);
    $few37['indirect17']=['p'=>['bad17']]+source33([17],0.7,'summary',6);
    foreach (['score_evidence'=>'H4','family_review'=>'similar_value'] as $where37=>$key37) {
        foreach (['rts17','bad17','indirect17'] as $i37=>$id37) {
            $pkt37=$base37;
            $row37=&$pkt37[1]['horses'][16];
            $row37['scores']['H4']=$row37['total_score']=null;
            $row37['score_status']='partial';
            $row37['observed_cap']=75;
            $row37['score_evidence']['H4']=['source_refs'=>['rts17'],'reason'=>'母数欠測'];
            $row37['family_review']['similar_value']=['status'=>'DATA_MISSING','evidence_ids'=>[],
                'source_refs'=>['rts17'],'reason'=>'母数欠測'];
            $row37[$where37][$key37]['source_refs']=[$id37];
            unset($row37);
            probe37('欠測 '.$key37.' '.$id37,$pkt37,$few37,$i37?'SOURCE_OPI':'');
        }
    }
    // CONTEXTだけの資料で採点できても、異なる目的のSIGNALでは肯定を裏付けられない。
    $groups37=[
        'similar_value'=>[['rts7 cns7','crts7 ns7','opi','ctxOpi ws7'],
            ['crts7 cns7 zs7','crts7 cns7 q7','crts7 cns7 ws7','ctxOpi zs7','ctxOpi ts7','ctxOpi q7','ctxOpi ls7']],
        'win_place'=>[['ws7 cls7','cws7 ls7','clean'],['cws7 cls7 q7','cws7 cls7 zs7','cws7 cls7 ts7']],
    ];
    foreach ($groups37 as $key37=>$sets37) foreach ($sets37 as $bad37=>$choices37) foreach ($choices37 as $choice37) {
        $sel37=array_intersect_key($src37,array_flip(explode(' ',$choice37)));
        $pkt37=addClaim33($base37,7,$key37,$sel37);
        probe37('根拠 '.$key37.' '.$choice37,$pkt37,$src37,$bad37?'SOURCE_SIGNAL':'');
    }
    foreach (['zs7','czs7 q7','czs7 ws7'] as $i37=>$choice37) {
        $pkt37=$base37;
        $entry37=&$pkt37[1]['horses'][6]['evidence'][0];
        $entry37['source_refs']=$pkt37[1]['horses'][6]['family_review']['ability']['source_refs']=explode(' ',$choice37);
        $entry37['facts']=[];
        foreach ($entry37['source_refs'] as $ref37) $entry37['facts'][]=['source_ref'=>$ref37,'value'=>$src37[$ref37]['v']];
        unset($entry37);
        probe37('能力 '.$choice37,$pkt37,$src37,$i37?'SOURCE_SIGNAL':'');
    }
    // 実測母数の単位が明示されている例。正の母数で実測0％は有効。
    foreach (['count','races','kg','m','sec','SECONDS','順位','着','人気','Ratio'] as $i37=>$unit37) {
        $one37=$src37;
        $one37['extraCount']=['unit'=>$unit37]+$one37['ns7'];
        foreach (['H4','V5','similar_value'] as $key37) {
            $pkt37=$base37;
            $group37=$key37==='similar_value'?'family_review':'score_evidence';
            $pkt37[1]['horses'][6][$group37][$key37]['source_refs']=['rts7','extraCount'];
            $error37='SCORE_MATERIAL_'.($key37==='similar_value'?'SIMILAR':$key37);
            probe37('母数 '.$key37.' '.$unit37,$pkt37,$one37,$i37>=2?$error37:'');
        }
    }
}
echo '出典の用途・支持・母数 ',json_encode($counts37),' 合計 ',array_sum($counts37),' 不一致 ',array_sum($errors37),PHP_EOL;
if ($errors37 || array_sum($counts37)!==480) {echo json_encode($errors37,JSON_UNESCAPED_UNICODE),PHP_EOL;exit(1);}
