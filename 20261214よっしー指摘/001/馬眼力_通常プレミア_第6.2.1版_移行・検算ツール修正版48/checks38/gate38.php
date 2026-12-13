<?php
declare(strict_types=1);
// 合成した訂正前後の回答を両役で照合。統合処理に到達できるかを比較。
use App\Support\Baganriki\Bands621 as Gate38;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once __DIR__.'/regression.php';

$ok = $rejected = $rechecked = 0;
foreach (['checkReply'=>1,'checkRecovery'=>2] as $method=>$index) {
    foreach (['complete','H2_GENUINE','H2','H3','H4','H5','V2'] as $key) {
        $bad = !in_array($key,['complete','H2_GENUINE'],true);
        $patterns = $bad ? [[$key,'complete'],['complete',$key],[$key,$key]] : [[$key,$key]];
        foreach ($patterns as [$a,$b]) {
            $pair = [sample37('1st',$a),sample37('2nd',$b)];
            Gate38::checkFrozenPair($pair[0][0],$pair[1][0],true);
            $blocked = 0;
            foreach ($pair as $i=>$p) {
                try { Gate38::$method($p[0],$p[$index],true); }
                catch (InvalidArgumentException $e) {
                    if (!$bad || $e->getMessage() !== 'BANDS621_FALSE_MISSING_'.$key) throw $e;
                    ++$blocked;
                    // 訂正済みの回答を同じ凍結入力で再検査する。採点の自動生成はしない。
                    $clean = sample37($p[0]['ai_role'],'complete');
                    if ($clean[0] !== $p[0]) throw new RuntimeException('訂正で凍結元が変化');
                    Gate38::$method($p[0],$clean[$index],true);
                    $pair[$i] = $clean;
                }
            }
            $expected = $bad ? (int)($a === $key) + (int)($b === $key) : 0;
            if ($blocked !== $expected) throw new RuntimeException('訂正対象の不一致');
            if ($bad) ++$rejected;
            else ++$ok;
            foreach ($pair as [$f,$regular]) {
                Gate38::checkReply($f,$regular,true);
                $candidates = array_values(array_intersect($regular['public_candidates'],range(7,12)));
                if ($candidates !== [7,8,$key === 'H2_GENUINE' ? 9 : 10])
                    throw new RuntimeException('再検査後のB帯候補の不一致');
            }
            if ($bad) ++$rechecked;
        }
    }
}
echo "通常・復旧の統合前検査 正常組 $ok 事前停止 $rejected 訂正後の両役受理 $rechecked\n";
exit($ok === 4 && $rejected === 30 && $rechecked === 30 ? 0 : 1);
