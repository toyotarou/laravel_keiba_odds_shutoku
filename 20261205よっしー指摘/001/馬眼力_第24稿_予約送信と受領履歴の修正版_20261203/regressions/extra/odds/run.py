"""Exercise normal W1/W2 saves and the shipped R24 acquisition fixture on the selected project."""
import argparse
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

here = Path(__file__).resolve().parent
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--php', default='php')
parser.add_argument('--kit', type=Path, required=True)
parser.add_argument('--project', type=Path)
args = parser.parse_args()
project = (args.project or args.kit/'project').resolve()
kit = args.kit.resolve()
env = dict(os.environ, PREMIUM_AUDIT_BASE=str(project), PREMIUM_AUDIT_SCORE=str(kit/'test_reference/ExpectedScoreService.php'),
           ODDS_NUMERIC_CASES=str(here/'cases.php'))
for flag in ['1','0']:
    subprocess.run([args.php,str(here/'raw_numeric.php')], env=env|{'RECEIPT_LEGACY_W1':flag}, check=True)
with tempfile.TemporaryDirectory() as temporary:
    suite = Path(temporary)/'suite'
    shutil.copytree(kit/'suite',suite)
    work = suite/'work'
    work.mkdir()
    for name, relative in json.loads((kit/'work-files.json').read_text()).items():
        shutil.copyfile(project/relative,work/name)
    subprocess.run([sys.executable,str(here/'r24.py'),str(suite),'--php',args.php],env=env,check=True)
