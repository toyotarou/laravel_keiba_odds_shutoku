<?php
declare(strict_types=1);
// php h4_matrix.php 修正版39の展開先
// 同じ母数に紐付く3着内率と5着内率。対象馬を1頭ずつ動かし、両役・通常と復旧で比較する。
use App\Support\Baganriki\Bands621 as Check;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require $argv[1].'/checks38/regression.php';
function packet(string $role, int $h, string $case): array {
    [$f,$a,$r] = sample37($role,'complete');
    $rows = sample37('1st','complete')[0]['source_dict']['entries'];
    $den = 'n'.$h;
    $three = 'a'.$h;
    $five = 'b'.$h;
    $rows[$den]['d']='sample'.$h;
    $rows['count3']=['f'=>'top3_count','v'=>0]+$rows[$den];
    $rows['count5']=['f'=>'top5_count','v'=>2]+$rows[$den];
    $rows[$three]=['d'=>'sample'.$h,'source_kind'=>'DERIVED','p'=>['count3',$den]]+$rows[$three];
    $rows[$five]=['f'=>'top5_rate','v'=>0.2,'p'=>['count5',$den]]+$rows[$three];
    if ($case==='3着内のみ') unset($rows[$five],$rows['count5']);
    if ($case==='5着内のみ') unset($rows[$three],$rows['count3']);
    if ($case==='資料なし') unset($rows[$three],$rows[$five],$rows['count3'],$rows['count5'],$rows[$den]);
    $refs=array_values(array_intersect([$three,$five,$den],array_keys($rows)));
    if ($case==='両率あり・未引用') $refs=[];
    $a['horses'][$h-1]['family_review']['similar_value']['source_refs']=$refs;
    $a['horses'][$h-1]['score_evidence']['H4']['source_refs']=$refs;
    $band=$a['horses'][$h-1]['band'];
    $missing=$case!=='両率あり・採点済';
    if ($missing) {
        $line=&$a['horses'][$h-1];
        $line['scores']['H4']=null;
        $line['score_status']='partial';
        $line['observed_cap']-=11;
        $line['total_score']=null;
        $line['family_review']['similar_value']['status']='DATA_MISSING';
        $line['family_review']['similar_value']['reason']=$line['score_evidence']['H4']['reason']='母数を確認できず';
        unset($line);
        if ($band!=='REF') {
            $a['selection_ranks'][$band]=$a['band_ranks'][$band];
            $a['yellow_reviews'][$band]['decision']='EVIDENCE_BASIS';
            $a['public_candidates']=[];
            foreach(['A','B','D'] as $b)
                array_push($a['public_candidates'],...array_slice($a['selection_ranks'][$b],0,$a['role_quota'][$b]));
            foreach($a['horses'] as &$row) {
                if ($row['band']!==$band) continue;
                $row['rank_basis']='EVIDENCE';
                $row['public_candidate']=in_array($row['horse_no'],$a['public_candidates'],true);
                $row['nonselect_reason']=$row['public_candidate']?null:['code'=>'BAND_QUOTA','reason'=>'枠外'];
            }
            unset($row);
        }
    } else {
        $a['horses'][$h-1]['family_review']['similar_value']['reason']='10件中3着内0件・5着内2件';
    }
    foreach($a['horses'] as $i=>$row)
        $r['horses'][$i]=array_diff_key($row,['public_candidate'=>1,'nonselect_reason'=>1]);
    if ($role==='1st') $f['source_dict']['entries']=$rows;
    else {
        $f['source_table']['columns'][]='dependency_key';
        $f['source_table']['rows']=[];
        foreach ($rows as $ref=>$row) {
            $line=[$ref];
            foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a','d'] as $key)
                $line[]=$row[$key]??null;
            $f['source_table']['rows'][]=$line;
        }
    }
    return [$f,$a,$r];
}
if (realpath($_SERVER["SCRIPT_FILENAME"] ?? "") !== __FILE__) return;
$n=$diff=0;
echo "馬番\t帯\t役\t検査\t資料\tH4\t期待\t実際\t結果\t回答の候補\tBの判定\n";
foreach (range(1,18) as $h) {
    foreach (['3着内のみ','5着内のみ','両率あり・引用','両率あり・未引用','両率あり・採点済','資料なし'] as $kind) {
        $first=packet('1st',$h,$kind);
        $second=packet('2nd',$h,$kind);
        Check::checkFrozenPair($first[0],$second[0],true);
        if ($kind==='両率あり・引用') $saved=[$first[0],$second[0]];
        if (str_starts_with($kind,'両率あり') && [$first[0],$second[0]]!==$saved)
            throw new RuntimeException('凍結入力の相違');
        $expected = in_array($kind,['両率あり・採点済','資料なし'],true)?'OK':'BANDS621_FALSE_MISSING_H4';
        foreach ([$first,$second] as [$f,$a,$r]) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
            $actual='OK';
            try { Check::$method($f,$answer,true); }
            catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
            ++$n;
            if ($actual !== $expected) ++$diff;
            $line=$a['horses'][$h-1];
            echo implode("\t",[$h,$line['band'],$f['ai_role'],$method,$kind,$line['scores']['H4']??'null',
                  $expected,$actual,$actual===$expected?'一致':'不一致',
                  $method==='checkReply'?implode(',',$a['public_candidates']):'',
                  $method==='checkReply'?$a['yellow_reviews']['B']['decision']:'']),PHP_EOL;
        }
    }
}
fwrite(STDERR,"checks=$n mismatches=$diff\n");
exit((int)($diff>0));
