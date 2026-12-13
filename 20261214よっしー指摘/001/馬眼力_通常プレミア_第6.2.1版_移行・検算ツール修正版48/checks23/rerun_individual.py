"""修正版22に記載の従来の個別試験78本。python3 -B rerun_individual.py 展開先"""
from pathlib import Path
import sys, subprocess
from concurrent.futures import ThreadPoolExecutor
if not __debug__: raise SystemExit('最適化なしで実行してください')
root=Path(sys.argv[1]).resolve()
tests=sorted([path for path in (root/'checks').glob('*') if path.suffix in ['.php','.py'] and path.name!='merged.php']+list((root/'schema').glob('test*.py'))+[root/'php'/'test_bands621.php',root/'verify_62.py'])
assert len(tests)==78, len(tests)
def execute(t):
    cmd=['php'] if t.suffix=='.php' else [sys.executable,'-B']
    cmd.append(str(t))
    if t.parent.name=='checks':
        cmd.append(str(root))
        if t.name=='merged.py':cmd.append('php')
    p=subprocess.run(cmd, cwd=root, stdout=subprocess.PIPE,stderr=subprocess.STDOUT,text=True)
    return t.relative_to(root), p.returncode, p.stdout.strip()
with ThreadPoolExecutor(5) as pool:
    bad=[]
    for path,rc,log in pool.map(execute,tests):
        print('==',path,rc,'==',log,flush=True)
        if rc:bad.append(path)
print('TOTAL',len(tests),'PASS',len(tests)-len(bad),'FAIL',len(bad),bad)
raise SystemExit(int(bool(bad)))
