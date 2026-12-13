<?php
declare(strict_types=1);
// php checks39/score.php 展開先　通常・復旧の集計資料を辞書、表と非圧縮の各形式で検算する。
use App\Support\Baganriki\Bands621 as Score39;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once __DIR__.'/../checks38/regression.php';
require_once __DIR__.'/../checks35/fixture35.php';

function scoreForms39(array $f, array $sources): array
{
    $plain = $f;
    unset($plain['source_table'],$plain['source_dict']);
    $registry = registry35($sources);
    foreach ($registry as $id=>$row) {
        foreach (['d'=>'dependency_key','o'=>'observed_at','a'=>'available_at'] as $abbr=>$name) {
            if (!isset($row[$abbr])) continue;
            $registry[$id][$name]=$row[$abbr];
            unset($registry[$id][$abbr]);
        }
    }
    $plain['source_registry']=$registry;
    if ($f['ai_role']==='1st') {
        $f['source_dict']['entries']=$sources;
    } else {
        $cols = [...$f['source_table']['columns'],'dependency_key','applicable_horse_nos'];
        $f['source_table']['columns']=$cols;
        $f['source_table']['rows']=[];
        foreach (array_reverse($registry,true) as $id=>$record) {
            $record+=['source_ref'=>$id,'applicable_horse_nos'=>[]];
            $f['source_table']['rows'][]=array_map(fn($k)=>$record[$k]??null,$cols);
        }
    }
    return [$f,$plain];
}

function scoreTrial39(string $case, string $which, string $error): void
{
    global $counts39,$failed39;
    $src=sample37('1st','complete')[0]['source_dict']['entries'];
    $src['rate7']=['d'=>'対象7']+$src['a7'];
    $src['size7']=['d'=>'対象7']+$src['n7'];
    $refs=['rate7','size7'];
    if ($case==='時点違い') $src['size7']['o']='2026-12-13T06:05:59.9999999Z';
    if ($case==='時差のみ') $src['size7']['o']='2026-12-13T06:06:00.000Z';
    if ($case==='スロット違い') { $src['rate7']['s']=6; $src['size7']['s']=9; }
    if ($case==='別集計') $src['size7']['d']='別集計7';
    if ($case==='対象違い' || $case==='同一対象') {
        foreach ($refs as $id) {
            $src[$id]['scope']='COHORT';
            $src[$id]['dependency_role']='CONTEXT';
            $src[$id]['h']=[];
            $src[$id]['ah']=$id==='rate7'?[7,8]:[($case==='対象違い'?9:8),7];
        }
    }
    if (str_starts_with($case,'分子')) {
        $src['rate7']['source_kind']='DERIVED';
        $src['rate7']['p']=['wins7'];
        $src['wins7']=['f'=>'top3_count','v'=>match($case){
            '分子過大'=>11,'分子負'=>-1,'分子小数'=>0.5,default=>0
        }]+$src['size7'];
        if ($case==='分子のみ') $refs=['rate7'];
        if ($case==='分子あり母数0') $src['size7']['v']=0;
    }
    if ($case==='別集計と有効組') {
        $src['size7']['d']='別集計7';
        $src['extra7']=['d'=>'対象7']+$src['n7'];
        $refs[]='extra7';
    }
    if ($case==='別集計と複勝幅') {
        $src['size7']['d']='別集計7';
        array_push($refs,'p7','u7');
    }
    if ($case==='補正OPI依存' || $case==='締切後依存') {
        $src['rate7']['source_kind']='DERIVED';
        $src['rate7']['p']=['parent7'];
        $src['parent7']=['source_kind'=>'DERIVED','p'=>['input7'],'f'=>'summary']+$src['size7'];
        $src['input7']=($case==='補正OPI依存'?['f'=>'adjusted_opi']:['s'=>3])+$src['w7'];
    }
    if ($which==='欠測') {
        unset($src['a7'],$src['n7']);
        $refs=[];
        if ($case==='別の母数あり' || $case==='同一集計で母数不明')
            $src['other7']=['d'=>$case==='別の母数あり'?'他の集計7':'対象7','v'=>20]+$src['size7'];
        if ($case==='別の率あり') $src['other7']=['d'=>'他の集計7','v'=>0.25]+$src['rate7'];
    }
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r]=sample37($role,$which==='欠測'?'H4':'complete');
        $h=&$a['horses'][6];
        if ($which==='欠測') {
            $h['family_review']['similar_value']=['status'=>'DATA_MISSING','evidence_ids'=>[],
                'source_refs'=>[],'reason'=>'集計資料なし'];
            $h['score_evidence']['H4']['source_refs']=[];
        } elseif ($which==='SIMILAR') $h['family_review']['similar_value']['source_refs']=$refs;
        else $h['score_evidence'][$which]['source_refs']=$refs;
        $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
        unset($h);
        $forms=scoreForms39($f,$src);
        if ($role==='1st') $first=$forms[0];
        else Score39::checkFrozenPair($first,$forms[0],true);
        foreach ($forms as $i=>$packet) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
            $before=serialize([$packet,$answer]);
            $actual='';
            try { Score39::$method($packet,$answer,true); }
            catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
            if ($before!==serialize([$packet,$answer])) throw new RuntimeException('原本が変更されました');
            ++$counts39[$error?'拒否':'受理'];
            if ($actual!==($error?'BANDS621_'.$error:'')) {
                ++$failed39;
                echo "$role 表現$i $method $which $case 期待=",($error?:'受理'),' 実際=',($actual?:'受理'),PHP_EOL;
            }
        }
    }
}

$counts39=['受理'=>0,'拒否'=>0];
$failed39=0;
foreach (['SIMILAR','H4','V5'] as $which) {
    foreach (['時差のみ','同一対象','分子0','別集計と有効組'] as $case) scoreTrial39($case,$which,'');
    foreach (['時点違い','スロット違い','別集計','対象違い','分子のみ','分子あり母数0','分子過大','分子負','分子小数'] as $case)
        scoreTrial39($case,$which,'SCORE_MATERIAL_'.$which);
}
scoreTrial39('別集計と複勝幅','V5','');
scoreTrial39('補正OPI依存','H4','SOURCE_OPI');
scoreTrial39('締切後依存','H4','SOURCE_LATE_MARKET');
foreach (['分子過大','分子負','分子小数','分子あり母数0','対象違い','別集計','同一集計で母数不明','補正OPI依存','締切後依存'] as $case)
    scoreTrial39($case,'欠測','');
foreach (['別の母数あり','別の率あり','分子0'] as $case) scoreTrial39($case,'欠測','FALSE_MISSING_H4');
echo '集計の組と誤欠測 ',json_encode($counts39,JSON_UNESCAPED_UNICODE),' 計 ',array_sum($counts39),
    ' 不一致 ',$failed39,PHP_EOL;
exit($failed39 || array_sum($counts39)!==432 ? 1 : 0);
