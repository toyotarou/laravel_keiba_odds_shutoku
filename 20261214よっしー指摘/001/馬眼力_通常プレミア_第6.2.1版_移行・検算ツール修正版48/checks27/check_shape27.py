"""旧版の定義の書き方を変え、通常・復旧の構造と異常時の一括停止を確認する。"""
from collections import Counter
from copy import deepcopy
from itertools import product
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
ROOT = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(ROOT / 'schema'))
from patch_ref import patch, FILES, IDS, VERSION_KEYS, V62, R24, V621, write_pair
from test_ref import DIALECT_CASES
from test_migration11 import source, answer

counts = Counter()
misses = Counter()


def run(d, rec, edition, name):
    _, engine, defs = d
    sch = source(d, rec, "base")
    fields = sch["properties"]
    horses = fields["horses"]
    row = horses["items"]
    attrs = row["properties"]
    for k, v in zip(VERSION_KEYS, edition):
        fields[k]["const"] = v
    if name == 'length':
        for k, v in zip(VERSION_KEYS, edition):
            fields[k].update(type="string", minLength=len(v), maxLength=len(v), description=k)
    if name == 'typed':
        for k in VERSION_KEYS:
            fields[k]["type"] = ["string"]
    if name == 'id_array':
        attrs[IDS]['type'] = ["array"]
    if name == 'copy':
        sch[defs] = {}
        for k, v in zip(VERSION_KEYS, edition):
            sch[defs][k] = {"const": v, "maxLength": len(v), "type": ["string"]}
            fields[k] = {"$ref": f"#/{defs}/{k}"}
    if name == 'optional_lists':
        for k, itemtype in (("public_candidates", "integer"), ("shortfalls", "object")):
            sch["required"].remove(k)
            sch.setdefault(defs, {})[k] = {"minItems": 1, "maxItems": 7, "items": {"type": itemtype}}
            fields[k] = {"allOf": [{"type": ["array"]}, {"$ref": f"#/{defs}/{k}"}]}
    if name == 'loose':
        for part in (sch, horses, row, attrs["scores"], attrs["score_evidence"]):
            part.pop("type", None)
    if name == 'nullable':
        for part in (sch, horses, row, attrs["scores"], attrs["score_evidence"]):
            part["type"] = [part['type'], "null"]
    engine.check_schema(sch)
    original = deepcopy(sch)
    example = answer(rec, 16, "2nd", "full")
    example.update(zip(VERSION_KEYS, edition))
    if not rec:
        example.pop("validation_issues")
    if name == 'optional_lists':
        example.pop("shortfalls")
    engine(sch).validate(example)
    counts["old"] += 1
    try:
        out = patch(sch, rec)
    except ValueError as exc:
        misses["変換停止/" + name] += 1
        return
    finally:
        assert sch == original
    engine.check_schema(out)
    assert out.get(defs) == sch.get(defs)
    counts["converted"] += 1
    check = engine(out)
    for role, state in product(("1st", "2nd"), ("full",) if rec else ("full", "short", "stop", "empty")):
        value = answer(rec, 18, role, state)
        check.validate(value)
        counts["valid"] += 1
    value = answer(rec, 18, "1st", "full")
    for k, v in zip(VERSION_KEYS, edition):
        assert not check.is_valid(dict(value, **{k: v}))
        counts["old_id_rejected"] += 1
    if name == 'optional_lists':
        for k, bad in (("shortfalls", [1]), ("public_candidates", [None]),
                       ("shortfalls", [{}]*8), ("public_candidates", [1]*8)):
            assert not check.is_valid(dict(value, **{k:bad}))
            counts["limits_kept"] += 1
    if name not in ("loose", "nullable", "baseline"):
        return
    horse = value["horses"][0]
    ref = value["horses"][-1]
    def changed(**values):
        return dict(value, horses=[{**horse, **values}])
    def altered_ref(**values):
        return dict(value, horses=[{**ref, **values}])
    bad = {"root":None, "horses":dict(value, horses=None), "row":dict(value,horses=[None]),
           "scores":changed(scores=None), "score_evidence":changed(score_evidence=None),
           "extra_score":changed(scores=dict(horse["scores"], V1=0)),
           "extra_ref":changed(score_evidence=dict(horse["score_evidence"], V1={})),
           "duplicate_rank_id":changed(**{IDS:["e","e"]}),
           "ref_tier":altered_ref(tier="C", eligibility="ELIGIBLE"),
           "ref_evidence":altered_ref(tier="UNVERIFIED", eligibility="UNVERIFIED")}
    if not rec:
        bad.update(selected_with_reason=changed(nonselect_reason={"code":"BAND_QUOTA"}),
                   unselected_without_reason=changed(public_candidate=False),
                   ineligible_pick=changed(tier="C", eligibility="NO_EVIDENCE", evidence=[],
                                          rank_basis="NOT_RANKED", **{IDS:[]}))
    for key, obj in bad.items():
        if check.is_valid(obj):
            misses["誤受理/" + key] += 1
        else:
            counts["rejected"] += 1


def blocked(d, rec, condition):
    with TemporaryDirectory() as tmp:
        src, dst = Path(tmp), Path(tmp) / "out"
        raw = {}
        for idx, file in enumerate(FILES):
            doc = source(d, bool(idx), "base")
            if idx == rec:
                p = doc["properties"]
                row = p["horses"]["items"]
                rules = {"版の長さ": (p["prompt_version"], {"maxLength": 1}),
                         "採点上限": (row["properties"]["scores"], {"maxProperties": 6}),
                         "採点必須": (row["properties"]["score_evidence"]["properties"], {"H4":False}),
                         "回答型": (doc, {"type":"array"}),
                         "馬行型": (row, {"type":"string"}),
                         "頭数型": (p["horses"], {"type":"object"})}
                rule, bad = rules[condition]
                rule.update(bad)
            d[1].check_schema(doc)
            raw[file] = json.dumps(doc).encode()
            (src/file).write_bytes(raw[file])
        try:
            write_pair(src, dst, require_full=True)
        except ValueError as exc:
            assert FILES[rec] in str(exc) and not dst.exists(), str(exc)
            counts["blocked"] += 1
        else:
            misses["矛盾を見逃し/" + condition] += 1
        assert all((src/k).read_bytes() == v for k, v in raw.items())


for d, rec in product(DIALECT_CASES, (False, True)):
    cases = ("baseline","loose","nullable","length","typed","id_array","copy")
    for edition, name in product((R24,V62), cases if rec else (*cases,"optional_lists")):
        run(d, rec, edition, name)
    for condition in ("版の長さ", "採点上限", "採点必須", "回答型", "馬行型", "頭数型"):
        blocked(d, rec, condition)
print("版ID・配列・馬行・7項目・ペア移行", dict(counts))
print("不一致", dict(misses))
assert not misses and counts == dict(old=90, converted=90, valid=468, old_id_rejected=180,
                                      rejected=414, limits_kept=24, blocked=36)
