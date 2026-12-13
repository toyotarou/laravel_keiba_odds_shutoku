"""python3 -B check_states23.py 展開先
両役の枠・頭数の関係をJSON Schemaと独立照合。条件の一部だけが確定する例で診断制約も検査。
"""
from collections import Counter
from copy import deepcopy
from itertools import combinations, product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import normal_condition, patch
from test_ref import DIALECT_CASES
from test_migration11 import source, answer

def prop(**entries):
    return {"properties":entries}

def predicates():
    second = prop(ai_role={"const":"2nd"})
    enabled = prop(selection_enabled={"const":True})
    fields = prop(horses={"type":["array"],"items":{"type":["object"]}},
                  mode={"type":"string"},mode_status={"type":["string"]},
                  target_count={"type":["integer","null"]})
    quota = {"patternProperties":{"quota$":{"type":"object","required":["A","B","D"],
                                              "patternProperties":{"^[ABD]$":{"type":"integer"}}}}}
    ranks = {"patternProperties":{"ranks$":{"type":"object","properties":{"D":{"type":"array"}}},
                                   "^yellow_reviews$":{"properties":{"A":{"type":"object"}}}}}
    empty = {"patternProperties":{"quota$":{"type":"null"},"^role_quota$":{"const":None}}}
    both = {"patternProperties":{"quota$":{"type":"object"},"^role_quota$":{"type":"null"}}}
    fixed = [second, enabled, fields, quota, ranks, empty, both,
             {"if":enabled,"then":quota,"else":empty},
             {"if":second,"then":prop(role_cap={"maximum":5}),"else":prop(role_cap={"maximum":7})}]
    for x in fixed:
        yield x
        yield {"not":x}
    for n in range(8):
        t=prop(target_count={"const":n})
        c=prop(role_cap={"const":n})
        for rule in (t,c,{"allOf":[t,c]},{"if":t,"then":c},{"oneOf":[c,t]},
                     {"anyOf":[{"not":t},prop(role_cap={"const":min(n,5)})]}):
            yield rule

def records(visible,role):
    # 枠の型を検査する。各帯の内訳の正しさは PHP の別試験で比較する。
    for goal in (range(1,8) if visible else [None,*range(8)]):
        cap=(goal if role=="1st" else min(goal,5)) if visible else 0
        data=dict(selection_enabled=visible,ai_role=role,target_count=goal,role_cap=cap,
                  quota={"A":1,"B":0,"D":0} if visible else None,
                  role_quota={"A":1,"B":0,"D":0} if visible else None,
                  mode="MIXED" if visible else "UNKNOWN",mode_status="CONFIRMED" if visible else "UNRESOLVED",
                  horses=[{}],yellow_reviews={k:{} for k in "ABD"})
        for f in ("band_ranks","evidence_band_ranks","selection_ranks"):
            data[f]={k:[] for k in "ABD"}
        yield data

states=list(product((True,False),("1st","2nd")))
counts=Counter()
for d in DIALECT_CASES:
    uri,engine,defs=d
    for on,role in states:
        for guard in predicates():
            check=engine(guard)
            values={check.is_valid(record) for record in records(on,role)}
            expected=values.pop() if len(values)==1 else None
            actual=normal_condition(guard,{},uri,enabled=on,role=role)
            assert actual is expected, (uri,on,role,guard,expected,actual)
            counts["schema_cases"]+=1

    # 選出・停止と両役の任意の組だけは確定。他の組は mode の値が MIXED の時のみ発動。
    # 後者では独自の診断下限を維持する。版IDの既知の上限はともに移行する。
    for size in range(1,5):
        for subset in combinations(states,size):
            chosen=[prop(ai_role={"const":role},selection_enabled={"const":on}) for on,role in subset]
            guard={"anyOf":chosen+[prop(mode={"const":"MIXED"})]}
            body=prop(validation_issues={"allOf":[{"minItems":1},{"maxItems":2}]},
                      prompt_version={"maxLength":57})
            sch=source(d,False,"base")
            sch["allOf"]=[{"if":guard,"then":body}]
            old=deepcopy(sch)
            out=patch(sch)
            assert old==sch
            engine.check_schema(out)
            check=engine(out)
            for flag,ai in states:
                pkt=answer(False,18,ai,"full" if flag else "stop")
                for mode in ("MIXED","UNKNOWN"):
                    active=(flag,ai) in subset
                    for n in (0,1,2,3):
                        data=dict(pkt,mode=mode,validation_issues=[{"code":"TEST"}]*n)
                        expected=n<=2 if active else (1<=n<=2 if mode=="MIXED" else True)
                        err=next(check.iter_errors(data),None)
                        assert (err is None)==expected, (uri,subset,flag,ai,mode,n,err and err.message)
                        counts["pass" if expected else "reject"]+=1
print("役割・配分の条件照合と部分的に成立する条件の判定",dict(counts))
assert counts["schema_cases"]==792 and counts["pass"]+counts["reject"]==1440
