"""python3 -B ref_extra.py 展開先
共通定義と個別条件の区別を確かめる合成試験。元の定義と共有先は保持する。
"""
import sys
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import IDS, V62, VERSION_KEYS, patch
from test_migration11 import source, answer
from test_ref import DIALECT_CASES


def props(**fields):
    return {"properties": fields}


def setup(d, rec, name, method):
    doc = source(d, rec, "base")
    defs = d[2]

    def link(key):
        return {"$ref": f"#/{defs}/{key}"}

    common = {"type": "object", "required": ["evidence_id"], **props(evidence_id=link("id"))}
    doc[defs] = {"id": {"type": "string", "minLength": 1}, "alias": link("id"), "ev": common}
    row = doc["properties"]["horses"]["items"]
    row["properties"]["evidence"] = {"type": "array", "items": link("ev")}
    if name == "alias":
        test = props(evidence_id={"allOf": [link("alias"), {"type": ["string"], "minLength": 0}]})
    elif name == "value":
        test = props(evidence_id={"allOf": [link("alias"), {"const": "special"}]})
    elif name == "length":
        test = props(evidence_id={"allOf": [link("alias"), {"minLength": 2}]})
    elif name == "closed":
        # 片方だけが memo の追加を認める。追加項目禁止という語だけで同一視しない。
        common["additionalProperties"] = False
        common["properties"]["memo"] = {"type": "string"}
        test = {"additionalProperties": False, **props(evidence_id=link("alias"))}
    elif name == "type":
        common["required"].append("memo")
        common["properties"]["memo"] = {"type": ["null", "string"]}
        test = props(memo={"type": "string"})
    elif name == "outer":
        # 16頭以下にだけ加わる制約は全馬共通の要件に含めない。
        when = props(horses={"maxItems": 16})
        then = props(horses={"items": props(evidence={"items": {"required": ["memo"]}})})
        doc["allOf"] = [{"if": when, "then": then}]
        test = {"required": ["memo"]}
    elif name == "prefix":
        # 2020-12 で items が適用されない先頭の例外を保持する。
        row["properties"]["evidence"] = {"type": "array", "prefixItems": [link("ev")],
            "items": {"allOf": [link("ev"), {"required": ["memo"]}]}}
        test = {"required": ["memo"]}
    else:
        raise AssertionError(name)
    predicate = {"contains": test} if method == "contains" else {"items": test, "minItems": 1}
    exact = props(eligibility={"const": "ELIGIBLE"}, evidence=predicate)
    row["allOf"].append({"if": exact, "then": props(**{IDS: {"minItems": 1}})})
    return doc


def packet(rec, name, role, state, n, restricted):
    doc = answer(rec, n, role, state)
    for h in doc["horses"]:
        ref = h["band"] == "REF"
        for i, ev in enumerate(h["evidence"]):
            if name in ("value", "length") and ref and restricted:
                ev["evidence_id"] = "special" + str(i) if name == "length" else "special"
            elif name == "closed" and not restricted:
                ev["memo"] = "allowed"
            elif name == "type":
                ev["memo"] = "present" if restricted else None
            elif name == "outer" and (n == 16 or restricted):
                ev["memo"] = "present"
            elif name == "prefix" and (i or restricted):
                ev["memo"] = "present"
    return doc


def check(d, rec, name, method, counts):
    uri, engine, defs = d
    old = setup(d, rec, name, method)
    before = deepcopy(old)
    engine.check_schema(old)
    new = patch(old, rec)
    engine.check_schema(new)
    assert old == before and new[defs] == old[defs]
    validator = engine(new)
    counts["schemas"] += 1
    for role, state in product(("1st", "2nd"), ("full",) if rec else ("full", "stop")):
        base = packet(rec, name, role, state, 16, False)
        original = deepcopy(base)
        original.update(zip(VERSION_KEYS, V62))
        if not rec:
            del original["validation_issues"]
        engine(old).validate(original)
        validator.validate(base)
        counts["control"] += 1
        for restricted in (False, True):
            doc = packet(rec, name, role, state, 17, restricted)
            # 特定IDの重複を避けるため、1件で足りるTier Bの参考馬を使用する。
            h = doc["horses"][-1]
            h.update(tier="B", evidence=h["evidence"][:1])
            assert h["band"] == "REF" and h[IDS] == []
            error = next(validator.iter_errors(doc), None)
            if restricted and name != "alias":
                assert error and error.validator == "minItems" and error.json_path.endswith("." + IDS), (
                    uri, name, method, role, state, error)
                counts["custom_rejected"] += 1
            else:
                assert error is None, (uri, name, method, role, state, error)
                counts["reference_ok"] += 1


counts = Counter()
for d, rec, name, method in product(DIALECT_CASES, (False, True),
        ("alias", "value", "length", "closed", "type", "outer", "prefix"), ("contains", "items")):
    if name == "prefix" and "2020-12" not in d[0]:
        continue
    check(d, rec, name, method, counts)
print("共通参照・型・追加項目・限定条件と配列先頭の例外", dict(counts))
assert counts == dict(schemas=76, control=228, custom_rejected=192, reference_ok=264)
