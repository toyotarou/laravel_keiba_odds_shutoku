<?php
declare(strict_types=1);
// php chronology.php 修正版の展開先
// 6分前①～⑰。前の時点の人数には、後に存在が確かな馬を含む。
// 逆方向に以前の実測を使って取消馬を復活させない。馬番から元単勝は補えない。
use App\Support\Baganriki\Bands621 as Check;
if (PHP_SAPI!=='cli' || $argc!==2) exit(2);
require_once $argv[1].'/checks41/h2_raw_cancel.php';

function packetChronology(string $role, int $when, string $observation, bool $missing, bool $derived): array {
    [$f,$a,$r]=makeRaw($role,18,$missing);
    $src=makeRaw('1st',18,$missing)[0]['source_dict']['entries'];
    $time=static fn(int $min): string=>sprintf('2026-12-13T%02d:%02d:00+09:00',intdiv(912-$min,60),(912-$min)%60);
    $src['past7']['s']=$when;
    $src['past7']['o']=$src['past7']['a']=$time($when);
    if ($observation==='なし') unset($src['t18']);
    elseif ($observation==='12分実測') {
        $src['t18']['s']=12;$src['t18']['o']=$src['t18']['a']=$time(12);
    } elseif ($observation==='9分欠損') $src['t18']['v']=null;
    elseif ($observation==='9分人気') $src['t18']=['f'=>'place_rank','v'=>17,'unit'=>'rank']+$src['t18'];
    elseif ($observation==='9分複勝') $src['t18']=['f'=>'place_min','v'=>6,'unit'=>'odds']+$src['t18'];
    if ($derived) {
        $src['past7']['source_kind']='DERIVED';
        $src['past7']['v']=7;
        $src['past7']['p']=[];
        foreach (range(1,17) as $h) {
            $src['past7']['p'][]='old'.$h;
            $src['old'.$h]=['s'=>$when,'o'=>$time($when),'a'=>$time($when)]+$src['w'.$h];
        }
    }
    if ($role==='1st') $f['source_dict']['entries']=$src;
    else {
        $f['source_table']['rows']=[];
        foreach ($src as $key=>$s) {
            $line=[$key];
            foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a'] as $field) $line[]=$s[$field];
            $f['source_table']['rows'][]=$line;
        }
    }
    $h=&$a['horses'][6];
    $h['family_review']['market']['reason']=$h['score_evidence']['H2']['reason']=$missing?'2時点の比較資料なし':
        "{$when}分前は".$src['past7']['v']."位、6分前は7位";
    $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
    return [$f,$a,$r];
}

function trialChronology(string $label, string $method, string $expect, ...$args):void {
    global $n,$diff;
    $snapshot=serialize($args);
    try { Check::$method(...$args); $actual='受理'; }
    catch(InvalidArgumentException $e) { $actual=$e->getMessage(); }
    if(serialize($args)!==$snapshot) throw new RuntimeException('検査中に原本が変化');
    ++$n;
    if($expect!==$actual){++$diff;echo "$label $method 期待=$expect 実際=$actual\n";}
}

$old=range(1,18);$live=range(1,17);
$n=$diff=0;
foreach ([12,15,18,21] as $when) {
    // 出走表と個別実測を別々に変化させる。後の⑱を確認できなければ、人数は確定可能な17頭まで。
    $cases=[
        '9分の正本に⑱'=>['なし',[9=>$old],true,true],
        '9分の実測に⑱'=>['9分実測',[],true,true],
        '9分の複勝に⑱'=>['9分複勝',[],true,true],
        '9分の人気に⑱'=>['9分人気',[],true,true],
        '9分の欠測は頭数の裏付けにならない'=>['9分欠損',[],true,false],
        '9分の正本にも実測にも⑱なし'=>['なし',[9=>$live],true,false],
        '当時の正本と9分実測の矛盾'=>['9分実測',[$when=>$live],false,false],
        '9分実測と当時の正本の整合'=>['9分実測',[$when=>$old],true,true],
        '当時の正本のみ⑱あり'=>['なし',[$when=>$old,9=>$live],true,true],
        '当時の正本と後の正本の矛盾'=>['なし',[$when=>$live,9=>$old],false,false],
    ];
    if ($when!==21) $cases['途中の資料が不足しても21分の正本に違反']=['9分実測',[21=>$live],false,false];
    foreach ($cases as $label=>[$obs,$official,$valid,$extra]) {
        foreach (['実測採点','実測欠測','単勝17頭分で計算'] as $mode) {
            $derived=$mode==='単勝17頭分で計算';
            $missing=$mode==='実測欠測';
            $label2="$when 分前 $label $mode";
            $pair=[];
            $input=$valid?'受理':'BANDS621_MARKET_ROSTER';
            $want=$input;
            // 18頭なら18位の実測は有効だが、17頭分だけの派生順位は無効。
            if ($valid) {
                if ($missing && $extra) $want='BANDS621_FALSE_MISSING_H2';
                elseif (!$missing && $derived===$extra) $want='BANDS621_MARKET_COMPARISON';
            }
            foreach(['1st','2nd'] as $role) {
                [$f,$a,$r]=packetChronology($role,$when,$obs,$missing,$derived);
                $pair[]=$f;
                trialChronology("$label2 $role",'checkYellowInput',$input,$f,true,$official);
                trialChronology("$label2 $role",'checkReply',$want,$f,$a,true,$official);
                trialChronology("$label2 $role",'checkRecovery',$want,$f,$r,true,$official);
            }
            trialChronology($label2,'checkFrozenPair',$input,$pair[0],$pair[1],true,$official);
        }
    }
}
// 先の実測を後の頭数として流用するのも誤り。12分前の⑱は9分前の不在と両立する。
foreach([[],[9=>$live],[12=>$old,9=>$live]] as $official)foreach([false,true] as $missing){
    $pair=[];
    foreach(['1st','2nd'] as $role) {
        [$f,$a,$r]=packetChronology($role,9,'12分実測',$missing,false);
        $pair[]=$f;
        $want=$missing?'受理':'BANDS621_MARKET_COMPARISON';
        trialChronology("過去だけで⑱を確認 $role",'checkYellowInput','受理',$f,true,$official);
        trialChronology("過去だけで⑱を確認 $role",'checkReply',$want,$f,$a,true,$official);
        trialChronology("過去だけで⑱を確認 $role",'checkRecovery',$want,$f,$r,true,$official);
    }
    trialChronology('過去だけで⑱を確認','checkFrozenPair','受理',$pair[0],$pair[1],true,$official);
}
echo "時点の前後関係 $n 判定、不一致 $diff\n";
exit((int)($n!==945 || $diff>0));
