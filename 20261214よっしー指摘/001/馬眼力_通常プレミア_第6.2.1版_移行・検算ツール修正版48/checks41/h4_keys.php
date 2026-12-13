<?php
declare(strict_types=1);
// php h4_keys.php 展開先   （詳細のJSONは H4_JSON=1 を指定）
// checks40 の例で、5資料の共通依存キーだけを置き換える。各役の凍結入力は採点の違いによらず同一。
use App\Support\Baganriki\Bands621 as B;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require $argv[1].'/checks40/h4_matrix.php';

function answers40(string $role, string $case, string $key, int $three): array {
    [$f,$a,$r]=packet($role,7,$case);
    $refs=['a7','b7','n7','count3','count5'];
    if ($role==='1st') {
        $s=&$f['source_dict']['entries'];
        foreach ($refs as $id) $s[$id]['d']=$key;
        $s['count3']['v']=$three;
        $s['a7']['v']=$three/10;
        unset($s);
    } else {
        $columns=array_flip($f['source_table']['columns']);
        foreach ($f['source_table']['rows'] as &$row) {
            $id=$row[$columns['source_ref']];
            if (in_array($id,$refs,true)) $row[$columns['dependency_key']]=$key;
            if ($id==='a7') $row[$columns['value']]=$three/10;
            if ($id==='count3') $row[$columns['value']]=$three;
        }
        unset($row);
    }
    $h=&$a['horses'][6];
    $why=$case==='両率あり・採点済'?"10件中3着内{$three}件、5着内2件":($three>2?'同一標本で実測件数が逆転しているため保留':'母数の確認ができず保留');
    $h['score_evidence']['H4']['reason']=$h['family_review']['similar_value']['reason']=$why;
    $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
    return [$f,$a,$r];
}
$json=getenv('H4_JSON')==='1';
$bad=$all=0;
if (!$json) echo "共通キー\t3着内/5着内/母数\t回答\t期待\t1st通常\t1st復旧\t2nd通常\t2nd復旧\t統合例\t不一致数\n";
foreach (['sample7','n7','a7','b7','count3','count5'] as $key) {
    foreach ([0,4] as $three) {
        $same=null;
        foreach (['両率あり・採点済','両率あり・引用','両率あり・未引用'] as $case) {
            $one=answers40('1st',$case,$key,$three);
            $two=answers40('2nd',$case,$key,$three);
            if ($same!==null && $same!==[$one[0],$two[0]]) throw new RuntimeException('凍結入力が変化');
            $same=[$one[0],$two[0]];
            B::checkFrozenPair($one[0],$two[0],true);
            $want=($case==='両率あり・採点済')===($three<=2);
            $status=[];
            $wrong=0;
            foreach ([$one,$two] as [$f,$a,$r]) {
                foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
                    try { B::$method($f,$answer,true); $actual='受理'; }
                    catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
                    $status[]=$actual;
                    if (($actual==='受理')!==$want) ++$wrong;
                    ++$all;
                }
            }
            $bad+=$wrong;
            if ($one[1]['selection_ranks']!==$two[1]['selection_ranks']) throw new RuntimeException('両役の順位に相違');
            $result=['selection_enabled'=>true,'allocation_mode'=>'MIXED','buy_recommended'=>false,
                'public_candidates'=>$one[1]['public_candidates'],'band_order'=>$one[1]['selection_ranks'],
                'fill'=>[],'shortfalls'=>[],'actual_quota'=>$one[0]['quota']];
            $merge='未実施';
            if ($status===array_fill(0,4,'受理')) {
                B::checkMerge($one[0]['runners'],range(1,18),$result,'MIXED');
                $merge=implode(',',$result['public_candidates']);
            }
            if (!$json) {
                echo implode("\t",[$key,"$three/2/10",$case,$want?'受理':'拒否',...$status,$merge,$wrong]),"\n";
            } elseif ($three===0 && $key==='n7') {
                echo json_encode([$case,$one,$two,$status,$result,$merge],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),"\n";
            }
        }
    }
}
if (!$json) {
    echo "判定数 $all  不一致 $bad  一致 ",$all-$bad,"\n";
    exit((int)($bad>0));
}
