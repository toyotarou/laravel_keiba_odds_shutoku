"""前回と同じ3試験を、第24稿の旧版IDを使う合成設定でも行う。"""
from pathlib import Path
import sys, runpy
if not __debug__: raise SystemExit('最適化を外してください')
root=Path(sys.argv[1]).resolve()
sys.path[:0]=[str(root),str(root/'schema')]
import patch_ref
import test_migration11
original=test_migration11.source
def r24(*a,**kw):
    doc=original(*a,**kw)
    for key,version in zip(patch_ref.VERSION_KEYS,patch_ref.R24):
        doc['properties'][key]['const']=version
    return doc

# このプロセスは試験用入力の作成と検算だけに使用する。
# 配布版の変換プログラムは別プロセスで実行するため、テスト用IDへの置換の影響を受けない。
test_migration11.source=r24
old=patch_ref.V62
failed=False
try:
    patch_ref.V62=patch_ref.R24
    for name in ('check_controls19','check_audit19','check_equivalent19'):
        print('試験',name,'旧ID',patch_ref.R24,flush=True)
        try:
            runpy.run_path(str(Path(__file__).with_name(name+'.py')),run_name='__main__')
        except SystemExit as exc:
            print(name,'exit',exc.code,flush=True)
            assert exc.code in (0,1)
            if exc.code: failed=True
        else:raise RuntimeError('終了値なし')
finally:
    patch_ref.V62=old
    test_migration11.source=original
sys.exit(int(failed))
