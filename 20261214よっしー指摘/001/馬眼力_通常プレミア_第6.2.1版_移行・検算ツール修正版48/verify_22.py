"""修正版22の移行試験と計算・配分の照合。合成した旧設定だけを一時領域に作る。"""
import argparse
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parent
TESTS = (
    ("check_controls.py",),
    ("check_saved.py",),
    ("check_more_controls.py",),
    ("check_conditions.py",),
    ("check_evidence.py",),
    ("check_saved_ref.py",),
    ("check_audit_equivalence.py",),
    ("check_audit_equivalence.py", "--r24"),
    ("audit_false_probe.py",),
    ("check_more_ref.py",),
    ("check_evidence_forms.py",),
    ("check_combined22.py",),
    ("verify_yellow.py",),
    ("distribution.php",),
)


def execute(job, php):
    name, *options = job
    command = [php] if name.endswith(".php") else [sys.executable, "-B"]
    command.extend([str(ROOT / "checks22" / name), str(ROOT), *options])
    if name in ("check_saved.py", "check_saved_ref.py"):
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
        tasks = [(job, pool.submit(execute, job, args.php)) for job in TESTS]
        for job, task in tasks:
            label = " ".join(job)
            try:
                output = task.result()
            except OSError as e:
                print("起動失敗", label, str(e), flush=True)
                failures.append(label)
                continue
            print("検査", label, "終了値", output.returncode, flush=True)
            print(output.stdout.rstrip(), flush=True)
            if output.returncode:
                failures.append(label)
    if failures:
        raise SystemExit("要確認　" + "、".join(failures))
    print(f"修正版22の追加試験 {len(TESTS)} 本に合格。運用中の設定、実回答、配信は対象外です。")


if __name__ == "__main__":
    main()
