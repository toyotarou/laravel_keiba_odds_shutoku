"""修正版43〜45の出力を使い、総数の違い・成功表示の重複・別行の不一致を検出する。"""
from importlib import import_module
from pathlib import Path
import sys

if not __debug__ or len(sys.argv)!=2:
    raise SystemExit('python3 -B checks46/runner46.py 展開先')
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
runner = import_module('verify_46' if (root/'verify_46.py').exists() else 'verify_45')
cases = {
    'checks43/ability43.php': '過去実績と類似成績の照合 288 判定 不一致 0',
    'checks43/schema43.py': '設定の照合 96 作成 48 停止 48 不一致 0',
    'checks44/freeze44.php': '実測の既定値と凍結時刻 判定 261 不一致 0',
    'checks44/score44.php': '過去着順と集計件数 判定 520 不一致 0',
    'checks45/score45.php': '同一母数の併記件数・過去実績の馬番 判定 272 不一致 0',
    'checks45/math45.py': '判定 100 不一致 0 {}',
}
n = wrong = 0
for name, line in cases.items():
    first = next(word for word in line.split() if word.isdecimal())
    for output, expected in [
        (line,True), (line+'\n',True), ('',False), (line+'\n'+line,False),
        (line.replace(first, str(int(first)-1),1),False), (line.replace('不一致 0','不一致 01'),False),
        (line+'\n不一致 1',False), ('不一致 9\n'+line,False), (line+' 不一致 1',False),
        ('Warning: test\n'+line,False),
    ]:
        n += 1
        wrong += runner.agrees(name, output) != expected
print('検算の集計表示 判定',n,'不一致',wrong)
raise SystemExit(int(n!=60 or wrong!=0))
