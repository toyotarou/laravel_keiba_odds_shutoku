<?php
declare(strict_types=1);
// php units.php 修正版41の展開先
use App\Support\Baganriki\Bands621 as B;
if(PHP_SAPI!=='cli'||$argc!==2)exit(2);
require_once $argv[1].'/checks38/regression.php';
$n=$diff=0;
foreach(['H1'=>['着'=>true,'rank'=>true,'順位'=>true,'人気'=>false,'倍'=>false,'頭'=>false],
    'H2'=>['人気'=>true,'rank'=>true,'順位'=>true,'着'=>false,'倍'=>false,'頭'=>false],
    'H3最下位'=>['人気'=>true,'rank'=>true,'順位'=>true,'着'=>false,'倍'=>false,'頭'=>false],
    'H3断層'=>['ratio'=>true,'倍'=>true,'秒'=>false,'頭'=>false,'件'=>false,'走'=>false]] as $test=>$data){
foreach($data as $unit=>$ok){
    $src=sample37('1st','complete')[0]['source_dict']['entries'];
    if ($test==='H1') $src['f7']['unit']=$unit;
    if ($test==='H2') {
        $src['rank97']=['f'=>'win_rank','v'=>7,'unit'=>$unit]+$src['t7'];
        $src['r7']['unit']=$unit;
    }
    if ($test==='H3最下位') $src['r18']['unit']=$unit;
    if ($test==='H3断層') $src['P7']['unit']=$src['W7']['unit']=$unit;
    $pair=[];$answers=[];
    foreach(['1st','2nd'] as $role){
        [$f,$a,$r]=sample37($role,'complete');
        if($role==='1st')$f['source_dict']['entries']=$src;
        else{
            $f['source_table']['rows']=[];
            foreach($src as $ref=>$s){
                $line=[$ref];
                foreach (['f','v','s','scope','h','dependency_role','source_kind','p','unit','o','a'] as $field) $line[]=$s[$field]??null;
                $f['source_table']['rows'][]=$line;
            }
        }
        $pair[]=$f;
        if ($test==='H2') {
            $h=&$a['horses'][6];
            $h['family_review']['market']['source_refs']=$h['score_evidence']['H2']['source_refs']=['rank97','r7'];
            $h['family_review']['market']['reason']=$h['score_evidence']['H2']['reason']='9分前と6分前の単勝人気はともに7位';
            $r['horses'][6]=array_diff_key($h,['public_candidate'=>1,'nonselect_reason'=>1]);unset($h);
        }
        foreach(['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$resp) {
            try{B::$method($f,$resp,true);$got='受理';}catch(InvalidArgumentException $e){$got=$e->getMessage();}
            ++$n;
            $diff+=(int)(($got==='受理')!==$ok);$answers[]=$got;
        }
    }
    B::checkFrozenPair($pair[0],$pair[1],true);
    echo "$test 単位=$unit 期待=",($ok?'受理':'拒否'),' 実際=',json_encode(array_count_values($answers),JSON_UNESCAPED_UNICODE),"\n";
}}
echo "検査 $n 不一致 $diff\n";
exit((int)($diff>0));
