<?php
declare(strict_types=1);
// php checks47/usage47.php 展開先
// 実測として引用された資料の期限と、専用母数・当該レース結果の用途を照合する。
use App\Support\Baganriki\Bands621 as Check47;
if (PHP_SAPI!=='cli' || $argc!==2) exit(2);
require_once $argv[1].'/checks38/regression.php';
$n=$diff=0;
$errors=[];
function usage47(string $label, array $src, callable $edit, string $expected): void {
    global $n,$diff,$errors;
    $cols=['field'=>'f','value'=>'v','slot_offset'=>'s','scope'=>'scope','horse_nos'=>'h',
           'dependency_role'=>'dependency_role','source_kind'=>'source_kind','parents'=>'p',
           'unit'=>'unit','observed_at'=>'o','available_at'=>'a'];
    $rows=[];
    foreach ($src as $id=>$entry) {
        $row=['source_ref'=>$id];
        foreach ($cols as $column=>$short) $row[$column]=$entry[$short]??null;
        $rows[]=$row;
    }
    foreach (['1st','2nd'] as $role) {
        [$f,$a,$r]=sample37($role,'complete');
        if ($role==='1st') $f['source_dict']['entries']=$src;
        else $f['source_table']['rows']=array_map('array_values',$rows);
        $plain=$f;
        unset($plain['source_dict'],$plain['source_table']);
        $plain['source_registry']=$rows;
        $edit($a['horses'][6]);
        $r['horses'][6]=array_diff_key($a['horses'][6],['public_candidate'=>1,'nonselect_reason'=>1]);
        foreach ([$f,$plain] as $frozen) foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $call=>$answer) {
            $before=serialize([$frozen,$answer]);
            try { Check47::$call($frozen,$answer,true); $got='OK'; }
            catch (InvalidArgumentException $err) { $got=$err->getMessage(); }
            if ($before!==serialize([$frozen,$answer])) throw new RuntimeException('凍結原本が変化');
            ++$n;
            if ($got!==$expected) {
                $errors["$label 期待=$expected 実際=$got"][]=$role.'/'.$call;
                ++$diff;
            }
        }
    }
}
$base=sample37('1st','complete')[0]['source_dict']['entries'];
$same='2026-12-13T06:06:00Z';
$late='2026-12-13T06:06:00.000000001Z';
$before='2026-12-13T06:02:59.999999999Z';
$nothing=static function(array &$row){};
foreach (['省略','明示null','別名の実測'] as $case) {
    foreach ([$late,$same,$before,null] as $time) {
        $src=$base;
        $edit=$nothing;
        if ($case==='別名の実測') {
            foreach (['t7','w7'] as $id) $src['alias'.$id]=['f'=>'feed_win_odds','unit'=>'倍']+$base[$id];
            $src['aliasw7']['o']=$time;
            $edit=static function(array &$row) { $row['score_evidence']['H2']['source_refs']=['aliast7','aliasw7']; };
        } else {
            if ($case==='省略') unset($src['w7']['source_kind']);
            else $src['w7']['source_kind']=null;
            $src['w7']['o']=$time;
        }
        $expected=match($time) {
            $late=>'BANDS621_SOURCE_OBSERVED_AFTER_FREEZE', $before=>'BANDS621_MARKET_COMPARISON', default=>'OK'
        };
        usage47("$case $time",$src,$edit,$expected);
    }
}
// 実測の種別が不明な未使用行は保留。派生の計算時刻と元の実測時刻は異なる。
foreach (['w7','p7','u7','r7'] as $id) {
    $src=$base;
    $src['extra']=['source_kind'=>null,'o'=>$late]+$src[$id];
    $src['note']=['source_kind'=>'DERIVED','c'=>$late,'p'=>['extra'],'f'=>'note']+$src['f7'];
    usage47('未引用 '.$id,$src,$nothing,'OK');
    $counter=static function(array &$row) {
        $row['counterevidence'][]=['source_refs'=>['note'],'reason'=>'元資料を確認'];
    };
    usage47('間接参照 '.$id,$src,$counter,'BANDS621_SOURCE_OBSERVED_AFTER_FREEZE');
    $src['extra']['o']=$same;
    usage47('計算時刻 '.$id,$src,$counter,'OK');
}
foreach (['past_win_return_rate_count',' PAST_PLACE_ROI_SAMPLE_SIZE　','past_win_roi_denominator',
          '過去の単勝回収率母数','過去複勝回収率の専用母数','current_race_finish','current_race_place_payout',
          '今回レースの着順','今回レース払戻金','sample_size','past_runs_count','past_finish'] as $field) {
    $source=$base;
    $source['data']=['f'=>$field,'v'=>10]+$base['f7'];
    $source['summary']=['f'=>'summary','p'=>['data'],'source_kind'=>'DERIVED']+$base['f7'];
    $ok=in_array($field,['sample_size','past_runs_count','past_finish'],true);
    usage47('未引用 '.$field,$source,$nothing,'OK');
    foreach (['data','summary'] as $id) foreach (['確認','反証','採点'] as $where) {
        usage47("$field $id $where",$source,static function(array &$row) use($id,$where) {
            if ($where==='確認') $row['family_review']['ability']['source_refs'][]=$id;
            elseif ($where==='反証') $row['counterevidence'][]=['source_refs'=>[$id],'reason'=>'確認用'];
            else $row['score_evidence']['V2']['source_refs'][]=$id;
        },$ok?'OK':'BANDS621_SOURCE_EXCLUDED');
    }
}
foreach ($errors as $reason=>$list) echo "$reason ".count($list)."件\n";
echo "実測時刻と引用範囲 判定 $n 不一致 $diff\n";
exit((int)($diff!==0 || $n!==864));
