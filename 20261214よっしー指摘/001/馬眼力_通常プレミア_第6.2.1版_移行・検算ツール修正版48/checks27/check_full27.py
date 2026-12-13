"""保存単勝に試験用の全欄を付け、通常・復旧の移行、訂正前後、JSON読戻し、PHPを照合する。"""
from collections import Counter
from copy import deepcopy
from hashlib import sha256
from itertools import product
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
php = sys.argv[2] if len(sys.argv) > 2 else "php"
sys.path[:0] = [str(root), str(root/"schema")]
from patch_ref import FILES, NORMAL_KEYS, R24, V62, VERSION_KEYS
from test_ref import DIALECT_CASES
from test_migration11 import source
from verify_all import trial
from verify_62 import HORSE
import quota_checks as qc
from yellow_621 import project, parse_cases

HORSE_KEYS = HORSE.split(",")
FAMILIES = ("ability", "market", "gap", "win_place", "similar_value")
STEPS = ("確定", "暫定・一部欠測", "訂正後", "停止")
TABLES = ("band_ranks", "evidence_band_ranks", "selection_ranks")
assert len(HORSE_KEYS) == 20 and len(NORMAL_KEYS) == 23


def horse_fields(rec):
    return [k for k in HORSE_KEYS if not rec or k not in ("public_candidate", "nonselect_reason")]


def old_schema(d, version, rec):
    doc = source(d, rec, "base")
    fields = doc["properties"]
    for k, v in zip(VERSION_KEYS, version, strict=True):
        fields[k].update(const=v, type=["string"], maxLength=len(v))
    if rec:
        fields.update(race_id={}, ai_role={}, snapshot_hash={}, rank_sources={})
        doc["required"] = list(fields)
    else:
        fields["target_count"] = {"anyOf": [{"enum": [4, 5]}, {"enum": [6, 7]}]}
        doc["allOf"] = [{"if": {"properties": {"ai_role": {"const": "2nd"},
                                               "target_count": {"minimum": 4}}},
                         "then": {"properties": {"validation_issues": {"minItems": 1, "maxItems": 2}}}}]
    for name in (("base_ranks",) if rec else TABLES):
        sizes = (6, 4, 8) if version == R24 else (6, 6, 4)
        fields[name] = {"type":"object", "required":list("ABD"), "additionalProperties":False,
                        "properties":{k:{"type":"array", "maxItems":cap} for k, cap in zip("ABD",sizes)}}
    row = fields["horses"]["items"]
    row["required"] = horse_fields(rec)
    for k in row["required"]:
        row["properties"].setdefault(k, {})
    row["properties"]["evidence_rank_evidence_ids"]["type"] = ["array"]
    row["properties"]["family_review"] = {"type":"object","required":list(FAMILIES)}
    doc["additionalProperties"] = False
    d[1].check_schema(doc)
    return doc


def fixture(rid, odds, role, stage):
    enabled = stage != "停止"
    goal, quota, _ = qc.allocate(qc.BASE, len(odds), 1)
    own = quota if role == "1st" else qc.second(quota, 5)
    f, a, r = trial(rid, project(odds), own if enabled else None, role, stage == "暫定・一部欠測")
    state = "CONFIRMED" if stage == "確定" else "PROVISIONAL" if enabled else "UNRESOLVED"
    for x in (f, a):
        x.update(mode="MIXED" if state == "CONFIRMED" else "UNKNOWN", mode_status=state,
                 allocation_mode="MIXED" if enabled else None, mode_policy_id="test27",
                 learning_stage="COLLECT_ONLY", target_count=goal, role_cap=sum(own) if enabled else 0,
                 quota=dict(zip("ABD",quota)) if enabled else None)
    digest = sha256(json.dumps(f, sort_keys=True).encode()).hexdigest()
    for x in (f, a, r):
        x["snapshot_hash"] = digest
    for row in a["horses"]:
        no = row["horse_no"]
        isref = row["band"] == "REF"
        row.update(tier="A", family_review={}, counterevidence=[], evidence=[],
                   rank_reason="参考区分" if isref else "試験用の根拠を比較",
                   evidence_rank_reason="参考区分" if isref else "試験用の能力資料",
                   explanation="検算用の仮の評価")
        for i, family in enumerate(FAMILIES, 1):
            ref = "h%d_%s" % (no, family)
            ident = f"e{i}"
            support = family != "gap" and not (family=="similar_value" and row["scores"]["H4"] is None)
            row["family_review"][family] = dict(status="SUPPORTED" if support else "NO_SUPPORT",
                                                source_refs=[ref], evidence_ids=[ident] if support else [],
                                                reason="試験値の照合")
            if support:
                row["evidence"].append(dict(evidence_id=ident, family=family, dependency_group=ref,
                                       source_refs=[ref], facts=[dict(source_ref=ref, value=i)],
                                       observation="試験値", interpretation="試験用の支持"))
        row["score_evidence"] = {k:dict(reason="採点資料" if v is not None else "資料未確認",
                                      source_refs=[f"h{no}_{k}"] if v is not None else [])
                                 for k,v in row["scores"].items()}
        if row["scores"]["H4"] is None:
            a["validation_issues"].append(dict(horse_no=no, field="H4", code="TEST",
                                               severity="INFO", reason="試験用の欠測"))
        assert set(row) == set(HORSE_KEYS)
    r["horses"] = [{k:deepcopy(row[k]) for k in horse_fields(True)} for row in a["horses"]]
    assert set(a) == set(NORMAL_KEYS)
    return [f, a, r]


def check_removed(validator, a, counts):
    for key in NORMAL_KEYS:
        bad = {k:v for k,v in a.items() if k != key}
        assert not validator.is_valid(bad), key
        counts["欠落拒否"] += 1
    for key in HORSE_KEYS:
        bad = {k:v for k,v in a["horses"][0].items() if k != key}
        assert not validator.is_valid(dict(a,horses=[bad]+a["horses"][1:])), key
        counts["欠落拒否"] += 1
    for k in TABLES:
        for band, vals in (("REF", []), ("D", None), ("B", [1,2,3,4,5,6,7]), ("D", [1,2,3,4,5])):
            bad = {**a[k], band:vals}
            assert not validator.is_valid({**a,k:bad})
            counts["順位異常拒否"] += 1


def exercise(d, version, data, counts):
    with TemporaryDirectory() as tmp:
        src, dst = Path(tmp)/"原本 2本", Path(tmp)/"出力 2本"
        src.mkdir()
        raw = {k:json.dumps(old_schema(d, version, i)).encode("utf-8-sig") for i,k in enumerate(FILES)}
        for k,v in raw.items():
            (src/k).write_bytes(v)
        proc = subprocess.run([sys.executable, "-B", "-S", str(root/"schema/patch_ref.py"), str(src), str(dst)],
                              capture_output=True, text=True)
        assert all((src/k).read_bytes() == v for k,v in raw.items())
        assert proc.returncode == 0, proc.stderr
        counts["ペア"] += 1
        for i,k in enumerate(FILES):
            s = json.loads((dst/k).read_bytes())
            d[1].check_schema(s)
            validator = d[1](s)
            for n, record in enumerate(data):
                validator.validate(record[i+1])
                counts["復旧" if i else "通常"] += 1
                if n in (0,4) and i==0:
                    check_removed(validator, record[1], counts)


records = []
saved = parse_cases((root/"odds_15.json").read_bytes())
for (rid, odds), role in product(saved.items(), ("1st", "2nd")):
    group = [fixture(rid, odds, role, stage) for stage in STEPS]
    assert group[1][0] == group[2][0]
    assert group[1][1]["validation_issues"] and not group[2][1]["validation_issues"]
    for old, corrected in zip(group[1][1]["horses"], group[2][1]["horses"], strict=True):
        for k in old["scores"]:
            if old["scores"][k] is not None:
                assert old["scores"][k] == corrected["scores"][k]
                assert old["score_evidence"][k] == corrected["score_evidence"][k]
    records.extend(group)
payload = "".join(json.dumps(row,ensure_ascii=False)+"\n" for row in records)
with TemporaryDirectory() as tmp:
    path = Path(tmp)/"読戻し.jsonl"
    path.write_text(payload,encoding="utf-8")
    restored = [json.loads(line) for line in path.read_bytes().splitlines()]
    assert restored == records
proc = subprocess.run([php, str(root/"php/cross.php")], input=payload.encode(), capture_output=True)
assert proc.returncode == 0 and int(proc.stdout) == len(records) == 120, proc.stderr[:1000]
print("保存単勝15レース・両役・4状態。試験用の通常23項目・各馬20項目と復旧、JSON読戻し・PHP照合120組")
counts = Counter()
for dialect, ids in product(DIALECT_CASES, (R24,V62)):
    exercise(dialect, ids, restored, counts)
print("合成設定の3規格・旧版2種", dict(counts))
assert counts == dict(ペア=6, 通常=720, 復旧=720, 欠落拒否=516, 順位異常拒否=144)
