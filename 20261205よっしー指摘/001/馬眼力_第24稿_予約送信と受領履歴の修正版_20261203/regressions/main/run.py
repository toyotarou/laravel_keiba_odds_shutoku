"""Exercise the actual freeze, three read APIs and two-race patrol using an offline fixture."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

here = Path(__file__).resolve().parent
php = sys.argv[1] if len(sys.argv)>1 else 'php'
env = dict(os.environ)
project = Path(env['PREMIUM_AUDIT_BASE'])
def run(script, args=(), settings=None, capture=False):
    return subprocess.run([php, str(here/script), *args], check=True, env=env | (settings or {}),
                          text=True, stdout=subprocess.PIPE if capture else None).stdout

with tempfile.TemporaryDirectory() as td:
    source = project / 'storage/app/baganriki/prompts/expected'
    invalid = Path(td)/'expected'
    shutil.copytree(source, invalid)
    config = invalid/'config/contract.json'
    data = json.loads(config.read_text())
    data['prompt_version'] = 'regression-fixture'
    config.write_text(json.dumps(data, ensure_ascii=False))
    for version in ['w1', 'w2']:
        settings = {'RECHECK_FORCE_VERSION':version, 'RECHECK_CONTRACT_ROOT':''}
        run('unpublished.php', settings=settings)
        run('bad_config.php', settings=settings | {'RECHECK_CONTRACT_ROOT':str(invalid)})

tokyo, kyoto = '20261128-5-05-7-1', '20261128-5-08-7-1'
for clock, second in [('09:56:05','09:56:40'), ('09:57:25','09:58:25')]:
    for case in ['control','invalid-quote','db-once']:
        for order in ['normal','reverse']:
            rows=[json.loads(x) for x in run('isolation/publish.php', [clock, second, case, order],
                  {'RECHECK_FORCE_VERSION':'w2', 'RECHECK_CONTRACT_ROOT':''}, True).splitlines()]
            first=rows[0]
            if first['freeze']['targets']!=2 or [r[1] for r in first['sends'] if r[0]==kyoto]!=['1st','2nd']:
                raise ValueError((case, order, clock, 'Kyoto freeze/send', first))
            for row in rows:
                pubs=[p for p in row['publications'] if p['race']==kyoto]
                if len(pubs)!=1 or pubs[0]['horses']!=[4] or pubs[0]['at']!=next(p['at'] for p in first['publications'] if p['race']==kyoto):
                    raise ValueError((case, order, clock,'Kyoto publication',row))
            if len(first['caught'])!=int(case=='db-once') or (case=='db-once' and tokyo not in first['freeze']['skipped']):
                raise ValueError((case, order, clock, 'exception accounting',first))
            if case=='db-once' and clock=='09:56:05' and not any(p['race']==tokyo for p in rows[1]['publications']):
                raise ValueError((case, order, clock, 'Tokyo recovery'))
print('PASS #16 two clocks × two target orders × three fault conditions, three patrols each')
