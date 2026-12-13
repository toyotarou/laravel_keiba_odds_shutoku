"""馬眼力 第6.2.1版 修正版45。標準136本、--full で全263本、--new-only で追加7本。"""
import argparse
import json
import re
import os
import shutil
import sys
from concurrent.futures import ThreadPoolExecutor, as_completed
from importlib.metadata import version, PackageNotFoundError
from pathlib import Path

import verify_44
from verify_28 import syntax
from verify_29 import execute
from verify_30 import check_files

ROOT = Path(__file__).resolve().parent
TESTS = {'freeze45.php':490,'market45.php':448,'score45.php':272,'tier45.php':84,
         'math45.py':100,'schema45.py':228,'runner45.py':27}
TIER_EXPECTED = {
    'A ability,market':'accepted',
    'A ability,ability,market':'BANDS621_EVIDENCE_FAMILY_DUPLICATE',
    'A ability,ability':'BANDS621_TIER_A_SUPPORT',
    'B ability,ability':'BANDS621_EVIDENCE_FAMILY_DUPLICATE',
    'B other':'BANDS621_TIER_B_FAMILY',
    'A ability,market,gap,win_place,similar_value,ability':'BANDS621_EVIDENCE_LIMIT',
}


def extra(php):
    for name in TESTS:
        cmd = [php] if name.endswith('.php') else [sys.executable, '-B']
        yield 'checks45/'+name, [*cmd, str(ROOT/'checks45'/name), str(ROOT)]


def agrees(name, output):
    if any(msg in output for msg in ('Traceback (most recent call last)', 'Fatal error',
            'Parse error','Warning:','AssertionError')):
        return False
    if name.startswith('checks45/'):
        # 総数と不一致を一組で検査し、途中終了や重複出力を成功扱いしない。
        n = TESTS.get(Path(name).name)
        return re.findall(r'判定 (\d+) 不一致 (\d+)(?=\s|$)',output) == [(str(n),'0')]
    if name == 'checks/check_tier_compare12.php':
        # 旧版の比較用スクリプトは各結果の件数を出力し、不一致でも終了値が0になる。
        lines = output.splitlines()
        if len(lines) != len(TIER_EXPECTED):
            return False
        for line, (label, result) in zip(lines, TIER_EXPECTED.items()):
            if line != label + ' ' + json.dumps({result:32},separators=(',', ':')):
                return False
        return True
    return verify_44.agrees(name, output)


def tasks(php, full=False):
    yield from extra(php)
    yield from verify_44.tasks(php, full)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--integrity', action='store_true', help='展開後のSHA-256を検証')
    parser.add_argument('--php', default='php', help='PHP CLI 8.0以上の実行ファイル')
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument('--full', action='store_true', help='従来の256本も全て実行')
    mode.add_argument('--new-only', action='store_true', help='修正版45で加えた7本だけを実行')
    parser.add_argument('--jobs', type=int, choices=range(1,9), default=3)
    args = parser.parse_args()
    if not __debug__ or sys.version_info < (3,10):
        parser.error('Python 3.10以上で最適化を外してください')
    if args.integrity:
        check_files()
        listed = {line[66:].removeprefix('./') for line in
                  (ROOT/'SHA256SUMS').read_text(encoding='utf-8').splitlines()}
        required = {'verify_45.py','verify_44.py','verify_43.py','verify_42.py','checks42/ability.php','checks42/alias.php','checks42/odds_case.php',
                    'checks42/saved_case.php','checks42/check_php.py','checks42/run_audit.py',
                    'verify_41.py','checks41/h2_examples.php','checks41/run_checks.py','verify_40.py','checks40/h4_follow.php','verify_39.py','verify_38.py','checks38/freeze_clock.py','checks38/freeze_clock.php',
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
    for key in ('ABILITY_JSON','ALIAS_JSON','MKT_JSON','H4_JSON'):
        os.environ.pop(key,None)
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
    expected=263 if args.full else len(TESTS) if args.new_only else 136
    if len(plan)!=expected or len({name for name,_ in plan})!=expected:
        raise SystemExit('試験名の重複または脱落があります')
    early=('verify_all.py','checks45/schema45.py','verify_25.py','verify_26.py','check_input29.py','checks40/schema_probe.py','checks39/schema.py','checks38/check_schema37.py','checks37/schema37.py','verify_24.py','verify_23.py','verify_22.py','verify_20.py',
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
