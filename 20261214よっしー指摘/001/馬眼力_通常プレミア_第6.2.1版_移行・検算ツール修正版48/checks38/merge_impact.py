"""合成18頭の回答を統合。独立根拠数同一、両役一致加点0の同梱検算ルールを使う。"""
import sys, os, json, subprocess
from pathlib import Path
if len(sys.argv)!=2 or not __debug__: raise SystemExit('python3 -B merge_impact.py 展開先')
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root))
from quota_checks import merge_example
from yellow_621 import project,compare
php=os.environ.get('CHECK_PHP','php')
sample=Path(__file__).with_name('regression.php')
data=subprocess.check_output([php,str(sample),str(root)],env=dict(os.environ,SAMPLE37_JSON='1'))
inputs={}
for line in data.splitlines():
    tag,f,a,r=json.loads(line)
    inputs[tag,f['ai_role']]=(f,a)
book=project({h:h+5 for h in range(1,19)})
orders={}
for tag in ('complete','H2_GENUINE','H2','H3','H4','H5','V2'):
    for role in ('1st','2nd'):
        f,a=inputs[tag,role]
        if tag!='H2_GENUINE': assert f==inputs['complete',role][0]
        assert f['yellow_expected_v2']['rows']==book['rows']
        for band in 'ABD':
            baseline=a['band_ranks'][band]
            totals=[a['horses'][h-1]['total_score'] for h in baseline]
            report,order,points=compare(book['groups'][band],baseline,totals,a['role_quota'][band])
            assert a['yellow_reviews'][band]==report and a['selection_ranks'][band]==order
        orders[tag,role]=a['selection_ranks']
print('個別回答の検査を意図的に省いた対照実験。採否の検査は gate38.php で実施。独立根拠数は同じ、一致加点0')
for tag in ('complete','H2_GENUINE','H2','H3','H4','H5','V2'):
    for x,y in ([(tag,tag)] if tag in ('complete','H2_GENUINE') else [(tag,'complete'),('complete',tag),(tag,tag)]):
        ranks=[orders[x,'1st'],orders[y,'2nd']]
        chosen,gaps=merge_example(range(1,19),ranks,(3,3,1),mode=1)
        assert gaps==(0,0,0)
        assert chosen==(1,2,3,7,8,(10 if x==y=='complete' else 9),14)
        merged={b:sorted(ranks[0][b],key=lambda k:(min(v[b].index(k) for v in ranks),k)) for b in 'ABD'}
        assert chosen==tuple(merged['A'][:3]+merged['B'][:3]+merged['D'][:1])
        result={'band_order':merged, 'selection_enabled':True,'public_candidates':chosen,
                'allocation_mode':'MIXED','actual_quota':dict(A=3,B=3,D=1),'shortfalls':[],'fill':[]}
        code=r"""require $argv[1].'/php/Bands621.php';
        [$runners,$res]=json_decode(stream_get_contents(STDIN),true,64,JSON_THROW_ON_ERROR);
        App\Support\Baganriki\Bands621::checkMerge($runners,range(1,18),$res,'MIXED');"""
        subprocess.run([php,'-r',code,str(root)],input=json.dumps([f['runners'],result]).encode(),check=True)
        print('1st',x,'2nd',y,'候補',chosen,'統合の形式のみ受理')
