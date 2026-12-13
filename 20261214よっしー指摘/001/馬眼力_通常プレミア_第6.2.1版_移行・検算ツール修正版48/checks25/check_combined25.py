"""python3 -B checks25/check_combined25.py 展開先
共通の列挙、根拠とIDの参照、監査条件を一つの旧設定に重ねて変換し、両ファイルを読み戻す。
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
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "schema"))
from test_ref import DIALECT_CASES
from test_migration11 import source, answer
from patch_ref import FILES, VERSION_KEYS, R24, V62, IDS


def fields(**kw):
    return {"properties": kw}


def make(d, version, rec, outside, conflict):
    doc = source(d, rec, "base")
    defs = d[2]

    def link(name):
        return {"$ref": f"#/{defs}/{name}"}

    p = doc["properties"]
    for key, value in zip(VERSION_KEYS, version):
        p[key]["const"] = value
    doc[defs] = {
        "id": {"allOf": [{"type": ["string"]}, {"minLength": 1}]},
        "ev": {"type": "object", "required": ["evidence_id"],
               **fields(evidence_id=link("id")), "additionalProperties": False},
        "strict": {"not": {"maxItems": 1}},
    }
    row = p["horses"]["items"]
    row["properties"]["audit"] = {"type": "boolean"}
    row["properties"]["rank_basis"]["type"] = "string"
    selector = {"required": ["audit"], **fields(rank_basis={"type": "string"}),
                "patternProperties": {"^audit$": {"const": True}}}
    regular = {"if": fields(eligibility={"const": "ELIGIBLE"}, evidence={"contains": link("ev")}),
               "then": fields(**{IDS: {"minItems": 1}})}
    strict = {"patternProperties": {"^" + IDS + "$": link("strict")}}
    row["allOf"].append({"if": selector, "then": strict, "else": regular} if not outside
                         else {"if": {"not": selector}, "then": regular, "else": strict})
    top = doc.setdefault("allOf", []) if outside or not rec else None
    if outside:
        top.append(fields(horses={"items": fields(evidence={"items": link("ev")})}))
    else:
        row["properties"]["evidence"]["items"] = link("ev")
    if not rec:
        states = ["CONFIRMED", "PROVISIONAL", "UNRESOLVED"]
        doc[defs]["status"] = {"type": "string", "enum": states}
        p["mode_status"] = link("status")
        cond = fields(ai_role={"const": "2nd"}, mode_status={"enum": states[::-1]})
        rule = {"maxProperties": 22 if conflict else 23,
                **fields(prompt_version={"maxLength": 57},
                         validation_issues={"minItems": 1, "maxItems": 2})}
        top.append({"if": cond, "then": rule})
    return doc


def paths(rec):
    return product(("1st", "2nd"), ("full",) if rec else ("full", "stop"))


def test(d, version, outside, conflict, counts):
    _, engine, defs = d
    with TemporaryDirectory() as td:
        src, dst = Path(td) / "変換前 原本", Path(td) / "確認用 出力"
        src.mkdir()
        original = {}
        for rec, name in enumerate(FILES):
            doc = make(d, version, rec, outside, conflict)
            engine.check_schema(doc)
            before = engine(doc)
            for role, state in paths(rec):
                old = answer(rec, 16, role, state)
                old.update(zip(VERSION_KEYS, version))
                if not rec:
                    del old["validation_issues"]
                before.validate(old)
                counts["old"] += 1
            original[name] = json.dumps(doc).encode("utf-8-sig")
            (src / name).write_bytes(original[name])
        cmd = [sys.executable, "-B", "-S", str(root / "schema/patch_ref.py"), str(src), str(dst)]
        proc = subprocess.run(cmd, capture_output=True, encoding="utf-8")
        assert all((src / k).read_bytes() == v for k, v in original.items())
        if conflict:
            assert proc.returncode == 2 and not dst.exists(), proc
            assert "maxProperties" in proc.stderr and "2nd" in proc.stderr, proc.stderr
            counts["blocked"] += 1
            return
        assert proc.returncode == 0, proc.stderr
        assert sorted(x.name for x in dst.iterdir()) == sorted(FILES)
        written = {k: (dst / k).read_bytes() for k in original}
        assert subprocess.run(cmd, capture_output=True).returncode == 2
        assert all((dst / k).read_bytes() == v for k, v in written.items())
        counts["pair"] += 1
        for rec, name in enumerate(FILES):
            new = json.loads(written[name])
            engine.check_schema(new)
            assert new[defs] == json.loads(original[name])[defs]
            check = engine(new)
            for role, state in paths(rec):
                for n in (16, 17, 18):
                    data = answer(rec, n, role, state)
                    check.validate(data)
                    counts["recovery" if rec else state] += 1
                    if not rec:
                        large = dict(data, validation_issues=[{}, {}, {}])
                        assert check.is_valid(large) == (role == "1st")
                        counts["limits"] += 1
                    if n == 16:
                        continue
                    for row in data["horses"][16:]:
                        assert row["band"] == "REF" and row[IDS] == [] and row["evidence"]
                        row["audit"] = False
                    check.validate(data)
                    counts["off"] += 1
                    for key, change in (("on", {"audit": True}), ("ref_ids", {IDS: ["e"]}),
                                        ("short_id", {"evidence": [{"evidence_id": ""}]}),
                                        ("extra", {"evidence": [{"evidence_id": "e", "extra": 1}]}),
                                        ("missing_id", {"evidence": [{}]}), ("ranked", {IDS: []})):
                        wrong = deepcopy(data)
                        index = 0 if key == "ranked" else -1
                        wrong["horses"][index].update(change)
                        error = next(check.iter_errors(wrong), None)
                        assert error is not None, (d[0], name, key, role, state, n)
                        if key == "on":
                            assert error.validator == "not" and error.json_path.endswith("." + IDS)
                        counts[key] += 1
        assert set(Path(td).iterdir()) == {src, dst}


counts = Counter()
for args in product(DIALECT_CASES, (R24, V62), (False, True), (False, True)):
    test(*args, counts)
print("単一の旧設定内の複合条件とファイル保護", dict(counts))
assert counts == dict(old=144, pair=12, blocked=12, full=72, stop=72, recovery=72, limits=144,
                      off=144, on=144, ref_ids=144, short_id=144, extra=144, missing_id=144, ranked=144)
