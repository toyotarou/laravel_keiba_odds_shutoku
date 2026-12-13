"""修正版27の追加試験。--full で従来の総合試験と修正版19〜26も再実行する。"""
import argparse
from concurrent.futures import ThreadPoolExecutor
from hashlib import sha256
from pathlib import Path
import shutil
import subprocess
import sys
import unicodedata

ROOT = Path(__file__).resolve().parent
PYTHON = [sys.executable, "-B"]
TESTS = ("check_ranks27.py", "check_shape27.py", "check_state27.py", "check_ref27.py",
         "check_math27.py", "check_php27.php", "check_full27.py")


def integrity():
    # macOSでファイル名が分解形になっても、照合の対象となるファイル本体は変換しない。
    actual = {}
    for path in ROOT.rglob("*"):
        if path.is_file() and "__pycache__" not in path.parts:
            key = unicodedata.normalize("NFC", path.relative_to(ROOT).as_posix())
            if key in actual:
                raise SystemExit("同じ名前のファイルが重複しています　" + key)
            actual[key] = path
    listed, errors = set(), []
    for line in (ROOT/"SHA256SUMS").read_text(encoding="utf-8").splitlines():
        digest, name = line.split("  ", 1)
        key = unicodedata.normalize("NFC", name.removeprefix("./"))
        path = actual.get(key)
        if key in listed or not path or sha256(path.read_bytes()).hexdigest() != digest:
            errors.append(name)
        listed.add(key)
    if not listed or errors:
        raise SystemExit("展開内容を確認してください　" + "、".join(errors))
    print(f"SHA-256 一致　{len(listed)}ファイル", flush=True)


def run(name, php):
    cmd = [php] if name.endswith(".php") else PYTHON.copy()
    cmd.extend([str(ROOT/"checks27"/name), str(ROOT)])
    if name == "check_full27.py":
        cmd.append(php)
    return subprocess.run(cmd, cwd=ROOT, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                          encoding="utf-8", errors="replace")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php", help="PHP CLI の実行ファイル")
    parser.add_argument("--jobs", type=int, choices=range(1, 9), default=3)
    parser.add_argument("--integrity", action="store_true", help="試験前にSHA256SUMSに記載のファイルを照合")
    parser.add_argument("--full", action="store_true", help="追加試験後に verify_all.py --matrix と verify_19.py〜verify_26.py を実行")
    args = parser.parse_args()
    if args.integrity:
        integrity()
    if not __debug__:
        parser.error("最適化なしで実行してください")
    path = shutil.which(args.php)
    if not path:
        parser.error("PHP CLI が見つかりません。--php で実行ファイルを指定してください")
    php = str(Path(path).absolute())
    failures = []
    with ThreadPoolExecutor(args.jobs) as pool:
        tasks = [(name, pool.submit(run, name, php)) for name in TESTS]
        for name, job in tasks:
            try:
                proc = job.result()
            except OSError as exc:
                print("起動失敗", name, str(exc), flush=True)
                failures.append(name)
                continue
            print("検査", name, "終了値", proc.returncode, flush=True)
            print(proc.stdout.rstrip(), flush=True)
            if proc.returncode:
                failures.append(name)
    if failures:
        raise SystemExit("要確認　" + "、".join(failures))
    print(f"修正版27　追加試験{len(TESTS)}本に合格。設定・採点・回答は試験用です。", flush=True)
    if args.full:
        scripts = [("verify_all.py", ["--matrix"]), ("verify_19.py", [])]
        scripts.extend((f"verify_{n}.py", ["--jobs", str(args.jobs)]) for n in range(20, 27))
        for script, flags in scripts:
            print("再検査", script, flush=True)
            result = subprocess.run([*PYTHON, str(ROOT/script), "--php", php, *flags], cwd=ROOT)
            if result.returncode:
                failures.append(script)
        if failures:
            raise SystemExit("要確認　" + "、".join(failures))
        print("総合試験と修正版19〜26が完了。本番環境は対象外です。")


if __name__ == "__main__":
    main()
