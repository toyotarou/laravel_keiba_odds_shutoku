"""python3 -B verification/registry42.py . php
圧縮辞書・表の試験と同じ材料を展開済みの出典にも渡す。正順と逆順、一覧と辞書を比較。
"""
import json
from collections import Counter
import os
from pathlib import Path
import subprocess
import sys

if not __debug__:
    raise SystemExit('最適化を外してください')
root=Path(sys.argv[1]).resolve()
php=sys.argv[2] if len(sys.argv)>2 else 'php'
checks=root/'checks42'
count=Counter()
env=dict(os.environ)
for switch in ('SAMPLE37_JSON','ALIAS_JSON','ABILITY_JSON','MKT_JSON','H4_JSON'):
    env.pop(switch,None)
print('PHP',subprocess.check_output([php,'-r','echo PHP_VERSION;'],text=True))
for source,flag in (('ability','ABILITY_JSON'),('alias','ALIAS_JSON'),('odds_case','MKT_JSON')):
    lines=subprocess.check_output([php,str(checks/(source+'.php')),str(root)],env={**env,flag:'1'}).splitlines()
    assert len(lines)=={'ability':8,'alias':18,'odds_case':10}[source]
    for line in lines:
        data=json.loads(line)
        one,two,baseline,merged,_=data[-5:]
        accept=(data[1]==0)==data[2].endswith('採点済') if source=='alias' else not data[1]
        assert len(baseline)==4 and all((ans=='受理')==accept for ans in baseline)
        t=two[0]['source_table']
        rows=[dict(zip(t['columns'],row,strict=True)) for row in t['rows']]
        for reverse in (True,False):
            ordered=rows[::-1] if reverse else rows
            for by_key in (True,False):
                registry={row['source_ref']:row for row in ordered} if by_key else ordered
                packets=[]
                for f,a,r in (one,two):
                    clone={k:v for k,v in f.items() if k not in ('source_dict','source_table')}
                    clone['source_registry']=registry
                    packets.append([clone,a,r])
                raw=subprocess.check_output([php,str(checks/'saved_case.php'),str(root)],
                         input=json.dumps([packets,merged],ensure_ascii=False).encode(),env=env)
                answers,ok=json.loads(raw)
                assert ok==accept and answers==baseline,(source,reverse,by_key,baseline,answers)
                count[source]+=len(answers)
assert sum(count.values())==576
print('展開済み出典と圧縮時の判定照合',dict(count),'計',sum(count.values()),'不一致0')
