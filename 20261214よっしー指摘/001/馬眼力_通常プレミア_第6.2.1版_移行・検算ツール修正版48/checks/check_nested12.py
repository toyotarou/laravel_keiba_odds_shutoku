"""修正版12の入れ子・共有定義の回帰試験。展開先で python3 -B checks/check_nested12.py ."""
from collections import Counter
from copy import deepcopy
from itertools import product
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化を外して実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "schema"))
from patch_ref import FILES, IDS, PREVIOUS, V62, VERSION_KEYS, write_pair
from test_migration11 import answer, source
from test_ref import DIALECT_CASES

ACCEPT = ("controls", "versions", "rows", "predicate", "reason", "optional")
STOP = ("extra_key", "lower_bound")


def fixture(dialect, case):
    defs = dialect[2]
    dep = "dependencies" if defs == "definitions" else "dependentSchemas"
    docs = [source(dialect, recovery, "combined") for recovery in (False, True)]

    for recovery, doc in enumerate(docs):
        shared = doc.setdefault(defs, {})
        row = doc["properties"]["horses"]["items"]
        fields = row["properties"]

        def link(name, rule):
            assert name not in shared
            shared[name] = rule
            return {"$ref": f"#/{defs}/{name}"}

        def via(key, rule):
            return {dep: {key: rule}}

        if case == "controls" and not recovery:
            # 旧設定では role_cap は省略可。新設定では停止時にも値0が必須。
            rule = {"properties": {
                "public_candidates": link("picks", {"minItems": 1, "items": {"type": "integer"}}),
                "role_cap": link("cap", {"type": "integer", "minimum": 1, "maximum": 7}),
                "role_quota": link("role", {"type": "object", "required": ["A", "B", "D"]}),
                "allocation_mode": link("mode", {"enum": ["MIXED", "VOLATILE", "FIRM"]}),
            }}
            nested = via("selection_enabled", {"allOf": [via("role_cap", link("live", rule))]})
            doc["allOf"].append(link("outer", nested))
        elif case == "versions":
            # 版ID2欄に対する例外を、同じ末尾の任意欄へ広げない。
            if recovery:
                doc["properties"]["archive_version"] = {"type": "string"}
            rule = {"patternProperties": {"_version$": link("length", {"maxLength": len(V62[1])})}}
            doc.setdefault("allOf", []).append(via("schema_version", {"allOf": [link("old", rule)]}))
        elif case == "rows":
            ids = link("id_list", {"minItems": 1, "items": {"type": "string"}})
            fields["other_ids"] = deepcopy(ids)
            rule = {"properties": {"rank_basis": link("basis", {"maxLength": 8})},
                    "patternProperties": {"_ids$": ids, "^band$": link("width", {"maxLength": 1})}}
            row["allOf"].append(via("eligibility", {"allOf": [link("limits", rule)]}))
        elif case == "predicate":
            # 旧判定の const と同じ意味の、型・説明付き単要素 enum。判定と制限を別に共有。
            gate = row["allOf"][-1]
            gate["if"]["properties"]["eligibility"] = link("eligible", {
                "enum": ["ELIGIBLE"], "type": "string", "title": "適格馬",
                "description": "有効な根拠あり", "$comment": "旧判定"})
            gate["then"] = link("eligible_rules", {
                "allOf": [{"properties": {IDS: link("positive", {"minItems": 1})}}]})
        elif case == "reason" and not recovery:
            # 外側と object 分岐の両方で同じ列挙を参照。通常の別用途には旧4値だけを残す。
            reason = fields["nonselect_reason"]
            code = link("code", {"type": "string", "enum": sorted(PREVIOUS)})
            reason["properties"] = {"code": deepcopy(code)}
            reason["anyOf"][1]["properties"]["code"] = deepcopy(code)
            fields["audit_code"] = deepcopy(code)
            row["allOf"].append({"properties": {"nonselect_reason": link("duplicate", deepcopy(reason))}})
        elif case == "optional":
            # 記録用の任意欄を出した時だけ、同名の参照先に旧制約が残ることを確かめる。
            fields.update(archive={"type": "boolean"}, archive_ids={"type": "array"})
            restriction = link("old_ids", {"minItems": 1, "items": {"type": "string"}})
            row["allOf"].append(via("archive", {"properties": {"archive_ids": deepcopy(restriction)}}))
            row["allOf"].append({"properties": {IDS: restriction}})
        elif case == "extra_key" and not recovery:
            # 元は任意の診断欄を必須化すると、24項目目も必須になってしまう。
            doc["properties"]["audit"] = {"type": "string"}
            more = via("selection_enabled", {"required": ["audit"]})
            doc["allOf"].append(via("validation_issues", {"allOf": [link("more", more)]}))
        elif case == "lower_bound" and not recovery:
            # 1件以上と同じ扱いにできない旧下限で出力を止める。
            limit = {"properties": {"shortfalls": link("two", {"minItems": 2})}}
            doc["allOf"].append(via("race_id", {"allOf": [link("limit", limit)]}))
    return docs


def verify(validator, recovery, case, counts):
    def accept(value):
        error = next(validator.iter_errors(value), None)
        if error is not None:
            raise AssertionError(f"{error.json_path} {error.validator} {error.message[:160]}")
        counts["recovery" if recovery else "normal"] += 1

    def reject(value, label):
        assert not validator.is_valid(value), f"誤受理 {label}"
        counts["bad"] += 1

    def change(data, i, **fields):
        changed = list(data["horses"])
        changed[i] = {**changed[i], **fields}
        return dict(data, horses=changed)

    for n, role, state in product((16, 18), ("1st", "2nd"),
                                  ("full",) if recovery else ("full", "empty", "stop")):
        data = answer(recovery, n, role, state)
        accept(data)
    data = answer(recovery, 17, "2nd", "full")
    accept(data)
    reject(change(data, 16, **{IDS: ["e"]}), "参考馬の順位用ID")
    reject(change(data, 0, **{IDS: []}), "適格馬の順位用ID")
    reject(change(data, 16, evidence=[]), "Tier Bの根拠不足")
    reject(change(data, 16, rank_basis="SCORE"), "参考馬の順位方式")
    reject(dict(data, prompt_version=V62[1]), "旧版ID")
    if case == "versions" and recovery:
        accept(dict(data, archive_version=V62[1]))
        reject(dict(data, archive_version=data["prompt_version"]), "別名の版IDの長さ")
    if case == "rows":
        accept(change(data, 16, other_ids=["test"]))
        reject(change(data, 16, other_ids=[]), "他のID配列の下限")
    if case == "optional":
        accept(change(data, 16, archive_ids=[]))
        accept(change(data, 16, archive=True, archive_ids=["old"]))
        reject(change(data, 16, archive=True, archive_ids=[]), "別用途の任意条件")
    if recovery:
        return
    reject(change(data, 16, nonselect_reason={"code": "BAND_QUOTA"}), "参考馬の理由")
    reject(change(data, 0, nonselect_reason={"code": "REFERENCE_ONLY"}), "A帯の理由")
    if case == "reason":
        accept(change(data, 16, audit_code="BAND_QUOTA"))
        reject(change(data, 16, audit_code="REFERENCE_ONLY"), "別用途の列挙")
    if case == "controls":
        stopped = answer(False, 17, "2nd", "stop")
        for field, value in (("role_cap", 0), ("role_quota", None), ("allocation_mode", None),
                             ("public_candidates", ["1"]), ("role_quota", {"A": 1, "B": 3})):
            reject({**data, field: value}, field)
        for field, value in (("role_cap", 1), ("role_quota", {}), ("public_candidates", [1])):
            reject({**stopped, field: value}, "停止時の" + field)


def check(dialect, case, counts):
    _, engine, defs = dialect
    docs = fixture(dialect, case)
    with TemporaryDirectory() as temp:
        src, out = Path(temp) / "source", Path(temp) / "migrated"
        src.mkdir()
        before = {}
        for i, (filename, doc) in enumerate(zip(FILES, docs)):
            engine.check_schema(doc)
            old = answer(bool(i), 16, "1st", "full")
            old.update(zip(VERSION_KEYS, V62))
            if not i:
                del old["shortfalls"], old["validation_issues"]
            engine(doc).validate(old)
            counts["old"] += 1
            before[filename] = json.dumps(doc, ensure_ascii=False).encode()
            (src / filename).write_bytes(before[filename])
        try:
            write_pair(src, out, require_full=True)
        except ValueError as exc:
            if case not in STOP:
                raise
            assert not out.exists() and str(exc)
            assert ("audit" in str(exc) if case == "extra_key" else "shortfalls" in str(exc)), str(exc)
            counts["stop"] += 1
            return
        finally:
            assert all((src / name).read_bytes() == b for name, b in before.items()), "移行元が変更された"
        assert case in ACCEPT, "矛盾する移行を停止しなかった"
        assert {p.name for p in out.iterdir()} == set(FILES)
        counts["written"] += 1
        for i, name in enumerate(FILES):
            new = json.loads((out / name).read_bytes())
            engine.check_schema(new)
            assert new[defs] == docs[i][defs], "共有元が変更された"
            verify(engine(new), bool(i), case, counts)


if __name__ == "__main__":
    totals = Counter()
    failures = []
    for case, dialect in product(ACCEPT + STOP, DIALECT_CASES):
        try:
            check(dialect, case, totals)
        except Exception as exc:
            failures.append(f"{case} {dialect[0]} {type(exc).__name__} {str(exc)[:240]}")
    if failures:
        raise SystemExit("\n".join(failures))
    assert totals == dict(written=18, stop=6, old=48, normal=246, recovery=102, bad=258), totals
    print("修正版12の入れ子・共有定義　3規格24構成で移行元48件を照合。"
          f"18構成で通常{totals['normal']}件・復旧{totals['recovery']}件を受理、"
          f"不正{totals['bad']}件を拒否。6構成は両ファイルの書き出し前に停止。")
