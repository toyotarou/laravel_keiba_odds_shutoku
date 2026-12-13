"""python3 -B check_cli23.py 展開先。BOM付き原本、日本語・空白パス、両ファイルの一括出力と保護。"""
from collections import Counter
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory
import json
import subprocess
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
ROOT = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(ROOT / "schema"))
from patch_ref import FILES, R24, V62, IDS, VERSION_KEYS
from test_ref import DIALECT_CASES
from test_migration11 import source, answer


def properties(**kw):
    return {"properties": kw}


def original(dialect, ids, recovery, conflict):
    doc = source(dialect, recovery, "base")
    for key, value in zip(VERSION_KEYS, ids):
        doc["properties"][key]["const"] = value
    row = doc["properties"]["horses"]["items"]
    row["properties"]["audit"] = {"type": "boolean"}
    row["properties"]["evidence"]["items"] = {"type": "object"}
    need = properties(**{IDS:{"minItems":1}})
    off = {"required":["audit"], **properties(audit={"const":False})}
    eligible = properties(eligibility={"const":"ELIGIBLE"},
                          evidence={"contains":{"type":["object"]},"minContains":1})
    row["allOf"].extend([{"if":off,"then":need,"else":True},{"if":eligible,"then":need}])
    if not recovery:
        defs = dialect[2]
        doc[defs] = {"second": properties(ai_role={"const":"2nd"})}
        guard = {"allOf":[{"$ref":f"#/{defs}/second"},
                          properties(selection_enabled={"const":True},
                                     role_cap={"maximum":5},
                                     horses={"type":"array","items":{"type":["object"]}}),
                          {"patternProperties":{"quota$":{"type":"object",
                               "patternProperties":{"^[ABD]$":{"type":"integer"}}}}}]}
        doc["allOf"] = [{"if":guard,"then":{
            "maxProperties":22 if conflict else 23,
            **properties(prompt_version={"maxLength":57},
                         validation_issues={"allOf":[{"minItems":1},{"maxItems":2}]})}}]
    return doc


def apply_cli(src, target):
    return subprocess.run([sys.executable,"-B","-S",str(ROOT/"schema"/"patch_ref.py"),str(src),str(target)],
                          text=True, capture_output=True)


def test(dialect, ids, totals):
    engine = dialect[1]
    with TemporaryDirectory() as temp:
        base = Path(temp)
        src = base/"旧 7項目"
        src.mkdir()
        for conflict in (False,True):
            dst = base/("矛盾時 出力なし" if conflict else "新版 検証用")
            saved = {}
            for rec, name in enumerate(FILES):
                sch = original(dialect,ids,rec,conflict)
                engine.check_schema(sch)
                for role,state in product(("1st","2nd"),("full",) if rec else ("full","stop")):
                    data = answer(rec,16,role,state)
                    data.update(zip(VERSION_KEYS,ids))
                    if not rec:
                        data.pop("validation_issues")
                    engine(sch).validate(data)
                saved[name] = json.dumps(sch,ensure_ascii=False).encode("utf-8-sig")
                (src/name).write_bytes(saved[name])
            result = apply_cli(src,dst)
            assert all((src/name).read_bytes()==value for name,value in saved.items())
            if conflict:
                assert result.returncode==2 and not dst.exists(),result
                assert all(token in result.stderr for token in (FILES[0],"2nd","maxProperties")),result.stderr
                totals["pair_blocked"]+=1
                continue
            assert result.returncode==0,result.stderr
            assert sorted(p.name for p in dst.iterdir())==sorted(FILES)
            totals["pairs"]+=1
            before = {name:(dst/name).read_bytes() for name in FILES}
            again = apply_cli(src,dst)
            assert again.returncode==2 and before=={p.name:p.read_bytes() for p in dst.iterdir()}
            assert all((src/name).read_bytes()==value for name,value in saved.items())
            totals["overwrite_blocked"]+=1
            for rec,name in enumerate(FILES):
                sch = json.loads(before[name])
                engine.check_schema(sch)
                check = engine(sch)
                for n,role,state in product((16,17,18),("1st","2nd"),("full",) if rec else ("full","stop")):
                    data = answer(rec,n,role,state)
                    check.validate(data)
                    totals["recovery" if rec else "normal"]+=1
                    if n>16:
                        data["horses"][-1]["audit"] = False
                        err = next(check.iter_errors(data),None)
                        assert err and err.validator=="minItems" and err.json_path.endswith("."+IDS)
                        totals["audit_rejected"]+=1
        assert set(base.iterdir())=={src,base/"新版 検証用"}

summary=Counter()
for d,ids in product(DIALECT_CASES,(R24,V62)):
    test(d,ids,summary)
print("実行コマンド、両ファイルの読戻し・保護",dict(summary))
assert summary==dict(pairs=6,pair_blocked=6,overwrite_blocked=6,normal=72,recovery=36,audit_rejected=72)
