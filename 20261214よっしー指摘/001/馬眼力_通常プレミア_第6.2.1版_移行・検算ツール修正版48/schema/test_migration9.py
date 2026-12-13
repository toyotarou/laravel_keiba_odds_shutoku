"""修正版9。診断欄追加時の項目数上限、Draft 7 の参照基準を実ファイルの移行で検査する。"""
import json
from pathlib import Path
from tempfile import TemporaryDirectory

from patch_ref import FILES, V62, VERSION_KEYS, load, need, patch, write_pair
from test_ref import DIALECT_CASES, sample
from test_migration7 import packet


def run_pair(dialect, rec, doc, verify, stop=None):
    uri, engine, _ = dialect
    need(engine is not None, "修正版9の試験には jsonschema 4系が必要です")
    name = FILES[rec]
    with TemporaryDirectory() as tmp:
        src, out = Path(tmp), Path(tmp) / "out"
        for i, file in enumerate(FILES):
            schema = doc if i == rec else sample(bool(i))
            schema["$schema"] = uri
            (src / file).write_text(json.dumps(schema), encoding="utf-8")
        original = [(src / file).read_bytes() for file in FILES]
        engine.check_schema(doc)
        verify(engine(doc), True)
        try:
            write_pair(src, out)
        except ValueError as exc:
            need(stop and name in str(exc) and stop in str(exc) and not out.exists(),
                 f"{uri} {name} 想定外の移行停止 {exc}")
        else:
            need(not stop, f"{uri} {name} {stop} の矛盾を見落としました")
            for file in FILES:
                migrated = load(out / file)
                engine.check_schema(migrated)
                if file == name:
                    verify(engine(migrated), False)
        need(original == [(src / file).read_bytes() for file in FILES], "移行元のファイルが変化しました")


def example(rec, old, size=16):
    data = packet(rec, size)
    if old:
        data.update(zip(VERSION_KEYS, V62))
        data.pop("validation_issues", None)
    return data


def check_limit(dialect, full, margin):
    doc = sample(False)
    # プロンプトのトップレベル全23項目と、部分定義の8項目を別々に検査。
    extra = {}
    if full:
        ranks = {"A": list(range(1, 7)), "B": list(range(7, 13)), "D": list(range(13, 17))}
        quota = {"A": 3, "B": 3, "D": 1}
        extra = dict(ai_role="1st", race_id="TEST", snapshot_hash="0"*64, mode="MIXED",
                     mode_status="CONFIRMED", allocation_mode="MIXED", mode_policy_id="test",
                     target_count=7, role_cap=7, quota=quota, role_quota=quota, learning_stage="COLLECT_ONLY",
                     band_ranks=ranks, evidence_band_ranks=ranks, selection_ranks=ranks)
        doc["properties"].update({key: {} for key in extra})
        doc["required"].extend(extra)
    previous = 22 if full else 7
    doc["maxProperties"] = previous + margin

    def verify(validator, old):
        schema = validator.schema
        need(schema["maxProperties"] == previous + margin and len(schema["required"]) == previous + int(not old),
             "上限または必須項目数の不一致")
        for size in ((16,) if old else (16, 17, 18)):
            data = dict(example(False, old, size), **extra)
            validator.validate(data)
            if not old:
                del data["validation_issues"]
                need(not validator.is_valid(data), "診断欄の省略を許可しました")

    run_pair(dialect, False, doc, verify, None if margin else "maxProperties")


def check_combined_limits(dialect):
    """無条件の件数制約を集め、別のオブジェクトや分岐だけの制限は混ぜない。"""
    uri, engine, defs = dialect
    for mode in ("allOf", "chain", "required", "local", "conditional", "sibling"):
        doc = sample(False)
        doc["$schema"] = uri
        doc[defs] = {"cap": {"maxProperties": 7}, "link": {"$ref": f"#/{defs}/cap"}, "free": {}}
        if mode == "allOf":
            doc["allOf"] = [{"allOf": [{"maxProperties": 7}]}]
        elif mode == "chain":
            doc["allOf"] = [{"$ref": f"#/{defs}/link"}]
        elif mode == "required":
            doc["maxProperties"] = 8
            doc["allOf"] = [{"required": ["horses", "extra"]}]
        elif mode == "local":
            doc["properties"]["yellow_reviews"]["maxProperties"] = 3
        elif mode == "conditional":
            doc["allOf"] = [{"if": {"required": ["extra"]}, "then": {"maxProperties": 7}}]
        else:
            doc["allOf"] = [{"$ref": f"#/{defs}/free", "maxProperties": 7}]
        stop = mode in ("allOf", "chain", "required") or (mode == "sibling" and defs != "definitions")
        engine.check_schema(doc)
        before = example(False, True)
        if mode == "required":
            before["extra"] = 1
        engine(doc).validate(before)
        try:
            result = patch(doc)
        except ValueError as exc:
            need(stop and "maxProperties" in str(exc), f"{uri} {mode} で想定外の停止 {exc}")
        else:
            need(not stop, f"{uri} {mode} で上限の矛盾を見逃しました")
            engine(result).validate(example(False, False, 18))


def check_ref(dialect, rec, mode):
    uri, _, defs = dialect
    doc = sample(rec)
    name = FILES[rec]
    doc["$id"] = "https://example.invalid/" + name
    field = "base_ranks" if rec else "role_quota"
    parent = doc
    ref = name + "#/properties/horses/items/properties/band"
    if mode == "independent":
        doc[defs] = {"quota": {"enum": ["A", "B", "D"]}}
        ref = name + f"#/{defs}/quota"
    if mode == "nested":
        parent = doc["properties"]["horses"]["items"]
        parent.update({"$schema": DIALECT_CASES[0][0], "$id": "https://example.invalid/horse.json"})
        ref = "horse.json#/properties/band"
    if mode == "modern":
        # 2019-09 と 2020-12 は $ref と同階層の $id が有効。別の定義を参照する。
        doc[defs] = {"other": {"$id": "sub/" + name, "properties": {
            "horses": {"items": {"properties": {"band": {"enum": ["A", "B", "D"]}}}}}}}
    rule = {"$ref": ref}
    if mode != "plain":
        rule["$id"] = "sub/key.json"
    parent["properties"][field] = {"type": "object", "propertyNames": rule}

    def verify(validator, old):
        data = example(rec, old)
        target = data["horses"][0] if mode == "nested" else data
        target[field] = {"A": [], "B": [], "D": []} if rec else {"A": 3, "B": 3, "D": 1}
        validator.validate(data)
        target[field]["REF"] = [] if rec else 0
        need(not validator.is_valid(data), f"{uri} {mode} {field} に REF キーが混入しました")

    stop = None if mode in ("modern", "independent") else "別用途"
    run_pair(dialect, rec, doc, verify, stop)


def check():
    for index, dialect in enumerate(DIALECT_CASES):
        for full in (False, True):
            for margin in (0, 1):
                check_limit(dialect, full, margin)
        check_combined_limits(dialect)
        for rec in (False, True):
            for mode in (("plain", "sibling", "independent") if not index else ("nested", "modern")):
                check_ref(dialect, rec, mode)
    print("項目上限7・22は6構成で停止、8・23は6構成で16～18頭を受理。")
    print("allOf・連鎖参照・別欄・条件付き制約などで項目数を照合　18構成合格。")
    print("順位表・枠への影響を8構成で検出、独立した参照6構成を維持。通常・復旧とも原本不変。")


if __name__ == "__main__":
    check()
