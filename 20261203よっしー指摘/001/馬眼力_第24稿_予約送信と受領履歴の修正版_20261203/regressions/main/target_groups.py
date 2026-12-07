"""Check order, scoped failure, recovery and the existing daily budget gate via normal patrols."""
import json
import os
from pathlib import Path
import subprocess
import sys

php = sys.argv[1]
script = Path(__file__).resolve().parent / 'isolation/publish.php'
tokyo = '20261128-5-05-7-1'
kyoto = '20261128-5-08-7-1'
settings = dict(os.environ, RECHECK_FORCE_VERSION='w2', RECHECK_CONTRACT_ROOT='', AUDIT_DAILY_BUDGET='')
for group in ['TEST', 'ALL']:
    for fault in ['control','group-failure','no-budget'] if group=='ALL' else ['control','group-failure']:
        for order in ['normal','reverse']:
            rows = [json.loads(line) for line in subprocess.check_output(
                [php,str(script),'09:57:25','09:58:25',fault,order,group],
                env=settings,text=True).splitlines()]
            first = rows[0]
            if fault=='no-budget':
                if any(row['sends'] or row['publications'] for row in rows):
                    raise ValueError('Unbudgeted ALL processed an AI request')
                continue
            if (group in first['freeze']['skipped'])!=(fault=='group-failure') or len(first['caught'])!=int(fault=='group-failure'):
                raise ValueError(('list failure accounting',group,order,fault,first))
            count = 2 if group=='ALL' and fault=='control' else 1
            if first['freeze']['targets']!=count:
                raise ValueError(('unique target count',group,order,fault,first))
            if [role for rid,role in first['sends'] if rid==kyoto]!=['1st','2nd']:
                raise ValueError(('first patrol did not handle independent race',first))
            expected = [{'race':kyoto,'at':'2026-11-28 09:57:27.000000','horses':[4]}]
            for row in rows:
                if [p for p in row['publications'] if p['race']==kyoto]!=expected:
                    raise ValueError(('missing or duplicated publication',group,order,fault,row))
            if fault=='group-failure' and (any(row['caught'] for row in rows[1:])
                  or rows[1]['freeze']['targets']!=(2 if group=='ALL' else 1)):
                raise ValueError(('wildcard list was not retried',group,order))
            print(f'PASS target list {group} {fault} {order}',flush=True)
print('PASS target lists, ten configuration/order cases and three patrols each',flush=True)
