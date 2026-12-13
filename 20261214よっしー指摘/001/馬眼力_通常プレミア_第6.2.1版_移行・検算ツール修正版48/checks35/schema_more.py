"""3組の馬番と順位が同時に成立するかを全割当ての積集合で照合する。第1引数は展開先。"""
from itertools import permutations, product
from pathlib import Path
import random
import sys
from collections import Counter
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / 'schema'))
from patch_ref import compatible_rows
if not __debug__:
    raise SystemExit('最適化を解除してください')


def options(rows):
    # 行順の異なる3組で同じ (馬番, 順位) の集合が得られることを必要とする。
    n = len(rows)
    hs = [x for x in permutations(range(1, n+2), n) if all(h in row[0] for h, row in zip(x, rows))]
    ps = [x for x in permutations(range(1, n+1)) if all(p in row[1] for p, row in zip(x, rows))]
    return {frozenset(zip(h, p)) for h in hs for p in ps}


def sample(n, r):
    def choose(candidate_count, required):
        return frozenset(k for k in range(1, candidate_count+1) if k == required or r.random() < 0.45)
    return [(choose(n+1, i), choose(n, j))
            for i, j in zip(r.sample(range(1,n+2), n), r.sample(range(1,n+1), n))]


r = random.Random(62135)
counts = Counter()
for n, count in ((2, 2000), (3, 1500), (4, 500)):
    for k in range(count):
        rows = [sample(n, r) for _ in range(3)]
        a, b, c = [options(x) for x in rows]
        expected = bool(a & b & c)
        assert compatible_rows(*rows) == expected, (n, k, rows, expected)
        counts['3組成立' if expected else '2組ずつ成立・3組不成立' if (a & b and b & c and a & c) else '2組で不成立'] += 1
print('3組の同時割当て', sum(counts.values()), dict(counts), '不一致0')
