"""修正版22の参考馬移行の再試験。展開先を指定して python3 -B check_ref22.py 展開先
7項目版の合成データで、同値な監査条件と好走根拠条件を照合する。異常時は終了値1。
"""
from collections import Counter
from itertools import product
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import FILES, IDS, R24, V62, VERSION_KEYS, write_pair
from test_migration11 import source, answer
from test_ref import DIALECT_CASES

# 単独の false 監査規定を同値な形に書き換えた場合に、制限が外れないこと。
off = {"required": ["audit"], "properties": {"audit": {"const": False}}}
need = {"properties": {IDS: {"minItems": 1}}}
tests = {
    "audit_base": {"if": off, "then": need},
    "audit_else_true": {"if": off, "then": need, "else": True},
    "audit_inverted": {"if": {"not": off}, "else": need},
}
# 好走根拠はオブジェクトの配列。いずれの条件も「好走根拠が最低1件」を表す。
for label, cond in {
    "contains_base": {"contains": {"type": "object"}},
    "contains_list": {"contains": {"type": ["object"]}},
    "contains_min1": {"contains": {"type": "object"}, "minContains": 1},
    "items_base": {"minItems": 1, "items": {"type": "object"}},
    "items_list": {"minItems": 1, "items": {"type": ["object"]}},
}.items():
    tests[label] = {"if": {"properties": {"eligibility": {"const": "ELIGIBLE"},
                                          "evidence": cond}}, "then": need}

def exercise(dialect, ids, label, rule, counts):
    uri, engine, _ = dialect
    audit = label.startswith("audit_")
    with TemporaryDirectory() as tmp:
        src = Path(tmp)
        out = src / "new"
        for rec, name in enumerate(FILES):
            old = source(dialect, rec, "base")
            for k, v in zip(VERSION_KEYS, ids):
                old["properties"][k]["const"] = v
            row = old["properties"]["horses"]["items"]
            row["properties"]["evidence"]["items"] = {"type": "object"}
            if audit:
                row["properties"]["audit"] = {"type": "boolean"}
            row["allOf"].append(rule)
            engine.check_schema(old)
            for role, state in product(("1st", "2nd"), ("full",) if rec else ("full", "stop")):
                data = answer(rec, 16, role, state)
                data.update(zip(VERSION_KEYS, ids))
                if not rec:
                    del data["validation_issues"]
                if audit:
                    data["horses"][-1]["audit"] = False
                engine(old).validate(data)
                counts["old_ok"] += 1
            (src / name).write_text(json.dumps(old), encoding="utf8")
        saved = [(src / name).read_bytes() for name in FILES]
        write_pair(src, out, require_full=True)
        assert saved == [(src / name).read_bytes() for name in FILES]
        counts["pairs"] += 1
        for rec, name in enumerate(FILES):
            doc = json.loads((out / name).read_bytes())
            engine.check_schema(doc)
            check = engine(doc)
            states = ("full",) if rec else ("full", "stop")
            for role, state in product(("1st", "2nd"), states):
                data = answer(rec, 16, role, state)
                if audit:
                    data["horses"][-1]["audit"] = False
                check.validate(data)
                counts["control16_ok"] += 1
                data["horses"][-1][IDS] = []
                assert not check.is_valid(data), "通常の適格馬で空IDを受理"
                counts["ordinary_bad_rejected"] += 1
                for n in (17, 18):
                    data = answer(rec, n, role, state)
                    h = data["horses"][-1]
                    assert h["band"] == "REF" and h["evidence"] and h[IDS] == []
                    if audit:
                        check.validate(data)
                        counts["omitted_ok"] += 1
                        h["audit"] = True
                        check.validate(data)
                        counts["true_ok"] += 1
                        h["audit"] = False
                    err = next(check.iter_errors(data), None)
                    if bool(err) == audit:
                        counts["ref_ok"] += 1
                    else:
                        kind = "wrong_accept" if audit else "wrong_reject"
                        if not counts[kind]:
                            print("例", label, uri, name, role, state, n,
                                  (err.json_path, err.validator, err.validator_value) if err else "受理")
                        counts[kind] += 1

errors = 0
for label, rule in tests.items():
    counts = Counter()
    for dialect, ids in product(DIALECT_CASES, (V62, R24)):
        exercise(dialect, ids, label, rule, counts)
    print(label, dict(counts), flush=True)
    errors += counts["wrong_accept"] + counts["wrong_reject"]
print("不一致合計", errors)
sys.exit(int(bool(errors)))
