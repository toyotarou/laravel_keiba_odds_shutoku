"""Observe the actual edition selected by each supported freeze configuration."""
import argparse
import os
from pathlib import Path
import subprocess
import tempfile

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("release", type=Path)
parser.add_argument("--php", default="php")
args = parser.parse_args()
root = args.release.resolve()
probe = Path(__file__).with_name("check.php")
with tempfile.TemporaryDirectory() as td:
    env = dict(os.environ, TMPDIR=td, PREMIUM_AUDIT_BASE=str(root/"project"),
               PREMIUM_AUDIT_SCORE=str(root/"test_reference/ExpectedScoreService.php"), RECHECK_CONTRACT_ROOT="")
    for edition in ["w1", "w2"]:
        subprocess.run([args.php, str(probe), str(root)], env=dict(env, RECHECK_FORCE_VERSION=edition), check=True)
