"""厳密移行後の全馬の一意性・帯別実頭数、末席のTierと復旧専用欄を3規格で検算する。"""
from collections import Counter
from copy import deepcopy
from pathlib import Path
from itertools import product
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path[:0] = [str(root), str(root / "schema")]
from patch_ref import patch, ROW_FIELDS, VERSION_KEYS, R24, V62
from test_ref import DIALECT_CASES
from test_migration11 import source
from verify_all import trial
from yellow_621 import project, summary

counts, errors = Counter(), Counter()


def engine(d, rec, edition):
    doc = source(d, rec, "base")
    fields = doc["properties"]
    for key, value in zip(VERSION_KEYS, edition, strict=True):
        fields[key] = {"const": value}
    for name in ROW_FIELDS:
        fields["horses"]["items"]["properties"].setdefault(name, {})
    if rec:
        fields.update(rank_sources={}, race_id={}, ai_role={}, snapshot_hash={})
        doc["required"] = list(fields)
        fields.update(N={}, input_freeze_at={})
        doc["additionalProperties"] = True
    original = deepcopy(doc)
    out = patch(doc, rec, strict=True)
    assert doc == original
    return d[1](out)


def sample(rec, role, n):
    q = (3 if role == "1st" else 1, 3, 1)
    _, normal, recovery = trial("合成", project({18-i: i+2 for i in range(n)}), None if rec else q, role, False)
    normal.update(target_count=7, role_cap=sum(q), quota=dict(A=3, B=3, D=1),
                  mode="MIXED", allocation_mode="MIXED", mode_status="CONFIRMED",
                  mode_policy_id="検算", learning_stage="COLLECT_ONLY")
    x = recovery if rec else normal
    x["snapshot_hash"] = "d"*64
    for h in x["horses"]:
        h.update(rank_reason="比較", explanation="検算", evidence_rank_reason="比較", counterevidence=[])
        h["scores"].update(H2=0, H5=0)
        h.update(summary(h["scores"]))
        h["score_evidence"] = {k: dict(source_refs=[k], reason="検算") for k in h["scores"]}
        h["family_review"] = {k: dict(status="NO_SUPPORT", source_refs=[k], reason="検算", evidence_ids=[])
                              for k in ("ability", "market", "gap", "win_place", "similar_value")}
        h["family_review"]["ability"].update(status="SUPPORTED", evidence_ids=["e1"])
        h["evidence"][0].update(family="ability", dependency_group="能力", source_refs=["ability"],
                                facts=[dict(source_ref="ability", value=1)], observation="観測", interpretation="検算")
    x["horses"].reverse()
    return x


def check(v, x, label="正常"):
    counts[label] += 1
    if v.is_valid(x) != (label == "正常"):
        errors[label] += 1


def promote(row):
    row.update(tier="A")
    row["evidence"].append(dict(evidence_id="e2", family="win_place", dependency_group="単複",
            source_refs=["単","複"], facts=[dict(source_ref="単",value=4),dict(source_ref="複",value=2)],
            observation="単複", interpretation="比較"))
    row["family_review"]["win_place"].update(status="SUPPORTED", evidence_ids=["e2"], source_refs=["単","複"])


def reviews(v, role):
    for b, side in product("ABD", ("incumbent", "challenger")):
        x = sample(False, role, 17)
        rows = {h["horse_no"]: h for h in x["horses"]}
        y = x["yellow_reviews"][b]
        # 入替の要否は外部照合。ここでは強化値が未確定の場合で比較する。
        x["selection_ranks"][b] = list(x["band_ranks"][b])
        x["public_candidates"] = [i for k in "ABD" for i in x["selection_ranks"][k][:x["role_quota"][k]]]
        for h in rows.values():
            if h["band"] == "REF":
                continue
            chosen = h["horse_no"] in x["public_candidates"]
            h.update(public_candidate=chosen, nonselect_reason=None if chosen else dict(code="BAND_QUOTA", reason="枠外"))
        y["decision"] = "TIER_MISMATCH"
        check(v, x, "同じTierで相違申告")
        promote(rows[y[side]])
        check(v, x)
        y["decision"] = "YELLOW_UNAVAILABLE"
        check(v, x, "Tier相違の見落とし")
        promote(rows[y["incumbent" if side == "challenger" else "challenger"]])
        check(v, x)


def roster(v, role):
    for n in (1, 6, 7, 12, 13, 16, 17, 18):
        x = sample(True, role, n)
        # 省略可の基礎順位は申告せず、非公開の全馬行だけで所属の誤りを検査。
        x.update(base_ranks={}, N=n, input_freeze_at="2026-12-13T13:54:00+09:00")
        check(v, x)
        if n > 1:
            y = deepcopy(x)
            y["horses"][0]["horse_no"] = y["horses"][-1]["horse_no"]
            check(v, y, "馬番重複")
        h = x["horses"][0]
        h["band"] = "B" if h["band"] == "A" else "A"
        h.update(rank_basis="SCORE", evidence_rank_evidence_ids=["e1"])
        check(v, x, "帯の実頭数")
    x = sample(True, role, 17)
    check(v, x)
    for n in (0, 16, 18, "17", None):
        check(v, dict(x, N=n), "復旧の頭数")
    for val in (True, False, None):
        check(v, dict(x, buy_recommended=val), "復旧の購入欄")
        check(v, dict(x, public_candidate=val), "復旧の公開フラグ")
        check(v, dict(x, nonselect_reason=val), "復旧の非選出理由")
    for val in ("　", None, 1):
        check(v, dict(x, input_freeze_at=val), "復旧の時刻")


for dialect, edition in product(DIALECT_CASES, (R24, V62)):
    role = "1st" if edition == R24 else "2nd"
    for rec in (True,False):
        v = engine(dialect, rec, edition)
        base = sample(rec, role, 18)
        check(v, base)
        base["horses"][1]["horse_no"] = base["horses"][0]["horse_no"]
        check(v, base, "参考馬の重複")
        if rec:
            roster(v, role)
        else:
            reviews(v, role)

print("全馬の一意性と実頭数・末席Tier・復旧", dict(counts), "計", sum(counts.values()))
print("不一致", dict(errors), "計", sum(errors.values()))
assert not errors
