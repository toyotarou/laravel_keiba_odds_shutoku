<?php
declare(strict_types=1);
// php h2_raw_cancel.php 修正版40の展開先
// 9分前は18頭、6分前までに⑱が取消。⑦の9分前の単勝は取得不能だが実測人気あり。
// 6分前の⑦の人気は7位。資料によりH2の正当な欠測、誤った欠測、既知点を区別する。
// 付属の合成データと同じく、ハッシュと採点理由は簡略化。配信なし。
use App\Support\Baganriki\Bands621 as V;
if (PHP_SAPI!=='cli'||$argc!==2) exit(2);
require_once $argv[1].'/checks38/regression.php';
function makeRaw(string $role, ?int $pastRank, bool $missing): array {
    [$f,$a,$r]=sample37($role,$missing?'H2_GENUINE':'complete');
    $src=sample37('1st','complete')[0]['source_dict']['entries'];
    $f['N']=17;
    array_pop($f['runners']); array_pop($f['yellow_expected_v2']['rows']);
    array_pop($a['horses']); array_pop($r['horses']);
    $a['horses'][16]['family_review']['gap']['source_refs']=$a['horses'][16]['score_evidence']['H3']['source_refs']=['r17'];
    $r['horses'][16]=array_diff_key($a['horses'][16],['public_candidate'=>1,'nonselect_reason'=>1]);
    foreach(['W17','P17','f18','w18','p18','u18','r18','a18','n18'] as $key)unset($src[$key]);
    if($pastRank!==null)$src['past7']=['f'=>'win_rank','v'=>$pastRank,'unit'=>'rank']+$src['t7'];
    unset($src['t7']);
    $src['r7']['unit']='rank';
    if($role==='1st')$f['source_dict']['entries']=$src;
    else{
        $f['source_table']['rows']=[];
        foreach ($src as $key=>$s) {
            $row=[$key];
            foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a'] as $field) $row[]=$s[$field];
            $f['source_table']['rows'][]=$row;
        }
    }
    $h=&$a['horses'][6];
    $h['family_review']['market']['source_refs']=$h['score_evidence']['H2']['source_refs']=$missing?[]:['past7','r7'];
    $h['family_review']['market']['reason']=$h['score_evidence']['H2']['reason']=$missing?'2時点の比較資料なし':"単勝人気は9分前{$pastRank}位、6分前7位";
    $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
    unset($h);
    return [$f,$a,$r];
}
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;
$wrong=0;
foreach ([[null,true],[17,true],[18,true],[17,false],[18,false]] as [$pastRank,$missing]) {
    $pair=[];
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r]=makeRaw($role,$pastRank,$missing);
        $pair[]=$f;
        foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $m=>$reply) {
            try { V::$m($f,$reply,true); $got='受理'; }
            catch (InvalidArgumentException $e) { $got=$e->getMessage(); }
            $expected=$missing && $pastRank!==null?'BANDS621_FALSE_MISSING_H2':'受理';
            $wrong+=(int)($got!==$expected);
            echo "$role $m 9分前実測人気=".($pastRank??'なし')." H2=".($missing?'欠測':'既知')." 期待=$expected 実際=$got".PHP_EOL;
        }
    }
    V::checkFrozenPair($pair[0],$pair[1],true);
}
echo "回答の不一致 $wrong / 20、凍結入力の照合5組はすべて通過".PHP_EOL;
exit($wrong?1:0);
