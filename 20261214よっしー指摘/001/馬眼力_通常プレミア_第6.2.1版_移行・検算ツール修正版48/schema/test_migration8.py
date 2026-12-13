"""修正版8の移行試験。通常・復旧の両方を一時フォルダに出力してから検査する。"""
from collections import Counter
from copy import deepcopy
from itertools import product
import json
from pathlib import Path
from tempfile import TemporaryDirectory

from patch_ref import FILES, IDS, V62, VERSION_KEYS, load, need, write_pair
from test_ref import DIALECT_CASES, sample
from test_migration7 import packet


def fixture(dialect, rec, mode):
    uri, engine, defs = dialect
    shared = mode in {"shared", "chain", "prefix", "upper", "backlink"}
    doc = sample(rec, shared, defs)
    doc["$schema"] = uri
    block = doc["properties"]["horses"]
    row = doc[defs]["horse"] if shared else block["items"]
    doc["examples"] = [{"$schema": "example data"}]
    if mode in {"same", "mixed", "no_id", "unknown", "nested"}:
        # 2020-12 と 2019-09 は minContains=0 を解釈する。Draft 7 では無効。
        if mode != "no_id":
            row["$id"] = "https://example.invalid/horse.json"
        row["$schema"] = uri if mode == "same" else DIALECT_CASES[0][0]
        row["properties"][IDS].update(contains={"type": "string"}, minContains=0)
        if mode == "unknown":
            row["$schema"] = "https://example.invalid/unknown"
        if mode == "nested":
            row["properties"][IDS].update({"$id": "urn:test:ids", "$schema": uri})
    elif mode in {"inline", "shared", "chain", "prefix", "upper", "backlink", "distinct"}:
        block["contains"] = deepcopy(block["items"])
        if "draft-07" not in uri:
            block.update(minContains=17, maxContains=17 if mode == "upper" else 18)
        if mode == "chain":
            doc[defs]["counted"] = block["contains"]
            block["contains"] = {"$ref": f"#/{defs}/counted"}
        elif mode == "prefix":
            block["prefixItems"] = [deepcopy(block["items"])]
        elif mode == "backlink":
            doc["properties"]["mirror"] = {"$ref": "#/properties/horses/contains"}
        elif mode == "distinct":
            block["contains"]["properties"]["band"] = {"enum": ["A", "B"]}
    elif mode == "wildcard":
        doc[defs] = {"any": {}}
        block["contains"] = {"$ref": f"#/{defs}/any"}
    elif mode == "external":
        block["contains"] = {"$ref": "https://example.invalid/not-fetched.json"}
    elif mode != "baseline":
        raise AssertionError(mode)
    engine.check_schema(doc)
    return doc


def verify(dialect, rec, mode, before, after, counts):
    uri, engine, defs = dialect
    engine.check_schema(after)
    need(before.get(defs) == after.get(defs), "共有定義が変わりました")
    old = before["properties"]["horses"]
    new = after["properties"]["horses"]
    for k in ("minContains", "maxContains"):
        need(old.get(k) == new.get(k), f"{mode} で {k} が変わりました")
    if mode == "wildcard":
        need(old["contains"] == new["contains"], "無制約の参照が変わりました")
    elif "contains" in old:
        need(new["contains"] == new["items"], "件数検査と馬行に差があります")
    elif mode in {"same", "mixed"}:
        ids = new["items"]["properties"][IDS]
        need(new["items"]["$schema"] == old["items"]["$schema"], "馬行の規格が変わりました")
        keep = mode == "same" and "draft-07" not in uri
        need(("contains" in ids) == keep, "順位用IDの規格判定が不正です")

    validator = engine(after)
    for first, size in product((True, False), (17, 18)):
        case = packet(rec, size, first, tier="A" if first else "B", on=first or rec)
        if mode == "upper" and size == 18:
            error = next(validator.iter_errors(case), None)
            need(error is not None and error.validator == "maxContains", "上限17の制約が失われました")
            counts["upper"] += 1
            continue
        validator.validate(case)
        counts["normal"] += 1
    if "minContains" in new:
        err = next(validator.iter_errors(packet(rec, 16)), None)
        need(err is not None and err.validator == "minContains", "下限17の制約が失われました")
        counts["lower"] += 1
    for pos, key, value in ((16, IDS, ["e"]), (16, "evidence", []), (16, "rank_basis", "SCORE"),
                            (0, IDS, []), (0, IDS, [1])):
        case = packet(rec, 17)
        case["horses"][pos][key] = value
        need(not validator.is_valid(case), f"{mode} で {pos + 1}番人気の {key} 不正を受理")
        counts["negative"] += 1


def run_pair(dialect, rec, mode, stop, counts):
    uri, engine, defs = dialect
    filename = FILES[rec]
    with TemporaryDirectory() as tmp:
        src, dst = Path(tmp) / "src", Path(tmp) / "out"
        src.mkdir()
        for idx, name in enumerate(FILES):
            doc = fixture(dialect, bool(idx), mode if idx == rec else "baseline")
            (src / name).write_text(json.dumps(doc), encoding="utf-8")
        original = [(src / f).read_bytes() for f in FILES]
        before = load(src / filename)
        if not stop:
            old = packet(rec, 17)
            old["horses"][-1] = deepcopy(old["horses"][-2])
            old.update(zip(VERSION_KEYS, V62))
            old.pop("validation_issues", None)
            engine(before).validate(old)
        try:
            write_pair(src, dst)
        except ValueError as exc:
            need(stop and filename in str(exc) and stop in str(exc) and not dst.exists(),
                 f"{uri} {filename} {mode} で想定外の停止 {exc}")
            counts["stopped"] += 1
        else:
            need(not stop and set(p.name for p in dst.iterdir()) == set(FILES), f"{mode} の出力異常")
            verify(dialect, rec, mode, before, load(dst / filename), counts)
            counts["migrated"] += 1
        need(original == [(src / f).read_bytes() for f in FILES], "原本が書き換えられました")


def check():
    counts = Counter()
    for i, dialect in enumerate(DIALECT_CASES):
        need(dialect[1] is not None, "修正版8の移行試験には jsonschema 4系が必要です")
        cases = ["same", "inline", "shared", "chain", "wildcard"]
        stops = {"distinct": "horses.contains", "external": "対応外の参照", "backlink": "別用途",
                 "unknown": "$schema"}
        if i:
            cases += ["mixed", "upper"]
            stops.update(no_id="$schema", nested="$schema")
        if i == 2:
            cases.append("prefix")
        for rec in (False, True):
            for mode in cases:
                run_pair(dialect, rec, mode, None, counts)
            for mode, stop in stops.items():
                run_pair(dialect, rec, mode, stop, counts)
    need(counts == dict(migrated=40, normal=152, upper=8, lower=18, negative=200, stopped=32),
         f"修正版8の試験件数不一致 {counts}")
    print("移行40構成で正常応答152件を受理、不正応答200件と件数の下限違反18件・上限違反8件を拒否。")
    print("規格混在・独自の件数条件・参照の問題など32構成で出力前に停止。両原本は不変。")


if __name__ == "__main__":
    check()
