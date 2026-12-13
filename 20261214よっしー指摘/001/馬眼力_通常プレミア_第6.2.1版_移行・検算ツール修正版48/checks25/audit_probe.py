"""python3 -B audit_probe.py 修正版24の展開先
独自監査を定める旧設定の同値な書き方を比較。合成データを一時フォルダでのみ使用する。
"""
from collections import Counter
from itertools import product
from tempfile import TemporaryDirectory
from pathlib import Path
import json, sys
if not __debug__: raise SystemExit('最適化を無効にしてください')
sys.path.insert(0,str(Path(sys.argv[1]).resolve()/'schema'))
from test_migration11 import answer, source
from test_ref import DIALECT_CASES
from patch_ref import IDS, R24, V62, VERSION_KEYS, FILES, write_pair


def prop(**fields):
    return {"properties":fields}


def variation(label):
    """監査を明示した真のときはIDを2件以上。それ以外の適格馬は移行前1件以上。"""
    condition = {"required":["audit"],**prop(audit={"const":True})}
    regular = {"if":prop(eligibility={"const":"ELIGIBLE"}),"then":prop(**{IDS:{"minItems":1}})}
    strict = prop(**{IDS:{"minItems":2}})
    if label=="pattern_key":
        condition = {"required":["audit"],"patternProperties":{"^audit$":{"const":True}}}
    elif label=="not_max":
        strict = prop(**{IDS:{"not":{"maxItems":1}}})
    elif label=="limit_allof":
        strict = {"allOf":[{"patternProperties":{"^"+IDS+"$":{"minItems":2}}}]}
    elif label=="required_extra":
        # 同じ馬行の主定義で必須かつ型が確定している rank_basis を確認する。
        condition["properties"]["rank_basis"]={"type":"string"}
    elif label=="direct" or label=="inverse":
        pass
    else:
        raise ValueError(label)
    if label=="inverse":
        return {"if":{"not":condition},"then":regular,"else":strict}
    return {"if":condition,"then":strict,"else":regular}


def paths(rec):
    return product(("1st","2nd"),("full",) if rec else ("full","stop"))


def check(d,version,style,c):
    uri,engine,defs=d
    extra=variation(style)
    for flag,n,eligible in product((None,False,True),range(6),("ELIGIBLE","NO_EVIDENCE","UNVERIFIED")):
        h={"eligibility":eligible,"rank_basis":"SCORE",IDS:list("efghi"[:n])}
        if flag is not None: h["audit"]=flag
        ok=n >= (2 if flag is True else int(eligible=="ELIGIBLE"))
        assert engine(extra).is_valid(h)==ok
        c["equivalent"]+=1
    with TemporaryDirectory() as tmp:
        src=Path(tmp)
        out=src/"converted"
        raw={}
        for rec,name in enumerate(FILES):
            doc=source(d,rec,"base")
            for k,v in zip(VERSION_KEYS,version):
                doc["properties"][k]["const"]=v
            row=doc["properties"]["horses"]["items"]
            row["properties"]["audit"]={"type":"boolean"}
            row["properties"]["rank_basis"]["type"]="string"
            row["allOf"].append(extra)
            engine.check_schema(doc)
            old=engine(doc)
            for role,st in paths(rec):
                data=answer(rec,16,role,st)
                data.update(zip(VERSION_KEYS,version))
                if not rec:del data["validation_issues"]
                h=data["horses"][0]
                old.validate(data)
                h["audit"]=False
                old.validate(data)
                h["audit"]=True
                assert not old.is_valid(data)
                h["evidence"]=[{"evidence_id":x} for x in "ef"]
                h[IDS]=["e","f"]
                old.validate(data)
                c["old_controls"]+=4
            raw[name]=json.dumps(doc).encode()
            (src/name).write_bytes(raw[name])
        write_pair(src,out,require_full=True)
        assert all((src/name).read_bytes()==v for name,v in raw.items())
        for rec,name in enumerate(FILES):
            doc=json.loads((out/name).read_bytes())
            engine.check_schema(doc)
            new=engine(doc)
            for role,st in paths(rec):
                data=answer(rec,16,role,st)
                new.validate(data)
                data["horses"][0][IDS]=[]
                assert not new.is_valid(data)
                c['control16']+=2
                for n,flag in product([17,18],[None,False,True]):
                    data=answer(rec,n,role,st)
                    refs=[h for h in data['horses'] if h['band']=='REF']
                    assert len(refs)==n-16
                    for h in refs:
                        assert h[IDS]==[] and h["evidence"]
                        if flag is not None:h['audit']=flag
                    err=next(new.iter_errors(data),None)
                    path='recovery' if rec else st
                    if flag is True:
                        assert err and err.json_path.endswith("."+IDS)
                        c["strict_rejected"]+=1
                    elif err:
                        assert err.validator=='minItems' and err.validator_value==1 and err.json_path.endswith("."+IDS)
                        if not c['wrong']:
                            print("first",style,uri,name,role,st,n,flag,err.json_path,err.validator,err.validator_value)
                        c["wrong"]+=1
                        c["bad_"+path]+=1
                        c["bad_"+("omit" if flag is None else "false")]+=1
                    else:
                        c["ok_"+("omit" if flag is None else "false")]+=1

failed=[]
for style in ('direct','inverse','limit_allof','pattern_key','not_max','required_extra'):
    c=Counter()
    for dialect,version in product(DIALECT_CASES,(R24,V62)):
        check(dialect,version,style,c)
    print(style,dict(c),flush=True)
    if c['wrong']:failed.append(style)
print("不一致",failed)
raise SystemExit(int(bool(failed)))
