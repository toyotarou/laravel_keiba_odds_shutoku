# python3 -B merged.py <extracted> <php>
import random, json,sys,subprocess,pathlib
from collections import Counter
root=pathlib.Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root))
import quota_checks as q
R=random.Random(20261213)
proc=subprocess.Popen([sys.argv[2],str(pathlib.Path(__file__).with_suffix('.php')),str(root)],stdin=subprocess.PIPE,text=True)
def send(tag, good, result):
 print(json.dumps([tag,good,runners,active,mode,result],separators=(',',':')),file=proc.stdin)
for n in range(1,19):
 for m,mode in enumerate(['FIRM','MIXED','VOLATILE']):
  for i in range(50):
   frozen=R.sample(range(1,19),n)
   byh={h:('A' if j<6 else 'B' if j<12 else 'D' if j<16 else 'REF') for j,h in enumerate(frozen)}
   runners=[dict(horse_no=h,win_rank=j+1,band=byh[h]) for j,h in enumerate(frozen)]
   R.shuffle(runners)
   gone=R.sample(frozen,R.randint(0,n) if i%2 else int(i%3!=0))
   active=[h for h in frozen if h not in gone]
   R.shuffle(active)
   roles=[]
   for a in range(1+i%2):
    roles.append({b:[h for h in R.sample(frozen,n) if byh[h]==b and R.random()<.6] for b in 'ABD'})
   target,caps,missing=q.allocate(q.BASE,n,m,[frozen.index(h)+1 for h in gone])
   picks,shorts=q.merge_example(frozen,roles,caps,gone+gone,mode=m)
   ranking={b:sorted({h for r in roles for h in r[b] if h in active},key=lambda h:(min(r[b].index(h) for r in roles if h in r[b]),h)) for b in 'ABD'}
   actual={b:sum(byh[h]==b for h in picks) for b in 'ABD'}
   fill=[]
   extras={b:ranking[b][cap:] for b,cap in zip('ABD',caps)}
   for b,cap in zip('DBA',caps[::-1]):
    for _ in range(cap-len(ranking[b])):
     d=next((d for d in 'BD' if d!=b and extras[d]),None)
     if d: fill.append(dict(requested=b,actual=d,horse_no=extras[d].pop(0)))
   shortfalls=[dict(band=b,missing=k,requested=c,filled=c-k) for b,k,c in zip('ABD',shorts,caps) if k]
   picks=list(picks)
   R.shuffle(picks)
   result=dict(band_order=ranking,public_candidates=picks,fill=fill,actual_quota=actual,shortfalls=shortfalls)
   send('valid',True,result)
   if gone: send('cancelled',False,{**result,'public_candidates':picks+[R.choice(gone)]})
   refs=[h for h in active if byh[h]=='REF']
   if refs: send('ref',False,{**result,'public_candidates':picks+[refs[0]]})
   if picks: send('shortfall_omitted',False,{**result,'public_candidates':picks[:-1],'actual_quota':{b:sum(byh[h]==b for h in picks[:-1]) for b in 'ABD'}})
   if len(fill)>1: send('fill_order',False,{**result,'fill':list(reversed(fill))})
   for b in 'ABD':
    selected,others=ranking[b][:actual[b]],ranking[b][actual[b]:]
    if selected and others:
     send('order',False,{**result,'band_order':{**ranking,b:others+selected}})
proc.stdin.close()
raise SystemExit(proc.wait())
