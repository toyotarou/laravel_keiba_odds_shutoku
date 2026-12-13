"""旧版の検査で表示と終了値が食い違う場合も成功に数えない。"""
from importlib import import_module
from pathlib import Path
import re
import sys

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit('python3 -B checks48/runner48.py 展開先')
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
runner = import_module('verify_48' if (root/'verify_48.py').is_file() else 'verify_47')
# 実行された旧試験の正常な表示を基に、合計件数違い、重複、失敗行、途中終了を再現。
names = ['checks42/'+s for s in ('ability_verify.py','alias_verify.py','numerator_unit.php',
          'alias_edges.php','chronology.php','band41.py','view41.py')]
names += ['checks41/'+s for s in ('h2_cancel.php','h2_raw_cancel.php','h2_size.php','h3_last.php',
           'h4_numerator.php','live_cancel.php','h4_keys.php','h4_v5.php','rosters.php')]
names += ['checks40/'+s for s in ('h4_matrix.php','market_derived.php','gap_ancestry.php','h2_ranks.php')]
log = (root/'verification/rev47_full84.log').read_text(encoding='utf-8')
parts = re.split(r'^試験 (\S+) 終了値 0 \(\d+/275\)\n',log,flags=re.M)
valid = dict(zip(parts[1::2], parts[2::2], strict=True))
n = errors = 0
for name in names:
    output = valid[name]
    summary = output.rstrip().splitlines()[-1]
    altered = re.sub(r'(?<![0-9])[1-9][0-9]*(?![0-9])', '0', summary, count=1)
    assert altered != summary
    for result, expected in [
        (output,True), (summary,True), ('',False), (altered,False),
        (summary+'\n'+summary,False), ('不一致 1\n'+summary,False),
        ('NG ケース1\n'+summary,False), (summary+'\n中断',False),
        ('MISMATCH\n'+summary,False), ('mismatches=2\n'+summary,False)
    ]:
        n += 1
        errors += runner.agrees(name,result) != expected
print('検算の集計 判定',n,'不一致',errors)
raise SystemExit(int(n != 200 or bool(errors)))
