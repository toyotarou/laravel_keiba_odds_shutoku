"""python3 -B check_presence15.py <展開先>。正常例の拒否・矛盾した出力・対照試験の停止で終了1。"""
from collections import Counter
from copy import deepcopy
from itertools import product
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化を外してください")
base = Path(sys.argv[1]).resolve() / "schema"
sys.path.insert(0, str(base))
from test_migration11 import source, answer
from test_ref import DIALECT_CASES
from patch_ref import FILES, V62, VERSION_KEYS, NORMAL_KEYS

ACCEPT = ("optional", "limit23", "all_names")
BLOCK = ("bare", "object", "list_object", "note", "empty", "true", "note_chain",
         "names", "names_link")

def samples(d, case):
    docs = [source(d, rec, "ids") for rec in (False, True)]
    doc, defs = docs[0], d[2]
    dep = "dependencies" if defs == "definitions" else "dependentSchemas"
    doc["required"].remove("shortfalls")
    # 旧回答では診断欄または不足欄のどちらかを省略できる。移行後は両方必要。
    key = "validation_issues"
    cond = {"required": [key]}
    rule = {"maxProperties": 23 if case == "limit23" else 22}
    if case == "optional":
        doc["properties"]["audit"] = {"type": "string"}
        key = "audit"
        cond = {"required": [key]}
    if case == "object":
        cond["type"] = "object"
    if case == "list_object":
        cond["type"] = ["object"]
    if case in ("note", "empty", "true", "note_chain", "limit23", "optional"):
        meta = {"empty": {}, "true": True}.get(case, {"description": "項目の説明"})
        cond["properties"] = {key: meta}
    if case == "note_chain":
        doc[defs] = {"has_issues": cond, "limit": rule}
        cond = {"allOf": [{"$ref": f"#/{defs}/has_issues"}]}
        rule = {dep: {"horses": {"$ref": f"#/{defs}/limit"}}}
    if case in ("all_names", "names", "names_link"):
        names = [k for k in NORMAL_KEYS if k != "shortfalls" or case == "all_names"]
        rule = {"propertyNames": {"enum": names}}
        if case == "names_link":
            doc[defs] = {"keys": rule["propertyNames"]}
            rule = {dep: {"horses": {"propertyNames": {"$ref": f"#/{defs}/keys"}}}}
    doc["allOf"] = [{"if": cond, "then": rule}]
    return docs

def examine(d, case):
    uri, engine, defs = d
    docs = samples(d, case)
    counts = Counter()
    with TemporaryDirectory() as tmp:
        src = Path(tmp) / "input"
        dst = src.parent / "output"
        src.mkdir()
        before = {}
        for i, (name, schema) in enumerate(zip(FILES, docs)):
            engine.check_schema(schema)
            old = engine(schema)
            for role in ("1st", "2nd"):
                payload = answer(bool(i), 16, role, "full")
                payload.update(zip(VERSION_KEYS, V62))
                if i == 0:
                    with_issue = deepcopy(payload)
                    del with_issue["shortfalls"]
                    with_issue["validation_issues"] = [{"code": "TEST"}]
                    del payload["validation_issues"]
                    assert len(payload) == len(with_issue) == 22
                    old.validate(with_issue)
                    counts["old_normal"] += 1
                old.validate(payload)
                counts["old_recovery" if i else "old_normal"] += 1
            before[name] = json.dumps(schema, ensure_ascii=False).encode()
            (src / name).write_bytes(before[name])
        proc = subprocess.run([sys.executable, "-B", str(base / "patch_ref.py"), str(src), str(dst)],
                              text=True, capture_output=True)
        assert all((src / k).read_bytes() == val for k, val in before.items())
        if proc.returncode:
            assert proc.returncode == 2 and not dst.exists() and FILES[0] in proc.stderr
            counts["unexpected_stop" if case in ACCEPT else "stopped"] += 1
            print(case, uri, "STOP", proc.stderr.strip().splitlines()[-1])
            return counts
        counts["written"] += 1
        if case in BLOCK:
            counts["unsafe"] += 1
        for i, name in enumerate(FILES):
            new = json.loads((dst / name).read_bytes())
            engine.check_schema(new)
            assert new.get(defs) == docs[i].get(defs)
            if not i:
                assert set(new["required"]) == set(NORMAL_KEYS)
            v = engine(new)
            tag = "recovery" if i else "normal"
            first = True
            for n, role, state in product((16,17,18), ("1st","2nd"),
                                          ("full",) if i else ("full","short","empty","stop")):
                data = answer(bool(i), n, role, state)
                assert i or len(data) == len(NORMAL_KEYS) == 23
                counts[tag] += 1
                error = next(v.iter_errors(data), None)
                if error is not None:
                    counts[tag+"_ng"] += 1
                    if first:
                        print(case, uri, name, error.json_path, list(error.absolute_schema_path),
                              error.validator, repr(error.validator_value)[:100])
                        first = False
                elif not i:
                    for key in ("shortfalls","validation_issues"):
                        bad = dict(data)
                        del bad[key]
                        assert not v.is_valid(bad)
                        counts["bad_blocked"] += 1
    return counts

total = Counter()
for key in ACCEPT + BLOCK:
    ct = sum((examine(d, key) for d in DIALECT_CASES), Counter())
    print("CASE", key, dict(ct), flush=True)
    total.update(ct)
print("TOTAL", dict(total), flush=True)
assert total == dict(old_normal=144, old_recovery=72, written=9, normal=216, bad_blocked=432, recovery=54, stopped=27),total
