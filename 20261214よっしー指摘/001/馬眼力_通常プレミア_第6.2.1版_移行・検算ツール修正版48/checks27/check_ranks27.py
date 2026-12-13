"""第24稿の順位配列上限を検査。通常の3順位と復旧の基礎順位を照合する。"""
from collections import Counter
from copy import deepcopy
from itertools import product
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import FILES, R24, V62, VERSION_KEYS, patch, write_pair
from test_migration11 import source, answer
from test_ref import DIALECT_CASES

counts = Counter()
errors = Counter()


def keys(rec):
    return ("base_ranks",) if rec else ("band_ranks", "evidence_band_ranks", "selection_ranks")


def schema(d, rec, kind):
    doc = source(d, rec, "base")
    fields = doc["properties"]
    for key, val in zip(VERSION_KEYS, R24, strict=True):
        fields[key]["const"] = val
    defs = d[2]
    def link(label):
        return {"$ref": f"#/{defs}/{label}"}

    def column(n):
        return {"type": "array", "uniqueItems": True, "minItems": 0, "maxItems": n,
                "items": {"type": "integer", "minimum": 1, "maximum": 18}}

    cols = {b: column(n) for b, n in zip("ABD", (6, 4, 8), strict=True)}
    table = {"type": "object", "properties": cols, "additionalProperties": False}
    # 旧Bの上限を根拠ID欄と混同しない。共有定義の原文と出力対象外の上限も維持する。
    doc[defs] = {"b": column(4), "d": column(8), "audit": {"maxItems": 4}}
    fields["horses"]["items"]["properties"]["evidence_rank_evidence_ids"]["maxItems"] = 4
    if kind in ("ref", "all", "nullable"):
        for b in ("B", "D"):
            val = link(b.lower())
            if kind == "nullable":
                # 復旧のみ null の帯を許可。通常の3表は選出停止中も配列。
                val = {"oneOf": [{"type": "null"}, val]} if rec else {"allOf": [{"type":"array"}, val]}
            cols[b] = val
        doc[defs]["table"] = table
        table = link("table")
    for name in keys(rec):
        if kind == "all":
            doc.setdefault("allOf", []).append({"properties": {name: {"allOf": [deepcopy(table)]}}})
        else:
            fields[name] = deepcopy(table)
    return doc


def example(rec, role, state, old=False):
    data = answer(rec, 16 if old else 18, role, state)
    if old:
        data.update(zip(VERSION_KEYS, R24))
        if not rec:
            del data["validation_issues"]
        for name in keys(rec):
            data[name] = dict(A=list(range(1, 7)), B=list(range(7, 11)), D=list(range(11, 17)))
        for h in data["horses"][10:12]:
            h["band"] = "D"
        if not rec and state == "full":
            # 第24稿のD先頭は11番人気。新版の13番人気と区別する。
            data["public_candidates"][-1] = 11
            data["horses"][10].update(public_candidate=True, nonselect_reason=None)
            data["horses"][12].update(public_candidate=False, nonselect_reason={"code":"BAND_QUOTA"})
    return data


def check(d, rec, kind):
    doc = schema(d, rec, kind)
    engine = d[1]
    engine.check_schema(doc)
    old = deepcopy(doc)
    new = patch(doc, rec)
    assert doc == old and new[d[2]] == old[d[2]]
    ids = new["properties"]["horses"]["items"]["properties"]["evidence_rank_evidence_ids"]
    assert ids["maxItems"] == 4
    engine.check_schema(new)
    valid = engine(new)
    for role, state in product(("1st", "2nd"), ("full",) if rec else ("full", "stop")):
        engine(old).validate(example(rec, role, state, True))
        counts["old"] += 1
        packet = example(rec, role, state)
        err = next(valid.iter_errors(packet), None)
        if err:
            errors["復旧の誤拒否" if rec else "通常の誤拒否"] += 1
            continue
        counts["recovery" if rec else "normal"] += 1
        for k in keys(rec):
            for b, values in (("B", [7,8,9,10,11,12,13]), ("D", [13,14,15,16,17]),
                              ("B", [7,7]), ("B", [19]), ("D", [False])):
                wrong = {**packet, k: {**packet[k], b: values}}
                assert not valid.is_valid(wrong), (kind, k, b, values)
                counts["rejected"] += 1
            if rec and kind == "nullable":
                valid.validate({**packet, k: {**packet[k], "D": None}})
                counts["nullable"] += 1
    # 6.2版の独自条件には第24稿の置換を適用しない。
    original = schema(d, rec, "direct")
    for k, v in zip(VERSION_KEYS, V62):
        original["properties"][k]["const"] = v
    out = patch(original, rec)
    for k in keys(rec):
        assert original["properties"][k] == out["properties"][k]


def ambiguous(d, rec, kind):
    raw = {}
    with TemporaryDirectory() as tmp:
        src, out = Path(tmp), Path(tmp) / "out"
        for pos, name in enumerate(FILES):
            doc = schema(d, pos, "direct")
            if rec == pos:
                first = keys(rec)[0]
                if kind == "custom":
                    doc["properties"][first]["properties"]["B"]["maxItems"] = 5
                else:
                    then = {"properties": {first: {"properties": {"B": {"maxItems": 4}}}}}
                    doc["allOf"] = [{"if": {"properties": {"ai_role": {"const": "2nd"}}}, "then": then}]
            d[1].check_schema(doc)
            raw[name] = json.dumps(doc).encode()
            (src/name).write_bytes(raw[name])
        try:
            write_pair(src, out, require_full=True)
        except ValueError as exc:
            assert not out.exists() and FILES[rec] in str(exc) and first in str(exc) and "maxItems" in str(exc)
            counts["blocked"] += 1
        else:
            errors["独自の上限を見逃し"] += 1
        assert all((src/name).read_bytes() == v for name, v in raw.items())


for dialect, recovery in product(DIALECT_CASES, (False, True)):
    for variant in ("direct", "ref", "all", "nullable"):
        check(dialect, recovery, variant)
    for variant in ("custom", "conditional"):
        ambiguous(dialect, recovery, variant)
print("第24稿の帯別順位・通常3表と復旧1表", dict(counts), "不一致", dict(errors))
assert not errors and counts == dict(old=72, normal=48, recovery=24, rejected=840, nullable=6, blocked=12)
