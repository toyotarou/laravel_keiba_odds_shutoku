"""展開先で python3 -B checks/check_joint15.py . を実行。5件の設定を重ねて再検査。"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory
import json
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
from check_more15 import fixture, reply
from test_ref import DIALECT_CASES
from patch_ref import FILES, IDS, VERSION_KEYS, V62, V621, R24, NORMAL_KEYS, write_pair


def settings(d, version, conflict):
    normal, rec = (fixture(d, i, "joint") for i in (False, True))
    for doc in (normal, rec):
        # 各移行元の未変換のIDが通る上限。第6.2.1版の元IDだけは58文字。
        doc["patternProperties"]["_version$"]["maxLength"]=len(version[1])
        for k,v in zip(VERSION_KEYS,version):
            doc["properties"][k]["const"] = v
    definitions = normal[d[2]]
    def ref(key, rule):
        assert key not in definitions
        definitions[key] = deepcopy(rule)
        return {"$ref": f"#/{d[2]}/{key}", "description": "試験用"}
    has_issues = {"type":["object"], "required":["validation_issues"],
                  "properties":{"validation_issues":{"description":"診断"}}}
    allowed = [key for key in NORMAL_KEYS if key != "shortfalls" or conflict != "names"]
    gate = {"maxProperties":22 if conflict=="cap" else 23,
            "propertyNames":ref("allowed",{"enum":allowed})}
    normal["allOf"].append({"if":has_issues, "then":gate})
    # 旧版は停止時にこの3項目を省略できる。移行後は null で返す。
    rules = {}
    for key in ("quota","role_quota","allocation_mode"):
        mode = key=="allocation_mode"
        active = {"pattern":"^(FIRM|MIXED|VOLATILE)$"} if mode else {"required":["A","B","D"]}
        rules[key] = {"type":"string" if mode else "object",
                      "oneOf":[ref("stop_"+key,{"type":["null"],"const":None}),
                               ref("active_"+key,active)]}
    normal["allOf"].append({"if":{"required":["horses"],"type":["object"],"properties":{}},
                            "then":{"properties":rules}})
    return normal,rec


def run(d,version,conflict,counts):
    uri,engine,defs=d
    docs = settings(d,version,conflict)
    with TemporaryDirectory() as temp:
        src=Path(temp)
        dst=src/"new"
        before={}
        for i,name in enumerate(FILES):
            engine.check_schema(docs[i])
            sample=reply(i,16,"1st",True)
            sample.update(zip(VERSION_KEYS,version))
            if not i:
                del sample["validation_issues"],sample["shortfalls"]
            engine(docs[i]).validate(sample)
            counts["old"]+=1
            before[name]=json.dumps(docs[i],ensure_ascii=False).encode()
            (src/name).write_bytes(before[name])
        try:
            write_pair(src,dst,require_full=True)
        except ValueError as exc:
            assert conflict and not dst.exists() and FILES[0] in str(exc), str(exc)
            assert ("maxProperties" if conflict=="cap" else "propertyNames") in str(exc), str(exc)
            counts[conflict]+=1
            return
        finally:
            assert all((src/name).read_bytes()==before[name] for name in FILES)
        assert conflict is None
        counts["written"]+=1
        for i,name in enumerate(FILES):
            new=json.loads((dst/name).read_bytes())
            engine.check_schema(new)
            assert new[defs]==docs[i][defs]
            validator=engine(new)
            for n,role,on in product((16,17,18),("1st","2nd"),(True,) if i else (True,False)):
                data=reply(i,n,role,on)
                validator.validate(data)
                counts["recovery" if i else "normal"]+=1
                for h in data["horses"]:
                    if h["band"]=="REF":
                        assert not h[IDS]
                if not i:
                    for key in ("quota","role_quota","allocation_mode","shortfalls","validation_issues"):
                        invalid=dict(data)
                        del invalid[key]
                        assert not validator.is_valid(invalid)
                        counts["rejected"]+=1
                    for key in ("quota","role_quota","allocation_mode"):
                        assert not validator.is_valid({**data,key:None if on else {}})
                        counts["rejected"]+=1

totals=Counter()
for d,ver,bad in product(DIALECT_CASES,(R24,V62,V621),(None,"cap","names")):
    run(d,ver,bad,totals)
assert totals==dict(old=54,cap=9,names=9,written=9,normal=108,recovery=54,rejected=864),totals
print("移行の5点を同時に検査。3規格・3版",dict(totals))
