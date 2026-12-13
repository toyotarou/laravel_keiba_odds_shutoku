"""python3 -B scores.py EXTRACTED_PATH [php]. Saved race prices with synthetic scores and ties."""
import sys, json, subprocess
from pathlib import Path
from collections import Counter
from itertools import product
from fractions import Fraction as F
from decimal import Decimal as D, localcontext
from copy import deepcopy
root=Path(sys.argv[1]).resolve()
php=sys.argv[2] if len(sys.argv)>2 else 'php'
sys.path.insert(0,str(root))
from verify_all import trial
import quota_checks as q, yellow_621 as y
if not __debug__:raise SystemExit('assertions required')
races=y.parse_cases((root/'odds_15.json').read_bytes())
medians=list(map(D,'3.20 4.60 6.30 8.40 10.90 14.30 16.30 20.20 24.90 29.30 38.00 55.10 71.40 81.00 118.75 146.05 153.55 197.20'.split()))
priors=list(map(F,'31/52 21/52 19/52 15/52 11/51 11/51 5/26 5/26 5/26 5/26 5/52 11/156 11/156 11/156 1/23 1/23 1/23 1/23'.split()))
c=Counter()
def scores_for(odds):
    with localcontext() as ctx:
        ctx.prec=90
        results={}
        for rank,(h,o) in enumerate(odds.items()):
            p=priors[rank]
            odds_ratio=(o/medians[rank])**D('1.102903301455')
            results[h]=100/(1+D(p.denominator-p.numerator)/p.numerator*odds_ratio)
        return results
def doubled(vals):
    return {h:1+sum((x>=v)+(x>v) for x in vals.values()) for h,v in vals.items()}
def build(rid,odds,role,on,mode,test,prices):
    goal,quota,_=q.allocate(q.BASE,len(odds),mode)
    own=quota if role=="1st" else q.second(quota,5)
    yellow=y.project(odds)
    f,a,r=trial(rid,yellow,own if on else None,role,False)
    label=['FIRM','MIXED','VOLATILE'][mode]
    for obj in (f,a):
        obj.update(snapshot_hash='0'*64, mode=label if on else 'UNKNOWN',
                   mode_status='CONFIRMED' if on else 'UNRESOLVED', mode_policy_id='test',learning_stage='COLLECT_ONLY',
                   quota=dict(zip('ABD',quota)) if on else None, target_count=goal, role_cap=sum(own) if on else 0,
                   allocation_mode=label if on else None)
    rows={item['horse_no']:item for item in a['horses']}
    for h,row in rows.items():
        for ev,family in zip(row['evidence'],('ability','market')):
            ev['family']=family
        # Equal totals in all three groups: break ties by V then horse number.
        v=0 if test==0 else h%4 if test==1 else (h+2)%9
        s=dict(H1=20-v,H2=12,H3=0,H4=8,H5=1,V2=v,V5=3)
        row.update(scores=s,**y.summary(s))
        assert row['observed_cap']==86 and row['total_score']==44
    chosen=[]
    for b in 'ABD':
        pool=yellow['groups'][b]
        order=sorted(pool,key=lambda h:(-rows[h]['scores']['V2'],h))
        a['band_ranks'][b]=order
        rev,selected,pts=y.compare(pool,order,[44]*len(order),a['role_quota'][b] if on else None,enabled=on)
        k=0 if not on else a['role_quota'][b]
        expect=order[:]
        if not on: decision='SELECTION_DISABLED'
        elif 0<k<len(order):
            rx=doubled({h:prices[h] for h in pool})
            left,right=(F(90*44,86)+F(5*(2*len(pool)-rx[order[i]]),len(pool)-1) for i in (k-1,k))
            decision='SWAP' if right>left else 'KEEP'
            if decision=='SWAP':expect[k-1],expect[k]=expect[k],expect[k-1]
        else:decision='NO_BOUNDARY'
        assert selected==expect and rev['decision']==decision
        a['selection_ranks'][b]=selected
        a['yellow_reviews'][b]=rev
        c[decision]+=1
        chosen.extend(expect[:k])
    a['public_candidates']=chosen
    for h,row in rows.items():
        row['public_candidate']=h in chosen
        code='SELECTION_DISABLED' if not on else 'REFERENCE_ONLY' if row['band']=='REF' else 'BAND_QUOTA'
        row['nonselect_reason']=None if h in chosen else dict(code=code,reason='test')
    r['horses']=deepcopy(a['horses'])
    for row in r['horses']:
        del row['public_candidate'],row['nonselect_reason']
    r['base_ranks']=deepcopy(a['band_ranks'])
    return json.dumps([f,a,r])
for rid,odds in races.items():
    costs=scores_for(odds)
    yellow=y.project(odds)
    assert yellow['global_ranks']==doubled(costs)
    assert yellow['top']==sorted(odds,key=lambda h:-costs[h])[:6]
    c['races']+=1
    for grp in yellow['groups'].values():
        for h in grp:
            assert abs(grp[h].c-costs[h])<D('1e-86')
            c['values']+=1
    packets=[build(rid,odds,role,on,mode,t,costs) for role,on,mode,t in product(['1st','2nd'],[True,False],range(3),range(3))]
    proc=subprocess.run([php,str(root/'php/cross.php')],input='\n'.join(packets)+'\n',text=True,capture_output=True,check=True)
    assert int(proc.stdout)==len(packets)
    c['php_pairs']+=len(packets)
print(dict(c))
