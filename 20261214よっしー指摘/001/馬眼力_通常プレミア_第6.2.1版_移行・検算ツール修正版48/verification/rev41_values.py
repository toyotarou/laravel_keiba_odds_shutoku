"""保存単勝の強化値・順位の比較用。各版の展開先を引数にして実行し、出力を比較する。"""
from hashlib import sha256
from pathlib import Path
import json
import sys
if len(sys.argv) != 2 or not __debug__:
    raise SystemExit("python3 -B verification/rev41_values.py 展開先")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
import yellow_621 as y
races = y.parse_cases((root/'odds_15.json').read_text(encoding='utf-8'))
assert (len(races),sum(map(len,races.values()))) == (15,207)
for rid, prices in races.items():
    result = y.project(prices)
    values = {}
    for horse, odds in prices.items():
        rank = result['pop'][horse]
        val = y.score(rank, odds)
        values[horse] = [rank, str(val.ratio), str(val.p), str(val.c)]
    groups = result.pop('groups')
    for band, pool in groups.items():
        for horse, v in pool.items():
            assert values[horse] == [v.win_rank, str(v.ratio), str(v.p), str(v.c)]
    data = json.dumps((result, values), sort_keys=True, separators=(',',':'))
    print(rid,len(values),sha256(data.encode()).hexdigest())
print('保存15レース・207頭の強化値、帯内順位、全体順位、上位候補')
