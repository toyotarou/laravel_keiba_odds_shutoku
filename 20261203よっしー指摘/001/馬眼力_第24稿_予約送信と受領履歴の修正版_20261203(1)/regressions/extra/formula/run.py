import argparse
from pathlib import Path
import subprocess
import tempfile
import os
p=argparse.ArgumentParser()
p.add_argument("suite", type=Path,help="Original or patched regression suite (with work/)")
p.add_argument("--php",default="php")
a=p.parse_args();suite=a.suite.resolve()
base=(suite/"tests/history_cache.php").read_text()
prefix,marker,_=base.partition("foreach ([false,true] as $dailyFirst)")
if not marker:raise ValueError("Historical fixture not recognized")
prefix=prefix.replace("__DIR__", "getenv('W1_CACHE_TESTS')")
end=Path(__file__).with_name("receipt_cache.inc").read_text()
with tempfile.TemporaryDirectory() as tmp:
 script=Path(tmp)/"case.php";script.write_text(prefix+end)
 subprocess.run([a.php,str(script)],env=dict(os.environ,W1_CACHE_TESTS=str(suite/"tests")),check=True)
