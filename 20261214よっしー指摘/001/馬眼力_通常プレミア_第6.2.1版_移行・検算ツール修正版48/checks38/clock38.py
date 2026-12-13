"""時差・日付境界・小数秒の観測時刻を生成し、PHPで凍結上限と照合する。"""
import os
from pathlib import Path
import subprocess
import sys

here = Path(__file__).resolve().parent
sample = subprocess.check_output([sys.executable, "-B", str(here / "freeze_clock.py")])
subprocess.run([os.environ.get("CHECK_PHP", "php"), str(here / "freeze_clock.php"), sys.argv[1]],
               input=sample, check=True)
