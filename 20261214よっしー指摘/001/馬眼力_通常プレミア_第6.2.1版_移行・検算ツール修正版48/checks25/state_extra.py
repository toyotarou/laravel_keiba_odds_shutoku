"""python3 -B state_extra.py 展開先
共通の列挙の順序・共有定義・積集合・数値型・反転を照合。
共通定義より狭い条件でだけ適用される診断の最低件数を保持することも確認する。
"""
from collections import Counter
from itertools import product
from pathlib import Path
import json
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import FILES, V62, VERSION_KEYS, normal_condition, write_pair
from test_ref import DIALECT_CASES
from test_migration11 import source, answer


def props(**fields):
    return {"properties": fields}


MODES = ["MIXED", "FIRM", "VOLATILE", "UNKNOWN"]
STATES = list(product(("1st", "2nd"), (True, False)))
counts = Counter()


def original(dialect):
    doc = source(dialect, False, "base")
    defs = dialect[2]
    # 一方にしかない予備値や、整数型に合致しない真偽値は候補に含めない。
    doc[defs] = {"modes": {"type": "string", "allOf": [
        {"enum": MODES + ["X"]}, {"enum": ["Y"] + list(reversed(MODES))}]}}
    doc["properties"]["mode"] = {"$ref": "#/" + defs + "/modes"}
    d_rule = {"type": "integer", "allOf": [
        {"enum": [0, 1.0, 2, False]}, {"enum": [3, 0, 1, True]}]}
    doc["properties"]["role_quota"] = {
        "type": ["object", "null"], "required": list("ABD"), **props(D=d_rule)}
    return doc


def guard(mode, d):
    return props(ai_role={"const": "2nd"}, selection_enabled={"const": True},
                 mode=mode, role_quota=props(D=d))


def check_truth(dialect):
    # 条件中の各フィールドは独立。検査器が取り得る全組合せの真偽を正解に使う。
    uri, engine, _ = dialect
    doc = original(dialect)
    modes = [{"enum": m} for m in (MODES[::-1], MODES + ["OTHER"], ["FIRM","MIXED"], ["Y"])]
    modes.extend([{"const":"UNKNOWN"}, {"pattern":"^M"}, {"minLength":4}])
    bands = [{"enum": q} for q in ([1,0], [0,1,2], [0], [False,True], [1,False])]
    bands.extend([{"const":1}, {"maximum":1}, {"minimum":1}, {"exclusiveMaximum":2}])
    for role, on in STATES:
        rows = [dict(ai_role=role, selection_enabled=on, mode=m,
                     role_quota={"D":v} if on else None)
                for m,v in product(MODES,(0,1))]
        for mode, q in product(modes,bands):
            rule = guard(mode, q)
            for test in (rule, {"not":rule}):
                validate = engine(test).is_valid
                results = {validate(row) for row in rows}
                expected = results.pop() if len(results) == 1 else None
                actual = normal_condition(test, doc, uri, enabled=on, role=role)
                assert expected is actual, (uri, role, on, test, expected, actual)
                counts["variable" if expected is None else "fixed"] += 1


def packet(role, on, firm):
    data = answer(False, 18, role, "full" if on else "stop")
    if on and firm:
        q = dict(A=5, B=2, D=0)
        own = dict(q, A=5 if role=="1st" else 3)
        picks = [h for b in "ABD" for h in data["band_ranks"][b][:own[b]]]
        data.update(mode="FIRM", allocation_mode="FIRM", quota=q, role_quota=own,
                    public_candidates=picks)
        for i, row in enumerate(data["horses"], 1):
            if row["band"] != "REF":
                row.update(public_candidate=i in picks,
                           nonselect_reason=None if i in picks else {"code":"BAND_QUOTA"})
    return data


def check_pair(dialect, case, inverse):
    uri, engine, _ = dialect
    mode = {"enum": ["MIXED","VOLATILE"] if case=="narrow_mode" else MODES[::-1]}
    slot = {"enum": [1,False] if case=="narrow_quota" else [1,0]}
    pred = guard(mode, slot)
    limited = case.startswith("narrow")
    limit = props(validation_issues={"minItems":1,"maxItems":2})
    if not limited:
        limit["properties"]["prompt_version"] = {"maxLength":57}
    if case=="conflict":
        limit = {"maxProperties":22}
    conditional = ({"if":{"not":pred}, "then":True, "else":limit} if inverse
                   else {"if":pred, "then":limit})
    with TemporaryDirectory() as td:
        src = Path(td)
        dst = src/"out"
        original_bytes = {}
        for rec, name in enumerate(FILES):
            doc = source(dialect, True, "base") if rec else original(dialect)
            if not rec:
                doc["allOf"] = [conditional]
            engine.check_schema(doc)
            for role, on in (STATES[:1] if rec else STATES):
                item = answer(rec,16,role,"full" if on else "stop")
                item.update(zip(VERSION_KEYS,V62))
                if not rec:
                    item.pop("validation_issues")
                engine(doc).validate(item)
                counts["old"] += 1
            original_bytes[name] = json.dumps(doc).encode()
            (src/name).write_bytes(original_bytes[name])
        try:
            write_pair(src,dst,require_full=True)
        except ValueError as exc:
            assert case=="conflict" and not dst.exists() and "maxProperties" in str(exc), str(exc)
            counts["blocked"] += 1
            return
        finally:
            assert all((src/k).read_bytes()==v for k,v in original_bytes.items())
        assert case!="conflict"
        normal, recovery = [json.loads((dst/name).read_bytes()) for name in FILES]
        for schema in (normal,recovery):
            engine.check_schema(schema)
        counts["pairs"] += 1
        for role in ("1st","2nd"):
            engine(recovery).validate(answer(True,18,role,"full"))
            counts["recovery"] += 1
        validator = engine(normal)
        for role,on in STATES:
            for firm in ((False,True) if on else (False,)):
                data = packet(role,on,firm)
                # 混戦はD=1、本命はD=0。数値の0は真偽のfalseと一致しない。
                restricted = role=="2nd" and on and (not limited or not firm)
                assert engine(pred).is_valid(data)==restricted
                for n in range(4):
                    issues = [{"code":str(i)} for i in range(n)]
                    allowed = not restricted or (n<=2 and (n>0 or not limited))
                    error = next(validator.iter_errors(dict(data,validation_issues=issues)),None)
                    assert (error is None)==allowed, (uri, case, inverse, role, on, firm, n, error)
                    if error:
                        assert error.json_path=="$.validation_issues"
                        assert error.validator==("minItems" if n==0 else "maxItems")
                    counts["accept" if allowed else "reject"] += 1


for d in DIALECT_CASES:
    check_truth(d)
    for label, reverse in product(("conflict", "common", "narrow_mode", "narrow_quota"),(False,True)):
        check_pair(d,label,reverse)
print("列挙の共有・順序変更・積集合・反転・数と真偽の区別",dict(counts))
assert counts["fixed"]+counts["variable"]==1512
assert counts["blocked"]==6 and counts["pairs"]==18 and counts["recovery"]==36
assert counts["accept"]==396 and counts["reject"]==36
