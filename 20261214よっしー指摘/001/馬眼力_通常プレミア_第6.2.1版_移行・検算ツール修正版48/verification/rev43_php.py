"""python3 -B verification/rev43_php.py /path/to/php
PHPを直接起動する個別試験と、運用形式のPHPに資料を渡すPythonの個別試験を再検査する。"""
import os
from pathlib import Path
import shutil
import sys
from concurrent.futures import ThreadPoolExecutor,as_completed
root=Path(__file__).resolve().parents[1]
sys.path.insert(0,str(root))
import verify_43 as suite

if not __debug__ or len(sys.argv)!=2:
    raise SystemExit(__doc__)
php=str(Path(shutil.which(sys.argv[1])).resolve())
os.environ.update(CHECK_PHP=php,BAGANRIKI_PHP35=php,BAGANRIKI_PHP36=php,PYTHONDONTWRITEBYTECODE='1',
                  PATH=str(Path(php).parent)+os.pathsep+os.environ.get('PATH',''))
for name in ('ABILITY_JSON','ALIAS_JSON','MKT_JSON','H4_JSON','SAMPLE37_JSON','PYTHONOPTIMIZE'):
    os.environ.pop(name,None)
version=suite.execute([php,'-r','echo PHP_VERSION;'])
version.check_returncode()
print('PHP CLI',version.stdout,flush=True)
jobs=[]
for name,cmd in suite.tasks(php,True):
    if name.endswith('.php'):
        jobs.append((name,cmd))
    elif name.startswith(('checks3','checks4','verification/')) and (
        php in cmd or '.php' in Path(cmd[2]).read_text(encoding='utf-8')
    ):
        jobs.append((name,cmd))
errors=[]
with ThreadPoolExecutor(max_workers=5) as workers:
    pending={workers.submit(suite.execute,cmd):name for name,cmd in jobs}
    for i,task in enumerate(as_completed(pending),1):
        name=pending[task]
        result=task.result()
        print('試験',name,'終了値',result.returncode,f'({i}/{len(jobs)})',flush=True)
        print(result.stdout.rstrip(),flush=True)
        if result.returncode or not suite.agrees(name,result.stdout):
            errors.append(name)
print('PHP関連',len(jobs),'要確認',errors)
raise SystemExit(int(bool(errors)))
