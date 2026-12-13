"""旧試験の件数・成否を取り違えた出力が、終了値0だけで合格しないことを確認する。"""
from importlib import import_module
from pathlib import Path
import sys

if not __debug__ or len(sys.argv)!=2:
    raise SystemExit("python3 -B checks47/runner47.py 展開先")
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root))
runner=import_module("verify_47" if (root/"verify_47.py").exists() else "verify_46")
n = errors = 0
for name,summary in {
    "checks42/alias_v5.php":"判定数 48 不一致 0",
    "checks42/units.php":"検査 96 不一致 0",
    "checks42/ranges.php":"検査 80 不一致 0",
    "checks42/roster.php":"検査 112 不一致 0",
    "checks42/saved_case.py":"判定 16 不一致 0",
    "checks42/odds_case.py":"通常・復旧 40 不一致 0",
    "checks42/check_migration.py":"Cases 48 mismatches 0",
    "checks41/probe.py":"Cases 48 mismatches 0",
    "checks44/schema44.py":"設定の照合 作成 66 停止 66 判定 132 不一致 0",
    "checks45/schema45.py":"設定の照合 作成 114 停止 114 判定 228 不一致 0",
    "checks46/schema46.py":"採点と順位方式 作成 54 停止 54 判定 108 不一致 0",
}.items():
    first=next(i for i in summary.split() if i.isdecimal())
    for result,expected in [(summary,True),(summary+'\n',True),('',False),
                            (summary[:-1]+'1',False),(summary+'\n'+summary,False),
                            (summary.replace(first,'0',1),False),(summary+'\n中断',False),
                            (summary+'\n不一致 1',False),('不一致 2\n'+summary,False)]:
        n+=1
        errors+=runner.agrees(name,result)!=expected
print('旧試験の件数と成否 判定',n,'不一致',errors)
raise SystemExit(int(n!=99 or errors!=0))
