"""件数範囲を組み合わせ、移行時の判定と独立したJSON Schema検証を比較する。"""
from collections import Counter
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import NORMAL_KEYS, normal_condition
from test_ref import DIALECT_CASES


def run():
    stats = Counter()
    x, y = "validation_issues", "shortfalls"
    packets = []
    # 条件中の最大件数は3。4件でそれ以降の全区間も代表できる。
    for nx, ny in product(range(5), repeat=2):
        packets.append(dict(dict.fromkeys(NORMAL_KEYS), validation_issues=[{}]*nx,
                            public_candidates=[], shortfalls=[{}]*ny))
    for (uri, engine, defs), lo, hi, op, other in product(
            DIALECT_CASES, range(4), range(4), ("anyOf","allOf","oneOf"), (x,y)):
        left = {"properties": {x: {"maxItems": hi}}}
        right = {"properties": {other: {"minItems": lo}}}
        for rule in ({op:[left,right]}, {"not":{op:[left,right]}},
                     {"if":left, "then":right, "else":{op:[right,left]}}):
            validator = engine(rule)
            values = {validator.is_valid(packet) for packet in packets}
            expected = next(iter(values)) if len(values) == 1 else None
            got = normal_condition(rule, {}, uri)
            assert got is expected, (uri, rule, expected, got)
            stats[str(got)] += 1
    assert sum(stats.values()) == 864
    print("配列件数の論理条件864通りが独立検証と一致", dict(stats))


if __name__ == "__main__":
    run()
