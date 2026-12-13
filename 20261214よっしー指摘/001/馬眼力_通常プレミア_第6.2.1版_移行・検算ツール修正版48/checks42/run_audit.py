"""馬眼力 修正版41向け追加試験。元の展開先は変更しない。"""
import argparse, sys, os, shutil, subprocess
from pathlib import Path
from importlib.metadata import version
here=Path(__file__).resolve().parent
parser=argparse.ArgumentParser(description=__doc__)
parser.add_argument('root',type=Path,help='修正版41のZIPを展開した場所')
parser.add_argument('--php',default='php',help='PHP CLI 実行ファイル')
args=parser.parse_args()
root=args.root.resolve()
php=shutil.which(args.php)
if not php or not (root/'checks41/h2_raw_cancel.php').is_file() or not __debug__ or sys.version_info<(3,10):
    parser.error('PHP CLI 8以上、最適化なしのPython 3.10以上と修正版41の展開先を確認してください。')
php=str(Path(php).absolute())
env=dict(os.environ,PYTHONDONTWRITEBYTECODE='1')
for key in ('ALIAS_JSON','MKT_JSON','SAMPLE37_JSON','H4_JSON','PYTHONOPTIMIZE','ABILITY_JSON'):
    env.pop(key,None)
print('Python',sys.version.split()[0],'PHP',subprocess.check_output([php,'-r','echo PHP_VERSION;'],text=True),
      'jsonschema',version('jsonschema'),'mpmath',version('mpmath'),flush=True)
need_php=['ability_verify.py','saved_case.py','alias_verify.py','odds_case.py','check_migration.py']
issues=[]
errors=[]
suite=['normal41.py','ability_verify.py','saved_case.py','alias_verify.py','alias_v5.php','odds_case.py','roster.php','units.php','ranges.php','numerator_unit.php','band41.py','view41.py','check_migration.py']
for item in suite:
    cmd=[php] if item.endswith('.php') else [sys.executable,'-B']
    cmd.extend([str(here/item),str(root)])
    if item in need_php: cmd.append(php)
    print('\n■',item,flush=True)
    run=subprocess.run(cmd,env=env,stdout=subprocess.PIPE,stderr=subprocess.STDOUT,text=True,encoding='utf-8')
    print(run.stdout.strip(),flush=True)
    if run.returncode not in (0,1) or any(k in run.stdout for k in ('Traceback (most recent call last)','Fatal error','Parse error','Warning:','AssertionError')):
        errors.append(item)
    elif run.returncode:
        issues.append(item)
print('\n試験の起動数',len(suite),'期待との差あり',len(issues),'実行エラー',len(errors))
print('差あり',*issues)
if errors: print('実行エラー',*errors)
print('同じ不具合を複数経路で調べています。試験の本数は原因の数や影響レース数と一致しません。')
sys.exit(2 if errors else int(bool(issues)))
