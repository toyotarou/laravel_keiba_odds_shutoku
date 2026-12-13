"""python3 -B state_probe.py 展開先
2ndの条件内に共通の列挙を繰り返した場合と、値を絞った場合を区別する。
設定・回答は同梱の合成例。旧設定の原本やサーバーに書き込まない。不一致なら終了値1。
"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory
import json
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import FILES, VERSION_KEYS, R24, V62, write_pair
from test_migration11 import source, answer
from test_ref import DIALECT_CASES


def fields(**kw):
    return {"properties": kw}


def packet(role, n, state):
    data = answer(False, n, role, "stop" if state == "stop" else "full")
    if state == "firm":
        # 16〜18頭の本命配分。混戦と違いD枠は0。
        quota = dict(A=5, B=2, D=0)
        own = dict(quota, A=5 if role == "1st" else 3)
        picks = [h for b in "ABD" for h in data["band_ranks"][b][:own[b]]]
        data.update(mode="FIRM", allocation_mode="FIRM", quota=quota,
                    role_quota=own, public_candidates=picks)
        for i, row in enumerate(data["horses"], 1):
            if row["band"] == "REF":
                continue
            row["public_candidate"] = i in picks
            row["nonselect_reason"] = None if i in picks else {"code":"BAND_QUOTA"}
    return data


def setup(doc, label, effect):
    p = doc["properties"]
    p["mode_status"] = {"type":"string", "enum":["CONFIRMED","PROVISIONAL","UNRESOLVED"]}
    p["mode"] = {"type":"string", "enum":["FIRM","MIXED","VOLATILE","UNKNOWN"]}
    p["snapshot_hash"] = {"type":"string", "minLength":64, "maxLength":64}
    d_rule = {"type":"integer", "enum":[0,1]}
    p["role_quota"] = {"type":["object","null"], "required":list("ABD"),
                       **fields(A={"type":"integer","minimum":0},
                                B={"type":"integer","minimum":0}, D=d_rule)}
    g = {"ai_role":{"const":"2nd"}}
    if label in ("mode_status","mode","snapshot_hash"):
        g[label] = deepcopy(p[label])
    if label.startswith("D_"):
        g["selection_enabled"] = {"const":True}
        if label == "D_enum":
            g["role_quota"] = {"type":"object", **fields(D=deepcopy(d_rule))}
        elif label == "D_range":
            d_rule.clear()
            d_rule.update(type="integer",minimum=0,maximum=1)
            g["role_quota"] = {"type":"object", **fields(D=deepcopy(d_rule))}
        elif label == "D_mixed":
            g["role_quota"] = {"type":"object", **fields(D={"enum":[1]})}
    if label == "mode_mixed":
        g["mode"] = {"enum":["MIXED","VOLATILE"]}
    guard = fields(**g)
    doc["allOf"] = [{"if":guard, "then":effect}]
    return guard


roles = ("1st","2nd")
states = ("mixed","firm","stop")
records = {(role,n,st): packet(role,n,st)
           for role,n,st in product(roles,(16,18),states)}
effects = {"cap22":{"maxProperties":22},
           "version57":fields(prompt_version={"maxLength":57}),
           "diagnosis":fields(validation_issues={"minItems":1,"maxItems":2})}


def exercise(dialect, ids, label, test, counts):
    uri, engine, _ = dialect
    limited = label.endswith("_mixed")
    with TemporaryDirectory() as tmp:
        src = Path(tmp)
        dst = src/"converted"
        saved = {}
        for rec, name in enumerate(FILES):
            old = source(dialect,rec,"base")
            for key,value in zip(VERSION_KEYS,ids):
                old["properties"][key]["const"] = value
            if not rec:
                condition = engine(setup(old,label,effects[test]))
            engine.check_schema(old)
            before = engine(old)
            for role, state in product(roles,("mixed",) if rec else states):
                data = answer(True,16,role,"full") if rec else dict(records[role,16,state])
                if not rec:
                    del data["validation_issues"]
                data.update(zip(VERSION_KEYS,ids))
                before.validate(data)
                counts["old_ok"] += 1
            saved[name] = json.dumps(old).encode("utf8")
            (src/name).write_bytes(saved[name])
        try:
            write_pair(src,dst,require_full=True)
        except ValueError as exc:
            assert test=="cap22" and FILES[0] in str(exc) and "maxProperties" in str(exc)
            assert not dst.exists()
            counts["blocked_ok"] += 1
            return
        finally:
            assert all((src/k).read_bytes()==v for k,v in saved.items())
        counts["bad_write" if test=="cap22" else "write_ok"] += 1
        assert sorted(p.name for p in dst.iterdir())==sorted(FILES)
        doc, rec = [json.loads((dst/name).read_bytes()) for name in FILES]
        for schema in (doc,rec):
            engine.check_schema(schema)
        after = engine(doc)
        for role in roles:
            engine(rec).validate(answer(True,18,role,"full"))
            counts["recovery_ok"] += 1
        for (role,n,state),data in records.items():
            active = (role=="2nd" and (not label.startswith("D_") or state!="stop")
                      and (not limited or state=="mixed"))
            assert condition.is_valid(data)==active
            error = next(after.iter_errors(data),None)
            if not active:
                assert error is None, (label,test,role,state,n,error.message)
                counts["other_ok"] += 1
            elif limited:
                if error is None:
                    counts["bad_relax"] += 1
                else:
                    assert error.validator=="minItems" and error.validator_value==1
                    counts["independent_limit_ok"] += 1
            elif error is not None:
                expected = {"cap22":"maxProperties","version57":"maxLength","diagnosis":"minItems"}[test]
                assert error.validator==expected
                if not counts["bad_"+state]:
                    print("拒否例",label,test,uri,role,state,n,error.json_path,error.validator,error.validator_value)
                counts["bad_"+state] += 1
            else:
                counts["normal_ok"] += 1
            if active and test=="diagnosis":
                for size in (1,2,3):
                    issue = [{"code":str(i)} for i in range(size)]
                    assert after.is_valid(dict(data,validation_issues=issue)) == (size<=2)
                    counts["other_sizes_ok"] += 1


failed = []
for name in ("snapshot_hash","D_range","mode_status","mode","D_enum","mode_mixed","D_mixed"):
    for case in (("diagnosis",) if name.endswith("_mixed") else effects):
        tally=Counter()
        for dialect,version in product(DIALECT_CASES,(R24,V62)):
            exercise(dialect,version,name,case,tally)
        print(name,case,dict(tally),flush=True)
        if any(k.startswith("bad_") for k in tally):
            failed.append((name,case))
print("不一致の条件",len(failed),failed)
sys.exit(int(bool(failed)))
