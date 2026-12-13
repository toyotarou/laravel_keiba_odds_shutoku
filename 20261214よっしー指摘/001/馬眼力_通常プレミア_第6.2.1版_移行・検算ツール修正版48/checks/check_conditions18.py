"""展開先直下で python3 -B check_conditions18.py . を実行。BAD は移行成功後の不整合。"""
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
root = Path(sys.argv[1] if len(sys.argv)>1 else ".").resolve()
sys.path.insert(0, str(root / "schema"))
from test_ref import DIALECT_CASES
from test_migration11 import source, answer
from patch_ref import FILES, IDS, VERSION_KEYS, V62

def settings(d, case):
    docs = [source(d, rec, "base") for rec in (False, True)]
    X, Y = "validation_issues", "shortfalls"
    if case.startswith("names"):
        forbid = {"propertyNames": {"not": {"const": Y}}}
        present = {"required": [X]}
        doc = docs[0]
        doc["required"].remove(Y)
        doc["allOf"] = [{
            "names_then": {"if": present, "then": forbid},
            "names_else": {"if": {"not": present}, "else": forbid},
            "names_any": {"anyOf": [{"propertyNames":{"not":{"const": X}}}, forbid]},
        }[case]]
    if case.startswith("audit"):
        for doc in docs:
            row = doc["properties"]["horses"]["items"]
            row["properties"]["audit"] = {"type":"boolean"}
            test = {"properties": {"eligibility":{"const":"ELIGIBLE"}}, "required":["eligibility"]}
            if case != "audit_control":
                test["properties"]["audit"] = {} if case == "audit_any" else {"const":True}
            row["allOf"].append({"if":test, "then":{"properties":{IDS:{"minItems":1}}}})
    if case.startswith("reason"):
        row = docs[0]["properties"]["horses"]["items"]
        prior = row["properties"]["nonselect_reason"]
        predicate = {"properties":{"public_candidate":{"const":False}, "tier":{"enum":["A","B"]}}}
        rule = {"if":predicate, "then":{"properties":{"evidence":{"minItems":1}, "nonselect_reason":deepcopy(prior)}}}
        if case == "reason_else":
            rule["else"] = {"properties":{"nonselect_reason":deepcopy(prior)}}
        row["allOf"].append(rule)
    return docs

def check(d, case, counts):
    _, engine, _ = d
    docs = settings(d,case)
    with TemporaryDirectory() as tmp:
        src = Path(tmp)
        dst = src / "new"
        saved = {}
        for rec, (doc,name) in enumerate(zip(docs, FILES)):
            engine.check_schema(doc)
            for role in ("1st","2nd"):
                old = answer(rec,16,role,"full")
                old.update(zip(VERSION_KEYS,V62))
                if not rec:
                    old.pop("validation_issues")
                engine(doc).validate(old)
                counts["old_OK"] += 1
                if not rec and case.startswith("names"):
                    old["validation_issues"] = [{"code":"TEST"}]
                    old.pop("shortfalls")
                    engine(doc).validate(old)
                    counts["old_OK"] += 1
            saved[name] = json.dumps(doc).encode()
            (src/name).write_bytes(saved[name])
        run = subprocess.run([sys.executable,"-B",str(root/"schema"/"patch_ref.py"),str(src),str(dst)],
                             capture_output=True,text=True)
        assert all((src/name).read_bytes()==data for name,data in saved.items())
        if run.returncode:
            assert run.returncode==2 and not dst.exists(), run.stderr
            counts["stopped"] += 1
            print(d[0], case, run.stderr.strip().splitlines()[-1])
            return
        counts["written"] += 1
        for rec, name in enumerate(FILES):
            new = json.loads((dst/name).read_bytes())
            engine.check_schema(new)
            if rec and not case.startswith("audit"):
                continue
            validator = engine(new)
            for role, n, state in product(("1st","2nd"), (16,17,18), ("full",) if rec else ("full","short","stop")):
                packet = answer(rec,n,role,state)
                if case.startswith("reason"):
                    for horse in packet["horses"][16:]:
                        horse.update(tier="C",eligibility="NO_EVIDENCE",evidence=[])
                err = next(validator.iter_errors(packet), None)
                label = ("recovery" if rec else "normal") + ("_BAD" if err else "_OK")
                if err and not counts[label]:
                    print(case, name, role, n, state, err.json_path, err.message[:140])
                counts[label] += 1

if __name__=="__main__":
    total = Counter()
    for case in ("names_then","names_else","names_any","audit_control","audit_any","audit_value","reason_control","reason_else"):
        counts = Counter()
        for dialect in DIALECT_CASES:
            check(dialect,case,counts)
        print(case, dict(counts),flush=True)
        total.update(counts)
        if case == "names_then":
            assert counts["stopped"] == len(DIALECT_CASES), "既知の矛盾を見逃しました"
        elif case.startswith(("audit_", "reason_")):
            assert counts["written"] == len(DIALECT_CASES), "正常例で出力停止"
        elif case in ("names_else", "names_any"):
            total["blocked_case_written"] += counts["written"]
    print("TOTAL",dict(total))
    if total["normal_BAD"] or total["recovery_BAD"] or total["blocked_case_written"]:
        sys.exit(1)
