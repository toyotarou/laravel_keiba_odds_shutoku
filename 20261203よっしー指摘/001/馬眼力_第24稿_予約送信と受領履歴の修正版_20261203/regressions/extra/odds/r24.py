"""Run independent scenarios against the specified package and its isolated acquisition DB fixture."""
import argparse
from pathlib import Path
import os
import subprocess
import tempfile

parser = argparse.ArgumentParser()
parser.add_argument('package', type=Path)
parser.add_argument('--php', default='php')
options = parser.parse_args()
src = (options.package / 'tests' / 'freeze_batches.php').resolve()
prefix, marker, _ = src.read_text().partition("$prior = batch(9,'cancel',2);")
if not marker:
    raise RuntimeError('The referenced acquisition scaffold changed')
prefix = prefix.replace('__DIR__', "getenv('R24_TESTS_DIR')")
with tempfile.TemporaryDirectory() as temp:
    runner = Path(temp, 'run.php')
    runner.write_text(prefix + Path(__file__).with_name('r24_checks.inc').read_text())
    subprocess.run([options.php, str(runner)], check=True, env={**os.environ, 'R24_TESTS_DIR': str(src.parent)})
