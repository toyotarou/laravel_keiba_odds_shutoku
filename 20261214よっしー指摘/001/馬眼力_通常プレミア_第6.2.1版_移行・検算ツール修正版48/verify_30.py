"""馬眼力 第6.2.1版 修正版30。追加8本、--full 指定で総合・修正版19〜29・従来の個別78本も実行。"""
import argparse
from concurrent.futures import ThreadPoolExecutor, as_completed
import os
from pathlib import Path
import shutil
import sys
import unicodedata

from verify_28 import integrity, syntax
from verify_29 import full_suite, execute, TESTS as V29

ROOT = Path(__file__).resolve().parent
PY = [sys.executable, "-B"]
TESTS = ("check_joint30.py", "check_contract30.py", "check_input30.py", "check_layout30.py",
         "check_ref30.py", "check_math30.py", "check_evidence30.php", "check_reply30.php")
DOCS = ("odds_15.json", "premium_1st_6.2.1.txt", "premium_2nd_6.2.1.txt",
        "馬眼力_通常予想用_新人気帯と全頭計算_第6.2.1版.txt", "はじめに.txt", "検算結果.txt",
        "schema/REFスキーマ修正手順.txt", "php/組込み手順.txt")


def check_files():
    integrity()
    listed = {unicodedata.normalize("NFC", s[66:].removeprefix("./"))
              for s in (ROOT/"SHA256SUMS").read_text(encoding="utf-8").splitlines()}
    needed = set(DOCS) | {"checks30/" + f for f in TESTS} | {"verify_30.py"}
    if needed - listed:
        raise SystemExit("照合表にない仕様・資料・試験　" + "、".join(sorted(needed - listed)))


def cases(php, full):
    def commands(version, tests):
        for name in tests:
            args = [php] if name.endswith(".php") else PY.copy()
            args.extend([str(ROOT/f"checks{version}"/name), str(ROOT)])
            if name in ("check_saved29.py", "check_joint30.py"):
                args.append(php)
            yield name, args
    if full:
        # 総合試験は他の試験と重なる。起動単位で集計し、判定件数とは区別する。
        old = iter(full_suite(php))
        yield next(old)
        yield from commands(30, TESTS)
        yield from commands(29, V29)
        yield from old
    else:
        yield from commands(30, TESTS)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--integrity", action="store_true", help="SHA256SUMSを照合")
    parser.add_argument("--php", default="php", help="PHP CLI 8.0以上の実行ファイル")
    parser.add_argument("--full", action="store_true", help="総合・過去版と個別試験を含める")
    parser.add_argument("--jobs", type=int, choices=range(1,9), default=3)
    args = parser.parse_args()
    if not __debug__:
        parser.error("最適化なしで実行してください")
    path = shutil.which(args.php)
    if not path:
        parser.error("PHP CLI が見つかりません。--php で指定してください")
    php = str(Path(path).absolute())
    if args.integrity:
        check_files()
    os.environ["PYTHONDONTWRITEBYTECODE"] = "1"
    os.environ.pop("PYTHONOPTIMIZE", None)
    os.environ["PATH"] = str(Path(php).parent) + os.pathsep + os.environ.get("PATH","")
    info = execute([php,"-r",'echo PHP_VERSION; exit(PHP_VERSION_ID < 80000 || PHP_SAPI !== "cli" ? 1 : 0);'])
    if info.returncode:
        parser.error("PHP CLI 8.0以上で実行してください")
    print("Python", sys.version.split()[0], "PHP", info.stdout, flush=True)
    syntax(php)
    tasks = list(cases(php,args.full))
    failures = []
    with ThreadPoolExecutor(args.jobs) as pool:
        jobs = {pool.submit(execute, cmd): name for name,cmd in tasks}
        for index, task in enumerate(as_completed(jobs),1):
            name = jobs[task]
            try:
                p = task.result()
            except OSError as exc:
                print("起動失敗", name, exc, flush=True)
                failures.append(name)
                continue
            print("試験", name, "終了値", p.returncode, f"({index}/{len(tasks)})", flush=True)
            print(p.stdout.rstrip(), flush=True)
            if p.returncode:
                failures.append(name)
    print("成功", len(tasks)-len(failures), "/", len(tasks), "起動単位（重複を含む）", flush=True)
    if failures:
        raise SystemExit("要確認　" + "、".join(failures))
    print("修正版30の指定試験に合格。運用中の設定・実回答・配信は対象外です。")


if __name__ == "__main__":
    main()
