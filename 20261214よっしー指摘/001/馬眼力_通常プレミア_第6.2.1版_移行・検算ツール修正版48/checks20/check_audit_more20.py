"""python3 -B check_audit_more20.py 展開先。監査条件と順位用ID、好走根拠、無関係な制約の独立試験。"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory
import json
import subprocess
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "schema"))
from patch_ref import FILES, IDS, VERSION_KEYS, V62
from test_migration11 import answer, source
from test_ref import DIALECT_CASES

def build(dialect, rec, kind):
    doc = source(dialect, rec, "base")
    row = doc["properties"]["horses"]["items"]
    row["properties"].update(audit={"type":"boolean"}, tag={"type":"string"})
    row["required"].append("tag")
    need = {"properties":{IDS:{"minItems":1}}}
    eligible = {"properties":{"eligibility":{"enum":["ELIGIBLE"]}}}
    test = {"properties":{"audit":{"const":True}}}
    normal = {"if":eligible,"then":deepcopy(need)}
    if kind.startswith("required"):
        row["required"].append("audit")
        # audit の存在と、指定値を満たすことは独立な条件。
        flag = kind == "required_true"
        cond = {"required":["audit"],"properties":{"audit":{"enum":[flag]}}}
        branch = {"if":{"allOf":[eligible,cond]},"then":need}
    elif kind == "nested":
        # properties 単独では audit の省略時も then に入る。
        branch = {"if":test, "then":{"allOf":[normal]}}
    else:
        branch = {"if":{"required":["audit"],**test},"then":need,"else":{"allOf":[normal]}}
    row["allOf"].extend([
        branch,
        {"if":{"properties":{"tier":{"const":"A"}}},"then":{"properties":{"evidence":{"minItems":2}}}},
        {"if":{"properties":{"eligibility":{"const":"ELIGIBLE"},"tag":{"const":"strict"}}},"then":deepcopy(need)},
        {"if":{"properties":{"tier":{"const":"B"}}},"then":{"properties":{"tag":{"maxLength":6}}}},
    ])
    return doc

def packet(rec, n, role, state, kind):
    doc = answer(rec,n,role,state)
    for row in doc["horses"]:
        row["tag"] = "free"
        if kind.startswith("required"):
            row["audit"] = kind == "required_false"
    # 馬行の先頭だけを参考馬の判定に使わない。
    if n>16:
        doc["horses"].insert(1,doc["horses"].pop())
    return doc

def exercise(dialect, kind, counts):
    uri, engine, _ = dialect
    with TemporaryDirectory() as tmp:
        src = Path(tmp)
        dst = src/"out"
        raw = {}
        for rec, name in enumerate(FILES):
            schema = build(dialect, rec, kind)
            engine.check_schema(schema)
            old = engine(schema)
            for role, flag in product(("1st","2nd"),(False,True)):
                data = packet(rec,16,role,"full",kind)
                data.update(zip(VERSION_KEYS,V62))
                if not rec:
                    del data["validation_issues"]
                for row in data["horses"]:
                    row.update(audit=flag,tag="strict")
                old.validate(data)
                counts["old_ok"] += 1
            raw[name] = json.dumps(schema).encode()
            (src/name).write_bytes(raw[name])
        run = subprocess.run([sys.executable,"-B",str(root/"schema"/"patch_ref.py"),str(src),str(dst)],
                             text=True,capture_output=True)
        assert all((src/name).read_bytes()==blob for name,blob in raw.items())
        assert run.returncode == 0, run.stderr
        counts["pairs"] += 1
        for rec, name in enumerate(FILES):
            doc = json.loads((dst/name).read_bytes())
            engine.check_schema(doc)
            v = engine(doc)
            def check(data,label,expect):
                err = next(v.iter_errors(data),None)
                if (err is None) == expect:
                    counts["valid" if expect else "rejected_"+label] += 1
                else:
                    key = ("wrong_reject_" if expect else "wrong_accept_")+label
                    if not counts[key]:
                        print(kind,uri,name,key,(err.json_path,err.message) if err else "accepted")
                    counts[key] += 1
            for n,role,state in product((17,18),("1st","2nd"),("full",) if rec else ("full","stop")):
                clean = packet(rec,n,role,state,kind)
                assert clean["horses"][1]["band"]=="REF"
                for flag in (None,False,True):
                    data = deepcopy(clean)
                    ref = data["horses"][1]
                    if flag is None:
                        ref.pop("audit",None)
                        allowed = not kind.startswith("required")
                    else:
                        ref["audit"] = flag
                        allowed = flag == (kind=="required_false")
                    check(data,"audit_"+str(flag),allowed)
                # 監査欄と独立な別の必須欄 tag の制約も保持すること。
                for label,changes in [
                    ("rank_ref",{IDS:["e"]}), ("evidence",{"evidence":clean["horses"][1]["evidence"][:-1]}),
                    ("strict",{"tag":"strict"}), ("bad_audit",{"audit":1}),
                ]:
                    data = deepcopy(clean)
                    data["horses"][1].update(changes)
                    check(data,label,False)
                if role=="2nd":
                    data=deepcopy(clean)
                    data["horses"][1]["tag"]="long-tag"
                    check(data,"max_length",False)
                for b in ("A","B","D"):
                    bad = deepcopy(clean)
                    row = next(r for r in bad["horses"] if r["band"]==b)
                    row[IDS] = []
                    check(bad,"ordinary_"+b,False)

total=Counter()
for kind in ("required_true","required_false","nested","else"):
    stats=Counter()
    for d in DIALECT_CASES:
        exercise(d,kind,stats)
    print(kind,dict(stats),flush=True)
    total.update(stats)
print("TOTAL",dict(total),flush=True)
assert total["old_ok"]==96 and total["pairs"]==12
sys.exit(int(any(k.startswith("wrong_") for k in total)))
