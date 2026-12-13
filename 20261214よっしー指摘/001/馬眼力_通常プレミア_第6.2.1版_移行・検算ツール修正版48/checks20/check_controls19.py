"""python3 -B check_controls19.py 修正版19展開先。合成した旧原本と回答だけを一時領域で使用。"""
from collections import Counter
from pathlib import Path
from itertools import product
from tempfile import TemporaryDirectory
import json
import subprocess
import sys
if not __debug__:
    raise SystemExit("最適化は使用できません")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root/"schema"))
from patch_ref import FILES, VERSION_KEYS, V62
from test_migration11 import source, answer
from test_ref import DIALECT_CASES

X = "validation_issues"
def when(arr, switch=None):
    props = {X:arr}
    if switch is not None:
        props["selection_enabled"] = switch
    return {"required":[X], "properties":props}

array = {"type":"array", "minItems":0}
boolean = {"type":"boolean"}
cap = {"maxProperties":22}
names = {"propertyNames":{"not":{"const":X}}}
length = {"properties":{"prompt_version":{"maxLength":57}}}
empty_or_more = {"type":"array", "anyOf":[{"const":[]},{"minItems":1}]}
cases = [
    ("control_cap", when(array), cap, True),
    ("control_names", when(array), names, True),
    ("boolean_cap", when(array,boolean), cap, True),
    ("boolean_names", when(array,boolean), names, True),
    ("control_length", when(array), length, False),
    ("array_items", when({**array,"items":{"type":"object"}}), length, False),
    ("array_empty", when(empty_or_more), length, False),
    ("active_length", when(array,{"const":True}), length, False),
]

def check(d, pred, restriction, stats):
    uri, engine, _ = d
    normal, recovery = [source(d,rec,"base") for rec in (False,True)]
    normal["allOf"] = [{"if":pred,"then":restriction}]
    with TemporaryDirectory() as tmp:
        src = Path(tmp)
        dst = src/"out"
        raw = {}
        for rec,(name,doc) in enumerate(zip(FILES,(normal,recovery))):
            engine.check_schema(doc)
            for role, state in product(("1st","2nd"),("full","stop")):
                old = answer(bool(rec),16,role,state)
                old.update(zip(VERSION_KEYS,V62))
                if not rec:
                    old.pop(X)
                engine(doc).validate(old)
                stats["old_ok"] += 1
            raw[name] = json.dumps(doc).encode()
            (src/name).write_bytes(raw[name])
        p = subprocess.run([sys.executable,"-B",str(root/"schema"/"patch_ref.py"),str(src),str(dst)],
                           capture_output=True,text=True)
        assert all((src/name).read_bytes()==data for name,data in raw.items())
        if p.returncode:
            assert p.returncode==2 and not dst.exists(),p.stderr
            stats["stopped"] += 1
            return
        assert sorted(x.name for x in dst.iterdir())==sorted(FILES)
        stats["written"] += 1
        result, repaired = [json.loads((dst/f).read_bytes()) for f in FILES]
        engine.check_schema(result)
        engine.check_schema(repaired)
        validator = engine(result)
        engine(repaired).validate(answer(True,18,"2nd","full"))
        for role,state in product(("1st","2nd"),("full","short","stop")):
            packet = answer(False,18,role,state)
            err = next(validator.iter_errors(packet),None)
            if err and not stats["rejected"]:
                print("例",role,state,err.validator, list(err.absolute_schema_path),err.validator_value)
            stats["rejected" if err else "accepted"] += 1
            if err:
                stats["stop_bad" if state=="stop" else "enabled_bad"] += 1

failed = []
for label, pred, restriction, must_stop in cases:
    stats=Counter()
    for d in DIALECT_CASES:
        check(d,pred,restriction,stats)
    print(label, dict(stats), flush=True)
    if (must_stop and stats["stopped"] != 3) or (not must_stop and (stats["written"] != 3 or stats["accepted"] != 18)):
        failed.append(label)
print("要確認",failed)
sys.exit(int(bool(failed)))
