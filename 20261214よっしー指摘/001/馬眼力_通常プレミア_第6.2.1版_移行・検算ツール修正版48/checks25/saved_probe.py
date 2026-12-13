"""python3 -B saved_probe.py 修正版24の展開先 [php]
修正版24の check_saved_ref23.py の入力生成部を使用。変換コマンドを一時フォルダで実行する。
保存単勝と合成データを組み合わせ、PHPが受理した回答を変換後の設定と照合する。不一致で終了値1。
"""
from collections import Counter
from itertools import product
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory
if not __debug__: raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
php = sys.argv[2] if len(sys.argv)>2 else "php"
sys.path[:0] = [str(root), str(root/'schema')]
from test_ref import DIALECT_CASES
from test_migration11 import source, answer
from patch_ref import FILES, NORMAL_KEYS, V62, VERSION_KEYS
from verify_all import trial
from yellow_621 import parse_cases, project
import quota_checks as qc

def build(rid, values, role, active):
    race = qc.allocate(qc.BASE, len(values), 1)[1]
    own = race if role == "1st" else qc.second(race, 5)
    f, a, r = trial(rid, project(values), own if active else None, role, False)
    for obj in (f, a):
        obj.update(snapshot_hash="0"*64, mode="MIXED" if active else "UNKNOWN",
                   mode_status="CONFIRMED" if active else "UNRESOLVED",
                   allocation_mode="MIXED" if active else None, mode_policy_id="recheck24",
                   target_count=sum(race), role_cap=sum(own) if active else 0,
                   quota=dict(zip("ABD",race)) if active else None, learning_stage="COLLECT_ONLY")
    for obj in (a, r):
        for h in obj["horses"]:
            for ev, family in zip(h["evidence"], ["ability","market"]):
                ev["family"] = family
    assert set(a)==set(NORMAL_KEYS)
    return f,a,r

def subset(obj, doc):
    props=doc["properties"]
    row=props["horses"]["items"]["properties"]
    out={k:obj[k] for k in props}
    out["horses"]=[{k:h[k] for k in row if k in h} for h in obj["horses"]]
    return out

races=parse_cases((root/"odds_15.json").read_bytes())
records=[build(rid,values,role,active) for (rid,values),role,active in
          product(races.items(),("1st","2nd"),(True,False))]
p=subprocess.run([php,str(root/"php"/"cross.php")],input="".join(json.dumps(v)+"\n" for v in records),
                 capture_output=True,text=True,check=True)
assert len(records)==60==int(p.stdout)
print("保存単勝15R・207頭、両役、選出・停止、PHP 60組を受理。採点、回答、設定は合成。")

from patch_ref import IDS

def props(**kw):
    return {"properties":kw}

def prepare(d,rec,kind):
    doc=source(d,rec,"base")
    row=doc["properties"]["horses"]["items"]
    if kind.startswith(("mode_","plain_")) and not rec:
        status={"type":"string","enum":["CONFIRMED","PROVISIONAL","UNRESOLVED"]}
        doc["properties"]["mode_status"]=status
        guard=props(ai_role={"const":"2nd"})
        if kind.startswith("mode_"):
            guard["properties"]["mode_status"]=status
        effect={"cap":{"maxProperties":22},"ver":props(prompt_version={"maxLength":57}),
                "diag":props(validation_issues={"minItems":1})}[kind.split("_")[1]]
        doc["allOf"]=[{"if":guard,"then":effect}]
    if kind.startswith("ref_"):
        defs=d[2]
        ref=lambda name: {"$ref":"#/"+defs+"/"+name}
        ident={"type":"string","minLength":1}
        ev={"type":"object","required":["evidence_id"],
            **props(evidence_id=ident if kind=="ref_control" else ref("id"))}
        doc[defs]={"id":ident,"ev":ev}
        row["properties"]["evidence"]={"type":"array","items":ref("ev")}
        row["allOf"].append({"if":props(eligibility={"const":"ELIGIBLE"},evidence={"contains":ref("ev")}),
                              "then":props(**{IDS:{"minItems":1}})})
    if kind.startswith("audit_"):
        row["properties"]["audit"]={"type":"boolean"}
        row["properties"]["rank_basis"]["type"]="string"
        selector=props(audit={"const":True}) if kind=="audit_control" else {"patternProperties":{"^audit$":{"const":True}}}
        selector["required"]=["audit"]
        row["allOf"].append({"if":selector,"then":props(**{IDS:{"minItems":2}}),
              "else":{"if":props(eligibility={"const":"ELIGIBLE"}),"then":props(**{IDS:{"minItems":1}})}})
    return doc

def case(d,kind,c):
    uri,engine,_=d
    with TemporaryDirectory() as temp:
        src=Path(temp)
        dst=src/"out"
        original={}
        for rec,fn in enumerate(FILES):
            doc=prepare(d,rec,kind)
            engine.check_schema(doc)
            for role,st in product(("1st","2nd"),("full",) if rec else ("full","stop")):
                data=answer(rec,16,role,st)
                data.update(zip(VERSION_KEYS,V62))
                if not rec: del data["validation_issues"]
                engine(doc).validate(data)
                c["old_ok"]+=1
            original[fn]=json.dumps(doc).encode()
            (src/fn).write_bytes(original[fn])
        cmd=[sys.executable,"-B","-S",str(root/"schema"/"patch_ref.py"),str(src),str(dst)]
        cli=subprocess.run(cmd,capture_output=True,text=True)
        assert all((src/fn).read_bytes()==b for fn,b in original.items())
        if cli.returncode:
            assert cli.returncode==2 and kind.endswith("_cap") and not dst.exists(),cli.stderr
            c["blocked_ok"]+=1
            return
        c["bad_output" if kind.endswith("_cap") else "pair_ok"]+=1
        for rec,fn in enumerate(FILES):
            sch=json.loads((dst/fn).read_bytes())
            engine.check_schema(sch)
            checker=engine(sch)
            for f,a,r in records:
                obj=subset(r if rec else a,sch)
                refs=[h for h in obj["horses"] if h["band"]=="REF"]
                assert all(h["evidence"] and h[IDS]==[] for h in refs)
                target=bool(refs) if kind.startswith(("ref_","audit_")) else not rec and a["ai_role"]=="2nd"
                err=next(checker.iter_errors(obj),None)
                if err:
                    if not c["wrong"]:
                        print(kind,uri,fn,a["ai_role"],len(obj["horses"]),err.json_path,err.validator,err.validator_value)
                    c["wrong"]+=1
                    c["bad_recovery" if rec else ("bad_full" if a["selection_enabled"] else "bad_stop")]+=1
                    if not target: c["unexpected"]+=1
                else:
                    c["target_ok" if target else "other_ok"]+=1
failed=[]
for kind in ("plain_cap","mode_cap","plain_ver","mode_ver","plain_diag","mode_diag",
             "ref_control","ref_nested","audit_control","audit_pattern"):
    c=Counter()
    for d in DIALECT_CASES:
        case(d,kind,c)
    print(kind,dict(c),flush=True)
    if c["wrong"] or c["bad_output"]: failed.append(kind)
print("要確認",failed)
sys.exit(int(bool(failed)))
