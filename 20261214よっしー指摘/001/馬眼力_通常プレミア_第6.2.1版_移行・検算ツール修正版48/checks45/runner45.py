"""Tier古典試験が終了値0で誤判定を表示しても、6組の過不足や取り違えを検出する。"""
from pathlib import Path
import sys
from importlib import import_module

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit('python3 -B checks45/runner45.py 展開先')
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
verify = import_module('verify_45' if (root/'verify_45.py').exists() else 'verify_44')
name = 'checks/check_tier_compare12.php'
rows = [
    'A ability,market {"accepted":32}',
    'A ability,ability,market {"BANDS621_EVIDENCE_FAMILY_DUPLICATE":32}',
    'A ability,ability {"BANDS621_TIER_A_SUPPORT":32}',
    'B ability,ability {"BANDS621_EVIDENCE_FAMILY_DUPLICATE":32}',
    'B other {"BANDS621_TIER_B_FAMILY":32}',
    'A ability,market,gap,win_place,similar_value,ability {"BANDS621_EVIDENCE_LIMIT":32}',
]
cases = [(rows, True), ([], False), (rows+['Warning: test'], False)]
for i, line in enumerate(rows):
    for value in ([], [line,line], [line.replace('32','31')], [line.split('{')[0]+'{"unexpected":32}']):
        cases.append((rows[:i]+value+rows[i+1:],False))
errors = sum(verify.agrees(name,'\n'.join(output)+'\n') != ok for output,ok in cases)
print('比較試験の表示照合 判定', len(cases), '不一致', errors)
raise SystemExit(int(errors != 0 or len(cases) != 27))
