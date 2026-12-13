"""REF、版ID、診断欄、旧定義の移行を試す。試験用の部分定義を本番に使わない。"""
import json
import tempfile
from copy import deepcopy
from decimal import Decimal
from itertools import product
from pathlib import Path
from patch_ref import (patch, FILES, IDS, PREVIOUS, REFERENCE, SCORES, need, write_pair, load,
                       R24, V62, V621, VERSION_KEYS, read_version)

try:
    from jsonschema import Draft7Validator, Draft201909Validator, Draft202012Validator as Validator
except ImportError:
    Draft7Validator = Draft201909Validator = Validator = None


DRAFT7 = "http://json-schema.org/draft-07/schema"
# 移行側の許可リストと独立に、検査器と正規の識別子を対応付ける。
DIALECT_CASES = (
    (DRAFT7 + "#", Draft7Validator, "definitions"),
    ("https://json-schema.org/draft/2019-09/schema", Draft201909Validator, "$defs"),
    ("https://json-schema.org/draft/2020-12/schema", Validator, "$defs"),
)


def sample(recovery, local=False, defs="$defs"):
    stats = {"type": "object", "properties": {k: {} for k in sorted(SCORES)}, "required": sorted(SCORES)}
    fields = {
        "band": {"enum": ["A", "B", "D"]}, "tier": {"enum": ["A", "B", "C", "UNVERIFIED"]},
        "eligibility": {"enum": ["ELIGIBLE", "NO_EVIDENCE", "UNVERIFIED"]},
        "evidence": {"type": "array"}, IDS: {"type": "array", "items": {"type": "string"}},
        "rank_basis": {"enum": ["SCORE", "EVIDENCE", "NOT_RANKED"]},
        "scores": stats, "score_evidence": deepcopy(stats),
    }
    root = {"schema_version": {"const": V62[0]}, "prompt_version": {"const": V62[1]}}
    if recovery:
        root["base_ranks"] = {"type": "object"}
    else:
        root.update(selection_enabled={"type": "boolean"}, yellow_reviews={"type": "object"},
                    public_candidates={"type": "array"}, shortfalls={"type": "array"})
        fields.update(public_candidate={"type": "boolean"}, nonselect_reason={"anyOf": [
            {"type": "null"}, {"type": "object", "required": ["code"],
                               "properties": {"code": {"enum": sorted(PREVIOUS)}}}]})
    row = {"type": "object", "additionalProperties": False, "properties": fields, "required": list(fields),
           "allOf": [{"if": {"properties": {"tier": {"enum": ["A", "B"]}}},
                      "then": {"properties": {"eligibility": {"const": "ELIGIBLE"},
                                              "evidence": {"minItems": 1}, IDS: {"minItems": 1}}}}]}
    root["horses"] = {"type": "array", "items": row}
    result = {"$schema": "https://json-schema.org/draft/2020-12/schema", "$id": "urn:test:original",
              "type": "object",
              "properties": root, "required": list(root)}
    if not recovery:
        root["validation_issues"] = {"type": "array", "minItems": 1, "items": {"type": "object"}}
    if local:
        result[defs] = {"horse": row, "band": fields["band"]}
        fields["band"] = {"$ref": f"#/{defs}/band"}
        root["horses"]["items"] = {"$ref": f"#/{defs}/horse"}
    return result


def response(recovery, enabled=True, **changes):
    raw = {k: 0 for k in sorted(SCORES)}
    horse = {"band": "REF", "tier": "A", "eligibility": "ELIGIBLE",
             "scores": raw, "score_evidence": raw, "evidence": [{"evidence_id": "e"}],
             "rank_basis": "NOT_RANKED", IDS: []}
    case = {"horses": [horse], "schema_version": V621[0], "prompt_version": V621[1]}
    if recovery:
        case["base_ranks"] = {}
    else:
        case.update(selection_enabled=enabled, public_candidates=[], shortfalls=[], yellow_reviews={},
                    validation_issues=[])
        horse.update(public_candidate=False, nonselect_reason={"code": REFERENCE if enabled else "SELECTION_DISABLED"})
    horse.update(changes)
    return case


def expect_rejection(fn):
    try:
        fn()
    except ValueError:
        return
    raise AssertionError("異常なスキーマまたは出力先を拒否しませんでした")


def check_migrations():
    """元の所属をほかで共用していても、変換後の馬行だけでREFを受理する。"""
    def check_limit(field, extra, limit):
        need(extra in field["enum"] and not set(limit).intersection(field), f"{extra} の制約が未更新")
        if limit:
            branches = field.get("anyOf", [])
            need({"const": extra} in branches and limit in branches, f"{extra} の例外か旧制約が不正")

    def reason_code(fields):
        return fields["nonselect_reason"]["anyOf"][1]["properties"]["code"]

    dialects = DIALECT_CASES + ((DRAFT7, Draft7Validator, "definitions"),)
    size, pattern = {"maxLength": 1}, {"pattern": "^[ABD]$"}
    old_codes = {"pattern": "^(" + "|".join(sorted(PREVIOUS)) + ")$"}
    total = invalid = 0
    for recovery in (False, True):
        for suffix in ("#fragment", "##"):
            bad = sample(recovery)
            bad["$schema"] = DRAFT7 + suffix
            expect_rejection(lambda: patch(bad, recovery))
            invalid += 1
        for (uri, engine, defs), local, limit in product(dialects, (False, True),
                                                        ({}, size, pattern, size | pattern)):
            base = sample(recovery, local, defs)
            base["$schema"] = uri
            row = base[defs]["horse"] if local else base["properties"]["horses"]["items"]
            if local:
                band = base[defs]["band"]
                base["properties"]["quota_band"] = {"$ref": f"#/{defs}/band"}
            else:
                band = row["properties"]["band"]
            band.update(type="string", **limit)
            if not recovery:
                reason_code(row["properties"]).update(old_codes)
            original = deepcopy(base)
            new = patch(base, recovery)
            label = f"{uri} recovery={recovery} local={local} {limit}"
            need(base == original and new["$schema"] == uri, f"原本か方言が変化 {label}")
            if local:
                need(new[defs] == original[defs], f"共有定義が変化 {label}")
            fields = new["properties"]["horses"]["items"]["properties"]
            check_limit(fields["band"], "REF", limit)
            if not recovery:
                check_limit(reason_code(fields), REFERENCE, old_codes)
            total += 1
            if engine is None:
                continue
            engine.check_schema(new)
            validator = engine(new)
            good = response(recovery)
            need(validator.is_valid(good), f"正常なREFを拒否 {label}")
            need(not validator.is_valid(response(recovery, **{IDS: ["e"]})), f"REFの順位IDを許可 {label}")
            if local:
                for b in ("D", "REF"):
                    need(validator.is_valid(dict(good, quota_band=b)) == (b == "D"), f"共有元の誤判定 {label}")
            other = {} if recovery else {"nonselect_reason": {"code": "BAND_QUOTA"}}
            for b in ("A", "B", "D", "C", "REFX"):
                row = response(recovery, band=b, rank_basis="SCORE", **{IDS: ["e"]}, **other)
                need(validator.is_valid(row) == (b in ("A", "B", "D")), f"所属 {b} を誤判定 {label}")
    detail = "構造・適合" if Validator else "構造のみ"
    print(f"3方言・旧所属制約の移行試験 {total} 条件（{detail}）、不正な識別子 {invalid} 条件の拒否に合格。")


def check_unknown_dialects():
    """末尾の / と /# を既知の識別子に正規化しない。"""
    slash = https = 0
    for (uri, _, _), suffix, recovery in product(DIALECT_CASES, ("/", "/#"), (False, True)):
        bad = sample(recovery)
        bad["$schema"] = uri.removesuffix("#") + suffix
        expect_rejection(lambda: patch(bad, recovery))
        slash += 1
    for suffix, recovery in product(("", "#"), (False, True)):
        bad = sample(recovery)
        bad["$schema"] = "https://json-schema.org/draft-07/schema" + suffix
        expect_rejection(lambda: patch(bad, recovery))
        https += 1
    need((slash, https) == (12, 4), "未登録識別子の試験数が不正")
    print(f"未登録の末尾 /・/# {slash} 件、Draft 7 の未登録の https 表記 {https} 件の拒否に合格。")


def check_tier_fields():
    """許可項目一覧の位置と、馬行の旧定義の重複を変えて移行する。"""
    def example(recovery, band, wrong_id=False):
        ref = band == "REF"
        changes = dict(band=band, tier="B", rank_basis="NOT_RANKED" if ref else "SCORE")
        changes[IDS] = [] if ref else ["e"]
        if wrong_id:
            changes[IDS] = ["e"] if ref else []
        if not recovery and not ref:
            changes["nonselect_reason"] = {"code": "BAND_QUOTA"}
        return response(recovery, **changes)

    for restriction, expected in ((None, 48), ("additionalProperties", 48), ("unevaluatedProperties", 32),
                                  ("ifと同階層の制限", 32), ("旧定義の重複", 48)):
        # Draft 7 に unevaluatedProperties はない。
        dialects = DIALECT_CASES[1:] if restriction in ("unevaluatedProperties", "ifと同階層の制限") else DIALECT_CASES
        configs = accepted = rejected = 0
        for (uri, engine, defs), local in product(dialects, (False, True)):
            with tempfile.TemporaryDirectory() as tmp:
                source, target = Path(tmp), Path(tmp) / "out"
                for i, name in enumerate(FILES):
                    doc = sample(bool(i), local, defs)
                    doc["$schema"] = uri
                    row = doc[defs]["horse"] if local else doc["properties"]["horses"]["items"]
                    if restriction:
                        rule = row["allOf"][0]
                        then = rule["then"]
                        for key in row["properties"]:
                            then["properties"].setdefault(key, {})
                        if restriction == "ifと同階層の制限":
                            rule["unevaluatedProperties"] = False
                            rule["else"] = {"properties": {key: {} for key in row["properties"]}}
                        elif restriction == "旧定義の重複":
                            then["additionalProperties"] = False
                            fields = row["properties"]
                            (doc[defs]["band"] if local else fields["band"]).update(maxLength=1)
                            then["properties"]["band"] = deepcopy(fields["band"])
                            if not i:
                                nr = fields["nonselect_reason"]
                                nr["anyOf"][1]["properties"]["code"]["pattern"] = "^(" + "|".join(sorted(PREVIOUS)) + ")$"
                                if local:
                                    doc[defs]["reason"] = nr
                                    fields["nonselect_reason"] = {"$ref": f"#/{defs}/reason"}
                                then["properties"]["nonselect_reason"] = deepcopy(fields["nonselect_reason"])
                        else:
                            then[restriction] = False
                    if engine is not None:
                        engine.check_schema(doc)
                        old = engine(doc)
                        for band in ("A", "B", "D"):
                            before = example(bool(i), band)
                            before.update(zip(VERSION_KEYS, V62))
                            if not i:
                                before["validation_issues"] = [{}]
                            need(old.is_valid(before), f"旧設定の正常例が不正 {name} {band}")
                    (source / name).write_text(json.dumps(doc), encoding="utf-8")
                write_pair(source, target)
                for i, name in enumerate(FILES):
                    new = load(target / name)
                    label = f"{uri} {name} local={local} {restriction}"
                    need(new["$schema"] == uri, f"識別子が変化 {label}")
                    if local:
                        need(new[defs] == load(source / name)[defs], f"共有定義が変化 {label}")
                    item = new["properties"]["horses"]["items"]
                    rule = item["allOf"][0]
                    then = rule["then"]
                    need(then["properties"].get(IDS) == {}, f"順位IDの項目名が欠落 {label}")
                    if restriction == "ifと同階層の制限":
                        need(rule.get("unevaluatedProperties") is False, f"ifと同階層の制限が欠落 {label}")
                    elif restriction == "旧定義の重複":
                        need(then.get("additionalProperties") is False, f"追加項目制限が欠落 {label}")
                        for field in (("band",) if i else ("band", "nonselect_reason")):
                            need(then["properties"][field] == item["properties"][field], f"重複定義の不一致 {label}")
                    elif restriction:
                        need(then.get(restriction) is False, f"旧制約が欠落 {label}")
                    configs += 1
                    if engine is None:
                        continue
                    engine.check_schema(new)
                    validator = engine(new)
                    for band in ("A", "B", "D", "REF"):
                        need(validator.is_valid(example(bool(i), band)), f"正常例を拒否 {label} {band}")
                        accepted += 1
                        need(not validator.is_valid(example(bool(i), band, True)),
                             f"不正な順位IDを受理 {label} {band}")
                        rejected += 1
        need(configs * 4 == expected, "Tier 条件の構成数が不正")
        detail = "構造のみ、回答の適合試験は未実施"
        if Validator is not None:
            need(accepted == rejected == expected, "Tier 条件の試験数が不正")
            detail = f"正常例 {accepted} 件を受理、不正な順位ID {rejected} 件を拒否"
        print(f"Tier A/B の移行（{restriction or '追加制限なし'}）　{configs} 構成合格（{detail}）。")

    for field, constraint in (("band", {"enum": ["A", "B"]}),
                              ("nonselect_reason", {"not": {"type": "null"}})):
        conflict = sample(False)
        conflict["properties"]["horses"]["items"]["allOf"][0]["then"]["properties"][field] = constraint
        expect_rejection(lambda: patch(conflict))
    print("Tier A/B に独自制約がある2例の自動変換を停止。")


def check_tier_references():
    """同じ制約を本体とTier条件で別の書き方にしても、共有元を変えずに移行する。"""
    passed = stopped = 0
    for (uri, engine, defs), recovery in product(DIALECT_CASES, (False, True)):
        ref = {"$ref": f"#/{defs}/shared"}
        cases = ["空定義", "true", "循環", "任意欄依存"]
        if not recovery:
            cases += ["条件のcode", "本体のcode", "条件の分岐", "本体の分岐", "異なるcode"]
        for case in cases:
            doc = sample(recovery)
            doc["$schema"] = uri
            row = doc["properties"]["horses"]["items"]
            rule = row["allOf"][0]
            rule["if"]["required"] = ["tier"]
            fields, then = row["properties"], rule["then"]["properties"]
            if case == "任意欄依存":
                fields["reviewed"] = {"type": "boolean"}
                rule["if"]["required"].append("reviewed")
            elif case in ("空定義", "true", "循環"):
                doc[defs] = {"shared": {"空定義": {}, "true": True, "循環": ref}[case]}
                then["band"] = deepcopy(ref)
            else:
                nr = "nonselect_reason"
                pattern = "^(" + "|".join(sorted(PREVIOUS)) + ")$"
                fields[nr]["anyOf"][1]["properties"]["code"]["pattern"] = pattern
                then[nr] = deepcopy(fields[nr])
                branches = (fields if case.startswith("本体") else then)[nr]["anyOf"]
                if case.endswith("分岐"):
                    doc[defs] = {"shared": branches[1]}
                    branches[1] = deepcopy(ref)
                else:
                    values = branches[1]["properties"]
                    doc[defs] = {"shared": values["code"]}
                    values["code"] = deepcopy(ref)
                    if case == "異なるcode":
                        doc[defs]["shared"]["enum"].remove("BAND_QUOTA")
            if case in ("循環", "任意欄依存", "異なるcode"):
                expect_rejection(lambda: patch(doc, recovery))
                stopped += 1
                continue
            label = f"{uri} 復旧={recovery} {case}"
            original = deepcopy(doc)
            new = patch(doc, recovery)
            need(doc == original and new[defs] == original[defs], f"原本か共有元が変化 {label}")
            item = new["properties"]["horses"]["items"]
            need("REF" in item["properties"]["band"]["enum"], f"REF未追加 {label}")
            if case.endswith(("code", "分岐")):
                for target in (item["properties"], item["allOf"][0]["then"]["properties"]):
                    code = target[nr]["anyOf"][1]["properties"]["code"]
                    need(REFERENCE in code["enum"] and {"pattern": pattern} in code["anyOf"],
                         f"非選出理由の移行か旧制約の保持に失敗 {label}")
            passed += 1
            if engine is None:
                continue
            engine.check_schema(new)
            validator = engine(new)
            other = {} if recovery else {"nonselect_reason": {"code": "BAND_QUOTA"}}
            normal = response(recovery, band="D", rank_basis="SCORE", **{IDS: ["e"]}, **other)
            need(validator.is_valid(normal) and validator.is_valid(response(recovery)), f"正常例を拒否 {label}")
            need(not validator.is_valid(response(recovery, **{IDS: ["e"]})), f"REFの順位IDを許可 {label}")
    need((passed, stopped) == (24, 15), "参照試験の構成数が不正")
    detail = "構造・適合" if Validator else "構造のみ、回答の適合試験は未実施"
    print(f"Tier A/Bの参照移行 {passed} 構成合格（{detail}）。循環・任意欄依存・制約差 {stopped} 構成で停止。")


def check_scoped_and_tier_refs():
    """同じ名前の定義を区別し、Tier の4項目を参照に置き換えても移行できることを確認する。"""
    scope = "馬行の$id"
    changed = {"tier": {"enum": ["A", "B", "C"]}, "eligibility": {"const": "NO_EVIDENCE"},
               "evidence": {"minItems": 2}, IDS: {"minItems": 2}}
    scoped = tier_refs = missing = circular = external = altered = 0

    def cases(engine, before, after, recovery, label):
        if engine is None:
            return
        engine.check_schema(before)
        engine.check_schema(after)
        old, new = engine(before), engine(after)
        for band, tier in product(("A", "B", "D", "REF"), ("A", "B")):
            ref = band == "REF"
            values = {"band": band, "tier": tier, "rank_basis": "NOT_RANKED" if ref else "SCORE",
                      IDS: [] if ref else ["e"]}
            if not recovery and not ref:
                values["nonselect_reason"] = {"code": "BAND_QUOTA"}
            good = response(recovery, **values)
            if not recovery:
                good["validation_issues"] = [{}]
            previous = deepcopy(good)
            previous.update(zip(VERSION_KEYS, V62))
            where = f"{label} band={band} tier={tier}"
            need(old.is_valid(previous) == (not ref), f"旧設定の判定不正 {where}")
            need(new.is_valid(good), f"移行後の正常例を拒否 {where}")
            for key, value in (("evidence", []), ("eligibility", "NO_EVIDENCE"), (IDS, ["e"] if ref else [])):
                wrong = deepcopy(good)
                wrong["horses"][0][key] = value
                need(not new.is_valid(wrong), f"移行後に不正な {key} を許可 {where}")

    for (uri, engine, defs), field in product(DIALECT_CASES, (scope, *changed)):
        with tempfile.TemporaryDirectory() as tmp:
            source, target = Path(tmp), Path(tmp) / "out"
            originals = {}
            for index, filename in enumerate(FILES):
                recovery = bool(index)
                doc = sample(recovery)
                doc["$schema"] = uri
                row = doc["properties"]["horses"]["items"]
                if field == scope:
                    # 馬行では D も許可する。ルートの同名定義は D を拒否するため、取り違えを検出できる。
                    doc["$id"] = "https://example.org/schema.json"
                    row["$id"] = "https://example.org/horse.json"
                    doc[defs] = {"band": {"enum": ["A", "B", "D"], "pattern": "^[AB]$"}}
                    row[defs] = {"band": row["properties"]["band"]}
                    row["properties"]["band"] = {"$ref": f"#/{defs}/band"}
                    absent = deepcopy(doc)
                    del absent["properties"]["horses"]["items"][defs]["band"]
                    expect_rejection(lambda: patch(absent, recovery))
                    missing += 1
                else:
                    rule = row["allOf"][0]
                    fields = rule["if" if field == "tier" else "then"]["properties"]
                    doc[defs] = {"shared": fields[field]}
                    fields[field] = {"$ref": f"#/{defs}/shared"}
                    for variant in (fields[field], {"$ref": "https://example.org/other.json"}, changed[field]):
                        bad = deepcopy(doc)
                        bad[defs]["shared"] = deepcopy(variant)
                        expect_rejection(lambda: patch(bad, recovery))
                    circular += 1
                    external += 1
                    altered += 1
                originals[filename] = doc
                (source / filename).write_text(json.dumps(doc), encoding="utf-8")
            write_pair(source, target)
            for index, filename in enumerate(FILES):
                before, after = originals[filename], load(target / filename)
                label = f"{uri} {filename} {field}"
                need(load(source / filename) == before and after[defs] == before[defs], f"原本か共有元が変化 {label}")
                row = after["properties"]["horses"]["items"]
                old_row = before["properties"]["horses"]["items"]
                if field == scope:
                    need(after["$id"] == before["$id"] and row["$id"] == old_row["$id"]
                         and row[defs] == old_row[defs], f"馬行の識別子か共有元が変化 {label}")
                    scoped += 1
                else:
                    tier_refs += 1
                band = row["properties"]["band"]
                need(set(band["enum"]) == {"A", "B", "D", "REF"} and not ({"pattern", "anyOf"} & band.keys()),
                     f"馬行の所属に別の制約が混入 {label}")
                rule = row["allOf"][0]
                then = rule["then"]["properties"]
                need(then[IDS] == {}, f"旧順位ID条件が残存 {label}")
                for key, expected in (("tier", {"enum": ["A", "B"]}),
                                      ("eligibility", {"const": "ELIGIBLE"}), ("evidence", {"minItems": 1})):
                    value = rule["if"]["properties"][key] if key == "tier" else then[key]
                    if value == {"$ref": f"#/{defs}/shared"}:
                        value = after[defs]["shared"]
                    need(value == expected, f"Tierの {key} 制約が変化 {label}")
                cases(engine, before, after, bool(index), label)
    need((scoped, tier_refs, missing, circular, external, altered) == (6, 24, 6, 24, 24, 24),
         "馬行の識別子・Tier参照試験の構成数が不正")
    detail = "構造・適合" if Validator else "構造のみ、回答の適合試験は未実施"
    print(f"馬行の独自$id {scoped} 構成、Tierの4項目の参照 {tier_refs} 構成で書出し・再読込に合格（{detail}）。")
    print(f"馬行内の定義欠落 {missing} 構成、循環・外部参照・制約差 各{circular} 構成で移行を停止。")


def check_nested_refs():
    """4項目を同時に参照。if・then と外側で同じ名前を別の意味で使う。"""
    for (uri, engine, defs), recovery in product(DIALECT_CASES, (False, True)):
        doc = sample(recovery)
        doc["$schema"] = uri
        doc["$id"] = "https://example.org/outer.json"
        row = doc["properties"]["horses"]["items"]
        row["$id"] = "horse.json"
        row[defs] = {"tier": {"enum": ["C"]}, "evidence": {"minItems": 0}}
        rule = row["allOf"][0]
        for key in ("if", "then"):
            node = rule[key]
            node["$id"] = key + ".json"
            node[defs] = {}
            for name, original in node["properties"].items():
                node[defs][name] = original
                node[defs][name + "_link"] = {"$ref": f"#/{defs}/{name}"}
                node["properties"][name] = {"$ref": f"#/{defs}/{name}_link"}
        new = patch(doc, recovery)
        migrated = new["properties"]["horses"]["items"]["allOf"][0]
        need(migrated["if"]["properties"]["tier"] == {"enum": ["A", "B"]}, "Tier条件の誤解決")
        for key in ("if", "then"):
            need(migrated[key][defs] == rule[key][defs], "参照元の定義が変化")
        if engine:
            engine.check_schema(new)
            checker = engine(new)
            other = {} if recovery else {"nonselect_reason": {"code": "BAND_QUOTA"}}
            d = response(recovery, band="D", rank_basis="SCORE", **{IDS: ["e"]}, **other)
            need(checker.is_valid(d) and checker.is_valid(response(recovery)), "正常なD・REFの誤拒否")
            need(not checker.is_valid(response(recovery, evidence=[])), "根拠なしのTier Aを誤受理")
    print("if・then が固有の $id を持つ4項目同時の連鎖参照 6構成に合格。")


def check_pair_guards():
    """片方だけが移行不可でも、原本も出力先も変えない。例示データ等の誤検出も検査する。"""
    mixed = "Tier条件と参照の併記"
    dup = ("$id", "$id＋参照", "$anchor", "$dynamicAnchor")
    differs = {"trueと1": (True, 1), "falseと0": (False, 0),
               "入れ子": ({"flags": [1, False]}, {"flags": [1, 0]})}
    aliases = ("別欄から識別子", "別欄から位置", "帯別キー")
    controls = ("単独参照", "変更対象外", "データ内の識別子", "数値の同値")
    eligible = "urn:check:eligible"
    path = "#/properties/horses/items"
    reason = "nonselect_reason"

    def configure(doc, defs, rec, kind):
        """試験対象の原本だけを変更し、停止理由に必要な語を返す。"""
        root = doc["properties"]
        if kind == "単独参照":
            root["mirror"] = {"$ref": f"#/{defs}/band"}
            return ()
        row = doc[defs]["horse"] if defs in doc else root["horses"]["items"]
        rule = row["allOf"][0]
        then = rule["then"]
        if kind == mixed:
            doc[defs] = {"old_tier": deepcopy(rule)}
            rule["$ref"] = f"#/{defs}/old_tier"
            return ("$ref", "併記")
        if kind in dup:
            keyword = kind.split("＋")[0]
            then[keyword] = eligible if keyword == "$id" else "eligible"
            if kind == "$id＋参照":
                root["mirror"] = {"$ref": eligible}
            return (keyword, "複製")
        if kind in differs or kind == "数値の同値":
            # JSONの数値同士は同値だが、真偽値と数値の異なる制約を上書きしてはならない。
            a, b = differs.get(kind, (1, 1.0))
            nr = row["properties"][reason]
            nr["anyOf"][1]["properties"]["confirmed"] = {"const": a}
            copy = then["properties"][reason] = deepcopy(nr)
            copy["anyOf"][1]["properties"]["confirmed"]["const"] = b
            return (reason, "異なります") if kind in differs else ()
        if kind in aliases:
            if kind == "別欄から識別子":
                then["$id"] = eligible
                root["mirror"] = {"$ref": eligible}
            elif kind == "別欄から位置":
                root["mirror"] = {"$ref": path + "/allOf/0/then"}
            else:
                root["base_ranks" if rec else "role_quota"] = {
                    "type": "object", "propertyNames": {"$ref": path + "/properties/band"}}
            return ("別用途", "$ref")
        if kind == "変更対象外":
            root["mirror"] = {"$ref": path + "/properties/tier"}
        elif kind == "データ内の識別子":
            data = {"$id": eligible, "$anchor": "eligible", "$dynamicAnchor": "eligible",
                    "$ref": path + "/allOf/0/then"}
            row["examples"] = [data]
            row["properties"]["metadata"] = {"const": data, "default": data}
        else:
            raise AssertionError(kind)
        return ()

    stops = passed = 0
    for (uri, engine, defs), rec in product(DIALECT_CASES, (False, True)):
        cases = [mixed, *dup[:2], *aliases, *controls[:3]]
        if defs == "$defs":
            cases.append("$anchor")
        if "2020-12" in uri:
            cases.append("$dynamicAnchor")
        if not rec:
            cases.extend((*differs, "数値の同値"))
        for kind in cases:
            with tempfile.TemporaryDirectory() as temp:
                src, target = Path(temp), Path(temp) / "out"
                label = f"{uri} {FILES[rec]} {kind}"
                originals = {}
                shared = kind in (*dup, "単独参照", "データ内の識別子")
                for i, name in enumerate(FILES):
                    doc = sample(bool(i), i == rec and shared, defs)
                    doc["$schema"] = uri
                    if i == rec:
                        expected = configure(doc, defs, rec, kind)
                    if engine:
                        engine.check_schema(doc)
                    originals[name] = json.dumps(doc).encode()
                    (src / name).write_bytes(originals[name])
                if expected:
                    try:
                        write_pair(src, target)
                    except ValueError as exc:
                        msg = str(exc)
                        need(msg.startswith(FILES[rec]) and all(word in msg for word in expected),
                             f"停止理由の誤り {label} {msg}")
                    else:
                        raise AssertionError(f"誤って移行を許可 {label}")
                    need(set(x.name for x in src.iterdir()) == set(FILES), f"部分出力が残存 {label}")
                    stops += 1
                else:
                    write_pair(src, target)
                    need(set(x.name for x in target.iterdir()) == set(FILES), f"出力不足 {label}")
                    new = load(target / FILES[rec])
                    fields = new["properties"]["horses"]["items"]["properties"]
                    need("REF" in fields["band"]["enum"], f"REF未反映 {label}")
                    if shared:
                        need(new[defs] == load(src / FILES[rec])[defs], f"共有定義の変更 {label}")
                    if kind == "データ内の識別子":
                        need(fields["metadata"] == new[defs]["horse"]["properties"]["metadata"],
                             f"データの変更 {label}")
                    if engine:
                        engine.check_schema(new)
                        validator = engine(new)
                        good = response(rec, tier="B")
                        wrong = deepcopy(good)
                        if kind in ("単独参照", "変更対象外"):
                            good["mirror"], wrong["mirror"] = "D" if shared else "C", "REF"
                        elif kind == "データ内の識別子":
                            good["horses"][0]["metadata"] = fields["metadata"]["const"]
                            wrong["horses"][0]["metadata"] = {}
                        else:
                            good["horses"][0][reason]["confirmed"] = 1
                            wrong["horses"][0][reason]["confirmed"] = True
                        need(validator.is_valid(good) and not validator.is_valid(wrong),
                             f"正常設定での受理・拒否不一致 {label}")
                    passed += 1
                need(all((src / name).read_bytes() == raw for name, raw in originals.items()),
                     f"移行元が変更された {label}")
    need((stops, passed) == (51, 21), "移行時の停止・対照試験数が不正")
    print(f"通常・復旧の片側異常 {stops} 構成で出力前停止、正常な対照 {passed} 構成で移行。原本不変。")


def check_ref_boundaries():
    """判定に関係しない単独の参照は残す。移行対象での別種の参照は止める。"""
    unrelated = dynamic = backlinks = 0
    for (uri, engine, defs), rec in product(DIALECT_CASES, (False, True)):
        doc = sample(rec)
        doc["$schema"] = uri
        doc["$id"] = "https://example.org/rules/original.json"
        doc[defs] = {"isB": {"properties": {"tier": {"const": "B"}}}}
        row = doc["properties"]["horses"]["items"]
        extra = {"if": {"$ref": f"#/{defs}/isB"}, "then": {"properties": {"tier": {"const": "B"}}}}
        row["allOf"].insert(0, extra)
        migrated = patch(doc, rec)
        need(migrated["properties"]["horses"]["items"]["allOf"][0] == extra, "別の条件が変更された")
        if engine:
            engine.check_schema(migrated)
            need(engine(migrated).is_valid(response(rec, tier="B")), "別の条件がある参考馬を誤拒否")
        unrelated += 1
        if defs == "$defs":
            key = "$dynamicRef" if "2020-12" in uri else "$recursiveRef"
            for part in ("items", "then"):
                test = deepcopy(doc)
                target = test["properties"]["horses"]["items"]
                if part == "then":
                    target = target["allOf"][1]["then"]
                test[defs]["old"] = deepcopy(target)
                target[key] = f"#/{defs}/old" if key == "$dynamicRef" else "#"
                try:
                    patch(test, rec)
                except ValueError as err:
                    need(key in str(err), f"想定外の停止理由 {err}")
                else:
                    raise AssertionError(f"{part} で {key} の併記を見逃した")
                dynamic += 1
        # 外側の $id、相対 URI、パーセント表記、名前付きアンカーを経た参照。
        for variant in ("uri", "encoded", "alias", "anchor"):
            if defs == "definitions" and variant == "anchor":
                continue
            test = deepcopy(doc)
            then = test["properties"]["horses"]["items"]["allOf"][1]["then"]
            ref = "#/properties/horses/items/allOf/1/then"
            if variant == "uri":
                then["$id"] = "sub/eligible.json"
                ref = "https://example.org/rules/sub/eligible.json"
            elif variant == "encoded":
                ref = "./original.json" + ref.replace("then", "%74hen")
            elif variant == "alias":
                test[defs]["alias"] = {"$ref": ref}
                ref = f"#/{defs}/alias"
            else:
                then["$anchor"] = "eligible"
                ref = "#eligible"
            test["properties"]["mirror"] = {"$ref": ref}
            try:
                patch(test, rec)
            except ValueError as err:
                need("別用途" in str(err), f"別用途の停止理由が不正 {err}")
            else:
                raise AssertionError(f"別用途の参照を見逃した {uri} {variant}")
            backlinks += 1
    need((unrelated, dynamic, backlinks) == (6, 8, 22), "参照範囲の検査数が不正")
    print(f"別条件の単独参照 {unrelated} 構成を維持。動的・再帰参照 {dynamic} 構成と別用途の参照 {backlinks} 構成で停止。")


def check():
    count = 0
    for recovery in (False, True):
        for local in (False, True):
            base = sample(recovery, local)
            previous = deepcopy(base)
            new = patch(base, recovery)
            need(base == previous, "原本を変更")
            need(new["$id"] == previous["$id"] and read_version(new) == V621, "版または$id")
            for versions in (R24, V62, V621):
                alternate = deepcopy(base)
                for key, v in zip(VERSION_KEYS, versions):
                    alternate["properties"][key]["const"] = v
                need(read_version(patch(alternate, recovery)) == V621, "版移行")
            altered = deepcopy(base)
            altered["properties"]["prompt_version"]["const"] = "unknown"
            expect_rejection(lambda: patch(altered, recovery))
            if not recovery:
                need("validation_issues" in new["required"] and
                     new["properties"]["validation_issues"]["minItems"] == 0, "診断欄")
                for issue in (None, {"type": "string"}, {"type": "array", "contains": {}}):
                    broken = deepcopy(base)
                    if issue is None:
                        del broken["properties"]["validation_issues"]
                    else:
                        broken["properties"]["validation_issues"] = issue
                    expect_rejection(lambda: patch(broken))
            if local:
                need(new["$defs"] == base["$defs"], "共有定義を変更")
            row = new["properties"]["horses"]["items"]
            need(set(row["properties"]["band"]["enum"]) == {"A", "B", "D", "REF"}, "band")
            need(row["allOf"][0]["then"]["properties"] ==
                 {"eligibility": {"const": "ELIGIBLE"}, "evidence": {"minItems": 1}, IDS: {}}, "Tier")
            expect_rejection(lambda: patch(new, recovery))
            if Validator is None:
                continue
            Validator.check_schema(new)
            validator = Validator(new)
            for key, v in zip(VERSION_KEYS, V62):
                need(not validator.is_valid({**response(recovery), key: v}), "旧版を誤受理")
                count += 1
            if not recovery:
                for value, ok in ((None, False), ({}, False), ([{}], True), (["bad"], False)):
                    case = response(False)
                    if value is None:
                        del case["validation_issues"]
                    else:
                        case["validation_issues"] = value
                    need(validator.is_valid(case) == ok, "診断欄の受理条件")
                    count += 1
            def trial(ok, **changes):
                case = response(recovery, **changes)
                need(validator.is_valid(case) == ok, f"誤判定 {recovery} {changes}")
            for tier in ("A", "B"):
                trial(True, tier=tier)
                trial(False, tier=tier, evidence=[])
                trial(False, tier=tier, eligibility="NO_EVIDENCE")
                trial(False, tier=tier, rank_basis="SCORE")
                trial(False, tier=tier, **{IDS: ["e"]})
                count += 5
            for tier, eligibility in (("C", "NO_EVIDENCE"), ("UNVERIFIED", "UNVERIFIED")):
                trial(True, evidence=[], tier=tier, eligibility=eligibility)
                count += 1
            for b in ("A", "B", "D"):
                other = {} if recovery else {"nonselect_reason": {"code": "BAND_QUOTA"}}
                trial(True, band=b, rank_basis="SCORE", **{IDS: ["e"]}, **other)
                trial(True, band=b, rank_basis="EVIDENCE", **{IDS: ["e"]}, **other)
                trial(False, band=b, rank_basis="SCORE", **other)
                trial(False, band=b, **{IDS: ["e"]}, **other)
                count += 4
            if not recovery:
                trial(False, public_candidate=True)
                trial(False, nonselect_reason=None)
                trial(False, nonselect_reason={"code": "BAND_QUOTA"})
                trial(True, enabled=False)
                trial(False, enabled=False, nonselect_reason={"code": REFERENCE})
                trial(False, nonselect_reason={"code": "SELECTION_DISABLED"})
                trial(False, band="D", rank_basis="SCORE", **{IDS: ["e"]})
                count += 7
    with tempfile.TemporaryDirectory() as tmp:
        path = Path(tmp)
        out = path / "out"
        for i, filename in enumerate(FILES):
            (path / filename).write_text(json.dumps(sample(bool(i), True)), encoding="utf-8")
        write_pair(path, out)
        expect_rejection(lambda: write_pair(path, out))
        for i, filename in enumerate(FILES):
            need(load(out / filename) == patch(sample(bool(i), True), bool(i)), "出力不一致")
        long_decimal = "0.12345678901234567890123456789012345678901234567"
        raw = json.dumps(sample(True))[:-1] + ', "multipleOf": ' + long_decimal + ', "minimum": 1e-400}'
        (path / FILES[1]).write_text(raw, encoding="utf-8")
        write_pair(path, path / "decimal")
        saved = load(path / "decimal" / FILES[1])
        need(saved["multipleOf"] == Decimal(long_decimal) and saved["minimum"] == Decimal("1e-400"),
             "十進数の精度低下")
        mismatch = sample(True)
        for name, version in zip(VERSION_KEYS, R24):
            mismatch["properties"][name]["const"] = version
        (path / FILES[1]).write_text(json.dumps(mismatch), encoding="utf-8")
        expect_rejection(lambda: write_pair(path, path / "mismatch"))
        bad = sample(True)
        bad["properties"]["horses"]["items"]["properties"]["scores"]["properties"]["V1"] = {}
        (path / FILES[1]).write_text(json.dumps(bad), encoding="utf-8")
        expect_rejection(lambda: write_pair(path, path / "invalid"))
        need(not (path / "invalid").exists(), "部分出力")
    print("REF部分修正の構造試験に合格。")
    if Validator is None:
        print("jsonschema未導入につき、JSON Schemaの適合試験は未実施。")
    else:
        print(f"通常・復旧のREF適合試験 {count} 条件に合格。")
    check_migrations()
    check_unknown_dialects()
    check_tier_fields()
    check_tier_references()
    check_scoped_and_tier_refs()
    check_nested_refs()
    check_pair_guards()
    check_ref_boundaries()


if __name__ == "__main__":
    check()
