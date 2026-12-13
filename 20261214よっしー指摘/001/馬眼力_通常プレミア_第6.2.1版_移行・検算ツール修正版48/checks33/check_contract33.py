"""3規格・原本2版。復旧の任意欄が実在する場合の配分と、不可視文字だけの入力を確認。"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path[:0] = [str(root), str(root / "schema")]
from patch_ref import patch, ROW_FIELDS, VERSION_KEYS, R24, V62
from test_migration11 import source
from test_ref import DIALECT_CASES
from verify_all import trial
from yellow_621 import project, summary
from quota_checks import BASE, allocate, second

stats, errors = Counter(), Counter()
modes = ("FIRM", "MIXED", "VOLATILE")
optional = ("mode", "mode_status", "mode_policy_id", "learning_stage", "model_version", "S",
            "target_count", "selection_enabled", "allocation_mode", "quota", "role_quota", "role_cap")


def validator(d, ver, rec, *, closed=False):
    doc = source(d, rec, "base")
    cols = doc["properties"]
    for name, value in zip(VERSION_KEYS, ver, strict=True):
        cols[name] = {"const": value}
    for key in ROW_FIELDS:
        cols["horses"]["items"]["properties"].setdefault(key, {})
    if rec:
        cols.update(rank_sources={}, race_id={}, ai_role={}, snapshot_hash={})
        doc["required"] = list(cols)
        if closed:
            doc.pop("additionalProperties", None)
            doc["unevaluatedProperties"] = False
        else:
            cols.update({k: {} for k in optional})
    saved = deepcopy(doc)
    converted = patch(doc, rec, strict=True)
    assert doc == saved
    return d[1](converted)


def sample(n, role, mode):
    goal, quota, _ = allocate(BASE, n, mode)
    own = quota if role == "1st" else second(quota, 5)
    _, a, r = trial("例", project({18-i: i+2 for i in range(n)}), own, role, False)
    a.update(target_count=goal, role_cap=sum(own), quota=dict(zip("ABD", quota)),
             mode=modes[mode], allocation_mode=modes[mode], mode_status="CONFIRMED",
             mode_policy_id="判定", learning_stage="COLLECT_ONLY")
    a["snapshot_hash"] = r["snapshot_hash"] = "a"*64
    for h in a["horses"]:
        h["scores"].update(H2=0, H5=0)
        h.update(summary(h["scores"]))
        h.update(rank_reason="比較", explanation="検算", evidence_rank_reason="比較", counterevidence=[])
        h["score_evidence"] = {k: dict(source_refs=[k], reason="検算") for k in h["scores"]}
        h["family_review"] = {k: dict(status="NO_SUPPORT", source_refs=[k], reason="検算", evidence_ids=[])
                              for k in ("ability", "market", "gap", "win_place", "similar_value")}
        h["family_review"]["ability"].update(status="SUPPORTED", evidence_ids=["e1"])
        h["evidence"][0].update(family="ability", dependency_group="能力", source_refs=["ability"],
                                facts=[dict(source_ref="ability", value=1)], observation="観測", interpretation="検算")
    r["horses"] = [{k:h[k] for k in ROW_FIELDS} for h in a["horses"]]
    return a, r


def expect(v, data, label="正常"):
    stats[label] += 1
    if v.is_valid(data) != (label == "正常"):
        errors[label] += 1


def recovery_cases(v, role, mode, n):
    a, r = sample(n, role, mode)
    on = {**r, **{k: a[k] for k in optional if k in a}}
    off = dict(on, mode="UNKNOWN", mode_status="UNRESOLVED", selection_enabled=False,
               role_cap=0, role_quota=None, quota=None, allocation_mode=None)
    temp = dict(on, mode="UNKNOWN", mode_status="PROVISIONAL", S=None, model_version=None)
    for good in (r, on, off, temp, dict(off, target_count=None), dict(off, target_count=0),
                 dict(r, role_quota=on["role_quota"]), dict(r, mode_policy_id=0),
                 dict(r, mode_status="PROVISIONAL"), dict(r, role_cap=0),
                 dict(off, allocation_mode="FIRM")):
        expect(v, good)
    for change in [dict(mode="FIRM "), dict(mode_status="UNRESOLVED "), dict(mode_status="UNRESOLVED"),
                   dict(mode_policy_id="　"), dict(learning_stage="LIVE"), dict(model_version="旧"),
                   dict(selection_enabled=1), dict(mode_status="PROVISIONAL",mode="FIRM")]:
        expect(v, {**on, **change}, "復旧の状態")
    expect(v, dict(temp, S=1), "暫定値")
    for key, value in (("target_count", 0), ("role_cap", 0), ("allocation_mode", None), ("quota", None),
                       ("role_quota", None), ("quota", {**on["quota"], "REF": 0}),
                       ("role_quota", {**on["role_quota"], "A": 0})):
        expect(v, {**on, key: value}, "復旧の配分")
    for key in ("quota", "role_quota", "role_cap", "selection_enabled"):
        expect(v, {**off, key: on[key]}, "停止時の配分")
    if n >= 14:
        expect(v, dict(on, ai_role="2nd" if role == "1st" else "1st"), "役割違い")


for index,(d, ver) in enumerate(product(DIALECT_CASES, (R24, V62))):
    role = "1st" if ver == R24 else "2nd"
    v = validator(d, ver, True)
    for n in range(index+1, 19, 6):
        for mode in range(3):
            recovery_cases(v, role, mode, n)
    if "draft-07" not in d[0]:
        closed = validator(d, ver, True, closed=True)
        r = sample(1, role, 0)[1]
        expect(closed, r)
        expect(closed, dict(r, mode="FIRM"), "独自制約")
    for data, engine in zip(sample(1, role, 1), (validator(d, ver, False), v)):
        for s in ("\u180b", "\U000e0100", "\U000e0061", "\u0483", "\u00ad\u200c\u2060", "\u200d\U000e0100"):
            expect(engine, dict(data, race_id=s), "不可視のID")
            h = dict(data["horses"][0], explanation=s)
            expect(engine, dict(data, horses=[h]), "不可視の説明")
            expect(engine, dict(data, race_id="葛"+s))
        for s in ("㈱成貴", "か\u3099", "𠮷", "0"):
            expect(engine, dict(data, race_id=s))
print("復旧時の状態と配分、両回答の文字列", dict(stats), "合計", sum(stats.values()), "不一致", sum(errors.values()), dict(errors))
assert not errors
