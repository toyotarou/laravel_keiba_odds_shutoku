"""通常・復旧の厳密設定を3規格・2版で照合。すべて合成した試験データ。"""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path[:0] = [str(root), str(root / "schema")]
from patch_ref import patch, VERSION_KEYS, R24, V62
from test_ref import DIALECT_CASES
from test_migration11 import source
from verify_62 import HORSE
from verify_all import trial
from yellow_621 import project
import quota_checks as qc

counts, errors = Counter(), Counter()
families = ("ability", "market", "gap", "win_place", "similar_value")
modes = ("FIRM", "MIXED", "VOLATILE")


def validator(d, rec, version):
    doc = source(d, rec, "base")
    fields = doc["properties"]
    for key, val in zip(VERSION_KEYS, version):
        fields[key] = {"const": val}
    if rec:
        fields.update(rank_sources={}, race_id={}, snapshot_hash={}, ai_role={})
        doc["required"] = list(fields)
    for key in HORSE.split(","):
        if not rec or key not in ("public_candidate", "nonselect_reason"):
            fields["horses"]["items"]["properties"].setdefault(key, {})
    old = deepcopy(doc)
    new = patch(doc, rec, strict=True)
    assert doc == old
    d[1].check_schema(new)
    return d[1](new)


def add_support(row, family, refs):
    ident = "id_" + family
    item = dict(evidence_id=ident, family=family, source_refs=refs, dependency_group=family,
                facts=[dict(source_ref=ref, value=1) for ref in refs], observation="観" * 20, interpretation="試験")
    if family == "market":
        item.update(observation="市場比較（支持加速を根拠にしない）", market_claim=dict(kind="OTHER", metric=None))
    row["evidence"].append(item)
    row["family_review"][family].update(status="SUPPORTED", source_refs=refs, evidence_ids=[ident])


def packet(n, role, mode):
    goal, race, _ = qc.allocate(qc.BASE, n, mode)
    own = race if role == "1st" else qc.second(race, 5)
    view = project({i: i + 1 for i in range(1, n + 1)})
    _, a, r = trial("検算", view, own, role, False)
    a.update(target_count=goal, role_cap=sum(own), quota=dict(zip("ABD", race)), mode=modes[mode],
             allocation_mode=modes[mode], mode_status="CONFIRMED", mode_policy_id="試験", learning_stage="COLLECT_ONLY")
    a["snapshot_hash"] = r["snapshot_hash"] = "c" * 64
    for h in a["horses"]:
        h.update(rank_reason="試験", explanation="試験", evidence_rank_reason="試験", evidence=[], counterevidence=[])
        h["score_evidence"] = {k: dict(reason="試験", source_refs=[k]) for k in h["scores"]}
        h["family_review"] = {k: dict(status="NO_SUPPORT", source_refs=[k], reason="試験", evidence_ids=[])
                              for k in families}
        add_support(h, "ability", ["出典1"])
        if h["band"] != "REF":
            h["evidence_rank_evidence_ids"] = ["id_ability"]
    r["horses"] = [{k: v for k, v in h.items() if k not in ("public_candidate", "nonselect_reason")}
                   for h in a["horses"]]
    return a, r


def evaluate(v, x, label="正常"):
    counts[label] += 1
    if v.is_valid(x) != (label == "正常"):
        errors[label] += 1


def probes(d, rec, version):
    v = validator(d, rec, version)
    x = packet(1, "1st", 0)[rec]
    evaluate(v, x)
    for label, update in [("識別", dict(race_id="\u200b\ufeff")), ("識別", dict(race_id=False))]:
        evaluate(v, dict(x, **update), label)
    if rec:
        evaluate(v, dict(x, snapshot_hash="Z" * 64), "復旧識別")
        evaluate(v, dict(x, ai_role="2"), "復旧識別")
    else:
        evaluate(v, dict(x, mode="UNKNOWN", mode_status="PROVISIONAL"))
        evaluate(v, dict(x, target_count=2, role_cap=2, quota=dict(A=2,B=0,D=0),
                         role_quota=dict(A=2,B=0,D=0)), "頭数不一致")
        for update in (dict(mode="　"), dict(mode_status="\u200b"), dict(mode_status="UNRESOLVED"),
                       dict(mode_status="PROVISIONAL"), dict(learning_stage="LIVE")):
            evaluate(v, dict(x, **update), "判定・学習")
    h = x["horses"][0]
    def one(label="正常", **updates):
        evaluate(v, dict(x, horses=[dict(h, **updates), *x["horses"][1:]]), label)
    one("根拠数", evidence_rank_evidence_ids=["id_ability", "余分"])
    one("不可視", explanation="\u2060")
    one("不可視", score_evidence={**h["score_evidence"], "H1": dict(reason="　", source_refs=["a"])})
    one("順位方式", rank_basis="EVIDENCE")
    partial = dict(scores={**h["scores"], "H4": None}, score_status="partial", total_score=None,
                   observed_sum=h["observed_sum"]-h["scores"]["H4"], observed_cap=75)
    one("順位方式", **partial)
    one(**partial, rank_basis="EVIDENCE")
    e = h["evidence"][0]
    one("観測文", evidence=[dict(e, observation="あ"*21)])
    one("重複事実", evidence=[dict(e, source_refs=["出典1","出典2"], facts=e["facts"]*2)])
    one("系統不一致", evidence=[dict(e, family="similar_value")])
    one("系統不一致", family_review={**h["family_review"], "gap": h["family_review"]["ability"]})
    # 断層を根拠にする構造試験は、隣接する下位馬がいる先頭馬を使う。
    x = packet(2, "1st", 0)[rec]
    h = x["horses"][0]
    e = h["evidence"][0]
    for k in families[1:]:
        refs = ["試験1", "試験2"]
        add_support(h, k, refs)
        one()
        one("同系統重複", evidence=[*h["evidence"][:-1], dict(e, evidence_id="他")],
            family_review={**h["family_review"], k: dict(status="NO_SUPPORT", source_refs=[k],
                                                         reason="試験", evidence_ids=[])})
        if k == "gap":
            g = h["evidence"][-1]
            one("断層参照", evidence=[*h["evidence"][:-1], dict(g, source_refs=refs[:1], facts=g["facts"][:1])])
    if rec:
        if version == V62:
            # 5系統の全32組合せ。根拠配列は系統定義と逆順でもよい。
            for mask in range(32):
                y = deepcopy(x)
                row = y["horses"][0]
                kept = {k for i, k in enumerate(families) if mask & (1 << i)}
                row["evidence"] = [e for e in reversed(row["evidence"]) if e["family"] in kept]
                for k, item in row["family_review"].items():
                    if k not in kept:
                        item.update(status="NO_SUPPORT", evidence_ids=[])
                row["evidence_rank_evidence_ids"] = [e["evidence_id"] for e in row["evidence"]]
                if not kept:
                    row.update(tier="C", eligibility="NO_EVIDENCE", rank_basis="NOT_RANKED")
                    y["base_ranks"] = {"A": [2]}
                elif len(kept) > 1:
                    row["tier"] = "A"
                evaluate(v, y)
                item = row["family_review"]["gap"]
                if "gap" in kept:
                    item.update(status="DATA_MISSING", evidence_ids=[])
                else:
                    item.update(status="SUPPORTED", evidence_ids=["id_gap"])
                evaluate(v, y, "5系統の申告")
        h.update(evidence=[], rank_basis="NOT_RANKED", evidence_rank_evidence_ids=[], tier="C", eligibility="NO_EVIDENCE")
        x["base_ranks"] = {}
        for item in h["family_review"].values():
            item.update(status="NO_SUPPORT", evidence_ids=[])
        one()
        other = dict(tier="UNVERIFIED", eligibility="UNVERIFIED")
        one("評価不能", **other)
        h["family_review"]["ability"].update(status="DATA_MISSING", source_refs=[])
        one("評価不能")
        one(**other)

        # 参考馬または非適格馬の欠測は他馬の方式に影響しない。適格馬の欠測だけ同帯に反映。
        y = packet(18, "2nd", 1)[1]
        for h in y["horses"]:
            if h["band"] == "REF" or h["horse_no"] in (1, 7):
                h["observed_sum"] -= h["scores"]["H4"]
                h["scores"]["H4"] = None
                h.update(total_score=None, score_status="partial", observed_cap=75)
            if h["horse_no"] == 1:
                h.update(tier="C", eligibility="NO_EVIDENCE", rank_basis="NOT_RANKED", evidence=[],
                         evidence_rank_evidence_ids=[])
                h["family_review"]["ability"].update(status="NO_SUPPORT", evidence_ids=[])
                y["base_ranks"]["A"].remove(1)
            if h["band"] == "B":
                h.update(rank_basis="EVIDENCE")
        evaluate(v, y)
        for num in (2, 8, 13):
            row = next(h for h in y["horses"] if h["horse_no"] == num)
            saved = row["rank_basis"]
            row["rank_basis"] = "SCORE" if saved == "EVIDENCE" else "EVIDENCE"
            evaluate(v, y, "帯別の方式")
            row["rank_basis"] = saved


for d, rec, version in product(DIALECT_CASES, (False, True), (R24, V62)):
    probes(d, rec, version)

# 固定頭数全18通りを別実装の配分計算で確認。同じ頭数のまま全体枠と役割枠をそれぞれ変更。
v = validator(DIALECT_CASES[-1], False, R24)
for n, role, mode in product(range(1, 19), ("1st","2nd"), range(3)):
    x = packet(n, role, mode)[0]
    evaluate(v, x)
    for key in ("role_quota", "quota"):
        bad = dict(x[key])
        bad["A"] -= 1
        bad["B"] += 1
        evaluate(v, dict(x, **{key: bad}), "配分")
print("厳密設定", dict(counts), "計", sum(counts.values()))
print("不一致", dict(errors), "計", sum(errors.values()))
assert not errors
