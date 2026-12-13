"""保存単勝を仕様書の係数と mpmath の独立計算で照合し、4帯の結合順も検査する。"""
from collections import Counter
from itertools import permutations
import json
from pathlib import Path
import re
import sys
from mpmath import mp

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
from yellow_621 import parse_cases, project, rank2

mp.dps = 120
spec, = root.glob("*第6.2.1版.txt")
text = spec.read_text(encoding="utf-8")
beta = mp.mpf(re.search(r"β\s*＝\s*([\d.]+)", text)[1])
rows = re.findall(r"^ *(\d+) +(\d+\.\d+) +(\d+)/(\d+) *$", text, re.M)
assert list(map(lambda x: int(x[0]), rows)) == list(range(1,19))
raw = (root/"odds_15.json").read_bytes()
cases = parse_cases(raw)
counts = Counter()
norders = 0
maximum = mp.mpf(0)
for entry in json.loads(raw):
    rid = entry["race_id"]
    prices = {int(h):mp.mpf(v) for h, v in entry["win6_by_horse"].items()}
    order = sorted(prices, key=lambda h:(prices[h],h))
    assert list(cases[rid]) == order
    view = project(cases[rid])
    groups = dict(A=order[:6], B=order[6:12], D=order[12:16], REF=order[16:])
    values = {}
    for h, (_,med,a,b) in zip(order, rows):
        ratio = (int(b)-int(a))/mp.mpf(a)
        values[h] = 100 / (1 + ratio * mp.exp(beta * mp.log(prices[h]/mp.mpf(med))))
    def ranks(numbers):
        return {h:1+sum(int(values[k]>values[h])+int(values[k]>=values[h]) for k in numbers) for h in numbers}
    expected = ranks(order)
    assert view["global_ranks"] == expected
    assert view["top"] == sorted(order, key=lambda h: -values[h])[:6]
    for band, members in groups.items():
        assert list(view["groups"][band]) == members
        if band != "REF":
            assert view["ranks"][band] == ranks(members)
        for h in members:
            maximum = max(maximum, abs(values[h]-mp.mpf(str(view["groups"][band][h].c))))
            counts[band] += 1
    for labels in permutations(groups):
        combined = view["groups"][labels[0]].copy()
        for b in labels[1:]:
            combined |= view["groups"][b]
        assert rank2(combined) == expected, (rid,labels)
        norders += 1
assert len(cases)==15 and counts==dict(A=90,B=82,D=31,REF=4) and norders==360
assert maximum < mp.mpf("1e-85")
print("独立計算120桁　保存単勝",len(cases),"レース",sum(counts.values()),"頭",dict(counts),
      "最大絶対差",mp.nstr(maximum,6),"全体順位・帯内順位・参考上位、全帯結合",norders,"通り一致")
