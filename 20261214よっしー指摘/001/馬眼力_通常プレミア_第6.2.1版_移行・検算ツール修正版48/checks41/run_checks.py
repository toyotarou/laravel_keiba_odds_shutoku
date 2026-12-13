"""python3 -B run_checks.py 修正版40の展開先 --php php
この点検で追加した試験だけを起動する。0=一致、1=要確認、2=実行エラー。
"""
from pathlib import Path
import argparse, os, shutil, subprocess, sys

HERE=Path(__file__).resolve().parent

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('target',type=Path)
    parser.add_argument('--php',default='php')
    args=parser.parse_args()
    root=args.target.resolve()
    php=shutil.which(args.php)
    if not php or sys.version_info<(3,10) or not __debug__ or not (root/'checks40/h4_matrix.php').is_file():
        parser.error('Python 3.10以上、PHP 8以上、修正版40の展開先を確認してください。')
    php=str(Path(php).absolute())
    env=dict(os.environ,PYTHONDONTWRITEBYTECODE='1')
    env.pop('PYTHONOPTIMIZE',None)
    env.pop('H4_JSON',None)
    env.pop('SAMPLE37_JSON',None)
    extra=['h2_cancel.php','h2_raw_cancel.php','h2_size.php','h3_last.php','h4_keys.php',
           'h4_numerator.php','h4_v5.php','live_cancel.php','h2_merge.py','h4_merge.py',
           'probe.py','validate.py','numeric.py','union.py','fixed_view.py']
    issues=[]
    errors=[]
    for name in extra:
        program=[php] if name.endswith('.php') else [sys.executable,'-B']
        tail=[php] if name in ('h2_merge.py','h4_merge.py','validate.py') else []
        print('\n■',name,flush=True)
        p=subprocess.run([*program,str(HERE/name),str(root),*tail],env=env,
                         stdout=subprocess.PIPE,stderr=subprocess.STDOUT,encoding='utf-8',errors='replace')
        print(p.stdout.rstrip(),flush=True)
        if p.returncode not in (0,1) or 'Traceback (most recent call last)' in p.stdout or 'Fatal error:' in p.stdout:
            errors.append(name)
        elif (p.returncode or (name=='union.py' and "欠測を上書き ('SWAP'" in p.stdout)
              or (name=='fixed_view.py' and ("実際の比較 ('SWAP'" in p.stdout or
                   '実際の統合 ((1, 2, 3, 7, 8)' in p.stdout))):
            issues.append(name)
    print('\n要確認の試験',len(issues),'/',len(extra),'本',*issues)
    print('実行エラー',len(errors),'本',*errors)
    print('関連試験は一部重複します。validate.py は設定の作成後に想定した拒否を確認できれば終了値0です。')
    return 2 if errors else int(bool(issues))

if __name__=='__main__':
    raise SystemExit(main())
