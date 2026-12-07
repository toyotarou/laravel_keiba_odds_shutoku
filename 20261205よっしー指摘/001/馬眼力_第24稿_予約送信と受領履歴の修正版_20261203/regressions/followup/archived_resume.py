"""Replay genuine saved role inputs, then isolate a misplaced or stale payload on resume."""
import argparse
import os
from pathlib import Path, PurePosixPath
import subprocess
import tempfile
from zipfile import ZipFile

p = argparse.ArgumentParser()
p.add_argument('kit', type=Path)
p.add_argument('--php', default='php')
p.add_argument('--project', type=Path)
args = p.parse_args()
root = args.kit.resolve()
env = dict(os.environ, PREMIUM_AUDIT_BASE=str((args.project or root/'project').resolve()),
           PREMIUM_AUDIT_SCORE=str(root/'test_reference/ExpectedScoreService.php'))
with tempfile.TemporaryDirectory() as temp, ZipFile(root/'suite/archives/replay-1108.zip') as archive:
    work = Path(temp)
    for member in map(PurePosixPath, archive.namelist()):
        if member.name not in ('00_frozen_input_1st.json', '00_frozen_input_2nd.json'):
            continue
        location = work/member.parent.name
        location.mkdir(exist_ok=True)
        test_file = location/member.name
        if test_file.exists():
            raise RuntimeError(f'Duplicate original for {test_file.name}')
        test_file.write_bytes(archive.read(str(member)))
    subprocess.run([args.php, str(Path(__file__).with_name('archived_resume.php')), str(root), temp], env=env, check=True)
