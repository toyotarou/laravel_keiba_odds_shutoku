"""Run the W2 production freeze/transport and R24 acquisition-boundary regressions."""
import argparse
import os
from pathlib import Path
import subprocess
import sys

root = Path(__file__).resolve().parent
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--php', default='php')
parser.add_argument('--project', type=Path, default=os.environ.get('PREMIUM_AUDIT_BASE'), required='PREMIUM_AUDIT_BASE' not in os.environ)
parser.add_argument('--score', type=Path, default=os.environ.get('PREMIUM_AUDIT_SCORE'), required='PREMIUM_AUDIT_SCORE' not in os.environ)
parser.add_argument('--suite', type=Path, required=True)
options = parser.parse_args()
env = os.environ | {'PREMIUM_AUDIT_BASE':str(options.project.resolve()), 'PREMIUM_AUDIT_SCORE':str(options.score.resolve())}
subprocess.run([options.php, str(root/'odds_freeze.php')], check=True, env=env)
for legacy in ('0','1'):
    subprocess.run([options.php, str(root/'precision_inputs.php')], check=True, env=env | {'RECEIPT_LEGACY_W1':legacy})
subprocess.run([sys.executable, str(root/'r24.py'), str(options.suite.resolve()), '--php', options.php], check=True, env=env)
