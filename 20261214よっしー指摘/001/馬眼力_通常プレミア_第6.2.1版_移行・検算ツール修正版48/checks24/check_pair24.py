"""python3 -B checks24/check_pair24.py 展開先
本体を標準ライブラリのみで実行。役割・上限・根拠・監査を組み合わせ、両ファイルを再読込。
"""
from collections import Counter
from itertools import product
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root/"schema"))
from patch_ref import FILES, IDS, R24, V62, VERSION_KEYS
from test_migration11 import answer, source
from test_ref import DIALECT_CASES


def props(**entries):
    return {"properties":entries}


def make(d, rec, version, conflict):
    doc = source(d, rec, "base")
    defs = d[2]
    doc[defs] = {
        "hash": {"allOf":[{"type":"string","minLength":64},{"maxLength":64}]},
        "common": {"required":["evidence_id"],"type":"object"},
        "ids": {"minItems":2},
        "cap": {"type":"integer","minimum":0},
    }
    def link(k):
        return {"$ref": f"#/{defs}/{k}"}
    p = doc["properties"]
    for key,value in zip(VERSION_KEYS,version):
        p[key]["const"]=value
    horse = p["horses"]["items"]
    horse["properties"]["audit"] = {"type":"boolean"}
    horse["properties"]["evidence"]["items"] = link("common")
    horse["allOf"].append({
        "if":{"required":["audit"],**props(audit={"const":True})},
        "then":{"patternProperties":{"^"+IDS+"$":link("ids")}},
        "else":{"if":props(evidence={"contains":{"allOf":[{"type":["object"]},{"required":["evidence_id"]}]}},
                           eligibility={"const":"ELIGIBLE"}),"then":props(**{IDS:{"minItems":1}})}
    })
    if not rec:
        p["learning_stage"]={"type":"string","enum":["COLLECT_ONLY"]}
        p["snapshot_hash"]=link("hash")
        p["horses"].update(minItems=1,maxItems=18)
        p["role_quota"]={"type":["object","null"],"required":list("ABD"),
                          "patternProperties":{"^[ABD]$":link("cap")}}
        cond=props(ai_role={"const":"2nd"},learning_stage={"const":"COLLECT_ONLY"},
                   snapshot_hash={"minLength":64,"maxLength":64},
                   horses={"minItems":1,"maxItems":18,"items":{"required":["tier","band"]}},
                   role_quota={"properties":{"A":{"minimum":0}}})
        constraint={"maxProperties":22 if conflict else 23,**props(
            prompt_version={"maxLength":57},validation_issues={"minItems":1,"maxItems":2})}
        doc["allOf"]=[{"if":{"not":cond},"else":constraint}]
    return doc


def call(src,dst):
    return subprocess.run([sys.executable,"-B","-S",str(root/"schema/patch_ref.py"),str(src),str(dst)],
                          capture_output=True,encoding="utf8")


def paths(rec):
    return product(("1st","2nd"),("full",) if rec else ("full","stop"))


def test(d,version,conflict,t):
    _,engine,defs=d
    with TemporaryDirectory() as td:
        src=Path(td)/"入力 原本"
        dst=Path(td)/"検証用"
        src.mkdir()
        saved={}
        for rec,fn in enumerate(FILES):
            doc=make(d,rec,version,conflict)
            engine.check_schema(doc)
            for role,state in paths(rec):
                pkt=answer(rec,16,role,state)
                pkt.update(zip(VERSION_KEYS,version))
                if not rec:
                    del pkt["validation_issues"]
                engine(doc).validate(pkt)
                t["old"]+=1
            saved[fn]=json.dumps(doc,ensure_ascii=False).encode("utf-8-sig")
            (src/fn).write_bytes(saved[fn])
        proc=call(src,dst)
        assert all((src/fn).read_bytes()==buf for fn,buf in saved.items())
        if conflict:
            assert proc.returncode==2 and not dst.exists() and "maxProperties" in proc.stderr and "2nd" in proc.stderr,proc.stderr
            t["blocked"]+=1
            return
        assert proc.returncode==0,proc.stderr
        assert sorted(p.name for p in dst.iterdir())==sorted(FILES)
        result={f:(dst/f).read_bytes() for f in FILES}
        assert call(src,dst).returncode==2 and result=={p.name:p.read_bytes() for p in dst.iterdir()}
        t["pair"]+=1
        for rec,fn in enumerate(FILES):
            converted=json.loads(result[fn])
            engine.check_schema(converted)
            assert converted[defs]==json.loads(saved[fn])[defs]
            check=engine(converted)
            for n in (16,17,18):
                for role,state in paths(rec):
                    pkt=answer(rec,n,role,state)
                    check.validate(pkt)
                    t["normal" if not rec else "recovery"]+=1
                    if n>16:
                        ref=pkt["horses"][-1]
                        ref["audit"]=False
                        check.validate(pkt)
                        t["off"]+=1
                        ref["audit"]=True
                        err=next(check.iter_errors(pkt),None)
                        assert err is not None and err.validator=="minItems" and err.validator_value==2 and err.json_path.endswith("."+IDS)
                        t["on_rejected"]+=1
                        del ref["audit"]
                    if not rec:
                        bad=dict(pkt,validation_issues=[{}, {}, {}])
                        assert check.is_valid(bad)==(role=="1st")
                        t["role_limit"]+=1
        assert set(Path(td).iterdir())=={src,dst}

t=Counter()
for args in product(DIALECT_CASES,(V62,R24),(False,True)):
    test(*args,t)
print("両ファイルの一括変換、読戻し、旧制限と監査、出力保護",dict(t))
assert t==dict(old=72,blocked=6,pair=6,normal=72,recovery=36,off=72,on_rejected=72,role_limit=72)
