"""厳密移行。方針IDの配列条件、馬行の7採点と合計欄を別計算と照合する。"""
import sys
from collections import Counter
from itertools import product
from pathlib import Path
from random import Random

if len(sys.argv) != 2 or not __debug__:
    raise SystemExit("実行例　python3 -B checks38/schema_extra.py .")
ROOT = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(ROOT / "schema"))
from patch_ref import (DIALECTS, DRAFT7, check_strict_state, reference_index, score_summary_possible)


def arrays():
    counts = Counter()
    integer, number, string = ({"type": k} for k in ("integer", "number", "string"))
    for draft in sorted(DIALECTS):
        modern = draft != DRAFT7
        latest = "2020-12" in draft
        prefix, rest = ("prefixItems", "items") if latest else ("items", "additionalItems")

        def array(items, n=1):
            return {"type": "array", "minItems": n, "items": items}

        def run(name, left, right, expected):
            docs = [{"$schema": draft, "properties": {"mode_policy_id": part}} for part in (left, right)]
            refs = {}
            for doc in docs:
                reference_index(doc, array_dialects=refs)
            try:
                check_strict_state(docs, {"mode_policy_id"}, refs, True, "1st")
            except ValueError as exc:
                assert "mode_policy_id" in str(exc), exc
                result = False
            else:
                result = True
            assert result == expected, (draft, name, expected, left, right)
            counts[result] += 1

        for ok in (True, False):
            run("整数と数、文字", array(integer), array(number if ok else string), ok)
            run("必須位置と任意位置", array(number, 1 if ok else 2), {prefix: [integer, string]}, ok)
            run("末尾", array(integer, 2), {prefix: [number], rest: number if ok else False}, ok)
            run("型の併記", array({"type": ["null", "integer"]}), array(
                {"type": ["string", "null"]} if ok else string), ok)
            run("allOfと否定", array(integer), array({"allOf": [{"not": string if ok else number}]}), ok)
            run("要素列挙", array({"enum": [False, 2]}), array({"const": 2.0 if ok else 0}), ok)
            run("空文字の要素", array({"type": "string", "maxLength": 0}),
                array({"minLength": 0 if ok else 1}), ok)
            run("空配列", array(number, 0), array(string, 0 if ok else 1), ok)
            run("空配列の禁止", array(number, 0), {"items": string, "not": {"const": [0] if ok else []}}, ok)
            run("再帰位置", array(array(integer)), array(array(number if ok else string)), ok)
            run("巨大な件数", array(integer, 10**12), {prefix: [number], rest: number if ok else string}, ok)
            run("包含条件", array(integer, 0), {"contains": number if ok else string}, ok)
            run("包含条件と任意の末尾", {prefix: [number], rest: string, "type": "array"},
                {"contains": string, "maxItems": 2 if ok else 1}, ok)
            run("代替型", {"type": ["array", "boolean"], "items": number, "minItems": 1},
                {"type": ["array", "boolean"] if ok else "array", "items": string}, ok)
        run("規格別の包含", array(integer, 0), {"contains": string, "minContains": 0}, modern)
        if not latest:
            run("旧規格で未使用のprefixItems", array(integer), {"prefixItems": [string]}, True)
    return counts


def scoring():
    # 本体とは別に、候補の直積を小さく保って合計と満点を直接計算する。
    caps = dict(H1=26, H2=17, H3=12, H4=11, H5=6, V2=10, V5=4)
    rng = Random(62138)
    counts = Counter()
    for i in range(768):
        options = {}
        for k, maximum in caps.items():
            pool = [None, 0, maximum, rng.randint(1, maximum - 1)]
            options[k] = rng.sample(pool, rng.randint(1, 2))
        # 先頭の128組で全ての欠測パターンを1回ずつ作る。0点と欠測を分ける。
        if i < 128:
            options = {k: [0 if i & (1 << j) else None] for j, k in enumerate(caps)}
        possibilities = set()
        for scores in product(*options.values()):
            known = [(cap, point) for cap, point in zip(caps.values(), scores) if point is not None]
            total = sum(point for _, point in known)
            cap = sum(limit for limit, _ in known)
            complete = len(known) == 7
            possibilities.add(("complete" if complete else "partial", cap, total, total if complete else None))
        keys = ("score_status", "observed_cap", "observed_sum", "total_score")
        witness = rng.choice(sorted(possibilities))
        row = {name: {value} for name, value in zip(keys, witness)}
        if i >= 128 and i % 2:
            field = rng.choice(keys)
            if field == "score_status":
                row[field] = {"complete", "partial"} - row[field]
            else:
                row[field] = {rng.randrange(87), rng.randrange(87)}
        row["scores"] = options
        expected = any(all(v in row[name] for v, name in zip(values, keys)) for values in possibilities)
        actual = score_summary_possible(row, lambda allowed, x: x in allowed)
        assert actual == expected, (i, row, expected, actual)
        counts[actual] += 1
    return counts


if __name__ == "__main__":
    for title, results in (("配列要素の成立判定", arrays()), ("採点と合計の成立判定", scoring())):
        print(title, "成立", results[True], "不成立", results[False], "不一致 0")
