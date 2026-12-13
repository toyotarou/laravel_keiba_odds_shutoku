<?php
declare(strict_types=1);
// 馬別の反証と過去走の引用。両役、通常・復旧、候補・候補外・参考。
use App\Support\Baganriki\Bands621 as Judge;
if ($argc !== 2 || PHP_SAPI !== 'cli') exit(2);
require __DIR__.'/../checks38/regression.php';

$counts = $errors = [];
foreach (['1st','2nd'] as $role) {
    [$f,$a,$r] = sample37($role,'complete');
    foreach ([1,7,9,13,17,18] as $h) {
        $own = 'f'.$h;
        $other = 'f'.($h === 18 ? 1 : $h+1);
        $none = 'absent'.$h;
        $alt = 'past'.$h;
        if ($role === '1st') {
            $rows = &$f['source_dict']['entries'];
            $rows[$none] = ['v'=>null]+$rows[$own];
            $rows[$alt] = ['v'=>6]+$rows[$own];
        } else {
            $rows = &$f['source_table']['rows'];
            $origin = $rows[array_search($own,array_column($rows,0),true)];
            foreach ([$none=>null,$alt=>6] as $id=>$value) {
                $line = $origin;
                $line[0]=$id;
                $line[array_search('value',$f['source_table']['columns'],true)]=$value;
                $rows[]=$line;
            }
        }
        unset($rows);
        Judge::checkYellowInput($f,true);
        foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$clean) {
            foreach (['反証','根拠','確認','H1','V2'] as $key) {
                foreach ([$alt,$other,$none] as $id) {
                    if ($id===$none && $key!=='反証') continue;
                    $out=$clean;
                    $row=&$out['horses'][$h-1];
                    if ($key==='反証') {
                        $row['counterevidence'][]=['source_refs'=>[$own,$id],'reason'=>'過去走で着外あり'];
                    } elseif ($key==='根拠' || $key==='確認') {
                        $row['family_review']['ability']['source_refs'][]=$id;
                        if ($key==='根拠') {
                            $row['evidence'][0]['source_refs'][]=$id;
                            $row['evidence'][0]['facts'][]=['source_ref'=>$id,'value'=>$id===$alt?6:2];
                        }
                    } else {
                        $row['score_evidence'][$key]['source_refs'][]=$id;
                    }
                    unset($row);
                    $before=serialize([$f,$out]);
                    $expected=match($id){$other=>'BANDS621_SOURCE_SCOPE',$none=>'BANDS621_SOURCE_MISSING',default=>''};
                    $actual='';
                    try { Judge::$method($f,$out,true); }
                    catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
                    if ($before!==serialize([$f,$out])) throw new RuntimeException('検査で入力が変化');
                    $label=$key.'/'.($expected?:'受理');
                    $counts[$label]=1+($counts[$label]??0);
                    if ($actual!==$expected) {
                        $label.='/'.($actual?:'誤受理');
                        $errors[$label]=1+($errors[$label]??0);
                    }
                }
            }
        }
    }
}
echo '過去走の直接引用と反証 ',json_encode($counts,JSON_UNESCAPED_UNICODE),' 合計 ',array_sum($counts),' 不一致 ',array_sum($errors),' ',json_encode($errors,JSON_UNESCAPED_UNICODE),PHP_EOL;
exit($errors || array_sum($counts)!==264 ? 1 : 0);
