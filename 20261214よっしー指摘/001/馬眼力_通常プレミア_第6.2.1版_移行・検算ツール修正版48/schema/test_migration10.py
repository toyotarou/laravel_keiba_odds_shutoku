"""修正版10。項目数の上限と、通常・復旧の帯別キーに対する参照を実ファイルで検査する。"""
import json
from pathlib import Path
from tempfile import TemporaryDirectory

from patch_ref import FILES, load, need, write_pair
from test_migration9 import example
from test_ref import DIALECT_CASES, sample


def run_pair(dialect, recovery, doc, verify, stop, label):
    """片側にだけ試験条件を設定し、停止時の出力と両原本も確認する。"""
    uri, engine, _ = dialect
    need(engine is not None, "修正版10の試験には jsonschema 4系が必要です")
    context = f"{uri} {FILES[recovery]} {label}"
    with TemporaryDirectory() as tmp:
        src, out = Path(tmp) / "input", Path(tmp) / "output"
        src.mkdir()
        original = {}
        for i, name in enumerate(FILES):
            schema = doc if i == recovery else sample(bool(i))
            schema["$schema"] = uri
            engine.check_schema(schema)
            original[name] = json.dumps(schema).encode("utf-8")
            (src / name).write_bytes(original[name])
        verify(engine(doc), True)
        try:
            write_pair(src, out)
        except ValueError as exc:
            need(stop and str(exc).strip(), f"{context} 想定外の停止 {exc}")
            need(not out.exists(), f"{context} 停止後も出力が残っています")
        else:
            need(not stop, f"{context} 矛盾する設定を出力しました")
            for i, name in enumerate(FILES):
                migrated = load(out / name)
                engine.check_schema(migrated)
                if i == recovery:
                    verify(engine(migrated), False)
                else:
                    engine(migrated).validate(example(bool(i), False, 18))
        for name in FILES:
            need((src / name).read_bytes() == original[name], f"{context} 原本の変更 {name}")


def check_limit(dialect, scenario, limit):
    """旧設定の required の長さだけでは、実際に返す全23項目を数えられない。"""
    _, _, defs = dialect
    doc = sample(False)
    ranks = {"A": list(range(1, 7)), "B": list(range(7, 13)), "D": list(range(13, 17))}
    quota = {"A": 3, "B": 3, "D": 1}
    extra = dict(ai_role="1st", race_id="TEST", snapshot_hash="0" * 64, mode="MIXED",
                 mode_status="CONFIRMED", allocation_mode="MIXED", mode_policy_id="test",
                 target_count=7, role_cap=7, quota=quota, role_quota=quota, learning_stage="COLLECT_ONLY",
                 band_ranks=ranks, evidence_band_ranks=ranks, selection_ranks=ranks)
    doc["properties"].update({key: {} for key in extra})
    doc["required"].extend(extra)
    if scenario == "dynamic":
        doc[defs] = {"cap": {"maxProperties": limit}}
        doc["allOf"] = [{"$dynamicRef": f"#/{defs}/cap"}]
    else:
        doc["maxProperties"] = limit
        if scenario == "dependency":
            doc["required"].remove("public_candidates")
            keyword = "dependencies" if defs == "definitions" else "dependentRequired"
            doc[keyword] = {"selection_enabled": ["public_candidates"]}
        elif scenario == "optional":
            doc["required"].remove("shortfalls")
        else:
            raise AssertionError(scenario)

    def verify(validator, old):
        schema = validator.schema
        cap = schema[defs]["cap"] if scenario == "dynamic" else schema
        need(cap["maxProperties"] == limit, "項目数上限が変更されました")
        for n in ((16,) if old else (16, 17, 18)):
            data = dict(example(False, old, n), **extra)
            need(len(data) == (22 if old else 23), "試験回答の項目数が不正です")
            validator.validate(data)
            if scenario == "dependency":
                wrong = data.copy()
                del wrong["public_candidates"]
                need(not validator.is_valid(wrong), "候補欄の省略を許可しました")
            if old and scenario == "optional":
                del data["shortfalls"]
                validator.validate(data)
            if not old and scenario == "optional":
                wrong = data.copy()
                del wrong["shortfalls"]
                need(not validator.is_valid(wrong), "通常の23項目から不足欄を省略できました")
            if not old:
                need(not validator.is_valid(dict(data, extra=True)), "24項目の回答を許可しました")
                del data["validation_issues"]
                need(not validator.is_valid(data), "診断欄の省略を許可しました")

    run_pair(dialect, False, doc, verify, limit == 22, f"{scenario} 上限{limit}")


def check_dependency(dialect, scenario, limit):
    """部分定義を使い、通常版の23項目の補完から独立して依存条件を検査する。"""
    _, _, defs = dialect
    doc = sample(False)
    doc["maxProperties"] = limit
    draft7 = defs == "definitions"
    by_name = doc.setdefault("dependencies" if draft7 else "dependentRequired", {})
    by_schema = doc.setdefault("dependencies" if draft7 else "dependentSchemas", {})
    indirect = []
    if scenario == "optional":
        # 任意の欄がない通常の応答には、下の必須欄も上限も課さない。
        by_name["legacy_note"] = ["legacy_source"]
        by_schema["legacy_review"] = {"maxProperties": 7}
    else:
        indirect.append("public_candidates")
        by_name["selection_enabled"] = ["public_candidates"]
        if scenario == "chain":
            indirect.append("shortfalls")
            by_name["public_candidates"] = ["shortfalls"]
        elif scenario == "schema":
            indirect.append("shortfalls")
            doc[defs] = {"more": {"required": ["shortfalls"]}}
            by_schema["public_candidates"] = {"allOf": [{"$ref": f"#/{defs}/more"}]}
        else:
            need(scenario == "direct", f"不明な依存条件 {scenario}")
        for key in indirect:
            doc["required"].remove(key)

    def verify(validator, old):
        need(validator.schema["maxProperties"] == limit, "部分定義の上限が変更されました")
        for n in ((16,) if old else (16, 17, 18)):
            data = example(False, old, n)
            need(len(data) == (7 if old else 8), "部分定義の試験回答の項目数が不正です")
            validator.validate(data)
            for key in indirect:
                wrong = data.copy()
                del wrong[key]
                need(not validator.is_valid(wrong), f"依存必須の {key} を省略できました")
            if old and scenario == "optional":
                for key in ("legacy_note", "legacy_review"):
                    need(not validator.is_valid(dict(data, **{key: True})), f"{key} の依存条件が無効です")

    run_pair(dialect, False, doc, verify, limit == 7, f"部分定義 {scenario} 上限{limit}")


def check_band_ref(dialect, recovery, scenario):
    """別定義の直接参照と、if や not の内部で基準URIが変わる場合を区別する。"""
    _, _, defs = dialect
    doc = sample(recovery)
    name = FILES[recovery]
    doc["$id"] = "https://example.invalid/" + name
    doc[defs] = {"other": {"$id": "sub/" + name, "properties": {
        "horses": {"items": {"properties": {"band": {"enum": ["A", "B", "D"]}}}}}}}
    ref = name + "#/properties/horses/items/properties/band"
    if scenario in ("independent", "not_independent"):
        # どちらの基準URIでも変換対象外の専用定義を参照する場合は止めない。
        doc[defs]["key"] = {"enum": ["A", "B", "D"]}
        doc[defs]["other"][defs] = {"key": {"enum": ["A", "B", "D"]}}
        ref = name + f"#/{defs}/key"
    if scenario in ("not", "not_independent"):
        # 二重否定で元と同じ列挙を要求し、否定条件の中の参照先だけを試す。
        names = {"not": {"$id": "sub/key.json", "not": {"$ref": ref}}}
    else:
        if scenario in ("nested", "independent"):
            rule = {"$id": "sub/key.json", "allOf": [{"$ref": ref}]}
        else:
            need(scenario in ("direct", "if"), f"不明な参照条件 {scenario}")
            rule = {"$id": "sub/key.json", "$ref": ref}
        names = rule if scenario == "direct" else {"if": rule, "else": False}
    field = "base_ranks" if recovery else "role_quota"
    doc["properties"][field] = {"type": "object", "propertyNames": names}

    def verify(validator, old):
        for n in ((16,) if old else (16, 17, 18)):
            data = example(recovery, old, n)
            data[field] = {"A": [], "B": [], "D": []} if recovery else {"A": 3, "B": 3, "D": 1}
            validator.validate(data)
            for key in ("C", "REF"):
                data[field][key] = [] if recovery else 0
                need(not validator.is_valid(data), f"{field} に {key} キーを許可しました")
                del data[field][key]

    run_pair(dialect, recovery, doc, verify, scenario in ("if", "nested", "not"), f"帯別キー {scenario}")


def check():
    caps = refs = links = optional = 0
    for dialect in DIALECT_CASES:
        modes = ["dependency", "optional"]
        if "2020-12" in dialect[0]:
            modes.append("dynamic")
        for mode in modes:
            for limit in (22, 23):
                check_limit(dialect, mode, limit)
            caps += 1
        for mode in ("direct", "chain", "schema"):
            for limit in (7, 8):
                check_dependency(dialect, mode, limit)
            links += 1
        check_dependency(dialect, "optional", 8)
        optional += 1
        if dialect[2] == "$defs":
            for recovery in (False, True):
                for risk, control in (("if", "direct"), ("nested", "independent"), ("not", "not_independent")):
                    check_band_ref(dialect, recovery, risk)
                    check_band_ref(dialect, recovery, control)
                    refs += 1
    need((caps, refs, links, optional) == (7, 12, 9, 3), "項目数・帯別キー試験の構成数が不正です")
    print(f"依存必須・旧任意欄・動的参照の上限22で{caps}構成停止、上限23で{caps}構成の16～18頭を受理。")
    print(f"部分定義の直接・連鎖・参照先の依存必須は上限7で{links}構成停止、上限8で{links}構成受理。"
          f"任意欄だけに適用する条件{optional}構成も受理。")
    print(f"通常・復旧の帯別キーは if 直下・if 内の allOf・not 内の参照{refs}構成で停止、"
          f"直接参照・独立した定義の{refs}構成でC・REFを拒否。両原本不変。")


if __name__ == "__main__":
    check()
