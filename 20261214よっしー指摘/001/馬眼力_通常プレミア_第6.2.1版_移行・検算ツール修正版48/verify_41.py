"""馬眼力 第6.2.1版 修正版41。標準99本、--full で全226本、--new-only で追加20本。"""
import argparse
import os
import shutil
import sys
from concurrent.futures import ThreadPoolExecutor, as_completed
from importlib.metadata import version, PackageNotFoundError
from pathlib import Path

import verify_40
from verify_28 import syntax
from verify_29 import execute
from verify_30 import check_files

ROOT = Path(__file__).resolve().parent
TESTS = (
    'h2_cancel.php', 'h2_raw_cancel.php', 'h2_size.php', 'h3_last.php', 'h4_keys.php',
    'h4_numerator.php', 'h4_v5.php', 'live_cancel.php', 'h2_merge.py', 'h4_merge.py',
    'probe.py', 'validate.py', 'numeric.py', 'union.py', 'fixed_view.py',
    'rosters.php', 'h4_all_keys.php', 'closure.py', 'schema_edges.py', 'python41.py',
)


def extra(php):
    for name in TESTS:
        cmd = [php] if name.endswith('.php') else [sys.executable, '-B']
        tail = [php] if name in ('h2_merge.py', 'h4_merge.py', 'validate.py') else []
        yield 'checks41/'+name, [*cmd, str(ROOT/'checks41'/name), str(ROOT), *tail]


def agrees(name, output):
    # 再点検時の比較用スクリプト2本は結果を表示するので、ここで期待値も照合する。
    if name == 'checks41/union.py':
        return (output.count('を左に置いて欠測を上書き 拒否') == 4
                and 'YELLOW_UNAVAILABLE' in output and '元表の⑧が欠測のままか True' in output)
    if name == 'checks41/fixed_view.py':
        return (output.count('実際の比較 拒否') == output.count('実際の統合 拒否') == 2
                and output.count('YELLOW_UNAVAILABLE') == 2)
    return True


def tasks(php, full=False):
    yield from extra(php)
    yield from verify_40.tasks(php, full)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--integrity', action='store_true', help='展開後のSHA-256を検証')
    parser.add_argument('--php', default='php', help='PHP CLI 8.0以上の実行ファイル')
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument('--full', action='store_true', help='従来の206本も全て実行')
    mode.add_argument('--new-only', action='store_true', help='修正版41で加えた20本だけを実行')
    parser.add_argument('--jobs', type=int, choices=range(1,9), default=3)
    args = parser.parse_args()
    if not __debug__ or sys.version_info < (3,10):
        parser.error('Python 3.10以上で最適化を外してください')
    if args.integrity:
        check_files()
        listed = {line[66:].removeprefix('./') for line in
                  (ROOT/'SHA256SUMS').read_text(encoding='utf-8').splitlines()}
        required = {'verify_41.py','checks41/h2_examples.php','checks41/run_checks.py','verify_40.py','checks40/h4_follow.php','verify_39.py','verify_38.py','checks38/freeze_clock.py','checks38/freeze_clock.php',
                    'verify_37.py','verification/rev36_compare.tsv','verify_36.py','verify_35.py','checks35/fixture35.php','yellow_621.py','quota_checks.py',
                    'php/Bands621.php','schema/patch_ref.py','verification/recheck34.py'}
        required.update('verify_'+str(n)+'.py' for n in range(19,35))
        for name, cmd in tasks('php', True):
            paths = [Path(x) for x in cmd if Path(x).name == Path(name).name and Path(x).is_absolute()]
            if not paths:
                parser.error('試験のパスを確認してください　'+name)
            required.add(paths[0].relative_to(ROOT).as_posix())
        if required-listed:
            parser.error('照合表にないプログラム　'+'、'.join(sorted(required-listed)))
    path = shutil.which(args.php)
    if not path:
        parser.error('PHP CLI が見つかりません。--php で指定してください')
    php = str(Path(path).absolute())
    os.environ['PYTHONDONTWRITEBYTECODE']='1'
    os.environ.pop('PYTHONOPTIMIZE',None)
    os.environ['CHECK_PHP']=php
    os.environ.pop('H4_JSON',None)
    os.environ.pop('SAMPLE37_JSON',None)
    os.environ['BAGANRIKI_PHP35']=php
    os.environ['BAGANRIKI_PHP36']=php
    os.environ['PATH']=str(Path(php).parent)+os.pathsep+os.environ.get('PATH','')
    try:
        deps=' '.join(name+' '+version(name) for name in ('jsonschema','mpmath'))
    except PackageNotFoundError as exc:
        parser.error('必要なパッケージを確認してください　'+str(exc))
    info=execute([php,'-r','echo PHP_VERSION; exit(PHP_VERSION_ID < 80000 || PHP_SAPI !== "cli" ? 1 : 0);'])
    if info.returncode:
        parser.error('PHP CLI 8.0以上で実行してください')
    print('Python',sys.version.split()[0],deps,'PHP CLI',info.stdout,flush=True)
    syntax(php)
    plan=list(extra(php) if args.new_only else tasks(php, args.full))
    expected=226 if args.full else 20 if args.new_only else 99
    if len(plan)!=expected or len({name for name,_ in plan})!=expected:
        raise SystemExit('試験名の重複または脱落があります')
    early=('verify_all.py','verify_25.py','verify_26.py','check_input29.py','checks40/schema_probe.py','checks39/schema.py','checks38/check_schema37.py','checks37/schema37.py','verify_24.py','verify_23.py','verify_22.py','verify_20.py',
           'verify_21.py','verify_28.py','verify_27.py','checks36/schema36.py','check_pair34.py',
           'check_schema34.py','check_joint30.py','checks35/schema_witness.py',
           'checks35/schema_extra.py','checks35/combined_extra.py','check_contract33.py')
    plan.sort(key=lambda job:early.index(job[0]) if job[0] in early else len(early))
    failures=[]
    with ThreadPoolExecutor(args.jobs) as pool:
        jobs={pool.submit(execute,cmd):name for name,cmd in plan}
        for index,job in enumerate(as_completed(jobs),1):
            name=jobs[job]
            try:
                result=job.result()
            except OSError as exc:
                print('起動失敗',name,exc,flush=True)
                failures.append(name)
                continue
            print('試験',name,'終了値',result.returncode,f'({index}/{expected})',flush=True)
            print(result.stdout.rstrip(),flush=True)
            if not agrees(name, result.stdout):
                print("表示された判定が期待値と一致しません", name, flush=True)
                failures.append(name)
            elif result.returncode:
                failures.append(name)
    print('成功',expected-len(failures),'/',expected,'起動単位（重複する試験を含む）',flush=True)
    if failures:
        raise SystemExit('要確認　'+'、'.join(failures))


if __name__=='__main__':
    main()
