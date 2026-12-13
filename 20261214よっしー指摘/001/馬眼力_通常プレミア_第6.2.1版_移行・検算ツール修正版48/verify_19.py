"""修正版19の追加試験。変換前の実ファイルや本番接続は不要です。"""
import argparse
from pathlib import Path
import subprocess
import sys


def run(php):
    root = Path(__file__).resolve().parent
    checks = root / "checks"
    python = [sys.executable, "-B"]
    for test in ("verify_branches18.py", "check_conditions18.py", "check_saved18.py",
                 "check_preserve19.py", "check_rows19.py", "check_compat19.py",
                 "check_lengths19.py", "merged.py", "scoring.php"):
        args = [php] if test.endswith(".php") else python.copy()
        args.extend((str(checks / test), str(root)))
        if test in ("check_saved18.py", "merged.py"):
            args.append(php)
        print("検査", test, flush=True)
        subprocess.run(args, check=True)
    print("修正版19の追加試験に合格。検証環境や本番の実データは含みません。")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php", help="PHP CLIの実行ファイル")
    options = parser.parse_args()
    try:
        run(options.php)
    except (OSError, subprocess.CalledProcessError) as exc:
        sys.exit("追加試験未完了　" + str(exc))
