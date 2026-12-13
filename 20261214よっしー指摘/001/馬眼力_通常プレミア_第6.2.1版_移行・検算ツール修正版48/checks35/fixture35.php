<?php
declare(strict_types=1);
// 旧版の18頭用の試験では0点の採点資料をすべて固定人気の例で代用していた。
// 運用検査では0点も既知点なので、採点ごとに実際に比較できる合成出典を付ける。
// 検査の対象となる引用は呼出側がこの初期化の後で設定する。
function packet35(string $role, array &$records, string $state='CONFIRMED', string $mode='MIXED'): array {
    [$f,$a,$r] = packetReply31($role,$state,$mode);
    foreach ($a['horses'] as $i=>$row) {
        $h = $row['horse_no'];
        foreach ([['w','win_odds',5+$h,6], ['t','win_odds',5+$h,9], ['l','place_min',2,6],
                  ['u','place_max',3,6], ['z','finish',2,null], ['rt','top3_rate',0,null],
                  ['n','sample_size',10,null]] as [$id,$field,$v,$slot]) {
            $records[$id.'s'.$h]=['f'=>$field,'v'=>$v,'s'=>$slot,'h'=>[$h],'scope'=>'HORSE',
                'dependency_role'=>'SIGNAL','p'=>[],'ah'=>[]];
        }
        foreach (['H2'=>['t','w'],'H4'=>['rt','n'],'H5'=>['w','l'],
                  'V2'=>['z','w'],'V5'=>['l','u']] as $field=>$letters) {
            $refs = array_map(fn($k)=>$k.'s'.$h,$letters);
            $row['score_evidence'][$field]['source_refs']=$refs;
            $family=['H2'=>'market','H4'=>'similar_value','H5'=>'win_place'][$field] ?? null;
            if ($family) $row['family_review'][$family]['source_refs']=$refs;
        }
        // 修正版36。最下位以外のNO_SUPPORTの0点には、直下の馬とのW・Pを両方そろえる。
        if ($h < 18) {
            $next = $h + 1;
            foreach (['W'=>'ws','P'=>'ls'] as $type=>$prefix) {
                $records[$type.'g'.$h]=['f'=>$type,'v'=>$type==='W'?(5+$next)/(5+$h):1,
                    's'=>6,'h'=>[$h,$next],'scope'=>'PAIR','dependency_role'=>'CONTEXT',
                    'p'=>[$prefix.$h,$prefix.$next],'ah'=>[]];
            }
            $row['family_review']['gap']['source_refs']=$row['score_evidence']['H3']['source_refs']
                =['Wg'.$h,'Pg'.$h];
        }
        $a['horses'][$i]=$row;
        $r['horses'][$i]=array_diff_key($row,['public_candidate'=>1,'nonselect_reason'=>1]);
    }
    return [$f,$a,$r];
}

function registry35(array $records): array {
    $names=['f'=>'field','v'=>'value','h'=>'horse_nos','ah'=>'applicable_horse_nos','s'=>'slot_offset','p'=>'parents'];
    $result=[];
    foreach ($records as $ref=>$entry) {
        foreach ($entry as $key=>$v) $result[$ref][$names[$key]??$key]=$v;
    }
    return $result;
}
