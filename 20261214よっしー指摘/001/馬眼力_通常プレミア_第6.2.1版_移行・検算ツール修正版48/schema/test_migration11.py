"""修正版11。移行元の受理、ペア書出し、移行後の正常・異常応答、停止時の両原本を照合する。"""
from collections import Counter
from itertools import product

from patch_ref import IDS, NORMAL_KEYS, PREVIOUS, V62, VERSION_KEYS, need
from test_migration7 import packet
from test_migration10 import run_pair
from test_ref import DIALECT_CASES, sample

# 旧設定では、空・0・null を表すときに欄自体を省略できたとする。
OPTIONAL = {
    "shortfalls": {"minItems": 1, "items": {"type": "object"}},
    "public_candidates": {"minItems": 1, "items": {"type": "integer"}},
    "quota": {"type": "object"},
    "role_quota": {"type": "object"},
    "role_cap": {"type": "integer", "minimum": 1, "maximum": 7},
    "allocation_mode": {"type": "string"},
}
COMMON = ("version", "band", "ids", "basis", "eligible", "combined")
STOP = ("dependency", "schema_dependency", "external", "external_dependency")


def source(dialect, rec, kind):
    uri, _, defs = dialect
    doc = sample(rec)
    doc["$schema"] = uri
    doc["$id"] = "https://example.invalid/input.json"
    fields = doc["properties"]
    row = fields["horses"]["items"]
    combined = kind == "combined"
    if combined or kind == "version":
        doc["patternProperties"] = {"_version$": {"maxLength": 57}}
    for name, key, rule in (("band", "band", {"maxLength": 1}), ("ids", IDS, {"minItems": 1}),
                            ("basis", "rank_basis", {"maxLength": 8})):
        if combined or kind == name:
            row["allOf"].append({"properties": {key: rule}})
    if combined or kind == "eligible":
        when = {"properties": {"eligibility": {"const": "ELIGIBLE"}}}
        if not combined:
            when["required"] = ["eligibility"]
        row["allOf"].append({"if": when, "then": {"properties": {IDS: {"minItems": 1}}}})
    if not rec:
        for key in NORMAL_KEYS:
            fields.setdefault(key, {})
        doc["required"] = [key for key in NORMAL_KEYS if key != "validation_issues"]
        doc["additionalProperties"] = False
        if kind in ("version", "eligible"):
            # 旧版から全23項目が必須で、不足0・診断0も正当に受理していた例。
            fields["validation_issues"]["minItems"] = 0
            doc["required"].append("validation_issues")
            doc["minProperties"] = doc["maxProperties"] = 23
        for key, rule in OPTIONAL.items():
            if combined or kind == key:
                fields[key].update(rule)
                doc["required"].remove(key)
        if combined or kind == "issues":
            doc["allOf"] = [{"properties": {"validation_issues": {"minItems": 1}}}]
        if combined or kind == "reason":
            branch = row["properties"]["nonselect_reason"]["anyOf"][1]
            branch["patternProperties"] = {"^code$": {"enum": sorted(PREVIOUS)}}
    via_schema = "dependencies" if defs == "definitions" else "dependentSchemas"
    if kind in ("dependency", "schema_dependency"):
        fields["validation_summary"] = {"type": "string"}
        extra = ["validation_summary"]
        if kind == "dependency":
            key = "dependencies" if defs == "definitions" else "dependentRequired"
            doc[key] = {"validation_issues": extra}
        else:
            doc[defs] = {"more": {"required": extra}}
            doc[via_schema] = {"validation_issues": {"allOf": [{"$ref": f"#/{defs}/more"}]}}
    elif kind == "external":
        doc["allOf"] = [{"$ref": "cap.json"}]
    elif kind == "external_dependency":
        doc[via_schema] = {"selection_enabled": {"$ref": "cap.json"}}
    return doc


def answer(rec, n, role, state):
    """馬行・復旧は同梱の部分定義に合わせる。通常の最上位は両役とも全23項目。"""
    on = state != "stop"
    data = packet(rec, n, tier="A" if role == "1st" else "B", on=on)
    ranks = {"A": list(range(1, 7)), "B": list(range(7, 13)), "D": list(range(13, 17))}
    if rec:
        data["base_ranks"] = ranks
        return data
    quota = dict(A=3, B=3, D=1)
    own = dict(quota, A=3 if role == "1st" else 1)
    if state == "empty":
        ranks = {key: [] for key in ranks}
    elif state == "short":
        ranks["D"] = []
    picks = [h for b in ranks for h in ranks[b][:own[b]]] if on else []
    for i, row in enumerate(data["horses"], 1):
        b = row["band"]
        if b == "REF":
            continue
        if not ranks[b]:
            row.update(tier="C", eligibility="NO_EVIDENCE", evidence=[], rank_basis="NOT_RANKED", **{IDS: []})
        row["public_candidate"] = i in picks
        reason = "SELECTION_DISABLED" if not on else ("BAND_QUOTA" if ranks[b] else "NO_EVIDENCE")
        row["nonselect_reason"] = None if i in picks else {"code": reason}
    data.update(ai_role=role, race_id="TEST", snapshot_hash="0"*64, mode="MIXED" if on else "UNKNOWN",
                mode_status="CONFIRMED" if on else "UNRESOLVED", allocation_mode="MIXED" if on else None,
                mode_policy_id="test", target_count=7, role_cap=sum(own.values()) if on else 0,
                quota=quota if on else None, role_quota=own if on else None, learning_stage="COLLECT_ONLY",
                band_ranks=ranks, evidence_band_ranks=ranks, selection_ranks=ranks, public_candidates=picks,
                shortfalls=[dict(band=b, requested=own[b], eligible=0, missing=own[b], reason="適格馬なし")
                            for b in ranks if on and not ranks[b]])
    if state == "short":
        data["validation_issues"] = [dict(horse_no=None, field=None, code="TEST", severity="INFO", reason="試験")]
    need(len(data) == 23 and set(data) == set(NORMAL_KEYS), "通常回答が23項目ではありません")
    return data


def check_one(dialect, rec, kind, totals):
    doc = source(dialect, rec, kind)
    stop = kind in STOP

    def verify(validator, old):
        if old:
            # 外部上限はメモリ内で代用。実際の移行元は参照のままとし、通信は行わない。
            if kind.startswith("external"):
                cap = 4 if rec else 22
                local = {**doc, "allOf": [{"maxProperties": cap}]}
                if kind == "external_dependency":
                    local.pop("dependencies" if dialect[2] == "definitions" else "dependentSchemas")
                validator = dialect[1](local)
            data = answer(rec, 16, "1st", "full")
            data.update(zip(VERSION_KEYS, V62))
            if not rec:
                for key in ("shortfalls", "validation_issues"):
                    if key not in doc["required"]:
                        del data[key]
            validator.validate(data)
            if kind in ("dependency", "schema_dependency"):
                validator.validate(dict(data, validation_issues=[{}], validation_summary="test"))
            return

        def reject(value, field):
            need(not validator.is_valid(value), f"{kind} で不正な {field} を許可しました")
            totals["bad"] += 1

        states = ("full",) if rec else ("full", "short", "empty", "stop")
        for n, role, state in product((16, 17, 18), ("1st", "2nd"), states):
            data = answer(rec, n, role, state)
            error = next(validator.iter_errors(data), None)
            if error is not None:
                raise AssertionError(f"{kind} {n}頭 {role} {state} {error.json_path} {error.message[:150]}")
            totals["recovery" if rec else "normal"] += 1
        data = answer(rec, 18, "1st", "full")
        rows = data["horses"]
        for i, key, bad in ((0, IDS, []), (16, IDS, ["e"]), (16, "evidence", []),
                            (16, "rank_basis", "SCORE"), (16, "band", "REFX")):
            changed = rows.copy()
            changed[i] = {**rows[i], key: bad}
            reject(dict(data, horses=changed), key)
        reject(dict(data, prompt_version=V62[1]), "prompt_version")
        if rec:
            if kind in ("version", "combined"):
                validator.validate(dict(data, other_version="x"*57))
                reject(dict(data, other_version="x"*58), "other_version")
            return
        need(set(validator.schema["required"]) == set(NORMAL_KEYS), "通常の必須欄が23項目と異なります")
        for key in (*OPTIONAL, "validation_issues"):
            reject({k: v for k, v in data.items() if k != key}, key)
        reject(dict(data, validation_issues=[None]), "validation_issues")
        if kind == "combined":
            for key, value in (("quota", None), ("role_quota", None), ("role_cap", 0), ("role_cap", 8),
                               ("allocation_mode", None), ("shortfalls", [1]), ("public_candidates", ["1"])):
                reject({**data, key: value}, key)
            stopped = answer(False, 17, "1st", "stop")
            for key, value in (("public_candidates", [1]), ("shortfalls", [{}])):
                reject({**stopped, key: value}, key)

    run_pair(dialect, rec, doc, verify, stop, kind)
    totals["stop" if stop else "written"] += 1


def check():
    totals = Counter()
    for dialect in DIALECT_CASES:
        for rec in (False, True):
            extra = ("external",) if rec else (*OPTIONAL, "issues", "reason", *STOP)
            for kind in (*COMMON, *extra):
                check_one(dialect, rec, kind, totals)
    need(totals == dict(written=60, stop=15, normal=1008, recovery=108, bad=729),
         f"修正版11の試験件数が不一致 {totals}")
    print("修正版11　3規格・60構成で16～18頭の通常1,008件と復旧108件を受理、不正729件を拒否。")
    print("追加必須欄と外部参照の15構成はペア出力前に停止。移行元2ファイルは全構成で不変。")


if __name__ == "__main__":
    check()
