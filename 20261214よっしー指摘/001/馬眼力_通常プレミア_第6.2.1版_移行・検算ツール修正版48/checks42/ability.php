<?php
declare(strict_types=1);
// php ability.php 展開先。凍結入力ごとに同一の能力資料と単勝で、V2既知と欠測の両方を調べる。
use App\Support\Baganriki\Bands621 as B;
if (PHP_SAPI!=='cli'||$argc!==2) exit(2);
require_once $argv[1].'/checks38/regression.php';
function abilityPacket(string $role,string $type,bool $missing): array {
    [$f,$a,$r]=sample37($role,$missing?'V2':'complete');
    $src=sample37('1st','complete')[0]['source_dict']['entries'];
    $base=$src['f7'];
    $field='past_top3_rate';$value=0.5;$unit='rate';$kind='DERIVED';$parents=['hits7','runs7'];
    $src['hits7']=['f'=>'past_top3_count','unit'=>'count','v'=>5]+$base;
    $src['runs7']=['f'=>'past_runs_count','unit'=>'count','v'=>10]+$base;
    $observation='過去10走中3着内5回';
    if ($type==='着順') {
        $field='finish';$value=2;$unit='rank';$kind='RAW';$parents=[];$observation='過去走2着';
    } elseif ($type==='実測率') {
        $kind='RAW';$parents=[];
    } elseif ($type==='5着内率') {
        $field='past_top5_rate';$src['hits7']['f']='past_top5_count';$observation='過去10走中5着内5回';
    }
    $src['f7']=['f'=>$field,'unit'=>$unit,'v'=>$value,'source_kind'=>$kind,'p'=>$parents]+$base;
    if ($kind==='DERIVED') {
        $src['f7']['formula_id']='past_count_ratio';
        $src['f7']['formula_version']='v1';
    }
    $h=&$a['horses'][6];
    $h['evidence'][0]['facts'][0]['value']=$value;
    $h['explanation']=$h['evidence'][0]['observation']=$h['score_evidence']['H1']['reason']=$observation;
    $h['score_evidence']['V2']=['source_refs'=>['f7','w7'],'reason'=>$missing?'能力と価格の対応を確認できず':'過去実績と単勝12倍から加点なし'];
    $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);
    unset($h);
    if ($role==='1st') $f['source_dict']['entries']=$src;
    else {
        $f['source_table']['columns'][]='formula_id';
        $f['source_table']['columns'][]='formula_version';
        $f['source_table']['rows']=[];
        foreach($src as $ref=>$s) {
            $line=[$ref];
            foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a','formula_id','formula_version'] as $key) $line[]=$s[$key]??null;
            $f['source_table']['rows'][]=$line;
        }
    }
    return [$f,$a,$r];
}
if (realpath($_SERVER['SCRIPT_FILENAME']??'')!==__FILE__) return;
$n=$diff=0;$json=getenv('ABILITY_JSON')==='1';
foreach(['着順','実測率','3着内率','5着内率'] as $type) {
    $same=null;
    foreach ([false,true] as $missing) {
        $one=abilityPacket('1st',$type,$missing); $two=abilityPacket('2nd',$type,$missing);
        if ($same!==null&&$same!==[$one[0],$two[0]]) throw new RuntimeException('入力差');
        $same=[$one[0],$two[0]];
        B::checkFrozenPair($one[0],$two[0],true);
        $status=[];
        foreach ([$one,$two] as [$f,$a,$r]) {
            B::checkYellowInput($f,true);
            foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$reply) {
                try {B::$method($f,$reply,true);$actual='受理';}
                catch (InvalidArgumentException $e) {$actual=$e->getMessage();}
                $status[]=$actual;
                ++$n;
                $diff+=(int)(($actual==='受理')===$missing);
            }
        }
        $merge='未実施';
        $result=['selection_enabled'=>true,'allocation_mode'=>'MIXED','buy_recommended'=>false,
           'public_candidates'=>$one[1]['public_candidates'],'band_order'=>$one[1]['selection_ranks'],
           'fill'=>[],'shortfalls'=>[],'actual_quota'=>$one[0]['quota']];
        if ($status===array_fill(0,4,'受理')) {
            if ($one[1]['selection_ranks']!==$two[1]['selection_ranks']) throw new RuntimeException('両役の順位不一致');
            B::checkMerge($one[0]['runners'],range(1,18),$result,'MIXED');
            $merge=implode(',',$result['public_candidates']);
        }
        if ($json) echo json_encode([$type,$missing,$one,$two,$status,$result,$merge],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),"\n";
        else echo implode("\t",[$type,$missing?'V2 欠測、拒否期待':'V2 0点、受理期待',...$status,$one[1]['yellow_reviews']['B']['decision'],$merge]),"\n";
    }
}
if (!$json) { echo "判定 $n 不一致 $diff\n";exit((int)($diff>0)); }
