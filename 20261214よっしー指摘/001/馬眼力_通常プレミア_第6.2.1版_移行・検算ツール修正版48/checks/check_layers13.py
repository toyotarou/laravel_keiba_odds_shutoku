"""移行検査。python3 -B checks/check_layers13.py <展開先>。3規格、正答・誤答と共有元を検査。"""
from collections import Counter
from copy import deepcopy
from itertools import product
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "schema"))
from patch_ref import FILES, IDS, V62, VERSION_KEYS, write_pair
from test_migration11 import answer, source
from test_ref import DIALECT_CASES

# 文書内で完結する旧設定。注釈付き参照と、同じ理由を複数の場所で制限する例。
GOOD = ("version", "eligibility", "reason_one", "reason_all", "reason_object", "together",
        "predicate_nested", "guaranteed_then", "wrapped_reason", "annotated_limit")
STOP = ("conflict_top", "conflict_cond", "conflict_code", "recursive", "recursive_predicate")


def fixture(d, rec, kind):
    doc = source(d, rec, "combined")
    defs = d[2]
    dep = "dependencies" if defs == "definitions" else "dependentSchemas"
    row = doc["properties"]["horses"]["items"]
    g = row["allOf"][-1]
    book = doc.setdefault(defs, {})

    def ref(name, data, notes=True):
        book[name] = deepcopy(data)
        target = {"$ref": f"#/{defs}/{name}"}
        if notes:
            target["description"] = "共有定義を参照"
        return target

    def ref2(name, data):
        return dict(ref(name + "2", ref(name, data)), title=name, **{"$comment": "注釈あり"})

    if kind in ("version", "together"):
        cap = {"properties": {"prompt_version": {"maxLength": 57}}}
        doc.setdefault("allOf", []).append({dep: {"horses": ref2("length", cap)}})
        if not rec:
            doc["allOf"][0] = ref2("diag", doc["allOf"][0])
    if kind in ("eligibility", "together"):
        pred = g["if"]["properties"]
        pred["eligibility"] = ref2("eligible", pred["eligibility"])
        g["if"] = ref2("require", g["if"])
        g["then"] = ref2("on", g["then"])
    if kind.startswith("reason") or kind == "together":
        if not rec:
            nr = row["properties"]["nonselect_reason"]
            dup = {"oneOf": deepcopy(nr["anyOf"][::-1])}
            obj = dup["oneOf"][0]
            if kind in ("reason_all", "together"):
                obj["properties"]["code"] = ref2("code", obj["properties"]["code"])
                dup["oneOf"][0] = ref2("obj", obj)
                dup = ref2("reason", dup)
            # 複数段の必須キー連動・共有定義。主分岐か、オブジェクト分岐の内側。
            layer = {"allOf": [{dep: {"code": {"allOf": [dup]}}}]}
            if kind == "reason_object":
                nr["anyOf"][1].update(layer)
            else:
                row["allOf"].append({"properties": {"nonselect_reason": layer}})
    if kind == "predicate_nested":
        pred = g["if"]["properties"]
        pred["eligibility"] = {"allOf": [{"type": "string"}, ref2("value", pred["eligibility"])]}
        g["if"] = ref2("pred", {"allOf": [{"required": ["eligibility"]}, ref2("direct", g["if"])]})
    if kind == "guaranteed_then":
        cap = {"properties": {"prompt_version": {"maxLength": 57}}}
        doc.setdefault("allOf", []).append({"if": {"required": ["horses"]}, "then": ref2("limit", cap)})
        if not rec:
            nr = row["properties"]["nonselect_reason"]
            nr.update({"if": {"required": ["code"]}, "then": ref2("nested", nr)})
            row["allOf"].append({"if": {"required": ["nonselect_reason"]},
                                 "then": {"properties": {"nonselect_reason": ref2("reason", nr)}}})
    if kind == "wrapped_reason" and not rec:
        nr = row["properties"]["nonselect_reason"]
        row["properties"]["nonselect_reason"] = {"allOf": [ref2("base", {"allOf": [nr]})]}
    if kind == "annotated_limit":
        cap = {"properties": {"prompt_version": {"maxLength": 57}}}
        entry = ref2("cap", cap)
        entry.update(maxProperties=7 if defs == "definitions" else 23)
        doc.setdefault("allOf", []).append(entry)
    if kind == "recursive_predicate" and rec:
        loop = ref("loop", {})
        book["loop"]["allOf"] = [loop]
        g["if"] = loop
    # 片方のファイルに不正な構成を追加。通常・復旧を両方とも出力しないこと。
    if kind == "conflict_top" and rec:
        c = ref("length", {"properties": {"prompt_version": {"maxLength": 57}}})
        doc["allOf"] = [dict(c, type="object")]
    if kind == "conflict_cond" and rec:
        g["if"] = dict(ref("condition", g["if"]), type="object")
    if kind == "conflict_code" and not rec:
        nr = row["properties"]["nonselect_reason"]
        custom = deepcopy(nr["anyOf"])
        custom[1]["properties"]["code"] = {"enum": ["BAND_QUOTA"]}
        nr["allOf"] = [{"allOf": [{"oneOf": custom}]}]
    if kind == "recursive" and not rec:
        nr = row["properties"]["nonselect_reason"]
        loop = ref("loop", {}, False)
        book["loop"]["allOf"] = [loop]
        nr["allOf"] = [loop]
    return doc


def run(d, kind, stats):
    _, engine, defs = d
    docs = [fixture(d, rec, kind) for rec in (False, True)]
    with TemporaryDirectory() as folder:
        src, dst = Path(folder), Path(folder) / "new"
        originals = {}
        for i, filename in enumerate(FILES):
            engine.check_schema(docs[i])
            if not kind.startswith("recursive"):
                old = answer(i, 16, "1st", "full")
                old.update(zip(VERSION_KEYS, V62))
                if not i:
                    del old["shortfalls"], old["validation_issues"]
                engine(docs[i]).validate(old)
                stats["old"] += 1
            originals[filename] = json.dumps(docs[i]).encode()
            (src / filename).write_bytes(originals[filename])
        try:
            write_pair(src, dst, require_full=True)
        except ValueError as err:
            assert not dst.exists()
            assert any(name in str(err) for name in FILES)
            if kind in STOP and not isinstance(err.__cause__, RecursionError):
                stats["stop"] += 1
            else:
                stats["unexpected_stop"] += 1
                print(kind, d[0], str(err)[:250])
            return
        finally:
            for name, raw in originals.items():
                assert (src / name).read_bytes() == raw
        if kind in STOP:
            stats["unsafe"] += 1
            return
        stats["written"] += 1
        for i, name in enumerate(FILES):
            schema = json.loads((dst / name).read_bytes())
            engine.check_schema(schema)
            assert docs[i][defs] == schema[defs]
            if kind == "annotated_limit":
                layer = schema["allOf"][-1 if i else -2]
                if defs == "definitions":
                    assert "maxProperties" not in layer
                else:
                    assert layer["maxProperties"] == 23
                    layer = layer["allOf"][0]
                assert layer["title"] == "cap" and layer["description"] == "共有定義を参照"
            validator = engine(schema)
            for n, role, state in product((16, 17, 18), ("1st", "2nd"), ("full",) if i else ("full", "stop")):
                data = answer(i, n, role, state)
                if role == "2nd":
                    data["horses"].reverse()
                error = next(validator.iter_errors(data), None)
                if error is not None:
                    if not stats["refused"]:
                        print(kind, d[0], error.json_path, error.message[:150])
                    stats["refused"] += 1
                    continue
                stats["recovery" if i else "normal"] += 1

                def reject(bad):
                    assert not validator.is_valid(bad), (kind, d[0], n, role, state)
                    stats["blocked"] += 1

                def changed(index, **fields):
                    rows = data["horses"].copy()
                    rows[index] = dict(rows[index], **fields)
                    reject(dict(data, horses=rows))

                reject(dict(data, prompt_version=V62[1]))
                changed(0 if role == "1st" else -1, **{IDS: []})
                if i:
                    reject(dict(data, other_version="x" * 58))
                    validator.validate(dict(data, other_version="x" * 57))
                else:
                    changed(0 if role == "1st" else -1, nonselect_reason={"code": "REFERENCE_ONLY"})
                if n > 16:
                    ix = -1 if role == "1st" else 0
                    changed(ix, **{IDS: ["z"]})
                    if not i:
                        wrong = "REFERENCE_ONLY" if state == "stop" else "SELECTION_DISABLED"
                        changed(ix, nonselect_reason={"code": wrong})
                        changed(ix, public_candidate=True)


if __name__ == "__main__":
    total = Counter()
    for kind in GOOD + STOP:
        current = Counter()
        for d in DIALECT_CASES:
            run(d, kind, current)
        print(kind, dict(current), flush=True)
        total.update(current)
    print("合計", dict(total))
    assert total == dict(old=78, written=30, normal=360, blocked=2460, recovery=180, stop=15), total
