<?php
declare(strict_types=1);
// 1st・2nd、通常・復旧、支持なしの確認と採点の引用を独立に検査する。
use App\Support\Baganriki\Bands621 as Gap36;
if ($argc !== 2 || PHP_SAPI !== 'cli') exit(2);
ob_start();
require $argv[1].'/checks31/check_reply31.php';
ob_end_clean();
require_once __DIR__.'/../checks35/fixture35.php';
$gapCounts=$gapErrors=[];
function testGap36(string $label,array $packet,array $sources,bool $ok): void {
    global $gapCounts,$gapErrors;
    [$f,$a,$r]=$packet;
    $f['source_registry']=registry35($sources);
    Gap36::checkYellowInput($f,true);
    foreach ($a['horses'] as $i=>$row)
        $r['horses'][$i]=array_diff_key($row,['public_candidate'=>1,'nonselect_reason'=>1]);
    foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$data) {
        $before=serialize([$f,$data]);
        $actual='';
        try { Gap36::$method($f,$data,true); }
        catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
        if (serialize([$f,$data])!==$before) throw new RuntimeException('原本が変化');
        $key=$method.($ok?'_accept':'_reject');
        $gapCounts[$key]=1+($gapCounts[$key]??0);
        if ($actual!==($ok?'':'BANDS621_SCORE_MATERIAL_H3')) {
            $key=$label.'/'.($actual?:'受理');
            $gapErrors[$key]=1+($gapErrors[$key]??0);
        }
    }
}
foreach (['1st','2nd'] as $role) {
    $sources=[];
    $base=packet35($role,$sources);
    foreach (range(1,18) as $i) {
        $common=['scope'=>'HORSE','h'=>[$i],'dependency_role'=>'SIGNAL'];
        $sources['h'.$i.'_rank']=['f'=>'rank','v'=>2]+$common;
        $sources['q'.$i]=['f'=>'win_rank','v'=>$i,'s'=>6]+$common;
    }
    foreach ([6,12,16,17] as $h) {
        $w='Wg'.$h; $p='Pg'.$h; $n=$h+1; $q='q'.$h;
        $s=$sources;
        $s['other']=['h'=>[$h,1]]+$s[$p];
        $s['old']=['s'=>9]+$s[$w];
        $s['decimal']=['p'=>[],'v'=>0.86]+$s[$p];
        $s['cross']=['p'=>['ws'.$h,'ls'.$n]]+$s[$w];
        $s['weak']=['p'=>[],'v'=>1.999]+$s[$p];
        $s['missing']=['v'=>null]+$s[$p];
        $s['zero']=['v'=>0]+$s[$p];
        $s['exact']=['p'=>[],'v'=>2]+$s[$p];
        $s['text']=['v'=>'1.5']+$s[$p];
        $s['one']=['f'=>'summary','p'=>[$w]]+$s[$w];
        $s['both']=['f'=>'summary','p'=>[$p,'one']]+$s[$w];
        $s['reverse']=['h'=>[$n,$h]]+$s[$p];
        $s['parent']=['v'=>4]+$s['ls'.$n];
        $s['conflict']=['p'=>['ls'.$h,'parent']]+$s[$p];
        $s['via']=['s'=>null]+$s[$p];
        $s['unknown']=['p'=>[]]+$s['via'];
        $cases=[
            [[$p,$w],[$w,'decimal'],[$w,'weak'],[$w,'reverse'],[$w,'via'],['both']],
            [[$q],[$w],[$p],[$w,'other'],['old',$p],['cross',$p],[$w,'missing'],[$w,'zero'],
             [$w,'text'],[$w,'exact'],[$w,'conflict'],['one'],[$w,'unknown'],[$w,$w]]
        ];
        foreach (['family_review'=>'gap','score_evidence'=>'H3'] as $field=>$sub)
        foreach ($cases as $bad=>$choices) foreach ($choices as $refs) {
            $pkt=$base;
            $pkt[1]['horses'][$h-1][$field][$sub]['source_refs']=$refs;
            testGap36($field.' '.implode('/',$refs),$pkt,$s,!$bad);
        }
    }
    // 17番人気の支持あり。好走根拠のWが有効でも、加点の引用が順位だけなら停止。
    $s=$sources;
    $s['strong']=['p'=>[],'v'=>2.1]+$s['Wg17'];
    $pkt=$base;
    $row=&$pkt[1]['horses'][16];
    $row['scores']['H3']=4;
    $row['observed_sum']=$row['total_score']=24;
    $row['tier']='A';
    $row['evidence'][]=['evidence_id'=>'gap','family'=>'gap','dependency_group'=>'W17',
        'source_refs'=>['strong','ws17'],'observation'=>'6分前の単勝比2.1','interpretation'=>'上側を支持',
        'facts'=>[['source_ref'=>'strong','value'=>2.1],['source_ref'=>'ws17','value'=>22]]];
    $row['family_review']['gap']=['status'=>'SUPPORTED','reason'=>'6分前の単勝比2.1',
        'source_refs'=>['strong','ws17'],'evidence_ids'=>['gap']];
    foreach ([['strong'],['q17'],['Wg17','Pg17']] as $i=>$refs) {
        $row['score_evidence']['H3']['source_refs']=$refs;
        testGap36('加点 '.$i,$pkt,$s,$i===0);
    }
    unset($row);
    // 片方が欠測の場合はREFのH3をnullとし、他の6項目を残す。
    $pkt=$base;
    $row=&$pkt[1]['horses'][16];
    $row['scores']['H3']=$row['total_score']=null;
    $row['score_status']='partial';
    $row['observed_cap']=74;
    $row['family_review']['gap']['status']='DATA_MISSING';
    $row['family_review']['gap']['source_refs']=$row['score_evidence']['H3']['source_refs']=['Wg17'];
    unset($row,$sources['Pg17']);
    testGap36('片方が欠測',$pkt,$sources,true);
}
echo '断層の確認と採点 ',json_encode($gapCounts),' 合計 ',array_sum($gapCounts),' 不一致 ',array_sum($gapErrors),PHP_EOL;
if ($gapErrors || array_sum($gapCounts)!==656) {echo json_encode($gapErrors,JSON_UNESCAPED_UNICODE),PHP_EOL; exit(1);}
