"""修正版7の移行試験。試験用の部分定義だけを一時フォルダに書き出して再読込する。"""
from collections import Counter
from copy import deepcopy
from itertools import product
import json
from pathlib import Path
from tempfile import TemporaryDirectory

from patch_ref import FILES, IDS, V62, V621, VERSION_KEYS, load, need, write_pair
from test_ref import DIALECT_CASES, response, sample


def fixture(name, dialect, rec):
    uri, engine, defs = dialect
    shared = name in ("prefix_ref", "combined")
    doc = sample(rec, shared, defs)
    doc["$schema"] = uri
    block = doc["properties"]["horses"]
    row = doc[defs]["horse"] if shared else block["items"]
    fields = row["properties"]
    then = row["allOf"][0]["then"]["properties"]
    basis = {"enum": ["SCORE", "EVIDENCE"]}
    if name in ("basis", "basis_used", "combined"):
        then["rank_basis"] = basis
    elif name == "basis_ref":
        doc[defs] = {"basis": basis}
        then["rank_basis"] = {"$ref": f"#/{defs}/basis"}
    elif name == "basis_custom":
        then["rank_basis"] = {"enum": ["SCORE"]}
    if name in ("contains", "contains_zero", "contains_used", "combined"):
        fields[IDS]["contains"] = {"type": "string"}
        if name == "contains_zero":
            fields[IDS]["minContains"] = 0
    if name in ("nullable", "combined"):
        fields["evidence"]["type"] = ["array", "null"]
    if name in ("relative", "absolute", "duplicate"):
        doc["$id"] = "https://test.invalid/main.json"
        block["$id"] = "parts/entry.json"
        # parts/entry.json を親の場所から解決すると parts/parts/entry.json。
        row["$id"] = {"relative": "parts/entry.json", "absolute": "https://test.invalid/parts/parts/entry.json",
                      "duplicate": "entry.json"}[name]
        row[defs] = {"band": fields["band"]}
        fields["band"] = {"$ref": f"#/{defs}/band"}
    if name.startswith("prefix") or name == "combined":
        block["prefixItems"] = [deepcopy(block["items"]), deepcopy(block["items"])]
        if name == "prefix_custom":
            block["prefixItems"][1]["properties"]["band"] = {"enum": ["A", "B"]}
    # 変更対象が別の検査欄から参照される場合、移行でそちらの意味を変えない。
    if name in ("basis_used", "contains_used", "prefix_used"):
        ref = {"basis_used": "items/allOf/0/then/properties/rank_basis",
               "contains_used": "items/properties/" + IDS,
               "prefix_used": "prefixItems/0/properties/band"}[name]
        doc["properties"]["other"] = {"$ref": "#/properties/horses/" + ref}
    engine.check_schema(doc)
    return doc


def packet(rec, size, first=False, tier="B", on=True):
    # 馬番と固定人気が一致する仮の1st混戦。馬行の並び替えは候補に影響しない。
    case = response(rec, on)
    rows = []
    for r in range(1, size + 1):
        band = "A" if r <= 6 else "B" if r <= 12 else "D" if r <= 16 else "REF"
        ref = band == "REF"
        row = response(rec, on, tier=tier, band=band)["horses"][0]
        if tier == "A":
            row["evidence"].append({"evidence_id": "f"})
        if not ref:
            row.update(rank_basis="SCORE", **{IDS: ["e"]})
            if not rec and on:
                chosen = r in (1, 2, 3, 7, 8, 9, 13)
                row["public_candidate"] = chosen
                row["nonselect_reason"] = None if chosen else {"code": "BAND_QUOTA"}
                if chosen:
                    case["public_candidates"].append(r)
        rows.append(row)
    case["horses"] = rows[16:] + rows[:16] if first else rows
    return case


def verify_output(validator, rec, label, totals):
    validator.validate(packet(rec, 16))
    for size, first, tier, on in product((17, 18), (False, True), ("A", "B"), (True,) if rec else (True, False)):
        case = packet(rec, size, first, tier, on)
        err = next(validator.iter_errors(case), None)
        if err is not None:
            raise AssertionError(f"正常な参考馬を拒否 {label} {size}頭 {first=} {tier=} {on=} {err.json_path} {err.message}")
        totals["normal"] += 1

    # 位置別の定義と通常の items のそれぞれで、順位用IDと好走根拠の両方を試す。
    for tier, position in (("A", 0), ("B", 2)):
        case = packet(rec, 17, True, tier)
        rows = case["horses"]
        rows[position], rows[0] = rows[0], rows[position]
        ref = rows[position]
        validator.validate(case)
        for field, wrong in (("rank_basis", "SCORE"), (IDS, ["e"]), ("evidence", None), ("evidence", [])):
            bad = {**ref, field: wrong}
            need(not validator.is_valid({**case, "horses": rows[:position] + [bad] + rows[position+1:]}),
                 f"不正なREFを受理 {label} {tier} {field}={wrong}")
            totals["negative"] += 1
        # 同じ位置の通常対象馬についても、2つの許可値とID下限の両方を確認する。
        rows[1], rows[position] = ref, dict(rows[1], rank_basis="EVIDENCE")
        eligible = rows[position]
        validator.validate(case)
        for field, wrong in (("rank_basis", "NOT_RANKED"), (IDS, []), (IDS, [1]), ("evidence", None)):
            bad = {**eligible, field: wrong}
            need(not validator.is_valid({**case, "horses": rows[:position] + [bad] + rows[position+1:]}),
                 f"不正な適格馬を受理 {label} {tier} {field}={wrong}")
            totals["negative"] += 1
    for tier, status in (("C", "NO_EVIDENCE"), ("UNVERIFIED", "UNVERIFIED")):
        for band in ("REF", "D"):
            unranked = response(rec, tier=tier, eligibility=status, band=band, evidence=[])
            if not rec and band != "REF":
                unranked["horses"][0]["nonselect_reason"] = {"code": status}
            validator.validate(unranked)
            totals["unranked"] += 1


def run_pair(dialect, rec, name, stop, totals):
    uri, engine, defs = dialect
    filename = FILES[int(rec)]
    label = f"{name} {uri} {filename}"
    with TemporaryDirectory() as temp:
        src, out = Path(temp) / "input", Path(temp) / "output"
        src.mkdir()
        for idx, file in enumerate(FILES):
            doc = fixture(name if bool(idx) == rec else "baseline", dialect, bool(idx))
            (src / file).write_text(json.dumps(doc, ensure_ascii=False), encoding="utf-8")
        before = {f: (src / f).read_bytes() for f in FILES}
        original = load(src / filename)
        if not stop:
            old_case = packet(rec, 16)
            old_case.update(zip(VERSION_KEYS, V62))
            old_case.pop("validation_issues", None)
            engine(original).validate(old_case)
        try:
            write_pair(src, out)
        except ValueError as exc:
            if not stop:
                raise AssertionError(f"正常な移行が停止 {label} {exc}") from exc
            need(filename in str(exc) and not out.exists(), f"異常の診断または出力が不正 {label}")
            totals["stopped"] += 1
        else:
            need(not stop, f"止めるべき移行を許可 {label}")
            outputs = {f: load(out / f) for f in FILES}
            for item in outputs.values():
                need(tuple(item["properties"][k]["const"] for k in VERSION_KEYS) == V621,
                     f"出力ペアの版が不一致 {label}")
            saved = outputs[filename]
            engine.check_schema(saved)
            need(saved.get(defs) == original.get(defs), f"共有定義が変更された {label}")
            verify_output(engine(saved), rec, label, totals)
            totals["migrated"] += 1
        need(before == {f: (src / f).read_bytes() for f in FILES}, f"入力を書き換えた {label}")


def check():
    totals = Counter()
    for index, dialect in enumerate(DIALECT_CASES):
        need(dialect[1] is not None, "修正版7の適合試験には jsonschema 4系が必要です")
        good = ["baseline", "basis", "basis_ref", "contains", "relative", "absolute", "nullable"]
        bad = ["basis_custom", "basis_used", "contains_used", "duplicate"]
        if index > 0:
            good.append("contains_zero")
        if index == 2:
            good += ["prefix_ref", "prefix_inline", "combined"]
            bad += ["prefix_custom", "prefix_used"]
        for rec in (False, True):
            for name in good + bad:
                run_pair(dialect, rec, name, name in bad, totals)
    need(totals == {"migrated": 52, "stopped": 28, "normal": 624, "negative": 832, "unranked": 208},
         f"修正版7の試験件数不一致 {totals}")
    print("移行52構成で17・18頭の正常応答624件と根拠なし・未確認208件を受理。不整合832件を拒否。")
    print("独自制約・別欄への波及・識別子重複の28構成で出力前に停止。両原本は不変。")


if __name__ == "__main__":
    check()
