"""第24稿・第6.2版の通常と復旧。既存と同じ抜粋に、仕様違反を1件ずつ加えて照合。"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory
import json
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path[:0] = [str(root / "schema"), str(root)]
from patch_ref import patch, write_pair, FILES, VERSION_KEYS, R24, V62
from test_ref import DIALECT_CASES
from test_migration11 import source, answer
from yellow_621 import CAPS

out, errors = Counter(), Counter()


def schema(d, rec, edition):
    doc = source(d, rec, "base")
    for key, val in zip(VERSION_KEYS, edition, strict=True):
        doc["properties"][key]["const"] = val
    if rec:
        doc["properties"]["rank_sources"] = {"type": "object"}
        doc["required"].append("rank_sources")
    return doc


def probe(d, rec, edition):
    doc = schema(d, rec, edition)
    saved = deepcopy(doc)
    new = patch(doc, rec)
    assert saved == doc
    engine = d[1]
    engine.check_schema(new)
    validate = engine(new)

    def check(item, key, expected=False):
        out[key] += 1
        if validate.is_valid(item) != expected:
            errors[key] += 1

    packet = answer(rec, 18, "2nd", "full")
    if rec:
        packet["rank_sources"] = dict.fromkeys("ABD")
    check(packet, "正常", True)
    for n in (0, 19):
        check(dict(packet, horses=(packet["horses"] * 2)[:n]), "頭数")
    horse = packet["horses"][0]
    for key, top in CAPS.items():
        for val in (-1, top+1, "0", True, 0.5, [], None, 0, top):
            test = dict(horse, scores={**horse["scores"], key: val})
            good = val is None or type(val) is int and val in (0,top)
            check(dict(packet, horses=[test]), "正常" if good else "点数", good)
    if rec:
        for band in "ABD":
            for arr in ([1,1], [0], [19], [False], [1.1], ["1"], {}, list(range(1,6 if band=="D" else 8))):
                check(dict(packet, base_ranks={band: arr}), "復旧順位")
            for missing in ({}, {band: None}):
                check(dict(packet, base_ranks=missing), "正常", True)
                check(dict(packet, base_ranks=missing,
                           rank_sources={**packet["rank_sources"],band:"SCORE"}), "出典のみ")
        for key in ("rank_sources","base_ranks"):
            for invalid in ([1],None,{"REF":[]},{"C":[]}):
                check(dict(packet, **{key:invalid}), "復旧の型・帯")
    else:
        for k, vals in (("role_cap", (3,6,7)), ("target_count", (None,0,"7",8)),
                        ("public_candidates", (list(range(1,7)), list(range(1,8)))),
                        ("shortfalls", ([{"band":"REF"}],[{}]*4)),
                        ("snapshot_hash", ("a"*63, "X"*64, 0, "1"*63+"\n")),
                        ("yellow_reviews", ({"REF":{}},{"A":{}}, {"A":{},"B":{},"D":{}}, []))):
            for v in vals:
                check({**packet,k:v}, k)
        for key in ("quota", "role_quota"):
            for field in ({"REF":0}, {"B":True}, {"A":-1}, {"A":"1"}, {"D":5}, {"B":1.5}):
                check({**packet, key:{**packet[key], **field}}, key)
            check({**packet, key:{"A":3,"B":2}}, key)
        for role, state in product(("1st","2nd"),("full","stop","short","empty")):
            check(answer(False,18,role,state),"正常",True)


def legacy(d, rec):
    table = "base_ranks" if rec else "band_ranks"
    for b in "ABD":
        doc = schema(d, rec, R24)
        extra = [{"minItems": 1}]
        if b != "A":
            extra.append({"not": {"type": "array", "minItems": 5 if b=="B" else 9}})
        doc["properties"][table] = {"properties": {b: {"type":"array","allOf":extra}}}
        before = deepcopy(doc)
        new = patch(doc, rec)
        d[1].check_schema(new)
        after = d[1](new)
        assert doc == before
        packet = answer(rec,18,"1st","full")
        if rec:
            packet["rank_sources"] = dict.fromkeys("ABD")
        for vals in ([], packet[table][b]):
            key = "旧下限1" if not vals else "旧上限の否定表記"
            out[key] += 1
            if not after.is_valid({**packet,table:{**packet[table],b:vals}}):
                errors[key] += 1
    for code in ("A5","B5","D3","下限2","上限6欄","必須8欄","V5禁止","H1禁止"):
        with TemporaryDirectory() as tmp:
            src = Path(tmp)
            raw = {}
            for idx, filename in enumerate(FILES):
                doc = schema(d, bool(idx), R24)
                if rec == bool(idx):
                    fields = doc["properties"]
                    if code[0] in "ABD" or code=="下限2":
                        band = "D" if code=="下限2" else code[0]
                        rule = {"minItems":2} if code=="下限2" else {"maxItems":int(code[1])}
                        fields[table] = {"allOf":[{"properties":{band:{"allOf":[rule]}}}]}
                    else:
                        comp = fields["horses"]["items"]["properties"]["scores"]
                        limit = {"上限6欄":{"maxProperties":6},"必須8欄":{"required":["H6"]},
                                 "V5禁止":{"properties":{"V5":False}},
                                 "H1禁止":{"patternProperties":{"^H1$":False}}}[code]
                        doc.setdefault(d[2],{})["rule"] = limit
                        comp["allOf"] = [{"$ref":f"#/{d[2]}/rule"}]
                d[1].check_schema(doc)
                raw[filename] = json.dumps(doc).encode()
                (src/filename).write_bytes(raw[filename])
            out["矛盾の停止"] += 1
            try:
                write_pair(src,src/"out",require_full=True)
            except ValueError as exc:
                assert FILES[int(rec)] in str(exc) and not (src/"out").exists()
            else:
                errors["矛盾の停止"] += 1
            assert all((src/name).read_bytes()==blob for name,blob in raw.items())


for d, rec in product(DIALECT_CASES,(False,True)):
    for version in (R24,V62):
        probe(d, rec, version)
    legacy(d, rec)
print("該当試験", dict(out), "計", sum(out.values()))
print("不一致", dict(errors), "計", sum(errors.values()))
assert not errors and out["矛盾の停止"]==48 and out["点数"]==504
