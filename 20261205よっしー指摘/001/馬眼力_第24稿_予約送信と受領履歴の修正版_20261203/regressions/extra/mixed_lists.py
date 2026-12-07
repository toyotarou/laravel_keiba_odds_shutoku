"""Test the normal patrol with two independent venue lists and no explicitly named race."""
import argparse
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import subprocess
import tempfile

root = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--php', default='php')
parser.add_argument('--project', type=Path, default=root/'project')
args = parser.parse_args()
fixture = root/'regressions/main/isolation'
tokyo, test_race = '20261128-5-05-7-1','20261128-5-91-7-1'
text = (fixture/'publish.php').read_text()
begin = text.index("putenv('AUDIT_RACES='")
end = text.index('prepareField();', begin)
text = text[:begin] + """putenv('AUDIT_RACES='.getenv('MIXED_TARGET_GROUPS'));
putenv('AUDIT_DAILY_BUDGET=1000');
$GLOBALS['failGroup'] = getenv('MIXED_FAILED_GROUP') ?: null;
""" + text[end:]
text = text.replace("const KYOTO_ID = '20261128-5-08-7-1';","const KYOTO_ID = '20261128-5-91-7-1';")
text = text.replace("$copy->basho = '08';","$copy->basho = '91';")
assert "const KYOTO_ID = '20261128-5-91-7-1'" in text and "$copy->basho = '91'" in text
settings = dict(os.environ, PREMIUM_AUDIT_BASE=str(args.project.resolve()),
                PREMIUM_AUDIT_SCORE=str(root/'test_reference/ExpectedScoreService.php'),
                RECHECK_FORCE_VERSION='w2', RECHECK_CONTRACT_ROOT='')
with tempfile.TemporaryDirectory() as directory:
    tmp = Path(directory)
    sub = tmp/'isolation'
    sub.mkdir()
    (sub/'publish.php').write_text(text)
    (sub/'fixture.php').write_bytes((fixture/'fixture.php').read_bytes())
    (tmp/'role_reply.php').write_bytes((fixture.parent/'role_reply.php').read_bytes())
    def run(case):
        groups, failing = case
        output = subprocess.check_output([args.php, str(sub/'publish.php'), '09:56:35', '09:57:40'],
                    env=settings | {'MIXED_TARGET_GROUPS':groups, 'MIXED_FAILED_GROUP':failing}, text=True)
        rows = [json.loads(line) for line in output.splitlines()]
        first = rows[0]
        expected = {tokyo, test_race}
        if failing: expected.remove(tokyo if failing=='ALL' else test_race)
        pubs = {p['race']:p['horses'] for p in first['publications']}
        if pubs!={rid:[4] for rid in expected} or first['freeze']['targets']!=len(expected):
            raise ValueError((case, 'published at first patrol', first))
        sent = sorted(map(tuple, first['sends']))
        if sent != sorted((race,role) for race in expected for role in ('1st','2nd')):
            raise ValueError((case,'unexpected initial sends',sent))
        if list(first['freeze']['skipped'])!=([failing] if failing else []) or len(first['caught'])!=int(bool(failing)):
            raise ValueError((case,'incorrect fault attribution',first))
        for row in rows[1:]:
            if row['freeze']['targets']!=2 or row['caught']:
                raise ValueError((case,'group retry',row))
            for p in first['publications']:
                if [copy for copy in row['publications'] if copy['race']==p['race']] != [p]:
                    raise ValueError((case,'original publication changed or duplicated',row))
        return {'order':groups,'failed_list':failing or None,'first_publications':pubs,'next_targets':rows[1]['freeze']['targets']}
    cases = [(order, fail) for order in ['ALL,TEST','TEST,ALL'] for fail in ['','ALL','TEST']]
    with ThreadPoolExecutor(max_workers=2) as workers:
        for result in workers.map(run, cases):
            print(json.dumps(result, ensure_ascii=False), flush=True)
print('PASS six mixed venue-list controls with no explicit race ID', flush=True)
