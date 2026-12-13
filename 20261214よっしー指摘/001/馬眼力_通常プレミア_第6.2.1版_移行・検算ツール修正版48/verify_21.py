"""修正版21の追加試験。保存単勝と合成設定を用い、実際のサーバーには接続しない。"""
import argparse
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parent


def main():
    if not __debug__:
        raise SystemExit("最適化なしで実行してください")
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php", help="PHP CLI の実行ファイル")
    parser.add_argument("--jobs", type=int, choices=range(1, 9), default=3)
    opts = parser.parse_args()
    tests = [
        ("check_migration.py", opts.php),
        ("check_migration.py", opts.php, "--r24"),
        ("check_state_extra.py",),
        ("check_state_forms.py",),
        ("check_audit.py",),
        ("check_audit.py", "--r24"),
        ("check_audit_extra.py",),
        ("check_combined.py",),
        ("check_calculation.py",),
    ]

    def run(job):
        filename, *args = job
        command = [sys.executable, "-B", str(ROOT / "checks21" / filename), str(ROOT), *args]
        return subprocess.run(command, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                              encoding="utf-8", errors="replace")

    failures = []
    with ThreadPoolExecutor(opts.jobs) as pool:
        jobs = [(job, pool.submit(run, job)) for job in tests]
        for job, future in jobs:
            label = job[0] + ("  第24稿" if "--r24" in job else "")
            try:
                result = future.result()
            except OSError as exc:
                print(label, exc, flush=True)
                failures.append(label)
                continue
            print("検査", label, "終了値", result.returncode, flush=True)
            print(result.stdout.rstrip(), flush=True)
            if result.returncode:
                failures.append(label)
    if failures:
        raise SystemExit("要確認　" + "、".join(failures))
    print(f"修正版21の追加試験 {len(tests)} 本に合格。運用中の原本・実回答・配信は対象外です。")


if __name__ == "__main__":
    main()
