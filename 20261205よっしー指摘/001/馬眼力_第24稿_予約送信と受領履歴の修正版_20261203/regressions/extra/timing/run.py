"""Verify the provenance of delayed callbacks against the published schedule history."""
import argparse
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import subprocess

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('kit', type=Path, help='Extracted preceding fix9 delivery')
parser.add_argument('project', type=Path, help='Patched or original project/')
parser.add_argument('--php', default='php')
parser.add_argument('--output', type=Path, required=True)
parser.add_argument('--observe', action='store_true', help='Collect pre-fix results without assertions')
args = parser.parse_args()
script = Path(__file__).with_name('schedule_crossing.php')
kit = args.kit.resolve()
env = {**os.environ, 'PREMIUM_AUDIT_BASE': str(args.project.resolve()),
       'PREMIUM_AUDIT_SCORE': str(kit/'test_reference/ExpectedScoreService.php'),
       'PREMIUM_AUDIT_FIXTURES': str(kit/'regressions/timing')}
cases = [(freeze, start, cycles, should_cancel, 'repair')
         for freeze in ['after-callback','before-callback','before-changes']
         for start,cycles,should_cancel in [('09:56:31.000000',0,True),
                                             ('09:56:31.000000',1,False),
                                             ('09:56:33.500000',1,True),
                                             ('09:56:31.000000',2,False),
                                             ('09:56:33.500000',2,False),
                                             ('09:56:35.500000',2,True)]]
for phase, source in [('between-commit-and-callback','repair'), ('legacy-receipt','repair'),
                     ('before-changes','patrol'), ('before-changes','import')]:
    for start, current in [('09:56:33.500000',False), ('09:56:35.500000',True)]:
        cases.append((phase,start,2,current,source))
def run(case):
    freeze, start, cycles, should_cancel, source = case
    proc = subprocess.run([args.php, script, freeze, start, str(cycles), source],
        text=True, capture_output=True, env=env)
    if proc.returncode or proc.stderr:
        raise RuntimeError(f'{case}: {proc.stdout}\n{proc.stderr}')
    out = json.loads(proc.stdout)
    out['expected_withdrawn'] = [4] if should_cancel else []
    expected = (14, ['1st:OK','2nd:OK'], out['expected_withdrawn'], 13 if should_cancel else 14,
                5 if should_cancel else 6, [[]] if should_cancel else [[4]])
    observed = tuple(out[k] for k in ['frozen','roles','withdrawn','active','target','publications'])
    out['matches'] = observed == expected
    return out
with ThreadPoolExecutor(max_workers=4) as pool:
    results = list(pool.map(run, cases))
args.output.write_text(''.join(json.dumps(r,ensure_ascii=False)+'\n' for r in results))
matched = sum(row['matches'] for row in results)
print(f'{matched}/{len(results)} matched')
if not args.observe and matched != len(results):
    raise SystemExit(1)
