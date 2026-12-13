"""修正版25の再現試験と追加検査。検査対象の原本には書き込まない。"""
import argparse
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parent
TESTS = (
    "state_probe.py", "ref_probe.py", "audit_probe.py", "saved_probe.py", "php_probe.py",
    "state_extra.py", "check_choices25.py", "ref_extra.py", "audit_extra.py", "check_combined25.py",
)


def execute(name, php):
    command = [sys.executable, "-B", str(ROOT / "checks25" / name), str(ROOT)]
    if name in ("saved_probe.py", "php_probe.py"):
        command.append(php)
    return subprocess.run(command, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                          encoding="utf-8", errors="replace")


def main():
    if not __debug__:
        raise SystemExit("最適化なしで実行してください")
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php", help="PHP CLI の実行ファイル")
    parser.add_argument("--jobs", type=int, choices=range(1, 9), default=3)
    args = parser.parse_args()
    failures = []
    with ThreadPoolExecutor(args.jobs) as pool:
        tasks = [(test, pool.submit(execute, test, args.php)) for test in TESTS]
        for test, task in tasks:
            try:
                output = task.result()
            except OSError as exc:
                print("起動失敗", test, str(exc), flush=True)
                failures.append(test)
                continue
            print("検査", test, "終了値", output.returncode, flush=True)
            print(output.stdout.rstrip(), flush=True)
            if output.returncode:
                failures.append(test)
    if failures:
        raise SystemExit("要確認　" + "、".join(failures))
    print(f"修正版25の追加試験 {len(TESTS)} 本に合格。運用中の設定、実回答、配信は対象外です。")


if __name__ == "__main__":
    main()
