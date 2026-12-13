"""馬眼力 第6.2.1版 修正版29。構文・追加8本と、--full 指定時は従来の試験を再実行。"""
import argparse
from concurrent.futures import ThreadPoolExecutor, as_completed
import os
from pathlib import Path
import shutil
import subprocess
import sys
import unicodedata

from verify_28 import integrity, syntax

ROOT = Path(__file__).resolve().parent
PY = [sys.executable, "-B"]
TESTS = ("check_input29.py", "check_contract29.py", "check_state29.py", "check_ref29.py",
         "check_math29.py", "check_front29.php", "check_back29.php", "check_saved29.py")
WITH_PHP = {"merged.py", "check_cross15.py", "check_guards.py", "check_joint16.py", "check_ranges13.py",
            "check_ranges14.py", "check_results8.py", "check_roles8.py", "check_saved18.py", "check_stop14.py"}


def full_suite(php):
    # 以前の総合試験と各版の追加試験を別々に実行し、並列数が再帰的に増えないようにする。
    for n in ("all", *range(28,18,-1)):
        name = f"verify_{n}.py"
        args = ["--matrix"] if n == "all" else [] if n == 19 else ["--jobs","1"]
        yield name, [*PY, str(ROOT/name), "--php", php, *args]
    old = [p for p in (ROOT/"checks").iterdir() if p.suffix in (".py",".php") and p.name != "merged.php"]
    old.extend((ROOT/"schema").glob("test*.py"))
    old.extend([ROOT/"php"/"test_bands621.php", ROOT/"verify_62.py"])
    if len(old) != 78:
        raise SystemExit("従来の個別78本の試験ファイルを確認してください")
    for path in sorted(old):
        cmd = [php] if path.suffix == ".php" else PY.copy()
        cmd.append(str(path))
        if path.parent.name == "checks":
            cmd.append(str(ROOT))
            if path.name in WITH_PHP:
                cmd.append(php)
            elif path.name == "check_shared11.py":
                cmd.extend(["--php",php])
        yield path.relative_to(ROOT).as_posix(), cmd


def execute(cmd):
    return subprocess.run(cmd, cwd=ROOT, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                          encoding="utf-8", errors="replace")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--integrity", action="store_true", help="試験前に SHA256SUMS と展開内容を照合")
    parser.add_argument("--php", default="php", help="PHP CLI 8.0以上の実行ファイル")
    parser.add_argument("--full", action="store_true", help="修正版28までの試験も再実行")
    parser.add_argument("--jobs", type=int, choices=range(1,9), default=3)
    args = parser.parse_args()
    if not __debug__:
        parser.error("最適化なしで実行してください")
    path = shutil.which(args.php)
    if not path:
        parser.error("PHP CLI が見つかりません。--php で指定してください")
    php = str(Path(path).absolute())
    if args.integrity:
        integrity()
        # 照合表から文書の行自体が抜けた場合も、試験用の仕様や入力のすり替わりを防ぐ。
        names = {unicodedata.normalize("NFC", s[66:].removeprefix("./"))
                 for s in (ROOT/"SHA256SUMS").read_text(encoding="utf-8").splitlines()}
        expected = {"odds_15.json", "premium_1st_6.2.1.txt", "premium_2nd_6.2.1.txt",
                    "馬眼力_通常予想用_新人気帯と全頭計算_第6.2.1版.txt", "はじめに.txt",
                    "検算結果.txt", "schema/REFスキーマ修正手順.txt", "php/組込み手順.txt"}
        if expected - names:
            raise SystemExit("照合表にない仕様・資料　" + "、".join(sorted(expected - names)))
    os.environ["PYTHONDONTWRITEBYTECODE"] = "1"
    os.environ.pop("PYTHONOPTIMIZE", None)
    os.environ["PATH"] = str(Path(php).parent) + os.pathsep + os.environ.get("PATH","")
    info = execute([php,"-r",'echo PHP_VERSION; exit(PHP_VERSION_ID < 80000 ? 1 : 0);'])
    if info.returncode:
        parser.error("PHP CLI 8.0以上で実行してください")
    print("Python", sys.version.split()[0], "PHP", info.stdout, flush=True)
    syntax(php)
    tasks = []
    for name in TESTS:
        cmd = [php] if name.endswith(".php") else PY.copy()
        cmd.extend([str(ROOT/"checks29"/name), str(ROOT)])
        if name == "check_saved29.py":
            cmd.append(php)
        tasks.append((name, cmd))
    if args.full:
        old = list(full_suite(php))
        tasks = old[:1] + tasks + old[1:]
    failures = []
    with ThreadPoolExecutor(args.jobs) as pool:
        jobs = {pool.submit(execute, cmd): name for name,cmd in tasks}
        for task in as_completed(jobs):
            name = jobs[task]
            try:
                p = task.result()
            except OSError as exc:
                print("起動失敗", name, exc, flush=True)
                failures.append(name)
                continue
            print("試験", name, "終了値", p.returncode, flush=True)
            print(p.stdout.rstrip(), flush=True)
            if p.returncode:
                failures.append(name)
    print("成功", len(tasks)-len(failures), "/", len(tasks), "起動単位（重複を含む）", flush=True)
    if failures:
        raise SystemExit("要確認　" + "、".join(failures))
    print("修正版29の指定試験に合格。運用中の設定・実回答・配信は対象外です。")


if __name__ == "__main__":
    main()
