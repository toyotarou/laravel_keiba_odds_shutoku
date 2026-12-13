"""保存された単勝の並びと、両役へ同じ誤りを入れた場合を比較。送信・投票なし。"""
from collections import Counter
import json
from pathlib import Path
import os
import subprocess
import sys
from hashlib import sha256

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit("実行例　python3 -B checks36/saved36.py .")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
from yellow_621 import project, parse_cases
from quota_checks import allocate, BASE, second, band

# 既存の保存データ以外の時刻、識別情報、付加した同値・欠番の例は検算用。
cases = parse_cases((root/'odds_15.json').read_bytes())
assert len(cases) == 15 and sum(map(len, cases.values())) == 207
cases['合成_欠番と同値'] = {3: 2, 18: 2, 4: 4, 8: 6, 11: 6, 13: 10, 5: 20, 7: 31}
program = r"""
use App\Support\Baganriki\Bands621 as Price36;
require $argv[1];
while ($line=fgets(STDIN)) {
    [$f,$s]=json_decode($line,true,64,JSON_THROW_ON_ERROR);
    $snapshot=serialize([$f,$s]);
    try {Price36::checkFrozenPair($f,$s,true); echo "OK\n";}
    catch(InvalidArgumentException $e) {echo $e->getMessage(),"\n";}
    if ($snapshot!==serialize([$f,$s])) throw new RuntimeException('値の変化');
}
"""


def packet(role, quotes, slot=6, extra=None):
    seats = quota if role == '1st' else second(quota, 5)
    frozen = dict(race_id=rid, ai_role=role, input_freeze_at=at, selection_enabled=True,
                  N=len(odds), target_count=target, quota=dict(zip('ABD', quota)),
                  role_quota=dict(zip('ABD', seats)), role_cap=sum(seats), mode='MIXED',
                  mode_status='CONFIRMED', allocation_mode='MIXED', mode_policy_id='合成',
                  prompt_text_revision='SCORE7_YELLOW_BANDS621_20261213', learning_stage='COLLECT_ONLY',
                  runners=[dict(horse_no=h, win_rank=k, band=band(k)) for k,h in enumerate(odds,1)],
                  yellow_expected_v2=dict(race_id=rid, input_freeze_at=at, basis='PREMIUM_YELLOW_ROUTED_6M_V2',
                     method_by_band=dict.fromkeys('ABD','CAL_3IN_ALL_V6'),
                     valid_counts=view['valid_counts'], rows=view['rows']))
    items = {f'h{h}_win_odds_{slot}':dict(f='win_odds', v=v, h=[h], s=slot, scope='HORSE',
                                        dependency_role='SIGNAL', unit='odds') for h,v in quotes.items()}
    if extra:
        items['検算用'] = dict(f='win_odds', v=9, h=[extra], s=6, scope='HORSE',
                             dependency_role='SIGNAL', unit='odds')
    if role=='1st':
        frozen['source_dict']=dict(race_id=rid, entries=items)
    else:
        frozen['runners'].reverse()
        frozen['source_table']=dict(race_id=rid, columns=['source_ref','field','value','horse_nos','slot_offset',
                                    'scope','dependency_role','unit'],
                                    rows=[[k,*v.values()] for k,v in reversed(items.items())])
    frozen['snapshot_hash']=sha256(json.dumps(frozen, sort_keys=True).encode()).hexdigest()
    return frozen


lines, expected = [], []
def pair(label, why, quotes, **options):
    expected.append((label, why))
    lines.append(json.dumps([packet(role, quotes, **options) for role in ('1st','2nd')]))


at='2026-11-08T09:00:00+09:00'
for rid, odds in cases.items():
    view = project(odds)
    target, quota, _ = allocate(BASE, len(odds), 1)
    values = {h: float(v) for h, v in odds.items()}
    pair('元の単勝', 'OK', values)
    horses = list(odds)
    for left, right in zip(horses, horses[1:]):
        swapped = values.copy()
        swapped[left], swapped[right] = values[right], values[left]
        if swapped != values:
            pair('両役の単勝を同じように逆転','BANDS621_SOURCE_WIN_ORDER',swapped)
        pair('9分前は固定人気に使わない','OK',swapped,slot=9)
        tied = values.copy()
        tied[right] = values[left]
        pair('同値の馬番順' if left < right else '同値の馬番逆順',
             'OK' if left < right else 'BANDS621_SOURCE_WIN_ORDER', tied)
    if rid == '合成_欠番と同値':
        # 桁数の境界を試す数値。実際の倍率ではない。上位値は変更せず最下位2頭で試す。
        for tail, reason in [((2**53+1, float(2**53)), 'BANDS621_SOURCE_WIN_ORDER'),
                             ((float(2**53), 2**53+1), 'OK')]:
            pair('整数と小数の精度境界',reason,values | dict(zip(horses[-2:],tail)))
    if len(horses) < 18:
        pair('凍結にいない馬の6分前出典','BANDS621_SOURCE_HORSE',values,
             extra=min(set(range(1,19))-set(horses)))

proc = subprocess.run([os.environ.get('BAGANRIKI_PHP36','php'),'-r',program,str(root/'php/Bands621.php')],
                      input='\n'.join(lines)+'\n', text=True, stdout=subprocess.PIPE, check=True)
counts, missed = Counter(), Counter()
for (case, why), result in zip(expected, proc.stdout.splitlines(), strict=True):
    counts[case] += 1
    if result != why:
        missed[(case, result)] += 1
print('保存15レース207頭と合成8頭1組。時刻・状態は合成。',dict(counts))
print('判定',len(expected),'合計不一致',sum(missed.values()),dict(missed))
if missed:
    raise SystemExit(1)
