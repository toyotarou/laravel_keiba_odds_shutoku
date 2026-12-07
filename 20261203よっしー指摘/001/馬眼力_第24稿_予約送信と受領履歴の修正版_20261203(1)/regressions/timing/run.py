"""Replay the schedule-change and repeated-withdrawal scenarios on independent, synthetic races."""
import argparse
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import subprocess

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('project', type=Path)
parser.add_argument('score_service', type=Path)
parser.add_argument('--php', default='php')
parser.add_argument('--output', type=Path)
args = parser.parse_args()
env = dict(os.environ, PREMIUM_AUDIT_BASE=str(args.project.resolve()),
           PREMIUM_AUDIT_SCORE=str(args.score_service.resolve()), RECHECK_FORCE_VERSION='w2',
           RECHECK_CONTRACT_ROOT='')
script = Path(__file__).with_name('withdrawal_intervals.php')
def invoke(case):
    proc = subprocess.run([args.php, script, case], text=True, capture_output=True, env=env)
    if proc.returncode or proc.stderr:
        raise RuntimeError(f'{case}: {proc.stdout}\n{proc.stderr}')
    return json.loads(proc.stdout)
names = invoke('--list')
with ThreadPoolExecutor(max_workers=3) as pool:
    results = list(pool.map(invoke, names))
if [r['case'] for r in results] != names:
    raise RuntimeError('One or more scenarios did not run')
text = ''.join(json.dumps(r, ensure_ascii=False) + '\n' for r in results)
if args.output:
    args.output.write_text(text)
print(text, end='')
