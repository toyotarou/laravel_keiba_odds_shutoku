"""python3 -B ref_probe.py 展開先
7項目版の合成スキーマ2本を一時フォルダで移行後に読戻し、REF用の順位IDを確認する。
判定条件と共通条件を同じ定義にして比較する。正常回答の拒否を検出した場合は終了値1。
"""
import json,sys
from collections import Counter
from pathlib import Path
from itertools import product
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0,str(Path(sys.argv[1]).resolve()/"schema"))
from patch_ref import FILES, IDS, R24, V62, VERSION_KEYS, write_pair
from test_migration11 import source, answer
from test_ref import DIALECT_CASES

def fields(**values):
    return {"properties":values}

def build(d,versions,rec,form,check):
    schema=source(d,rec,"base")
    for k,v in zip(VERSION_KEYS,versions):
        schema["properties"][k]["const"]=v
    defs=d[2]
    def link(k):
        return {"$ref":f"#/{defs}/{k}"}
    string={"type":"string","minLength":1}
    common={"type":"object","required":["evidence_id"],**fields(evidence_id=string)}
    schema[defs]={"ev":common,"id":string}
    row=schema["properties"]["horses"]["items"]
    row["properties"]["evidence"]={"type":"array","items":link("ev")}
    match=link("ev")
    if form=="id_ref":
        # 共通条件と判定条件はまったく同じ参照。IDだけを再利用定義へ移す。
        common["properties"]["evidence_id"]=link("id")
    elif form=="closed":
        # 共通条件と判定条件は同じ参照。根拠オブジェクトの追加項目を禁止する。
        common["additionalProperties"]=False
    elif form=="type_list":
        match={**common,**fields(evidence_id={"type":["string"],"minLength":1})}
    elif form=="allOf":
        match={**common,**fields(evidence_id={"allOf":[{"type":"string"},{"minLength":1}]})}
    elif form=="outer":
        # 常に成立する全馬共通の定義を最上位の allOf へ移す。
        common_list=row["properties"]["evidence"]
        row["properties"]["evidence"]={"type":"array"}
        schema["allOf"]=[fields(horses={"items":fields(evidence=common_list)})]
    elif form=="specific":
        # 特定値の要件を緩和しない対照。通常の "e" と "f" は該当しない。
        match=fields(evidence_id={"const":"special"})
    else:
        assert form=="control"
    guard={"contains":match} if check=="contains" else {"minItems":1,"items":match}
    cond=fields(eligibility={"const":"ELIGIBLE"},evidence=guard)
    row["allOf"].append({"if":cond,"then":fields(**{IDS:{"minItems":1}})})
    return schema

def run(d,versions,form,check,c):
    uri,engine,defs=d
    with TemporaryDirectory() as tmp:
        src=Path(tmp)
        out=src/"out"
        saved={}
        for rec,fn in enumerate(FILES):
            old=build(d,versions,rec,form,check)
            engine.check_schema(old)
            before=engine(old)
            for role,state in product(("1st","2nd"),("full",) if rec else ("full","stop")):
                data=answer(rec,16,role,state)
                data.update(zip(VERSION_KEYS,versions))
                if not rec:del data["validation_issues"]
                before.validate(data)
                c["old_ok"]+=1
            saved[fn]=json.dumps(old).encode()
            (src/fn).write_bytes(saved[fn])
        write_pair(src,out,require_full=True)
        assert all((src/f).read_bytes()==b for f,b in saved.items())
        c["pairs"]+=1
        for rec,fn in enumerate(FILES):
            new=json.loads((out/fn).read_bytes())
            engine.check_schema(new)
            assert new[defs]==json.loads(saved[fn])[defs]
            validator=engine(new)
            for role,state in product(("1st","2nd"),("full",) if rec else ("full","stop")):
                base=answer(rec,16,role,state)
                validator.validate(base)
                c["no_ref_ok"]+=1
                base["horses"][0][IDS]=[]
                assert not validator.is_valid(base)
                c["ranked_missing_rejected"]+=1
                for n in (17,18):
                    packet=answer(rec,n,role,state)
                    refs=[h for h in packet["horses"] if h["band"]=="REF"]
                    assert len(refs)==n-16
                    assert all(h["evidence"] and h[IDS]==[] and h["rank_basis"]=="NOT_RANKED" for h in refs)
                    errs=list(validator.iter_errors(packet))
                    label="recovery" if rec else state
                    if errs:
                        assert all(e.validator=="minItems" and e.validator_value==1 and
                                   e.json_path.endswith("."+IDS) for e in errs)
                        assert {e.json_path for e in errs}=={f"$.horses[{i}].{IDS}" for i in range(16,n)}
                        if not c["bad_"+label]:
                            print("例",form,check,uri,fn,role,state,n,errs[0].json_path,errs[0].validator,errs[0].validator_value)
                    c[("bad_" if errs else "ok_")+label]+=1
                    if form=="specific":
                        for ev in refs[0]["evidence"]:ev["evidence_id"]="special"
                        assert any(e.validator=="minItems" and e.json_path.endswith("."+IDS)
                                   for e in validator.iter_errors(packet))
                        c["specific_rejected"]+=1
                    if n==17:
                        del refs[0]["evidence"][0]["evidence_id"]
                        assert any(e.validator=="required" and "evidence_id" in e.message
                                   for e in validator.iter_errors(packet))
                        c["id_required"]+=1

totals=Counter()
bad=[]
for form in ("control","id_ref","closed","type_list","allOf","outer","specific"):
    for check in ("contains","items"):
        c=Counter()
        for d,ids in product(DIALECT_CASES,(R24,V62)):
            run(d,ids,form,check,c)
        print(form,check,dict(c),flush=True)
        if any(k.startswith("bad_") for k in c):bad.append((form,check))
        totals.update(c)
print("合計",dict(totals))
print("不一致",bad)
sys.exit(int(bool(bad)))
