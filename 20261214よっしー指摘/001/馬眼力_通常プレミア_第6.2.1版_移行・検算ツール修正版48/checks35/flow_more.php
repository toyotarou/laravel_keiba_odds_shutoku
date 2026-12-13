<?php
declare(strict_types=1);
// php checks35/flow_more.php 展開先
// 0点も既知点。両役の通常・復旧で同一時点、派生資料の親、別経路、他馬混入を確認する。
use App\Support\Baganriki\Bands621 as F35;
if ($argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks31/check_reply31.php';
ob_end_clean();
require_once __DIR__.'/fixture35.php';
$res35=$miss35=[];
function testMaterial35($role,$method,$f,$out,$code,$label): void {
    global $res35,$miss35;
    $snapshot=serialize([$f,$out]);
    $actual='';
    try { F35::$method($f,$out,true); }
    catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
    if ($snapshot!==serialize([$f,$out])) throw new RuntimeException('原本変更');
    $name=$method.($code ? '_reject' : '_accept');
    $res35[$name]=1+($res35[$name]??0);
    if ($actual!==($code===''?'':'BANDS621_'.$code)) $miss35[]=[$role,$method,$label,$code,$actual];
}
function material35(int $h,string $field,$value,?int $slot=null,array $parents=[]): array {
    return ['f'=>$field,'v'=>$value,'s'=>$slot,'h'=>[$h],'scope'=>'HORSE','dependency_role'=>'SIGNAL','p'=>$parents];
}
$material35=[
    'win'=>material35(7,'win_odds',7.2,6),'lo'=>material35(7,'place_min',1.8,6),
    'hi'=>material35(7,'place_max',3.8,6),'lo9'=>material35(7,'place_min',1.8,9),
    'hi9'=>material35(7,'place_max',3.8,9),'win9'=>material35(7,'win_odds',7.2,9),
    'other'=>material35(8,'place_max',3.8,6),'inverted'=>material35(7,'place_max',1.4,6),
    'ability'=>material35(7,'finish',2),'opi'=>material35(7,'raw_opi',1.1,6),
    'rate'=>material35(7,'similar_top3_rate',0),'size'=>material35(7,'sample_size',13),
    'zero'=>material35(7,'sample_size',0),'comp'=>material35(7,'win_place',5.4,6,['win','lo']),
    'band'=>material35(7,'range',2.0,6,['hi','lo']),'part'=>material35(7,'partial',1.8,6,['lo']),
    'indirect'=>material35(7,'linked',2.0,6,['band']),
];
foreach(range(1,18) as $h35) {
    $material35['h'.$h35.'_rank']=material35($h35,'rank',2);
    $material35['q'.$h35]=material35($h35,'win_rank',$h35,6);
}
foreach (['1st','2nd'] as $role35) {
    [$f35,$a35,$r35]=packet35($role35,$material35);
    $sources35=['race_id'=>$f35['race_id']];
    if ($role35==='1st') $f35['source_dict']=$sources35+['entries'=>$material35];
    else {
        $sources35['columns']=['source_ref','field','value','slot_offset','horse_nos','scope','dependency_role','parents'];
        foreach (array_reverse($material35,true) as $id35=>$item35) $sources35['rows'][]=[$id35,...array_values(array_diff_key($item35,["ah"=>1]))];
        $f35['source_table']=$sources35;
    }
    F35::checkYellowInput($f35,true);
    if ($role35==='1st') $one35=$f35;
    else F35::checkFrozenPair($one35,$f35,true);
    $cases35=[
        'H5'=>[['win lo','hi win','lo9 win9','comp'],['win','lo hi','win lo9','part','win other']],
        'V2'=>[['win ability','ability lo','hi ability','ability opi'],['win','ability','ability win9','opi']],
        'V5'=>[['hi lo','hi9 lo9','size rate','band','indirect'],['lo','hi','lo hi9','lo inverted','lo other','rate zero','size','rate','part']],
    ];
    foreach ($cases35 as $key35=>$groups35) foreach ($groups35 as $invalid35=>$choices35)
    foreach ($choices35 as $choice35) foreach (['checkReply'=>$a35,'checkRecovery'=>$r35] as $method35=>$out35) {
        $out35['horses'][6]['score_evidence'][$key35]['source_refs']=explode(' ',$choice35);
        testMaterial35($role35,$method35,$f35,$out35,$invalid35?'SCORE_MATERIAL_'.$key35:'',$key35.'/'.$choice35);
    }
}
echo '既知0点での採点資料・同時点・代替経路 ',json_encode($res35),' 合計 ',array_sum($res35),' 不一致 ',count($miss35),PHP_EOL;
if ($miss35 || array_sum($res35)!==124) {echo json_encode($miss35),PHP_EOL; exit(1);}
