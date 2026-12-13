<?php
declare(strict_types=1);
// 同一集計の確認。辞書での省略、表の展開、非圧縮の行、0%と欠測を区別する。
use App\Support\Baganriki\Bands621 as Stats38;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once __DIR__.'/regression.php';
require_once $argv[1].'/checks35/fixture35.php';
$trials = $misses = 0;
foreach (['prefix','default','separate','base','percent','zero','bad_rate','time','wrong_unit','cohort','other','unresolved','nested','nill','tz','derived'] as $case) {
    $reject = in_array($case,['prefix','default','base','percent','cohort','tz','derived'],true);
    $pair = [];
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r] = sample37($role,'H4');
        $names = ['a7'=>'集計7_rate','n7'=>'集計7_size'];
        foreach ([$a,$r] as $j=>$out) {
            $row = &$out['horses'][6];
            $row['family_review']['similar_value'] = ['status'=>'DATA_MISSING','source_refs'=>array_values($names),
                'reason'=>'検算','evidence_ids'=>[]];
            $row['score_evidence']['H4']['source_refs']=array_values($names);
            unset($row);
            if ($j) $r = $out;
            else $a = $out;
        }
        $src = sample37('1st','complete')[0]['source_dict']['entries'];
        foreach ($names as $old=>$name) {
            $src[$name] = $src[$old];
            unset($src[$old]);
            $src[$name]['d'] = ($case === 'separate' && $old === 'n7') ? '集計8' : '集計7';
            if (in_array($case,['cohort','other'],true)) {
                $src[$name]['scope']='COHORT';
                $src[$name]['dependency_role']='CONTEXT';
                $src[$name]['h']=[];
                $src[$name]['ah']=$old==='n7'?($case==='other'?[7,9]:[8,7]):[7,8];
            }
        }
        if ($case==='zero') $src['集計7_size']['v']=0;
        if ($case==='bad_rate') $src['集計7_rate']['v']=1.1;
        if ($case==='time') $src['集計7_rate']['o']='2026-12-13T15:02:00+09:00';
        if ($case==='wrong_unit') $src['集計7_size']['unit']='kg';
        if ($case==='unresolved') $src['集計7_rate']['p']=['外部未照合'];
        if ($case==='tz') $src['集計7_rate']['o']='2026-12-13T06:06:00Z';
        if (in_array($case,['nill','nested','derived'],true)) {
            $src['集計7_rate']['source_kind']='DERIVED';
            $src['集計7_rate']['p']=['入力'];
            $src['入力']=['f'=>'top3_count','v'=>$case==='nill'?null:0,'d'=>'集計7',
                'source_kind'=>$case==='nested'?'DERIVED':'RAW','p'=>$case==='nested'?['未収録']:[]]+$src['集計7_size'];
        }
        if ($case==='percent') { $src['集計7_rate']['v']=100; $src['集計7_rate']['unit']='percent'; }
        if ($case==="default") foreach ($src as $id=>$item) {
            if (in_array($item["f"],["top3_rate","sample_size"],true)) $src[$id]["d"]="集計".$item["h"][0];
        }
        $reg = registry35($src);
        $reg = array_map(static function($s) {
            foreach (['d'=>'dependency_key','o'=>'observed_at','a'=>'available_at'] as $old=>$new) {
                if (array_key_exists($old,$s)) { $s[$new]=$s[$old]; unset($s[$old]); }
            }
            return $s;
        },$reg);
        if ($role==='1st') {
            if ($case==='prefix') foreach ($names as $name) $src[$name]['d']=strlen('集計7');
            if ($case==='default') foreach ($names as $name) {
                unset($src[$name]['d']);
                $f['source_dict']['field_auto'][$src[$name]['f']]['d']='集計{h}';
            }
            $f['source_dict']['entries']=$src;
        } else {
            $cols = [...$f['source_table']['columns'],'dependency_key','applicable_horse_nos'];
            $f['source_table']['columns']=$cols;
            $f['source_table']['rows']=[];
            foreach ($reg as $id=>$line) {
                $line+=['source_ref'=>$id,'applicable_horse_nos'=>[]];
                $f['source_table']['rows'][]=array_map(fn($col)=>$line[$col]??null,$cols);
            }
        }
        $pair[]=$f;
        $unpacked=$f;
        unset($unpacked['source_dict'],$unpacked['source_table']);
        $unpacked['source_registry']=$reg;
        foreach ([$f,$unpacked] as $packet) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$answer) {
            $error='';
            try { Stats38::$method($packet,$answer,true); }
            catch (InvalidArgumentException $e) { $error=$e->getMessage(); }
            ++$trials;
            if ($error!==($reject?'BANDS621_FALSE_MISSING_H4':'')) {
                echo "$case $role $method 実際=".($error?:'受理').PHP_EOL;
                ++$misses;
            }
        }
    }
    Stats38::checkFrozenPair($pair[0],$pair[1],true);
}
echo "集計と母数の照合 $trials 件、不一致 $misses 件\n";
exit($misses || $trials!==128 ? 1 : 0);
