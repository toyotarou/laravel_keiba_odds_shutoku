"""python3 -B check_repeat15.py <展開先>。注釈付きローカル参照をほかの条件と重ね、旧新双方を検査。"""
from collections import Counter
from copy import deepcopy
from itertools import product
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "schema"))
from patch_ref import FILES, IDS, V62, VERSION_KEYS
from test_ref import DIALECT_CASES
from test_migration11 import source, answer

def fixture(d, rec, kind):
    doc = source(d, rec, "combined")
    h = doc["properties"]["horses"]
    row = h["items"]
    fields = row["properties"]
    defs = d[2]
    deps = "dependencies" if defs == "definitions" else "dependentSchemas"

    def ref(name, obj):
        doc.setdefault(defs, {})[name] = deepcopy(obj)
        return {"$ref": f"#/{defs}/{name}", "description": "重複制限"}

    if kind.startswith("tier"):
        test = deepcopy(row["allOf"][0])
        if kind.endswith("typed"):
            test["if"]["properties"]["tier"]["type"] = "string"
        if kind == "tier_row":
            row["allOf"].append({"allOf": [test]})
        elif kind == "tier_ref":
            row["allOf"].append(ref("tierRule", test))
        elif kind == "tier_dependency":
            row[deps] = {"tier": test}
        else:
            h["allOf"] = [{"items": ref("tierRule", test)}]
    elif not rec:
        nr = fields["nonselect_reason"]
        obj = nr["anyOf"][1]
        obj["required"].append("reason")
        obj["properties"]["reason"] = {"type": "string", "minLength": 1}
        fields["audit_reason"] = ref("reasonOld", nr)
        duplicate = deepcopy(fields["audit_reason"])
        if kind.startswith("candidate"):
            value = {"type":"boolean", "const":False}
            if kind == "candidate_all":
                value = {"allOf":[{"type":"boolean"}, {"const":False}]}
            elif kind == "candidate_both":
                value = {"allOf":[{"const":False}, {"const":False}]}
            cond = {"if":{"properties":{"public_candidate":value}},
                    "then":{"properties":{"nonselect_reason":duplicate}}}
            row["allOf"].append(cond)
        elif kind.startswith("reason"):
            dep = {deps:{"reason":duplicate}}
            if kind == "reason_primary":
                nr.update(dep)
            elif kind == "reason_primary_all":
                nr["allOf"] = [dep]
            elif kind == "reason_overlay":
                h["allOf"] = [{"items":{"properties":{"nonselect_reason":dep}}}]
            elif kind == "reason_tier":
                row["allOf"][0]["then"]["allOf"] = [{"properties":{"nonselect_reason":dep}}]
            elif kind == "reason_row":
                row["allOf"].append({"properties":{"nonselect_reason":dep}})
    return doc

def data(rec, n, role, state):
    a = answer(rec, n, role, state)
    for horse in a["horses"]:
        if horse.get("nonselect_reason") is not None:
            horse["nonselect_reason"]["reason"] = "確認例"
    if role == "2nd":
        a["horses"].reverse()
    return a

def run(d, kind, stats):
    uri, engine, defs = d
    with TemporaryDirectory() as folder:
        src = Path(folder)
        dst = src/"new"
        docs = [fixture(d, rec, kind) for rec in (False, True)]
        for i, name in enumerate(FILES):
            old = docs[i]
            engine.check_schema(old)
            for role in ("1st", "2nd"):
                x = data(i, 16, role, "full")
                x.update(zip(VERSION_KEYS, V62))
                if not i:
                    del x["validation_issues"], x["shortfalls"]
                engine(old).validate(x)
                stats["old"] += 1
            (src/name).write_text(json.dumps(old), encoding="utf8")
        p = subprocess.run([sys.executable,"-B",str(root/"schema"/"patch_ref.py"),str(src),str(dst)],
                           capture_output=True,text=True)
        assert all(json.loads((src/name).read_bytes()) == docs[i] for i,name in enumerate(FILES))
        if p.returncode:
            assert not dst.exists()
            print(kind, uri, "STOP", p.stderr[-250:], flush=True)
            stats["stopped"] += 1
            return
        stats["written"] += 1
        for i, name in enumerate(FILES):
            new = json.loads((dst/name).read_bytes())
            engine.check_schema(new)
            assert new.get(defs) == docs[i].get(defs)
            validator = engine(new)
            tag = "recovery" if i else "normal"
            modes = ("full",) if i else ("full", "short", "empty", "stop")
            for n, role, state in product((16,17,18), ("1st","2nd"), modes):
                x = data(i, n, role, state)
                stats[tag] += 1
                e = next(validator.iter_errors(x), None)
                if e:
                    if not stats[tag+"_ng"]:
                        print(kind, tag, n, role, state, e.json_path, list(e.absolute_schema_path), e.message[:140])
                    stats[tag+"_ng"] += 1
                    stats["n"+str(n)] += 1
                    stats[state] += 1
                else:
                    x["horses"][0 if role=="1st" else -1][IDS] = ["e"] if state == "empty" else []
                    assert not validator.is_valid(x)
                    stats["bad_blocked"] += 1

if __name__ == "__main__":
    counts = Counter()
    tests = ("tier_array", "tier_row", "tier_ref", "tier_dependency", "tier_array_typed",
             "candidate_direct", "candidate_all", "candidate_both",
             "reason_primary", "reason_primary_all", "reason_row", "reason_overlay", "reason_tier")
    for kind in tests:
        stats = Counter()
        for d in DIALECT_CASES:
            run(d, kind, stats)
        counts.update(stats)
        print(kind, dict(stats), flush=True)
    print("合計", dict(counts))
    assert counts == dict(old=156, written=39, normal=936, recovery=234, bad_blocked=1170), counts
