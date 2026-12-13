"""両役回答と統合の照合。指定例 python3 -B check_joint_roles19.py 展開先 [php]"""
from pathlib import Path
from itertools import combinations
from collections import Counter
import sys, subprocess, json, random
if not __debug__: raise SystemExit("最適化を外してください")
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root))
import quota_checks as qc
from verify_all import trial
from yellow_621 import project
php=sys.argv[2] if len(sys.argv)>2 else 'php'
script=r"""
require $argv[1].'/php/Bands621.php';
use App\Support\Baganriki\Bands621;
$n=[];
while (($line=fgets(STDIN))!==false){
  [$tag,$good,$method,$args]=json_decode($line,true,100,JSON_THROW_ON_ERROR);
  $ok=true; $msg='';
  try { Bands621::$method(...$args); }
  catch (InvalidArgumentException $e){ $ok=false; $msg=$e->getMessage(); }
  if($ok!==$good)throw new Exception($tag.' '.$msg.' '.$line);
  $n[$tag]=1+($n[$tag]??0);
}
echo json_encode($n);
"""
p=subprocess.Popen([php,'-r',script,str(root)],stdin=subprocess.PIPE,stdout=subprocess.PIPE,text=True)
def send(tag,good,method,*args):
    print(json.dumps((tag,good,method,args),separators=(',',':')),file=p.stdin)
def quota(cap,m):
    s=sum(cap)
    k=min(4,s) if s<=8 else 5 if s<=13 else 6 if s<=15 else 7
    table={4:['310','220','211'],5:['410','320','221'],6:['420','321','321'],7:['520','331','331']}
    q=[k,0,0] if k<4 else list(map(int,table[k][m]))
    for src,first,second in ((2,1,0),(1,2,0),(0,1,2)):
        while q[src]>cap[src]:
            q[src]-=1
            if q[first]<cap[first]:q[first]+=1
            elif q[second]<cap[second]:q[second]+=1
    return q
def abd(q):return dict(zip('ABD',q,strict=True))
rng=random.Random(62119)
tests=0
frozen_ties=0
for n in range(1,19):
    frozen=rng.sample(range(1,19),n)
    yellow=project({h:i+2 for i,h in enumerate(frozen)})
    band=dict(zip(frozen,'AAAAAABBBBBBDDDDXX'))
    for m,mode in enumerate(('FIRM','MIXED','VOLATILE')):
        q=quota([sum(b==key for b in band.values()) for key in 'ABDX'],m)
        roles=[]
        for name in ('1st','2nd'):
            own=q[:] if name=='1st' or sum(q)<=5 else [5-q[1]-q[2],q[1],q[2]]
            f,a,_=trial('T'+str(n),yellow,own,name,False)
            for doc in (f,a):
                doc.update(allocation_mode=mode,quota=abd(q),role_cap=sum(own),target_count=sum(q))
            send('reply_ok',True,'checkReply',f,a)
            send('wrong_role_cap',False,'checkReply',dict(f,role_cap=sum(own)+1),dict(a,role_cap=sum(own)+1))
            if sum(q)>5:
                other=q if name=='2nd' else [5-q[1]-q[2],q[1],q[2]]
                # 両方に同じ別役の枠を転記した場合もエラーとする。
                wrong=dict(role_cap=sum(other),role_quota=abd(other))
                send('wrong_role_quota',False,'checkReply',dict(f,**wrong),dict(a,**wrong))
            roles.append(a['selection_ranks'])
        for k in range(min(n,2)+1):
            for removed in combinations(frozen,k):
                live=[h for h in frozen if h not in removed]
                caps=[sum(band[h]==b for h in live) for b in 'ABDX']
                live_q=quota(caps,m)
                assert qc.allocate(qc.BASE,n,m,[frozen.index(h)+1 for h in removed]*2)[1]==tuple(live_q)
                # 固定順位を保持。各役で同順位なら馬番の小さい順に一度ずつ採用。
                order={}
                for b in 'ABD':
                    order[b]=[]
                    for pair in zip(roles[0][b],roles[1][b],strict=True):
                        for h in sorted(pair):
                            if h in live and h not in order[b]:order[b].append(h)
                    if k:
                        compact=[[h for h in r[b] if h in live] for r in roles]
                        wrong=sorted(order[b],key=lambda h:(min(group.index(h) for group in compact),h))
                        if wrong[:live_q['ABD'.index(b)]]!=order[b][:live_q['ABD'.index(b)]]: frozen_ties+=1
                expected=tuple(h for b,limit in zip('ABD',live_q) for h in order[b][:limit])
                picked,short=qc.merge_example(frozen,roles,live_q,removed*2,mode=m)
                assert picked==expected and not any(short)
                result=dict(band_order=order,public_candidates=list(expected[::-1]),actual_quota=abd(live_q),fill=[],shortfalls=[])
                send('merge_ok',True,'checkMerge',f['runners'],live,result,mode)
                if removed:
                    # 取消馬を候補に含めず、加点や根拠だけに残したケース。
                    for key in ('agreement_bonus','public_proof_hashes'):
                        send('cancelled_'+key,False,'checkMerge',f['runners'],live,{**result,key:{removed[0]:1}},mode)
                if any(band[h]=='X' for h in live):
                    ref=next(h for h in live if band[h]=='X')
                    send('ref_bonus',False,'checkMerge',f['runners'],live,dict(result,agreement_bonus={ref:1}),mode)
                tests+=1
p.stdin.close()
counts=json.loads(p.stdout.read())
assert p.wait()==0 and counts['merge_ok']==tests and counts['reply_ok']==108
print('集計',counts)
print('統合の照合',tests,'件。取消馬の順位を詰めてしまうと上位順または集合が変わる帯',frozen_ties,'件を含む。')
print('合成した1〜18頭、3配分、両役で全件一致。全馬適格、独立根拠数同一、一致加点0の設定。')
