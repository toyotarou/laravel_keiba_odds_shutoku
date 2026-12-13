"""第6.2.1版の固定計算表・7項目の上限を同じプロセスで使い回す場合の検算。"""
from collections import Counter
from decimal import Decimal as D
from pathlib import Path
import sys

if len(sys.argv) != 2 or not __debug__:
    raise SystemExit('python3 -B checks45/math45.py 展開先')
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
import yellow_621 as y

counts = Counter()
errors = Counter()
REJECT = object()


def check(label, expected, fn, *args):
    try:
        actual = fn(*args)
    except ValueError:
        actual = REJECT
    counts[label] += 1
    if actual != expected:
        errors[label] += 1


def compare(odds):
    pool = y.project(odds)['groups']['B']
    review, selected, _ = y.compare(pool, [7, 8, 9], [70, 70, 70], 1)
    return review['decision'], selected


odds = {h: h + 1 for h in range(1, 10)}
normal = ('SWAP', [8, 7, 9])
check('通常時の末席', normal, compare, odds)
# 元表を参照したまま別の人気の係数を転記した場合。変更後の値との自己照合は禁止。
table, caps, beta = y.TABLE.copy(), y.CAPS.copy(), y.BETA
for r, (m, p) in table.items():
    control = y.score(r, r+1)
    for label, replacement in (('中央値', (m + D('0.1'), p)), ('基準率', (m, table[1 if r != 1 else 2][1]))):
        try:
            y.TABLE[r] = replacement
            check(label, REJECT, y.score, r, r+1)
        finally:
            y.TABLE[r] = table[r]
        check('係数復元後の計算', control, y.score, r, r+1)
try:
    y.TABLE[8] = y.TABLE[7]
    check('7番人気を8番人気に転記', REJECT, compare, odds)
finally:
    y.TABLE[8] = table[8]
for changed in (D('1'), D('1.102903301456')):
    try:
        y.BETA = changed
        check('別のβ', REJECT, compare, odds)
    finally:
        y.BETA = beta
    check('復元後の末席', normal, compare, odds)
for key, limit in caps.items():
    try:
        y.CAPS[key] += 1
        check('上限超過', REJECT, y.summary, y.CAPS.copy())
        check('既知項目の満点の誤集計', REJECT, y.summary, dict.fromkeys(caps, 0))
    finally:
        y.CAPS[key] = limit
    check('復元後の一部欠測', dict(score_status='partial', total_score=None,
          observed_sum=86-limit, observed_cap=86-limit), y.summary, {**caps, key:None})
check('正常な86点', dict(score_status='complete',total_score=86,observed_sum=86,observed_cap=86),
      y.summary, y.CAPS)
print('判定', sum(counts.values()), '不一致', sum(errors.values()), dict(counts), dict(errors))
if errors:
    raise SystemExit(1)
