"""馬眼力 第6.2.1版 修正版33。追加8本と保存単勝の結合試験。--full で従来の全試験を含める。"""
import argparse
from concurrent.futures import ThreadPoolExecutor, as_completed
from importlib.metadata import version, PackageNotFoundError
import os
from pathlib import Path
import shutil
import sys

import verify_32
import verify_31
import verify_30
from verify_28 import syntax
from verify_29 import execute

ROOT = Path(__file__).resolve().parent
TESTS = ("check_contract33.py", "check_pair33.py", "check_schema33.py", "check_math33.py",
         "check_input33.php", "check_flow33.php", "check_json33.php", "check_odds33.py")


def tasks(php, full):
    previous = list(verify_32.tasks(php, full))
    for name in TESTS:
        cmd = [php] if name.endswith(".php") else [sys.executable, "-B"]
        yield name, [*cmd, str(ROOT / "checks33" / name), str(ROOT)]
    if full:
        yield from previous
    else:
        yield from (row for row in previous if row[0] == "check_joint30.py")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--integrity", action="store_true", help="展開先で SHA256SUMS を照合")
    parser.add_argument("--php", default="php", help="PHP CLI 8.0以上の実行ファイル")
    parser.add_argument("--full", action="store_true", help="従来の121起動単位を含めて実行")
    parser.add_argument("--jobs", type=int, choices=range(1,9), default=3)
    args = parser.parse_args()
    if not __debug__ or sys.version_info < (3, 10):
        parser.error("Python 3.10以上で最適化を外してください")
    if args.integrity:
        verify_30.check_files()
        listed = {line[66:].removeprefix("./") for line in
                  (ROOT / "SHA256SUMS").read_text(encoding="utf-8").splitlines()}
        needed = {"verify_33.py", *("checks33/" + name for name in TESTS)}
        needed.update({"verify_32.py", *("checks32/" + n for n in verify_32.TESTS)})
        needed.update({"verify_31.py", *("checks31/" + n for n in verify_31.TESTS)})
        if needed - listed:
            parser.error("照合表にない試験　" + "、".join(sorted(needed - listed)))
    path = shutil.which(args.php)
    if not path:
        parser.error("PHP CLI が見つかりません。--php で指定してください")
    php = str(Path(path).absolute())
    os.environ["PYTHONDONTWRITEBYTECODE"] = "1"
    os.environ.pop("PYTHONOPTIMIZE", None)
    os.environ["PATH"] = str(Path(php).parent) + os.pathsep + os.environ.get("PATH","")
    try:
        deps = " ".join(name+" "+version(name) for name in ("jsonschema","mpmath"))
    except PackageNotFoundError as exc:
        parser.error("試験に必要なパッケージを確認してください　" + str(exc))
    info = execute([php,"-r",'echo PHP_VERSION; exit(PHP_VERSION_ID < 80000 || PHP_SAPI !== "cli" ? 1 : 0);'])
    if info.returncode:
        parser.error("PHP CLI 8.0以上で実行してください")
    print("Python", sys.version.split()[0], deps, "PHP CLI", info.stdout, flush=True)
    syntax(php)
    plan = list(tasks(php, args.full))
    if len({name for name, _ in plan}) != len(plan) or len(plan) != (129 if args.full else 9):
        raise SystemExit("試験名の重複または試験の脱落があります")
    # 時間のかかる旧総合試験と結合試験を先に開始する。入れ子の並列数は増やさない。
    early = ("verify_all.py", "check_joint30.py", "check_contract33.py", "verify_28.py",
             "verify_27.py", "verify_24.py", "verify_23.py", "verify_22.py", "verify_20.py")
    plan.sort(key=lambda item: early.index(item[0]) if item[0] in early else len(early))
    failures = []
    with ThreadPoolExecutor(args.jobs) as pool:
        jobs = {pool.submit(execute, cmd): name for name,cmd in plan}
        for index, job in enumerate(as_completed(jobs),1):
            name = jobs[job]
            try:
                result = job.result()
            except OSError as exc:
                print("起動失敗", name, exc, flush=True)
                failures.append(name)
                continue
            print("試験", name, "終了値", result.returncode, f"({index}/{len(plan)})", flush=True)
            print(result.stdout.rstrip(), flush=True)
            if result.returncode:
                failures.append(name)
    print("成功", len(plan)-len(failures), "/", len(plan), "起動単位（試験条件の重複を含む）", flush=True)
    if failures:
        raise SystemExit("要確認　" + "、".join(failures))
    print("修正版33の指定試験に合格。運用中の設定・実回答・配信は対象外です。")


if __name__ == "__main__":
    main()
