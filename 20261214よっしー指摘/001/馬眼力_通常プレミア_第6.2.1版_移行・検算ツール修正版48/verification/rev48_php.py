"""python3 -B verification/rev48_php.py 展開先 php
全体試験のうち、PHPを直接起動する試験だけ別バージョンでも同じ条件で照合する。
"""
from pathlib import Path
import os
import sys
import shutil

if not __debug__ or len(sys.argv)!=3:
    raise SystemExit(__doc__)
root = Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root))
import verify_48 as runner
php = shutil.which(sys.argv[2])
if not php:
    raise SystemExit('PHP CLIを指定してください')
php = str(Path(php).absolute())
os.environ['PATH'] = str(Path(php).parent) + os.pathsep + os.environ.get('PATH','')
for flag in ('ABILITY_JSON','ALIAS_JSON','MKT_JSON','H4_JSON','SAMPLE37_JSON'):
    os.environ.pop(flag,None)
for key in ('CHECK_PHP','BAGANRIKI_PHP35','BAGANRIKI_PHP36'):
    os.environ[key]=php
info=runner.execute([php,'-r','echo PHP_VERSION; exit(PHP_VERSION_ID < 80000 || PHP_SAPI !== "cli" ? 1 : 0);'])
info.check_returncode()
print('PHP CLI',info.stdout,flush=True)
tests=[(n,c) for n,c in runner.tasks(php, True) if c[0]==php]
assert len(tests)==len(set(n for n,c in tests))==112
failed=[]
for i,(name,cmd) in enumerate(tests,1):
    r=runner.execute(cmd)
    print('試験',name,'終了値',r.returncode,f'({i}/{len(tests)})',flush=True)
    if r.returncode or not runner.agrees(name,r.stdout):
        print(r.stdout,flush=True)
        failed.append(name)
print('PHP直接起動',len(tests),'本　不一致',len(failed),failed)
raise SystemExit(int(bool(failed)))
