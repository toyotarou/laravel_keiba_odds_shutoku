<?php
declare(strict_types=1);
// php gap_ancestry.php /path/to/rev39
// ⑦のW=13/12、P=2/2。Pが禁止資料に依存すると、有効なのはW未達だけなのでH3は欠測。
use App\Support\Baganriki\Bands621 as Check;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require $argv[1].'/checks38/regression.php';

function packet(string $role, string $variant, bool $missing): array {
    [$f,$a,$r] = sample37($role, $missing?'H3':'complete');
    $rows = sample37('1st','complete')[0]['source_dict']['entries'];
    if ($variant === 'absent') unset($rows['P7']);
    if (in_array($variant, ['adjusted_opi','late'],true)) {
        $rows['bad7'] = ($variant==='late'?['s'=>3]:['f'=>'adjusted_opi'])+$rows['w7'];
        $rows['P7']['p'][] = 'bad7';
    }
    if ($missing) {
        $row = &$a['horses'][6];
        $row['family_review']['gap']['source_refs']=$row['score_evidence']['H3']['source_refs']=['W7'];
        $row['family_review']['gap']['reason']=$row['score_evidence']['H3']['reason']='有効な複勝比なし';
        $r['horses'][6]=array_diff_key($row,['public_candidate'=>1,'nonselect_reason'=>1]);
        unset($row);
    }
    if ($role==='1st') $f['source_dict']['entries']=$rows;
    else {
        $f['source_table']['rows']=[];
        foreach ($rows as $ref=>$row) {
            $line=[$ref];
            foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a'] as $key)
                $line[]=$row[$key];
            $f['source_table']['rows'][]=$line;
        }
    }
    return [$f,$a,$r];
}
$n=$diff=0;
foreach (['valid','absent','adjusted_opi','late'] as $variant) foreach ([true,false] as $missing) {
    if (!$missing && $variant==='absent') continue;
    $first=packet('1st',$variant,$missing);
    $second=packet('2nd',$variant,$missing);
    Check::checkFrozenPair($first[0],$second[0],true);
    $expected = $missing ? ($variant==='valid'?'BANDS621_FALSE_MISSING_H3':'OK')
        : ['valid'=>'OK','adjusted_opi'=>'BANDS621_SOURCE_OPI','late'=>'BANDS621_SOURCE_LATE_MARKET'][$variant];
    foreach ([$first,$second] as [$f,$a,$r]) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
        $actual='OK';
        try { Check::$method($f,$answer,true); }
        catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
        ++$n;
        if ($actual !== $expected) ++$diff;
        echo $f['ai_role'],' ',$method,' P7=',$variant,' H3=',($missing?'null':'0'),
             ' expected=',$expected,' actual=',$actual,($actual!==$expected?' MISMATCH':''),PHP_EOL;
    }
}
echo "checks=$n mismatches=$diff",PHP_EOL;
exit((int)($diff>0));
