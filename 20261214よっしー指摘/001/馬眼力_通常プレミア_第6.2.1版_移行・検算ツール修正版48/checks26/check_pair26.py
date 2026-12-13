"""python3 -B checks26/check_pair26.py 展開先 [php]
共通の出典・監査・2nd条件を併用。保存単勝から作った合成回答をPHPと移行後の設定で照合する。
"""
from collections import Counter
from copy import deepcopy
from itertools import product
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化を無効にしてください")
ROOT = Path(sys.argv[1]).resolve()
PHP = sys.argv[2] if len(sys.argv) > 2 else "php"
sys.path[:0] = [str(ROOT), str(ROOT / "schema")]
from patch_ref import FILES, IDS, R24, V62, VERSION_KEYS
from test_ref import DIALECT_CASES
from test_migration11 import source
from verify_all import trial
from yellow_621 import parse_cases, project
import quota_checks as qc


def props(**fields):
    return {"properties": fields}


def schema(d, version, recovery, conflict):
    doc = source(d, recovery, "base")
    defs = d[2]
    p = doc["properties"]
    for k, v in zip(VERSION_KEYS, version, strict=True):
        p[k]["const"] = v

    def link(key):
        return {"$ref": f"#/{defs}/{key}"}

    doc[defs] = {
        "token": {"type": "string", "minLength": 1},
        "ev": {"type": "object", "required": ["evidence_id", "family", "source_refs", "facts"],
               **props(evidence_id=link("token"), family=link("token"),
                       source_refs={"type": "array", "minItems": 1, "items": link("token")},
                       facts={"type": "array", "minItems": 1, "items": {
                           "type": "object", "required": ["source_ref", "value"]}})},
    }
    row = p["horses"]["items"]
    row["properties"]["audit"] = {"type": "boolean"}
    row["properties"]["evidence"]["items"] = link("ev")
    ordinary = {"if": props(eligibility={"const": "ELIGIBLE"}, evidence={"contains": link("ev")}),
                "then": props(**{IDS: {"minItems": 1}})}
    row["allOf"].append({
        "if": {"required": ["audit"], **props(audit={"const": True})},
        "then": {"not": props(**{IDS: {"maxItems": 1}})}, "else": ordinary})
    if not recovery:
        choices = ["CONFIRMED", "PROVISIONAL", "UNRESOLVED"]
        doc[defs].update({v: {"const": v} for v in choices})
        p["mode_status"] = {"type": "string", "oneOf": [link(v) for v in choices]}
        p["target_count"] = {"type": "integer", "minimum": 4, "maximum": 7}
        p["role_quota"] = {"type": ["object", "null"], "required": list("ABD"),
                           **props(D={"type": "integer", "minimum": 0, "exclusiveMaximum": 2})}
        guard = props(ai_role={"const": "2nd"}, mode_status={"enum": choices},
                      target_count={"enum": [4, 5, 6, 7]}, role_cap={"enum": [0, 4, 5]},
                      role_quota=props(D={"oneOf": [{"const": i} for i in (0, 1)]}))
        doc["allOf"] = [{"if": guard, "then": {"maxProperties": 22 if conflict else 23,
                         **props(prompt_version={"maxLength": 57},
                                 validation_issues={"minItems": 1, "maxItems": 2})}}]
    return doc


def packet(rid, odds, role, state):
    enabled = state != "UNRESOLVED"
    goal, all_quota, _ = qc.allocate(qc.BASE, len(odds), 1)
    own = all_quota if role == "1st" else qc.second(all_quota, 5)
    f, a, r = trial(rid, project(odds), own if enabled else None, role, state == "PROVISIONAL")
    for obj in (f, a):
        obj.update(snapshot_hash="0" * 64, mode="MIXED" if state == "CONFIRMED" else "UNKNOWN",
                   mode_status=state, allocation_mode="MIXED" if enabled else None, mode_policy_id="case26",
                   target_count=goal, role_cap=sum(own) if enabled else 0, learning_stage="COLLECT_ONLY",
                   quota=dict(zip("ABD", all_quota, strict=True)) if enabled else None)
    for obj in (a, r):
        for horse in obj["horses"]:
            for ev, family in zip(horse["evidence"], ("ability", "market")):
                token = "t_" + str(horse["horse_no"]) + "_" + family
                ev.update(family=family, source_refs=[token], facts=[dict(source_ref=token, value=1)])
            if horse["band"] == "REF":
                assert horse[IDS] == [] and horse["evidence"]
                horse["audit"] = False
    return f, a, r


def project_fields(obj, doc):
    keys = doc["properties"]
    row = keys["horses"]["items"]["properties"]
    out = {k: obj[k] for k in keys}
    out["horses"] = [{k: h[k] for k in row if k in h} for h in obj["horses"]]
    return out


def run(d, version, conflict, records, counts):
    engine = d[1]
    with TemporaryDirectory() as temp:
        src, dst = Path(temp) / "原本 7項目", Path(temp) / "出力 2本"
        src.mkdir()
        original = {}
        for rec, name in enumerate(FILES):
            old = schema(d, version, rec, conflict)
            engine.check_schema(old)
            validator = engine(old)
            for record in records:
                if record[0]["N"] > 16:
                    continue
                data = project_fields(record[rec+1], old)
                data.update(zip(VERSION_KEYS, version))
                if not rec:
                    del data["validation_issues"]
                validator.validate(data)
                counts["old"] += 1
            original[name] = json.dumps(old).encode("utf-8-sig")
            (src / name).write_bytes(original[name])
        cmd = [sys.executable, "-B", "-S", str(ROOT / "schema/patch_ref.py"), str(src), str(dst)]
        result = subprocess.run(cmd, text=True, capture_output=True)
        assert all((src / k).read_bytes() == v for k, v in original.items())
        if conflict:
            if result.returncode == 0:
                counts["missed_cap"] += 1
                return
            assert result.returncode == 2 and not dst.exists() and "2nd" in result.stderr
            assert "maxProperties" in result.stderr and FILES[0] in result.stderr, result.stderr
            counts["blocked"] += 1
            return
        assert not result.returncode, result.stderr
        assert sorted(x.name for x in dst.iterdir()) == sorted(FILES)
        saved = {k: (dst / k).read_bytes() for k in FILES}
        assert subprocess.run(cmd, capture_output=True).returncode == 2
        assert saved == {k: (dst / k).read_bytes() for k in FILES}
        counts["pairs"] += 1
        for rec, name in enumerate(FILES):
            new = json.loads(saved[name])
            engine.check_schema(new)
            assert new[d[2]] == json.loads(original[name])[d[2]]
            validator = engine(new)
            for record in records:
                obj = project_fields(record[rec+1], new)
                error = next(validator.iter_errors(obj), None)
                if error:
                    counts["bad_" + error.validator] += 1
                    continue
                counts["recovery" if rec else record[0]["mode_status"]] += 1
                if not rec and obj["ai_role"] == "2nd":
                    assert not validator.is_valid(dict(obj, validation_issues=[{}, {}, {}]))
                    counts["max_issues"] += 1
                if record[0]["N"] <= 16:
                    continue
                for test in ("active_audit", "missing_source", "bad_rank"):
                    wrong = deepcopy(obj)
                    ref = next(h for h in wrong["horses"] if h["band"] == "REF")
                    if test == "active_audit":
                        ref["audit"] = True
                    elif test == "missing_source":
                        ref["evidence"][0]["source_refs"] = []
                    else:
                        ref[IDS] = ["e1"]
                    assert not validator.is_valid(wrong), test
                    counts[test] += 1


races = parse_cases((ROOT / "odds_15.json").read_bytes())
records = [packet(rid, odds, role, state) for (rid, odds), role, state in
           product(races.items(), ("1st", "2nd"), ("CONFIRMED", "PROVISIONAL", "UNRESOLVED"))]
result = subprocess.run([PHP, str(ROOT / "php/cross.php")], text=True, capture_output=True,
                        input="".join(json.dumps(r) + "\n" for r in records))
assert result.returncode == 0 and int(result.stdout) == len(records) == 90, result.stderr
print("保存単勝15レース・合成回答のPHP照合", len(records), "組")
counts = Counter()
for d, version, conflict in product(DIALECT_CASES, (R24, V62), (False, True)):
    run(d, version, conflict, records, counts)
print("複合条件の通常・復旧、既存出力の保護", dict(counts))
assert counts == dict(old=1872, blocked=6, pairs=6, CONFIRMED=180, PROVISIONAL=180, UNRESOLVED=180,
                      recovery=540, max_issues=270, active_audit=144, missing_source=144, bad_rank=144)
