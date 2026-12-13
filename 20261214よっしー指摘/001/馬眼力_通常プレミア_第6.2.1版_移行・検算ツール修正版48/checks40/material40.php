<?php
declare(strict_types=1);
// php material40.php 展開先
// 1st・2nd × 圧縮・展開 × 通常・復旧。検算用の入力と回答を使用する。
use App\Support\Baganriki\Bands621 as Judge40;
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require_once $argv[1].'/checks38/regression.php';

function packet40(string $role, string $case, array $sources, callable $alter): array {
    [$f,$a,$r]=sample37($role,$case);
    $alter($a['horses'][6]);
    $r['horses'][6]=array_diff_key($a['horses'][6],['public_candidate'=>1,'nonselect_reason'=>1]);
    $cols=['field'=>'f','value'=>'v','slot_offset'=>'s','scope'=>'scope','horse_nos'=>'h',
           'dependency_role'=>'dependency_role','source_kind'=>'source_kind','parents'=>'p',
           'unit'=>'unit','observed_at'=>'o','available_at'=>'a','dependency_key'=>'d'];
    $raw=$f;
    unset($raw['source_dict'],$raw['source_table']);
    $raw['source_registry']=[];
    foreach ($sources as $id=>$source) {
        $entry=['source_ref'=>$id];
        foreach ($cols as $name=>$short) $entry[$name]=$source[$short]??null;
        $raw['source_registry'][$id]=$entry;
    }
    if ($role==='1st') $f['source_dict']['entries']=$sources;
    else {
        $f['source_table']['columns']=['source_ref',...array_keys($cols)];
        $f['source_table']['rows']=array_values(array_map('array_values',array_reverse($raw['source_registry'],true)));
    }
    return [['圧縮'=>$f,'展開'=>$raw],['checkReply'=>$a,'checkRecovery'=>$r]];
}

function trial40(string $key,string $label,string $state,array $sources,callable $alter,string $expected):void {
    global $counts40,$wrong40;
    $packets=[];
    foreach (['1st','2nd'] as $role) $packets[$role]=packet40($role,$state,$sources,$alter);
    foreach (['圧縮','展開'] as $form) {
        Judge40::checkFrozenPair($packets['1st'][0][$form],$packets['2nd'][0][$form],true);
        foreach ($packets as $role=>[$variants,$answers]) foreach ($answers as $method=>$reply) {
            $input=$variants[$form];
            $before=serialize([$input,$reply]);
            $actual='';
            try { Judge40::$method($input,$reply,true); }
            catch (InvalidArgumentException $e) { $actual=$e->getMessage(); }
            if ($before!==serialize([$input,$reply])) throw new RuntimeException("原本の変化 $label");
            $counts40[$key]=1+($counts40[$key]??0);
            if ($actual!==($expected===''?'':'BANDS621_'.$expected)) {
                $failure="$key $label 期待=".($expected?:'受理').' 実際='.($actual?:'受理');
                $wrong40[$failure][]="$role/$form/$method";
            }
        }
    }
}

function rank40(string $criterion):array {
    // 馬番⑦の単勝人気。9分前・6分前とも全馬の価格は6〜23倍で、通常は7位。
    $s=sample37('1st','complete')[0]['source_dict']['entries'];
    $s['r7']['unit']='rank';
    $s['r9_7']=['f'=>'win_rank','v'=>7,'unit'=>'rank']+$s['t7'];
    if ($criterion!=='両方実測' && $criterion!=='6分のみ算出') {
        $s['r9_7']['source_kind']='DERIVED';
        foreach (range(18,1) as $h) $s['r9_7']['p'][]='t'.$h;
    }
    if (in_array($criterion,['6分のみ算出','両方算出','両方算出で9分誤順位','両方算出で9分頭数不足'],true)) {
        $s['r7']['source_kind']='DERIVED';
        foreach (range(1,18) as $h) $s['r7']['p'][]='w'.$h;
    }
    $rank=&$s['r9_7'];
    // 他馬自身のH2に使う元資料を変えず、⑦の順位に使う親の誤りだけを切り分ける。
    if (in_array($criterion,['複勝混入','ゼロ価格','価格欠測'],true)) {
        $rank['p'][0]='invalid18';
        $s['invalid18']=$s['t18'];
    }
    switch ($criterion) {
        case '誤順位': case '両方算出で9分誤順位': $rank['v']=8; break;
        case '馬番順の同値': case '同値の誤順位':
            $s['t6']['v']=$s['t8']['v']=12;
            if ($criterion==='同値の誤順位') $rank['v']=6;
            break;
        case '9分の実測から6位': $s['t6']['v']=12.5; $rank['v']=6; break;
        case '別スロット': $rank['p'][0]='w18'; break;
        case '本人以外の脱落': case '両方算出で9分頭数不足': array_shift($rank['p']); break;
        case '本人の脱落': $rank['p']=array_values(array_diff($rank['p'],['t7'])); break;
        case '馬番重複で別馬不足': $rank['p'][0]='t17'; break;
        case '複勝混入': $s['invalid18']['f']='place_min'; break;
        case '過去着順混入': $rank['p'][0]='f18'; break;
        case 'ゼロ価格': $s['invalid18']['v']=0; break;
        case '価格欠測': $s['invalid18']['v']=null; break;
        case '親一覧なし': $rank['p']=[]; break;
        case '未収録の親': $rank['p'][0]='absent'; break;
        case '別馬の順位': $rank['h']=[8]; $rank['v']=8; break;
    }
    unset($rank);
    return $s;
}

function checkH2_40(array $s,string $label,array $refs,bool $ok):void {
    // 片方の欄を成立させておき、もう片方の誤りだけを検出できるか調べる。
    foreach (['確認','採点'] as $field) {
        trial40('H2',"$label/$field",'complete',$s,static function(array &$h) use($field,$refs) {
            if ($field==='確認') $h['family_review']['market']['source_refs']=$refs;
            else $h['score_evidence']['H2']['source_refs']=$refs;
        },$ok?'':'MARKET_COMPARISON');
    }
}

function checkH3_40(array $base):void {
    // 上側の⑦で2倍の複勝比が成立。根拠欄を固定して、採点欄の資料を変える。
    $s=$base;
    $s['p8']['v']=4;
    $s['u8']['v']=5;
    $s['P7']['v']=2;
    $s['P8']['v']=0.5;
    foreach ([0,3] as $score) foreach (['P7','r7','P8','W7','p7'] as $ref) {
        trial40('H3',"支持あり $score 点 $ref",'complete',$s,static function(array &$h) use($score,$ref) {
            $h['tier']='A';
            $h['scores']['H3']=$score;
            $h['total_score']=$h['observed_sum']=20+$score;
            $h['family_review']['gap']=['status'=>'SUPPORTED','evidence_ids'=>['gap7'],'source_refs'=>['p7','P7'],
                'reason'=>'6分前の複勝比2倍'];
            $h['evidence'][]=['evidence_id'=>'gap7','family'=>'gap','dependency_group'=>'P7','source_refs'=>['p7','P7'],
                'observation'=>'6分前の複勝比2倍','interpretation'=>'上側を支持',
                'facts'=>[['source_ref'=>'P7','value'=>2],['source_ref'=>'p7','value'=>2]]];
            $h['score_evidence']['H3']['source_refs']=[$ref];
        },$ref==='P7'?'':($ref==='P8'?'SOURCE_SCOPE':'SCORE_MATERIAL_H3'));
    }
    // ⑦→⑧はWもPも未達。禁止資料に依存するPだけなら、W未達を残してH3は欠測。
    foreach (['正常','Pなし','補正OPI','3分前','間接禁止','別に有効なP'] as $label) {
        $s=$base;
        if ($label==='Pなし') unset($s['P7']);
        elseif ($label!=='正常') {
            $s['bad7']=($label==='3分前'?['s'=>3]:['f'=>'adjusted_opi'])+$s['w7'];
            $s['mid7']=['f'=>'summary','source_kind'=>'DERIVED','p'=>['bad7']]+$s['w7'];
            $s['P7']['p'][]=$label==='間接禁止'?'mid7':'bad7';
            if ($label==='別に有効なP') $s['validP']=$base['P7'];
        }
        trial40('H3',"未達と欠測 $label",'H3',$s,static function(array &$h) {
            $h['family_review']['gap']['source_refs']=$h['score_evidence']['H3']['source_refs']=['W7'];
        },in_array($label,['正常','別に有効なP'],true)?'FALSE_MISSING_H3':'');
        if ($label!=='Pなし') {
            trial40('H3',"未達の引用 $label",'complete',$s,static function(array &$h) use($label) {
                if ($label==='別に有効なP')
                    $h['family_review']['gap']['source_refs']=$h['score_evidence']['H3']['source_refs']=['W7','validP'];
            },match($label){'補正OPI','間接禁止'=>'SOURCE_OPI','3分前'=>'SOURCE_LATE_MARKET',default=>''});
        }
    }
}

function checkH4_40(array $base):void {
    // 同一の直接の親 n7 によって母数を一意に決定できる場合と、候補が複数残る場合。
    $cases=['共通母数'=>true,'3着内のみ'=>true,'5着内のみ'=>true,'同一標本の実測率'=>true,
            '別の母数もあるが親は特定済み'=>true,'5着内の分子だけ過大'=>true,'5着内だけ禁止資料に依存'=>true,
            '両方の分子が過大'=>false,'親に指定した母数が0'=>false,'母数なし'=>false,
            '別集計の母数のみ'=>false,'時刻違いの母数のみ'=>false,'母数の候補が複数'=>false,
            '集計別に成立'=>true,'別集計の5着内のみ成立'=>true];
    foreach ($cases as $label=>$known) {
        $s=$base;
        $s['n7']['d']='same7';
        $s['c37']=['f'=>'top3_count','v'=>0]+$s['n7'];
        $s['c57']=['f'=>'top5_count','v'=>2]+$s['n7'];
        $s['a7']=['d'=>'same7','source_kind'=>'DERIVED','p'=>['c37','n7']]+$s['a7'];
        $s['b7']=['f'=>'top5_rate','p'=>['c57','n7'],'v'=>0.2]+$s['a7'];
        switch ($label) {
            case '3着内のみ': unset($s['b7'],$s['c57']); break;
            case '5着内のみ': unset($s['a7'],$s['c37']); break;
            case '同一標本の実測率':
                foreach (['a7','b7'] as $id) { $s[$id]['source_kind']='RAW'; $s[$id]['p']=[]; }
                break;
            case '別の母数もあるが親は特定済み': $s['extra']=['v'=>20]+$s['n7']; break;
            case '5着内の分子だけ過大': $s['c57']['v']=11; break;
            case '5着内だけ禁止資料に依存':
                $s['forbidden']=['f'=>'corrected_opi']+$s['w7'];
                $s['b7']['p'][]='forbidden';
                break;
            case '両方の分子が過大': $s['c57']['v']=$s['c37']['v']=11; break;
            case '親に指定した母数が0': $s['n7']['v']=0; break;
            case '母数なし': unset($s['n7']); break;
            case '別集計の母数のみ':
                $s['n7']['d']='other7';
                $s['a7']['p']=['c37']; $s['b7']['p']=['c57'];
                break;
            case '時刻違いの母数のみ':
                $s['n7']['o']='2026-12-13T15:05:00+09:00';
                $s['a7']['p']=['c37']; $s['b7']['p']=['c57'];
                break;
            case '母数の候補が複数':
                $s['extra']=['v'=>20]+$s['n7'];
                $s['a7']['p']=['c37']; $s['b7']['p']=['c57'];
                break;
            case '集計別に成立': case '別集計の5着内のみ成立':
                $s['n57']=['d'=>'other7','v'=>15]+$s['n7'];
                $s['c57']=['d'=>'other7','v'=>3]+$s['c57'];
                $s['b7']=['d'=>'other7','p'=>['c57','n57']]+$s['b7'];
                if ($label==='別集計の5着内のみ成立') $s['n7']['v']=0;
                break;
        }
        foreach ([false,true] as $cited) {
            if ($cited && $label==='5着内だけ禁止資料に依存') continue;
            $refs=$cited?array_values(array_intersect(['a7','b7','n7','n57','extra'],array_keys($s))):[];
            trial40('H4',$label.($cited?' 引用':' 未引用'),'H4',$s,static function(array &$h) use($refs) {
                $h['family_review']['similar_value']['status']='DATA_MISSING';
                $h['family_review']['similar_value']['source_refs']=$h['score_evidence']['H4']['source_refs']=$refs;
            },$known?'FALSE_MISSING_H4':'');
        }
        if (in_array($label,['共通母数','同一標本の実測率','5着内の分子だけ過大','集計別に成立'],true)) {
            trial40('H4',$label.' 3着内を採点','complete',$s,static function(array &$h) {},'');
        }
    }
}

$counts40=$wrong40=[];
$base40=sample37('1st','complete')[0]['source_dict']['entries'];
foreach (['両方実測','9分のみ算出','6分のみ算出','両方算出','馬番順の同値','9分の実測から6位'] as $label)
    checkH2_40(rank40($label),$label,['r9_7','r7'],true);
foreach (['誤順位','同値の誤順位','別スロット','本人以外の脱落','本人の脱落','馬番重複で別馬不足',
          '複勝混入','過去着順混入','ゼロ価格','価格欠測','親一覧なし','未収録の親','別馬の順位',
          '両方算出で9分誤順位','両方算出で9分頭数不足'] as $label)
    checkH2_40(rank40($label),$label,['r9_7','r7'],false);
foreach (['両時点','片方のみ','別馬の補助資料','別指標','自身の元値も引用せず'] as $label) {
    $s=$base40;
    $parents=match ($label) { '片方のみ'=>['w7'], '別指標'=>['p7','w7'],default=>['t7','w7'] };
    $s['pct7']=['f'=>'win_odds_change_9_6','v'=>0,'unit'=>'ratio','dependency_role'=>'CONTEXT',
        'source_kind'=>'DERIVED','p'=>$parents,'h'=>[$label==='別馬の補助資料'?8:7]]+$s['w7'];
    $refs=$label==='自身の元値も引用せず'?['pct7']:['pct7','w7'];
    checkH2_40($s,$label,$refs,$label==='両時点');
}
checkH3_40($base40);
checkH4_40($base40);
$missed40=0;
foreach ($wrong40 as $failure=>$forms) {
    $missed40+=count($forms);
    echo $failure,' ',count($forms),'件 ',implode(',',$forms),PHP_EOL;
}
echo '採点の根拠 ',json_encode($counts40,JSON_UNESCAPED_UNICODE),' 計 ',array_sum($counts40),
    ' 不一致 ',$missed40,PHP_EOL;
exit((int)($wrong40!==[] || $counts40!==['H2'=>416,'H3'=>168,'H4'=>264]));
