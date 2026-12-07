<?php
namespace App\Http\Controllers\Api;
$suite = $argv[1];
require $suite . '/tests/gap.php';

$base = $cases[1068];
$ref9 = 'g1_7_win_ratio_9';
$reference = ['source_ref'=>$ref9,'value'=>$base['input']['source_registry'][$ref9]['value']];
$nine = $base['row']['evidence'][0];
$nine['source_refs'] = [$ref9]; $nine['facts'] = [$reference]; $nine['evidence_id'] = 'test9';
$nine['observation'] = '9分前の単勝断層を確認。';
$nine['interpretation'] = '当馬は単勝断層の上側です。';
$base['row']['evidence'][] = $nine;
$base['row']['family_review']['gap']['source_refs'][] = $ref9;
$base['row']['family_review']['gap']['evidence_ids'][] = 'test9';
$casesToTry = [
    ['independent_nine_after_adverse_six','adverse6',0,true],
    ['independent_nine_before_adverse_six','reorder',0,true],
    ['both_adverse','adverse_all',0,false],
    ['unused_nine','uncited',0,false],
    ['accepted_nine_but_newer_response','adverse6',1,false],
    ['accepted_nine_but_other_band','other_band',0,false],
];
foreach ($casesToTry as [$label,$change,$revision,$expected]) {
    $case=$base;
    $case['row']['evidence'][0]['interpretation']='当馬は断層の下側にいます。';
    $last = array_key_last($case['row']['evidence']);
    if ($change === 'adverse_all') { $case['row']['evidence'][$last]['interpretation']='当馬は断層の下側にいます。'; }
    if ($change === 'reorder') { $case['row']['evidence']=array_reverse($case['row']['evidence']); }
    if ($change === 'uncited') { $case['row']['family_review']['gap']['evidence_ids']=['e1_gap']; }
    if ($change === 'other_band') { $case['rank_source']['2nd']['A']='NONE'; }
    $actual=renderGap($case,$revision);
    $shown=str_contains($actual['reason'],'オッズの断層');
    if ($shown !== $expected || $actual['num'] !== 1) { throw new \RuntimeException($label); }
    echo json_encode(['case'=>$label,'gap'=>$shown,'official_horse'=>$actual['num']],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),PHP_EOL;
}
