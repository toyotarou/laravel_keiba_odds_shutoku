"""Inject one schedule journal write failure into the existing independent clock regression."""
import argparse
import json
from pathlib import Path
import shutil
import subprocess
import tempfile

p = argparse.ArgumentParser(description=__doc__)
p.add_argument('kit', type=Path)
p.add_argument('project', type=Path)
p.add_argument('--php', default='php')
a = p.parse_args()
source = (a.kit/'suite/tests/deadline.php').read_text()
start = "$notice=BaganrikiRaceState::syncLiveStartTime(1,'repairStartTime');"
if source.count(start) != 1:
    raise ValueError('The original clock regression changed. Check the insertion point.')
source = source.replace(start, "DB::$failAudit='R122_WITHDRAWAL_SCHEDULE';\n" + start +
     "\ncheck(DB::$failAudit,null,'withdrawal journal fault was exercised');")
with tempfile.TemporaryDirectory() as td:
    suite = Path(td)
    (suite/'tests').mkdir()
    (suite/'work').mkdir()
    shutil.copytree(a.kit/'suite/tests/fixtures',suite/'tests/fixtures')
    shutil.copytree(a.kit/'suite/tests/helpers',suite/'tests/helpers')
    for name, rel in json.loads((a.kit/'work-files.json').read_text()).items():
        (suite/'work'/name).symlink_to((a.project/rel).resolve())
    test = suite/'tests/deadline.php'
    test.write_text(source)
    subprocess.run([a.php, str(test)], check=True)
