<?php
declare(strict_types=1);
// php checks38/missing_extra.php .  参考馬も全頭採点し、引用を空にした誤欠測を見逃さない。
use App\Support\Baganriki\Bands621 as Missing38;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once __DIR__.'/regression.php';

function markMissing38(array &$row, string $key, array $refs, string $reason): void
{
    $caps = ['H1'=>26,'H2'=>17,'H3'=>12,'H4'=>11,'H5'=>6,'V2'=>10,'V5'=>4];
    $family = ['H1'=>'ability','H2'=>'market','H3'=>'gap','H4'=>'similar_value','H5'=>'win_place'];
    $row['observed_sum'] -= $row['scores'][$key];
    $row['observed_cap'] -= $caps[$key];
    $row['scores'][$key] = $row['total_score'] = null;
    $row['score_status'] = 'partial';
    $row['score_evidence'][$key] = ['source_refs'=>$refs, 'reason'=>$reason];
    if (isset($family[$key])) {
        $row['family_review'][$family[$key]] = ['status'=>'DATA_MISSING','evidence_ids'=>[]]
            + $row['score_evidence'][$key];
    }
}

function missingCase38(string $role, string $key, bool $genuine): array
{
    [$f,$a,$r] = sample37($role,'complete');
    $row = &$a['horses'][16]; // 17番人気。参考馬のため候補と順位は元のまま。
    $drop = [];
    if ($key === 'H1') {
        // 能力資料の欠測時はV2も採点不可。単勝だけは残す。
        if ($genuine) $drop[] = 'f17';
        markMissing38($row,'H1',$genuine?[]:['f17'],'能力資料なし');
        markMissing38($row,'V2',$genuine?['w17']:['f17','w17'],'能力資料なし');
        $row['tier'] = $row['eligibility'] = 'UNVERIFIED';
        $row['evidence'] = [];
        $row['explanation'] = '能力資料なし';
    } elseif ($key === 'V5') {
        // 正の母数がなくても、本人の複勝両端がそろえばV5を評価できる。
        $drop[] = 'n17';
        if ($genuine) $drop[] = 'u17';
        markMissing38($row,'H4',['a17'],'母数なし');
        markMissing38($row,'V5',$genuine?['p17']:['p17','u17'],'母数と複勝上限なし');
    } elseif (!$genuine) {
        markMissing38($row,$key,[],'資料なし');
    } elseif ($key === 'H2') {
        $drop[] = 't17';
        markMissing38($row,$key,['w17'],'単勝は6分前のみ');
    } elseif ($key === 'H3') {
        $drop[] = 'P17';
        markMissing38($row,$key,['W17'],'単勝比は未達、複勝比の登録なし');
    } elseif ($key === 'H4') {
        $drop[] = 'n17';
        markMissing38($row,$key,['a17'],'母数なし');
    } else {
        // H5・V2の対照は18番人気を使い、欠けた価格に依存する17番人気のPAIRも除く。
        $last = &$a['horses'][17];
        $drop = ['p18','u18','P17'];
        $last['score_evidence']['V5'] = ['source_refs'=>['a18','n18'],'reason'=>'類似成績の母数を確認'];
        if ($key === 'V2') {
            array_push($drop,'w18','W17');
            markMissing38($row,'H3',[],'ペアの登録なし');
            markMissing38($last,'H2',['t18'],'単勝は9分前のみ');
            markMissing38($last,'V2',['f18'],'6分前の価格なし');
            markMissing38($last,'H5',['t18'],'複勝なし');
        } else {
            markMissing38($row,'H3',['W17'],'単勝比は未達、複勝比の登録なし');
            markMissing38($last,'H5',['w18'],'複勝なし');
        }
        unset($last);
    }
    unset($row);
    if ($role === '1st') {
        foreach ($drop as $ref) unset($f['source_dict']['entries'][$ref]);
    } else {
        $f['source_table']['rows'] = array_values(array_filter($f['source_table']['rows'],
            static fn(array $line): bool => !in_array($line[0],$drop,true)));
    }
    foreach ([16,17] as $i) {
        $r['horses'][$i] = array_diff_key($a['horses'][$i],['public_candidate'=>1,'nonselect_reason'=>1]);
    }
    return [$f,$a,$r];
}

$counts = ['誤欠測'=>0,'正当欠測'=>0];
$failures = 0;
foreach (['H1','H2','H3','H4','H5','V2','V5'] as $key) foreach ([false,true] as $genuine) {
    $label = $genuine ? '正当欠測' : '誤欠測';
    $expected = $genuine ? '' : 'BANDS621_FALSE_MISSING_'.$key;
    $one = missingCase38('1st',$key,$genuine);
    $two = missingCase38('2nd',$key,$genuine);
    Missing38::checkFrozenPair($one[0],$two[0],true);
    foreach ([$one,$two] as [$f,$a,$r]) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
        $before = serialize([$f,$answer]);
        $actual = '';
        try { Missing38::$method($f,$answer,true); }
        catch (InvalidArgumentException $e) { $actual = $e->getMessage(); }
        if ($before !== serialize([$f,$answer])) throw new RuntimeException('検査で入力または回答が変化');
        ++$counts[$label];
        if ($actual !== $expected) {
            echo $label,' ',$key,' ',$f['ai_role'],' ',$method,' 期待=',($expected?:'受理'),' 実際=',($actual?:'受理'),PHP_EOL;
            ++$failures;
        }
    }
}
echo '参考馬の欠測と引用 ',json_encode($counts,JSON_UNESCAPED_UNICODE),' 不一致 ',$failures,PHP_EOL;
exit($failures || $counts !== ['誤欠測'=>28,'正当欠測'=>28] ? 1 : 0);
