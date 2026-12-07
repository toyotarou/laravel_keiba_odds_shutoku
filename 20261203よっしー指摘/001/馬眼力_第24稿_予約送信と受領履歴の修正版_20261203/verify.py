"""Run the shipped and newly added regressions against the packaged or specified project."""
import argparse
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

def main():
    root = Path(__file__).resolve().parent
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php', default='php')
    parser.add_argument('--project', type=Path, default=root/'project')
    args = parser.parse_args()
    php = shutil.which(args.php)
    if not php:
        parser.error('PHP CLI is required')
    php = str(Path(php).resolve())
    project = args.project.resolve()
    groups = root/'regressions'
    env = {k:v for k,v in os.environ.items() if not k.startswith(('BAGANRIKI_', 'PREMIUM_AUDIT_', 'RECHECK_', 'PYTHONOPTIMIZE'))}
    env.update(PREMIUM_AUDIT_BASE=str(project), PREMIUM_AUDIT_SCORE=str(root/'test_reference/ExpectedScoreService.php'))
    with tempfile.TemporaryDirectory() as td:
        suite = Path(td)/'suite'
        shutil.copytree(root/'suite', suite)
        work = suite/'work'
        work.mkdir()
        for name, rel in json.loads((root/'work-files.json').read_text()).items():
            shutil.copyfile(project/rel, work/name)
        env['PREMIUM_AUDIT_PACKAGE'] = str(suite)
        def run(*args):
            subprocess.run([str(a) for a in args], env=env, check=True)
        def stage(label, *args):
            print(label, flush=True)
            run(*args)
        run(php,'-r',"""foreach (['mbstring','pdo_sqlite','pcntl'] as $e) if (!extension_loaded($e)) {fwrite(STDERR,"Required: $e\\n");exit(1);}""")
        stage('Original regression suite with withdrawal, gap and historical cases', sys.executable, suite/'run_tests.py', '--php', php)
        stage('SQLite freeze', php, suite/'optional/sqlite_freeze.php', work)
        stage('SQLite receipt', php, suite/'optional/sqlite_receipt.php', work)
        stage('01/10 owner recovery', php, groups/'worker/ownership.php', project)
        stage('01 patrol phases', php, groups/'worker/sweep_phase.php', project)
        stage('02/08 official schedule and duplicate withdrawals', php, groups/'timing/withdrawal_intervals.php')
        stage('03/07/11 historical publication', php, groups/'history/history_boundaries.php', work)
        stage('04/05 missing and conflicting receipts', php, groups/'acquisition/receipt_sources.php', suite)
        stage('06 historical metrics', php, groups/'formula/06_metric_time.php')
        stage('12/13 precise odds in W1/W2 and R24 acquisition', sys.executable, groups/'receipt/run.py', '--php', php,
              '--project', project, '--score', env['PREMIUM_AUDIT_SCORE'], '--suite', suite)
        recorded=json.loads(subprocess.check_output([php, str(groups/'receipt/standard_control.php')], env=env, text=True))
        expected=json.loads((groups/'receipt/standard-hashes.json').read_text())
        if recorded != expected:
            raise ValueError('Ordinary quote changed the frozen or role bytes')
        print('PASS original common and both role SHA-256 values', flush=True)
        stage('12/13 two-role formal publication', php, groups/'band/band.php')
        stage('14/15/16 invalid input, deadlines and race isolation', sys.executable, groups/'main/run.py', php)
        additional = groups/'extra'
        stage('Independent target after a wildcard list failure', sys.executable, groups/'main/target_groups.py', php)
        stage('Raw JSON tokens and rejected acquisition audit', sys.executable, additional/'odds/run.py',
              '--kit', root, '--project', project, '--php', php)
        stage('Mixed historical W1 publication records', php, additional/'history/legacy_mixed_publications.php', work)
        print('Receipt corrections with a populated historical cache', flush=True)
        cache_output = Path(td)/'cache.jsonl'
        with cache_output.open('w') as stream:
            subprocess.run([sys.executable, str(additional/'formula/run.py'), str(suite), '--php', php],
                           env=env, stdout=stream, check=True)
        stage('Compare warm and cold history reads', sys.executable, additional/'formula/assertions.py', cache_output)
        stage('Multiple gap records for one runner', php, additional/'formula/gap_multiple.php', suite)
        stage('Cross-schedule withdrawal receipts', sys.executable, additional/'timing/run.py',
              root, project, '--php', php, '--output', Path(td)/'schedule.jsonl')
        stage('An unavailable journal preserves the official deadline', sys.executable, additional/'timing/journal_failure.py',
              root, project, '--php', php)
        stage('Ownership of public request and callback entry points', php, additional/'worker/entry_ownership.php', project)
        stage('W2 reserved-token ownership', php, additional/'worker/reserved_w2.php')
        latest = groups/'recheck'
        stage('Previously frozen races after a venue setting change', php, latest/'target_scope.php', root)
        stage('Historic W1 metric and audited publication time', php, latest/'audited_metric_time.php', work, '--check-cache')
        stage('Independently failing mixed venue lists', sys.executable, additional/'mixed_lists.py', '--php', php, '--project', project)
        followup = groups/'followup'
        stage('Independent W1 correction and patrol ordering', php, latest/'correction/correction_patrol.php', project)
        stage('Fifteen archived race-pair inputs through normal resume', sys.executable, followup/'archived_resume.py',
              root, '--php', php, '--project', project)
        stage('Archived W1 receipts for different response bodies in one slot', php, followup/'dual_audit.php', work)
        stage('Reserved requests after a target or budget change', php, followup/'reserved_target.php', root)
    print('PASS all regression groups', flush=True)

if __name__=='__main__':
    main()
