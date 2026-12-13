"""馬眼力 第6.2.1版 修正版28。構文・追加6本を実行。--full で総合、19〜27、従来の個別78本も実行。"""
import argparse
from concurrent.futures import ThreadPoolExecutor
from hashlib import sha256
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import unicodedata

ROOT = Path(__file__).resolve().parent
PY = [sys.executable, "-B"]
TESTS = ("check_math28.py", "check_php28.php", "check_contract28.py", "check_state28.py",
         "check_ref28.py", "check_pair28.py")


def integrity():
    def canonical(path):
        return unicodedata.normalize("NFC", path)

    actual = {}
    for path in ROOT.rglob("*"):
        if not path.is_file() or "__pycache__" in path.parts:
            continue
        key = canonical(path.relative_to(ROOT).as_posix())
        if key in actual:
            raise SystemExit("同名ファイルが重複しています　" + key)
        actual[key] = path
    listed, errors = set(), []
    for line in (ROOT/"SHA256SUMS").read_text(encoding="utf-8").splitlines():
        m = re.fullmatch(r"([0-9a-f]{64})  (.+)", line)
        if not m:
            raise SystemExit("SHA256SUMS の行形式が不正です")
        key = canonical(m[2].removeprefix("./"))
        path = actual.get(key)
        if key in listed or path is None or path.is_symlink() or sha256(path.read_bytes()).hexdigest()!=m[1]:
            errors.append(key)
        listed.add(key)
    for key in actual.keys() - listed:
        if Path(key).suffix.lower() in (".py", ".php"):
            errors.append("照合表にないプログラム " + key)
    if not listed or errors:
        raise SystemExit("展開内容を確認してください　" + "、".join(errors))
    print("SHA-256 一致", len(listed), "ファイル", flush=True)


def syntax(php):
    paths = [p for p in ROOT.rglob("*") if p.is_file() and "__pycache__" not in p.parts]
    scripts = sorted(p for p in paths if p.suffix==".py")
    sources = sorted(p for p in paths if p.suffix==".php")
    for path in scripts:
        compile(path.read_bytes(),str(path.relative_to(ROOT)),"exec")
    for path in sources:
        p=subprocess.run([php,"-l",str(path)],capture_output=True)
        if p.returncode:
            raise SystemExit((p.stdout+p.stderr).decode("utf-8","replace"))
    print("構文確認　Python", len(scripts), "本、PHP", len(sources), "本", flush=True)


def main():
    ap=argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--php",default="php",help="PHP 8.0以上のCLI実行ファイル")
    ap.add_argument("--jobs",type=int,choices=range(1,9),default=3)
    ap.add_argument("--integrity",action="store_true",help="最初に照合表を検査")
    ap.add_argument("--full",action="store_true",help="追加6本の後で従来の検算も実行")
    args=ap.parse_args()
    if not __debug__:
        ap.error("最適化なしで実行してください")
    executable=shutil.which(args.php)
    if not executable:
        ap.error("PHP CLI が見つかりません。--php で指定してください")
    php=str(Path(executable).absolute())
    if args.integrity:
        integrity()
    # 子プロセスは展開先を基準とし、書込み先は一時フォルダだけにする。
    os.environ["PYTHONDONTWRITEBYTECODE"]="1"
    os.environ.pop("PYTHONOPTIMIZE",None)
    os.environ["PATH"]=str(Path(php).parent)+os.pathsep+os.environ.get("PATH","")
    info = subprocess.run([php,"-r",'echo PHP_VERSION; exit(PHP_VERSION_ID < 80000 ? 1 : 0);'],capture_output=True)
    if info.returncode:
        ap.error("PHP CLI 8.0以上で実行してください")
    print("Python",sys.version.split()[0],"PHP",info.stdout.decode(), flush=True)
    syntax(php)
    failures=[]

    def call(cmd):
        return subprocess.run(cmd,cwd=ROOT,stdout=subprocess.PIPE,stderr=subprocess.STDOUT,
                              encoding="utf-8", errors="replace")

    def batch(commands, title):
        with ThreadPoolExecutor(args.jobs) as pool:
            tasks=[(name,pool.submit(call,cmd)) for name,cmd in commands]
            for name,task in tasks:
                p=task.result()
                print("検査",name,"終了値",p.returncode,flush=True)
                print(p.stdout.rstrip(),flush=True)
                if p.returncode:
                    failures.append(name)
        print(title,len(tasks),"本を実行",flush=True)

    def check_cmd(path):
        cmd=[php] if path.suffix==".php" else PY.copy()
        cmd.extend([str(path),str(ROOT)])
        if path.name in ("check_pair28.py","merged.py","check_cross15.py","check_guards.py",
                          "check_joint16.py","check_ranges13.py","check_ranges14.py","check_results8.py",
                          "check_roles8.py","check_saved18.py","check_stop14.py"):
            cmd.append(php)
        return cmd

    batch([(x,check_cmd(ROOT/"checks28"/x)) for x in TESTS],"修正版28の追加試験")
    if args.full:
        # 以前の一括起動は再帰させず、各世代の追加試験を1回ずつ実行。
        for n in ["all",*range(19,28)]:
            script=f"verify_{n}.py"
            flags=["--matrix"] if n=="all" else [] if n==19 else ["--jobs",str(args.jobs)]
            cmd=[*PY,str(ROOT/script),"--php",php,*flags]
            print("再検査",script,flush=True)
            if subprocess.run(cmd,cwd=ROOT).returncode:
                failures.append(script)
        # 旧個別試験も --php で指定した実行ファイルを使用する。
        old=[p for p in (ROOT/"checks").iterdir() if p.suffix in (".py",".php") and p.name!="merged.php"]
        old.extend((ROOT/"schema").glob("test*.py"))
        old.extend([ROOT/"php"/"test_bands621.php",ROOT/"verify_62.py"])
        if len(old)!=78:
            raise SystemExit("個別78本の試験ファイルを確認してください")
        items=[]
        for path in sorted(old):
            if path.parent.name=="checks":
                cmd=check_cmd(path)
                if path.name=="check_shared11.py":
                    cmd.extend(["--php",php])
            else:
                cmd=[php,str(path)] if path.suffix==".php" else [*PY,str(path)]
            items.append((str(path.relative_to(ROOT)),cmd))
        batch(items,"従来の個別試験")
    if failures:
        raise SystemExit("要確認　"+"、".join(failures))
    print("修正版28　指定した試験に合格。実際の運用設定・実回答・配信は対象外です。")


if __name__=="__main__":
    main()
