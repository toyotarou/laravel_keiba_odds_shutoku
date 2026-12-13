"""通常・復旧の厳密移行。採点と出典、Tierと5系統、オブジェクト型の方針IDを照合。"""
from collections import Counter
from itertools import product
import json
import os
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit("python3 -B checks39/schema.py 展開先")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "checks35"))
from schema_extra import DIALECT_CASES, FILES, R24, V62, template, write_pair
from patch_ref import SUPPORTS, check_strict_state, reference_index


def pair(d, version, case, ok):
    normal, recovery = [template(d, version, rec) for rec in (False, True)]
    # 第24稿では主に通常側、6.2版では復旧側に同じ必須条件を置く。
    target = normal if version == R24 else recovery
    row = target["properties"]["horses"]["items"]["properties"]
    if case == "0点の出典":
        row["scores"]["properties"]["H2"] = {"const": 0}
        row["score_evidence"]["properties"]["H2"] = {"properties": {"source_refs": {"maxItems": 2 if ok else 0}}}
    elif case == "全項目完了":
        row["score_status"] = {"const": "complete"}
        row["score_evidence"]["properties"]["H1"] = {"properties": {"source_refs": {"items": ok}}}
    elif case == "Tierと適格":
        row["tier"]["const"] = "B" if ok else "C"
        row["eligibility"]["const"] = "ELIGIBLE"
    elif case == "Tierと根拠数":
        row["tier"]["const"] = "B" if ok else "A"
        row["evidence"]["maxItems"] = 1
    elif case == "5系統の支持数":
        row["eligibility"]["const"] = "ELIGIBLE"
        row["family_review"] = {"properties": {
            k: {"properties": {"status": {"const": "SUPPORTED" if ok and k == "ability" else "NO_SUPPORT"}}}
            for k in SUPPORTS}}
    elif case == "方針ID":
        # 片側だけ必須のキーも両側で照合する。選ばなければよい任意キーは残す。
        normal["properties"]["mode_policy_id"] = {"type": "object", "required": ["id"],
            "properties": {"id": {"type": "integer"}, "option": {"type": "integer"}}}
        recovery["properties"]["mode_policy_id"] = {"type": "object", "patternProperties": {
            "^id$": {"type": "number" if ok else "string"}, "^option$": {"type": "string"}}}
        recovery["required"].append("mode_policy_id")
    return normal, recovery


def sample():
    raw = subprocess.check_output([os.environ.get("CHECK_PHP", "php"), str(root / "checks38/regression.php"),
                                   str(root)], env=dict(os.environ, SAMPLE37_JSON="1"))
    return next((a, r) for tag, f, a, r in map(json.loads, raw.splitlines())
                if tag == "complete" and f["ai_role"] == "1st")


def run(d, version, case, ok, replies):
    with TemporaryDirectory() as folder:
        src, dst = (Path(folder)/name for name in ("before", "after"))
        src.mkdir()
        before = [json.dumps(x).encode() for x in pair(d, version, case, ok)]
        for name, content in zip(FILES, before):
            (src / name).write_bytes(content)
        try:
            write_pair(src, dst, require_full=True, strict=True)
        except ValueError as exc:
            assert not dst.exists()
            assert not ok, (d[0], version, case, exc)
            field = {"0点の出典": "score_evidence", "全項目完了": "score_evidence",
                     "方針ID": "mode_policy_id"}.get(case, "tier")
            assert field in str(exc), (case, exc)
            made = False
        else:
            made = True
            assert sorted(f.name for f in dst.iterdir()) == sorted(FILES)
            if ok:
                for filename, reply in zip(FILES, replies):
                    model = d[1](json.loads((dst / filename).read_bytes()))
                    data = dict(reply, mode_policy_id={"id": 39}) if case == "方針ID" else reply
                    err = next(model.iter_errors(data), None)
                    assert err is None, (case, filename, err.json_path, err.message[:120])
        assert before == [(src / name).read_bytes() for name in FILES]
        return made


def object_checks(d):
    # 構造を入れ子にしても必須の位置だけを照合する。文字列の空白制限は方針ID直下だけ。
    def obj(rule, required=True):
        return {"type": "object", "required": ["x"] if required else [], "properties": {"x": rule}}
    def array(rule):
        return {"type": "array", "items": rule, "minItems": 1}
    number, string = {"type": "number"}, {"type": "string"}
    tests = (
        (obj(number), obj(string), False), (obj(number, False), obj(string, False), True),
        (obj(number), {"propertyNames": {"const": "y"}}, False),
        (obj(number), {"additionalProperties": False}, False),
        (obj(number), {"additionalProperties": {"type": "integer"}}, True),
        (array(obj(number)), array(obj(string)), False),
        (obj(array(number)), obj(array({"type": "integer"})), True),
        (obj(array(number)), obj(array(string)), False),
        (obj({"const": ""}), obj(string), True),
        (obj(number), {"type": ["boolean", "object"], "additionalProperties": string}, False),
        (dict(obj(number), type=["object", "null"]), dict(obj(string), type=["object", "null"]), True),
        (obj({"enum": [1.0, True]}), obj({"const": 1}), True),
        (obj({"enum": [True]}), obj({"const": 1}), False),
    )
    for left, right, expected in tests:
        docs = [{"$schema": d[0], "properties": {"mode_policy_id": field}} for field in (left, right)]
        refs = {}
        for doc in docs:
            reference_index(doc, array_dialects=refs)
        try:
            check_strict_state(docs, {"mode_policy_id"}, refs, True, "1st")
        except ValueError as exc:
            assert "mode_policy_id" in str(exc)
            actual = False
        else:
            actual = True
        yield expected, actual


if __name__ == "__main__":
    cases = ("0点の出典", "全項目完了", "Tierと適格", "Tierと根拠数", "5系統の支持数", "方針ID")
    replies = sample()
    mismatches, results = Counter(), Counter()
    for d, version, case, ok in product(DIALECT_CASES, (R24, V62), cases, (True, False)):
        made = run(d, version, case, ok, replies)
        results[made] += 1
        if made != ok:
            mismatches[case] += 1
    additional = [pair for d in DIALECT_CASES for pair in object_checks(d)]
    wrong = sum(ok != actual for ok, actual in additional)
    print("厳密移行", sum(results.values()), "組、作成", results[True], "停止", results[False],
          "不一致", sum(mismatches.values()), dict(mismatches), flush=True)
    print("方針IDの内部条件", len(additional), "件、不一致", wrong)
    assert not mismatches and not wrong
