"""修正版20。検査は同梱データと一時ファイルで行い、外部に接続しない。"""
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import argparse
import subprocess
import sys

ROOT = Path(__file__).resolve().parent
TESTS = (
    "check_r24.py", "check_clean19.py", "check_integration20.py",
    "check_equivalent19.py", "check_controls19.py", "check_audit19.py",
    "check_protect20.py", "check_audit_more20.py", "check_audit_flags20.py",
    "check_stopped20.py", "check_order_roundtrip19.py", "readback19.php",
    "check_math19.py", "weighted19.py", "partial19.php", "check_joint_roles19.py",
)
WITH_PHP = {"check_r24.py", "check_clean19.py", "check_integration20.py",
            "check_equivalent19.py", "check_joint_roles19.py"}

def run(name, php):
    command = [php] if name.endswith(".php") else [sys.executable, "-B"]
    command.extend((str(ROOT / "checks20" / name), str(ROOT)))
    if name in WITH_PHP:
        command.append(php)
    return subprocess.run(command, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                          encoding="utf-8", errors="replace")

def main():
    if not __debug__:
        raise SystemExit("最適化を外してください")
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php", help="PHP CLIの実行ファイル")
    parser.add_argument("--jobs", type=int, choices=range(1,9), default=3)
    opts = parser.parse_args()
    failures = []
    with ThreadPoolExecutor(opts.jobs) as pool:
        jobs = {name:pool.submit(run, name, opts.php) for name in TESTS}
        for name, job in jobs.items():
            try:
                result = job.result()
            except OSError as exc:
                print(name, exc, flush=True)
                failures.append(name)
                continue
            print("検査", name, "終了値", result.returncode, flush=True)
            print(result.stdout.rstrip(), flush=True)
            if result.returncode:
                failures.append(name)
    if failures:
        raise SystemExit("要確認　" + "、".join(failures))
    print("修正版20の追加試験", len(TESTS), "本に合格。運用中のデータ・配信は対象外です。")

if __name__ == "__main__":
    main()
