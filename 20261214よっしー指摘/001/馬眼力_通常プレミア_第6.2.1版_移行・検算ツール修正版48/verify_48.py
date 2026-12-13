"""馬眼力 第6.2.1版 修正版48。標準155本、--full で全282本、--new-only で追加7本。"""
import argparse
import os
import re
import shutil
import sys
from concurrent.futures import ThreadPoolExecutor, as_completed
from importlib.metadata import version, PackageNotFoundError
from pathlib import Path

import verify_47
from verify_28 import syntax
from verify_29 import execute
from verify_30 import check_files

ROOT = Path(__file__).resolve().parent
TESTS = {
    'market48.php': ('市場資料', 936),
    'price48.php': ('価格の転記', 672),
    'score48.php': ('採点根拠', 1040),
    'quota48.py': ('登録行と参照値', 280),
    'yellow48.py': ('強化値', 1293),
    'schema48.py': ('設定の照合', 192),
    'runner48.py': ('検算の集計', 200),
}

# この形式の試験は明細が出ても最後の集計が必須。重複した集計は認めない。
SUMMARIES = {
    'checks42/ability_verify.py': '形式検証合格 32 PHPの不一致 0 統合例照合 4',
    'checks42/alias_verify.py': '通常・復旧の形式検証を通過 72 PHP判定の不一致 0 統合例を照合 9',
    'checks42/numerator_unit.php': '1st・2nd / 通常・復旧で一致=64 不一致=0',
    'checks42/alias_edges.php': '母数の併記・分子と親順の対照 計 448 不一致 0',
    'checks42/chronology.php': '時点の前後関係 945 判定、不一致 0',
    'checks42/band41.py': '欠測検査で想定と異なる結果 0 / 5 []',
    'checks42/view41.py': '見逃し 0 / 4',
    'checks41/h2_cancel.php': '回答の不一致 0 / 20、凍結入力の照合5組はすべて通過',
    'checks41/h2_raw_cancel.php': '回答の不一致 0 / 20、凍結入力の照合5組はすべて通過',
    'checks41/h2_size.php': '1st・2nd / 通常・復旧で一致=48 不一致=0',
    'checks41/h3_last.php': '1st・2nd / 通常・復旧で一致=36 不一致=0',
    'checks41/h4_numerator.php': '1st・2nd / 通常・復旧で一致=48 不一致=0',
    'checks41/live_cancel.php': '取消時の統合 不一致 0 / 36',
    'checks41/h4_keys.php': '判定数 144  不一致 0  一致 144',
    'checks41/h4_v5.php': '判定数 64  不一致 0  一致 64',
    'checks41/rosters.php': '時点別の正本 252 判定、不一致 0',
    'checks40/h4_matrix.php': 'checks=432 mismatches=0',
    'checks40/market_derived.php': 'checks=32 mismatches=0',
    'checks40/gap_ancestry.php': 'checks=28 mismatches=0',
    'checks40/h2_ranks.php': '不一致 0 / 16',
}
# 検出して拒否した件数（例「不一致24件を拒否」）はエラー集計ではない。
ERROR = re.compile(r'(?:不一致|mismatches|見逃し)[ =]+0*[1-9]|'
                   r'(?:^|\s)(?:NG|MISMATCH)(?=\s|$)|'
                   r'\b[1-9][0-9]* mismatches(?=\s*$)')


def extra(php):
    for name in TESTS:
        cmd = [php] if name.endswith('.php') else [sys.executable, '-B']
        yield 'checks48/'+name, [*cmd, str(ROOT/'checks48'/name), str(ROOT)]


def agrees(name, output):
    if ERROR.search(output) or not verify_47.agrees(name, output):
        return False
    if name.startswith('checks48/'):
        test = TESTS.get(Path(name).name)
        return bool(test) and output.splitlines() == [f'{test[0]} 判定 {test[1]} 不一致 0']
    if name in SUMMARIES:
        lines = output.splitlines()
        expected = SUMMARIES[name]
        # 同じ様式の集計が複数あれば、前の件数だけが異なる場合も止める。
        shape = re.sub(r'[0-9]+', '#', expected)
        return (lines[-1:] == [expected] and
                all(re.sub(r'[0-9]+', '#', line) != shape for line in lines[:-1]))
    if name == 'checks41/h4_all_keys.php':
        return output.splitlines() == ['展開 120 判定 不一致 0','混在 512 判定 不一致 0',
                                        'H4の出典名と共通キー 合計 632 不一致 0']
    return True


def tasks(php, full=False):
    yield from extra(php)
    yield from verify_47.tasks(php, full)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--integrity', action='store_true', help='展開後のSHA-256を検証')
    parser.add_argument('--php', default='php', help='PHP CLI 8.0以上の実行ファイル')
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument('--full', action='store_true', help='従来の275本も全て実行')
    mode.add_argument('--new-only', action='store_true', help='修正版48で加えた7本だけを実行')
    parser.add_argument('--jobs', type=int, choices=range(1,9), default=3)
    args = parser.parse_args()
    if not __debug__ or sys.version_info < (3,10):
        parser.error('Python 3.10以上で最適化を外してください')
    if args.integrity:
        check_files()
        listed = {line[66:].removeprefix('./') for line in
                  (ROOT/'SHA256SUMS').read_text(encoding='utf-8').splitlines()}
        required = {'verification/rev47_full84.log','verify_48.py','verify_47.py','verify_46.py','verify_45.py','verify_44.py','verify_43.py','verify_42.py','checks42/ability.php','checks42/alias.php','checks42/odds_case.php',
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
    expected = len(TESTS) + (275 if args.full else 0 if args.new_only else 148)
    if len(plan)!=expected or len({name for name,_ in plan})!=expected:
        raise SystemExit('試験名の重複または脱落があります')
    early=('verify_all.py','checks48/schema48.py','checks47/schema47.py','checks46/schema46.py','checks45/schema45.py','verify_25.py','verify_26.py','check_input29.py','checks40/schema_probe.py','checks39/schema.py','checks38/check_schema37.py','checks37/schema37.py','verify_24.py','verify_23.py','verify_22.py','verify_20.py',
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
