<?php
declare(strict_types=1);
// php market_derived.php /path/to/rev39
// ⑦の9→6分の単勝は12→12。6分の本人SIGNALと、元の両時点を親に持つ本人の変化率を引用。
use App\Support\Baganriki\Bands621 as Check;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require $argv[1].'/checks38/regression.php';

function packet(string $role, string $kind, string $target): array {
    [$f,$a,$r] = sample37($role,'complete');
    $rows = sample37('1st','complete')[0]['source_dict']['entries'];
    $rows['pct7']=['f'=>'win_odds_change_9_6','v'=>0,'unit'=>'ratio',
       'dependency_role'=>$kind==='SIGNAL'?'SIGNAL':'CONTEXT','source_kind'=>'DERIVED',
       'p'=>$kind==='single'?['w7']:['t7','w7']]+$rows['w7'];
    $refs=($kind==='original'?['t7','w7']:['pct7','w7']);
    $row = &$a['horses'][6];
    if ($target==='market') {
        $row['family_review']['market']['source_refs']=$refs;
        $row['family_review']['market']['reason']='単勝9→6分で横ばい';
    } else {
        $row['score_evidence']['H2']['source_refs']=$refs;
        $row['score_evidence']['H2']['reason']='単勝9→6分で横ばい';
    }
    $r['horses'][6]=array_diff_key($row,['public_candidate'=>1,'nonselect_reason'=>1]);
    unset($row);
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
foreach (['original','single','SIGNAL','CONTEXT'] as $kind) foreach (['market','H2'] as $target) {
    $first=packet('1st',$kind,$target);
    $second=packet('2nd',$kind,$target);
    Check::checkFrozenPair($first[0],$second[0],true);
    $expected = $kind==='single' ? 'BANDS621_MARKET_COMPARISON' : 'OK';
    foreach ([$first,$second] as [$f,$a,$r]) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
        $actual='OK';
        try { Check::$method($f,$answer,true); }
        catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
        ++$n;
        if ($actual !== $expected) ++$diff;
        echo $f['ai_role'],' ',$method,' variant=',$kind,' target=',$target,
             ' expected=',$expected,' actual=',$actual,($actual!==$expected?' MISMATCH':''),PHP_EOL;
    }
}
echo "checks=$n mismatches=$diff",PHP_EOL;
exit((int)($diff>0));
