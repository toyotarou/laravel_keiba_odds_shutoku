<?php
declare(strict_types=1);
// 6分の実測と9分の値から作った派生値を取り違えない。実測への直接の親がある正しい例と比較。
use App\Support\Baganriki\Bands621 as Source38;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once __DIR__.'/regression.php';

$count = $wrong = 0;
foreach (['1st','2nd'] as $role) {
    [$frozen,$normal,$recovery] = sample37($role,'complete');
    foreach (['H2'=>['t7','w7'], 'H5'=>['w7','p7'], 'V2'=>['w7','f7'],
              'V5'=>['u7','p7'], 'H3'=>['w7','W7']] as $key=>[$ref,$other]) {
        foreach (['real','prior','absent','linked'] as $case) {
            $f=$frozen; $a=$normal; $r=$recovery;
            $parent = match ($case) { 'prior'=>['t7'], 'linked'=>[$ref], default=>[] };
            $kind = $case==='real' ? 'RAW' : 'DERIVED';
            if ($role==='1st') {
                $s=&$f['source_dict']['entries'];
                $s['test7']=['p'=>$parent,'source_kind'=>$kind]+$s[$ref];
                if ($key==='H3') $s['W7']['p']=['test7','w8'];
                unset($s);
            } else {
                $s=&$f['source_table']['rows'];
                $cols=array_flip($f['source_table']['columns']);
                $new=$s[array_search($ref,array_column($s,0),true)];
                $new[0]='test7'; $new[$cols['parents']]=$parent; $new[$cols['source_kind']]=$kind;
                $s[]=$new;
                if ($key==='H3') $s[array_search('W7',array_column($s,0),true)][$cols['parents']]=['test7','w8'];
                unset($s);
            }
            if ($key!=='H3') {
                $a['horses'][6]['score_evidence'][$key]['source_refs']=['test7',$other];
                $r['horses'][6]['score_evidence'][$key]=$a['horses'][6]['score_evidence'][$key];
            }
            // 断層比も同じ馬・指標・時点・値の元資料が確認できる例は有効。
            $ok = $case==='real' || $case==='linked' || ($key==='H2' && $case==='prior');
            $code = $key==='H2' ? 'MARKET_COMPARISON' : 'SCORE_MATERIAL_'.$key;
            foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
                $actual = '';
                try { Source38::$method($f,$answer,true); }
                catch (InvalidArgumentException $e) { $actual = $e->getMessage(); }
                ++$count;
                if ($actual!==($ok?'':'BANDS621_'.$code)) {
                    echo "$role $method $key $case 実際=".($actual?:'受理').PHP_EOL;
                    ++$wrong;
                }
            }
        }
    }
}
echo "市場の元資料と派生値 $count 件、不一致 $wrong 件\n";
exit($wrong || $count!==80 ? 1 : 0);
