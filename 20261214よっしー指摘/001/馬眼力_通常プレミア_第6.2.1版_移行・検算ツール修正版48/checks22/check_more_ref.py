"""python3 -B check_more_ref.py 展開先
根拠件数を含む監査・通常条件を正順と反転で比較。馬行と復旧には同梱の部分定義を使う。
"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import IDS, V62, VERSION_KEYS, patch
from test_migration11 import answer, source
from test_ref import DIALECT_CASES


def fields(**kw):
    return {"properties": kw}


def original(d, rec, reverse):
    doc = source(d, rec, "base")
    row = doc["properties"]["horses"]["items"]
    row["properties"]["audit"] = {"type": "boolean"}
    base = {"eligibility": {"const": "ELIGIBLE"}, "evidence": {"minItems": 1}}
    # audit は任意。省略時にも監査扱いにしないよう、真の判定と存在を同時に求める。
    pred = {"required": ["audit"], **fields(audit={"const": True}, **base)}
    limit = {"maxItems": 2, "uniqueItems": True}
    strict = fields(**{IDS: {**limit, "minItems": 2}})
    regular = {"if": fields(**base), "then": fields(**{IDS: {**limit, "minItems": 1}})}
    rule = ({"if": {"not": pred}, "then": regular, "else": strict} if reverse
            else {"if": pred, "then": strict, "else": regular})
    row["allOf"].append(rule)
    return doc


def variant(packet, pos, flag, ids, *, no_support=False):
    rows = packet["horses"].copy()
    h = rows[pos].copy()
    if flag is not None:
        h["audit"] = flag
    h[IDS] = list(ids)
    if no_support:
        h["evidence"] = []
    elif "f" in ids or "g" in ids:
        h["evidence"] = [{"evidence_id": i} for i in ("efg" if "g" in ids else "ef")]
    rows[pos] = h
    return {**packet, "horses": rows}


def exercise(d, rec, reverse, tally, errors):
    uri, engine, _ = d
    doc = original(d, rec, reverse)
    engine.check_schema(doc)
    before = engine(doc)
    saved = deepcopy(doc)
    migrated = patch(doc, rec)
    assert saved == doc
    engine.check_schema(migrated)
    after = engine(migrated)
    for role, state in product(("1st", "2nd"), ("full",) if rec else ("full", "stop")):
        path = "recovery" if rec else state

        def verify(packet, expected, label):
            err = next(after.iter_errors(packet), None)
            if (err is None) != expected:
                kind = "wrong_reject" if expected else "wrong_accept"
                if not errors[kind]:
                    print("不一致例", uri, reverse, role, path, label,
                          (err.json_path, err.validator, err.validator_value) if err else "受理")
                errors[kind] += 1
            else:
                tally["accepted" if expected else "rejected"] += 1

        # 16頭の対照群だけで通常馬の制約を確認。別の参考馬のエラーで誤って合格させない。
        control = answer(rec, 16, role, state)
        old = {**control, **dict(zip(VERSION_KEYS, V62))}
        if not rec:
            del old["validation_issues"]
        for flag, ids in ((None, "e"), (False, "e"), (True, "ef")):
            before.validate(variant(old, 0, flag, ids))
            tally["old"] += 1
        assert not before.is_valid(variant(old, 0, True, "e"))
        for band in "ABD":
            pos = next(i for i, h in enumerate(control["horses"]) if h["band"] == band)
            for flag, ids, valid in (
                (None, "e", True), (False, "e", True), (True, "ef", True),
                (None, "", False), (False, "ee", False), (False, "efg", False),
                (True, "e", False), (True, "ee", False), (True, "efg", False),
            ):
                verify(variant(control, pos, flag, ids), valid, (band, flag, ids))

        # 17番人気は監査欄を省略、18番人気は偽。各参考馬を独立にも照合する。
        for n, flag in ((17, None), (18, False)):
            packet = answer(rec, n, role, state)
            ref = packet["horses"][-1]
            assert ref["band"] == "REF" and ref["evidence"] and ref[IDS] == []
            verify(variant(packet, -1, flag, ""), True, ("REF", n, flag))
            verify(variant(packet, -1, True, ""), False, ("REF", n, "監査有効"))
            verify(variant(packet, -1, flag, "e"), False, ("REF", n, "順位用ID混入"))
            verify(variant(packet, -1, flag, "", no_support=True), False, ("REF", n, "根拠欠落"))


total = Counter()
issues = Counter()
for inverted in (False, True):
    counts = Counter()
    errors = Counter()
    for dialect, recovery in product(DIALECT_CASES, (False, True)):
        exercise(dialect, recovery, inverted, counts, errors)
    print("逆順" if inverted else "正順", dict(counts), "不一致", dict(errors), flush=True)
    total.update(counts)
    issues.update(errors)
if issues:
    raise SystemExit(1)
assert total == dict(old=108, accepted=396, rejected=864), total
print("監査と根拠件数の複合条件に合格", dict(total))
