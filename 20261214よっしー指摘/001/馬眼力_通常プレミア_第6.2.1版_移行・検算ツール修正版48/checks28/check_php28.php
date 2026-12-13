<?php
declare(strict_types=1);
// php checks28/check_php28.php 展開先
// 同一馬番・役割の試験用入力。修正前の見逃しも同じ手順で集計できる。
use App\Support\Baganriki\Bands621 as B28;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
ob_start();
require $argv[1].'/checks/check_mode_copy15.php';
ob_end_clean();
$totals28 = $failed28 = [];
function probe28(string $group, string $want, string $method, array $left, array $right): void
{
    global $totals28, $failed28;
    $before = serialize([$left,$right]);
    $error = '';
    try {
        if ($method === 'checkYellowInput') {
            B28::checkYellowInput($left);
        } else {
            $out = B28::$method($left, $right);
        }
        if ($method === 'sourceDictForJson') {
            $wire = json_decode(json_encode($out, JSON_THROW_ON_ERROR),true,64,JSON_THROW_ON_ERROR);
            if ($want === '' && $wire !== $left) throw new RuntimeException('辞書の転記が変化');
        }
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
    if ($before !== serialize([$left,$right])) throw new RuntimeException('原本が変化');
    $key = $group.($want === '' ? '_valid' : '_reject');
    $totals28[$key] = 1 + ($totals28[$key] ?? 0);
    if ($error !== ($want === '' ? '' : 'BANDS621_'.$want)) {
        $k = $key.' expected '.$want.' got '.$error;
        $failed28[$k] = 1 + ($failed28[$k] ?? 0);
    }
}
function both28(string $group, string $want, array $f, array $r): void
{
    probe28($group,$want,'checkReply',$f,$r);
    $rec = array_intersect_key($r,array_flip(['horses','ai_role','race_id','snapshot_hash','schema_version','prompt_version']));
    $rec['base_ranks'] = $r['band_ranks'];
    $rec['rank_sources'] = ['A'=>null,'B'=>null,'D'=>null];
    foreach ($rec['horses'] as &$row) unset($row['public_candidate'],$row['nonselect_reason']);
    unset($row);
    probe28($group,$want,'checkRecovery',$f,$rec);
}
function choose28(array $r, string $b, string $d): array
{
    $r['yellow_reviews'][$b]['decision'] = $d;
    $order = $r['band_ranks'][$b];
    $q = $r['role_quota'][$b];
    if ($d === 'SWAP') [$order[$q-1],$order[$q]] = [$order[$q],$order[$q-1]];
    $r['selection_ranks'][$b] = $order;
    $r['public_candidates'] = [];
    foreach ($r['selection_ranks'] as $k=>$list) {
        array_push($r['public_candidates'], ...array_slice($list,0,$r['role_quota'][$k]));
    }
    foreach ($r['horses'] as &$row) {
        $pick = in_array($row['horse_no'],$r['public_candidates'],true);
        $row['public_candidate'] = $pick;
        $row['nonselect_reason'] = $pick ? null : ['code'=>$row['band'] === 'REF' ? 'REFERENCE_ONLY' : 'BAND_QUOTA'];
    }
    unset($row);
    return $r;
}
function compare28(array $f, array $r, string $b, string $expected): void
{
    foreach (['KEEP','SWAP','YELLOW_UNAVAILABLE'] as $decision) {
        probe28('yellow', $decision === $expected ? '' : 'YELLOW_DECISION_'.$b,
                'checkReply',$f,choose28($r,$b,$decision));
    }
}
$ref = 'h1_能力_6';
$entry = ['s'=>6,'v'=>null,'h'=>[1],'p'=>['0'],'ah'=>[],'d'=>9];
foreach ([3,6,9,11,'能力'] as $d) {
    probe28('source','','sourceDictForJson',['entries'=>[$ref=>['d'=>$d]+$entry]],[$ref=>'能力']);
}
foreach ([
    ['SOURCE_VALUE',[]], ['SOURCE_VALUE',['s'=>6]],
    ['SOURCE_PARENT',['p'=>["\u{3000}"]]+$entry], ['SOURCE_PARENT',['p'=>[1]]+$entry],
    ['SOURCE_LIST',['p'=>[1=>'a']]+$entry], ['SOURCE_LIST',['h'=>[1=>1]]+$entry],
    ['SOURCE_LIST',['ah'=>null]+$entry], ['SOURCE_HORSE',['h'=>[19]]+$entry],
    ['SOURCE_HORSE',['ah'=>[false]]+$entry],
    ...array_map(fn($d)=>['SOURCE_DEPENDENCY',['d'=>$d]+$entry],[4,5,7,8,12,-1,true,[]])
] as [$err,$bad]) probe28('source',$err,'sourceDictForJson',['entries'=>[$ref=>$bad]],[$ref=>'能力']);

foreach (['1st','2nd'] as $role) foreach (['CONFIRMED','PROVISIONAL','UNRESOLVED'] as $state) {
    [$f,$r] = modeFixture15($role,$state);
    $shared = ['race_id'=>'R28','schema_version'=>'baganriki-v041-r12-2-w2-score7-yellow-v2-bands621',
               'snapshot_hash'=>str_repeat('a',64)];
    $shared['prompt_version'] = $shared['schema_version'].'-20261213';
    $r += $shared;
    $f += $shared;
    both28('copy','',$f,$r);
    foreach (['schema_version'=>'v24','prompt_version'=>'v62','race_id'=>"\u{200B}",'ai_role'=>'old'] as $key=>$bad) {
        both28('copy',strtoupper($key),[$key=>$bad]+$f,[$key=>$bad]+$r);
    }
    $issue = ['horse_no'=>null,'code'=>'INPUT','reason'=>'確認用','field'=>null,'severity'=>'INFO'];
    foreach (['INFO','WARNING','ERROR'] as $sev) {
        probe28('issue','','checkReply',$f,['validation_issues'=>[['severity'=>$sev]+$issue]]+$r);
    }
    foreach (['severity'=>'ERROR ', 'field'=>1,'code'=>"\u{200B}"] as $key=>$bad) {
        probe28('issue','VALIDATION_ISSUE_'.strtoupper($key),'checkReply',$f,
                ['validation_issues'=>[[$key=>$bad]+$issue]]+$r);
    }
    foreach ([0,6,12,16] as $ix) {
        $x = $r;
        $sc = array_fill_keys(array_keys($x['horses'][$ix]['scores']), ['source_refs'=>['r'],'reason'=>'試験値']);
        $x['horses'][$ix]['score_evidence'] = $sc;
        both28('score','',$f,$x);
        foreach (array_keys($sc) as $k) {
            $bad = $x;
            $bad['horses'][$ix]['score_evidence'][$k]['extra'] = 1;
            both28('score','SCORE_EVIDENCE',$f,$bad);
        }
        $ev = ['family'=>'market','evidence_id'=>'e','dependency_group'=>'price','source_refs'=>['o12','o9','o6'],
               'facts'=>[['source_ref'=>'o6','value'=>4],['source_ref'=>'o12','value'=>8],['source_ref'=>'o9','value'=>7]],
               'observation'=>'支持加速（12→9→6分）','interpretation'=>'連続短縮を確認',
               'market_claim'=>['kind'=>'ACCELERATION','metric'=>'win_odds']];
        foreach (['win_odds','place_min','place_max',null] as $metric) {
            $entry = $ev;
            $entry['market_claim']['metric'] = $metric;
            if ($metric === null) {
                $entry['market_claim']['kind'] = 'OTHER';
                $entry['observation'] = '市場比較（支持加速を根拠にしない）';
            }
            $x['horses'][$ix]['evidence'] = [$entry];
            both28('market','',$f,$x);
            foreach ([
                ['family'=>'ability']+$entry, ['observation'=>'別の記録']+$entry,
                ['market_claim'=>['kind'=>'OTHER','metric'=>'win_odds']]+$entry,
                ['market_claim'=>['kind'=>'ACCELERATION','metric'=>'place']]+$entry,
                ['market_claim'=>['kind'=>'OTHER']]+$entry, ['market_claim'=>null]+$entry,
                array_diff_key($entry,['market_claim'=>true])
            ] as $bad) {
                $x['horses'][$ix]['evidence'] = [$bad];
                both28('market','MARKET_CLAIM',$f,$x);
            }
        }
        $x['horses'][$ix]['evidence'] = [['dependency_group'=>"\u{FEFF}"]+$ev];
        both28('market','DEPENDENCY_GROUP',$f,$x);
        array_pop($ev['source_refs']);
        array_shift($ev['facts']);
        $x['horses'][$ix]['evidence'] = [$ev];
        both28('market','MARKET_CLAIM',$f,$x);
    }
    $f['input_freeze_at'] = '2026-12-13T15:04:00+09:00';
    $y = ['race_id'=>$f['race_id'],'input_freeze_at'=>$f['input_freeze_at'],'basis'=>'PREMIUM_YELLOW_ROUTED_6M_V2',
          'method_by_band'=>array_fill_keys(['A','B','D'],'CAL_3IN_ALL_V6'),
          'valid_counts'=>['A'=>6,'B'=>6,'D'=>4],'rows'=>[]];
    foreach ($f['runners'] as $row) {
        $h = $row['horse_no'];
        $y['rows'][] = ['horse_no'=>$h,'win_rank'=>$h,'status'=>$h>16?'UNAVAILABLE':'READY',
                        'rank_x2'=>$h>16?null:2*(1+($h-1)%6)];
    }
    $f['yellow_expected_v2'] = $y;
    if (!$f['selection_enabled']) {
        probe28('yellow','','checkReply',$f,$r);
        probe28('yellow','','checkReply',['yellow_expected_v2'=>null]+$f,$r);
        continue;
    }
    $rev = $y;
    $rev['rows'] = array_reverse($y['rows']);
    probe28('yellow','','checkReply',['yellow_expected_v2'=>$rev]+$f,$r);
    foreach (['A'=>0,'B'=>6,'D'=>12] as $b=>$base) {
        $q = $r['role_quota'][$b];
        $i = $base+$q-1;
        $j = $i+1;
        $n = $y['valid_counts'][$b];
        compare28($f,$r,$b,'KEEP');
        $swap = $y;
        $swap['rows'][$i]['rank_x2'] = 2*$q+2;
        $swap['rows'][$j]['rank_x2'] = 2*$q;
        compare28(['yellow_expected_v2'=>$swap]+$f,$r,$b,'SWAP');
        // 順位が1つ上がっても、2点差なら6頭帯でKEEP、4頭帯でSWAP。
        $high = $r;
        foreach (range($base,$i) as $idx) {
            $high['horses'][$idx]['scores']['H1'] = 22;
            $high['horses'][$idx]['observed_sum'] = $high['horses'][$idx]['total_score'] = 22;
        }
        compare28(['yellow_expected_v2'=>$swap]+$f,$high,$b,$n===6?'KEEP':'SWAP');
        $tie = $y;
        $tie['rows'][$i]['rank_x2'] = $tie['rows'][$j]['rank_x2'] = 2*$q+1;
        compare28(['yellow_expected_v2'=>$tie]+$f,$r,$b,'KEEP');
        $tie['rows'][$i]['rank_x2'] = $tie['rows'][$j]['rank_x2'] = 2*$q; // 範囲内だが同値群の順位が不正
        $broken = [$tie];
        foreach (['horse_no'=>$i+1,'win_rank'=>99,'status'=>'UNAVAILABLE','rank_x2'=>null] as $key=>$bad) {
            $z = $y;
            $z['rows'][$j][$key] = $bad;
            $broken[] = $z;
        }
        foreach (['valid_counts'=>'6','method_by_band'=>'CAL_3IN_14_18'] as $key=>$bad) {
            $z = $y;
            $z[$key][$b] = $bad;
            $broken[] = $z;
        }
        $z = $y;
        array_splice($z['rows'],$base,1);
        $broken[] = $z;
        foreach ($broken as $z) compare28(['yellow_expected_v2'=>$z]+$f,$r,$b,'YELLOW_UNAVAILABLE');
    }
    $unknown = $y;
    $unknown['rows'][0]['horse_no'] = '1';
    foreach ([null, [], $unknown, ['basis'=>'old']+$y, ['race_id'=>'R27']+$y, ['input_freeze_at'=>'x']+$y] as $bad) {
        $x = $r;
        foreach (['A','B','D'] as $b) $x = choose28($x,$b,'YELLOW_UNAVAILABLE');
        probe28('yellow','','checkReply',['yellow_expected_v2'=>$bad]+$f,$x);
        foreach (['A','B','D'] as $b) {
            probe28('yellow','YELLOW_DECISION_'.$b,'checkReply',['yellow_expected_v2'=>$bad]+$f,choose28($x,$b,'SWAP'));
        }
    }
}
// 生成時の新規API。比較元に未実装の場合は「見逃し件数」には数えない。
if (method_exists(B28::class,'checkYellowInput')) {
    foreach (range(1,18) as $n) {
        // Nより大きい馬番を残し、凍結人気と馬番を逆順にする。
        $f = ['N'=>$n,'race_id'=>'test28','input_freeze_at'=>'2026-12-13T15:04:00+09:00','runners'=>[]];
        $block = ['race_id'=>$f['race_id'],'input_freeze_at'=>$f['input_freeze_at'],'basis'=>'PREMIUM_YELLOW_ROUTED_6M_V2',
                  'method_by_band'=>array_fill_keys(['A','B','D'],'CAL_3IN_ALL_V6'),
                  'valid_counts'=>['A'=>0,'B'=>0,'D'=>0],'rows'=>[]];
        foreach (range(1,$n) as $rank) {
            $b = B28::band($rank);
            $h = 19-$rank;
            $f['runners'][] = ['horse_no'=>$h,'win_rank'=>$rank,'band'=>$b];
            $block['rows'][] = ['horse_no'=>$h,'win_rank'=>$rank,'status'=>$b==='REF'?'UNAVAILABLE':'READY',
                                'rank_x2'=>$b==='REF'?null:2*(++$block['valid_counts'][$b])];
        }
        $f['runners'] = array_reverse($f['runners']);
        $probe = static function(array $data, string $reason='') use ($f) {
            probe28('input',$reason,'checkYellowInput',$f+['yellow_expected_v2'=>$data],[]);
        };
        $probe($block);
        probe28('input','YELLOW_BLOCK','checkYellowInput',$f,[]);
        $probe(['input_freeze_at'=>'x']+$block,'YELLOW_IDENTITY');
        $probe(['rows'=>null]+$block,'YELLOW_ROWS');
        $z = $block;
        $z['rows'][0]['horse_no'] = 0;
        $probe($z,'YELLOW_HORSE');
        $z = $block;
        $z['valid_counts']['REF'] = 0;
        $probe($z,'YELLOW_BANDS');
        foreach (['A'=>0,'B'=>6,'D'=>12] as $b=>$base) {
            $error = 'YELLOW_BAND_'.$b;
            foreach (['valid_counts'=>1.0,'method_by_band'=>'old'] as $k=>$v) {
                $z = $block;
                $z[$k][$b] = $v;
                $probe($z,$error);
                unset($z[$k][$b]);
                $probe($z,$error);
            }
            $k = $block['valid_counts'][$b];
            if (!$k) continue;
            $off = $block;
            $off['valid_counts'][$b] = 0;
            for ($i = $base; $i < $base+$k; ++$i) {
                $off['rows'][$i]['status'] = 'UNAVAILABLE';
                $off['rows'][$i]['rank_x2'] = null;
            }
            $probe($off);
            $off['rows'][$base]['rank_x2'] = 2;
            $probe($off,$error);
            // k頭が占める順位を、連続する同値群に分ける全通り。
            for ($mask = 0; $mask < (1 << ($k-1)); ++$mask) {
                $z = $block;
                for ($a = 1; $a <= $k; $a = $last+1) {
                    $last = $a;
                    while ($last < $k && !(($mask >> ($last-1)) & 1)) ++$last;
                    for ($j = $a; $j <= $last; ++$j) $z['rows'][$base+$j-1]['rank_x2'] = $a+$last;
                }
                $probe($z);
                ++$z['rows'][$base]['rank_x2'];
                $probe($z,$error);
            }
        }
        foreach ($block['rows'] as $idx=>$row) {
            $err = 'YELLOW_BAND_'.B28::band($row['win_rank']);
            $z = $block;
            $z['rows'][] = $row;
            $probe($z,$err);
            $z = $block;
            array_splice($z['rows'],$idx,1);
            $probe($z,$err);
            foreach (['status'=>'INVALID','rank_x2'=>0,'win_rank'=>0,'extra'=>0] as $k=>$value) {
                $z = $block;
                $z['rows'][$idx][$k] = $value;
                $probe($z,$err);
            }
        }
    }
    // 参考行の破損が他帯の強化順位に影響しないことを、通常回答の検査でも確認。
    [$f,$r] = modeFixture15('2nd','PROVISIONAL');
    $f += ['race_id'=>$y['race_id'],'input_freeze_at'=>$y['input_freeze_at'],'yellow_expected_v2'=>$y];
    $f['yellow_expected_v2']['rows'][16]['status'] = 'READY';
    $f['yellow_expected_v2']['rows'][16]['rank_x2'] = 2;
    probe28('input','YELLOW_BAND_REF','checkYellowInput',$f,[]);
    probe28('input','','checkReply',$f,$r);
} elseif (realpath($argv[1]) !== realpath(dirname(__DIR__))) {
    echo "比較元に checkYellowInput なし。新規APIの試験は対象外。",PHP_EOL;
} else {
    throw new RuntimeException('checkYellowInput がありません');
}
echo '判定数 ',json_encode($totals28),' 合計 ',array_sum($totals28),PHP_EOL;
if ($failed28) {
    echo '期待と不一致 ',array_sum($failed28),'件 ',json_encode($failed28,JSON_UNESCAPED_UNICODE),PHP_EOL;
    exit(1);
}
echo '強化順位と末席の整数比較、転記・診断・採点・市場根拠・1st辞書・原本保持　合格',PHP_EOL;
