"""python3 -B check_issues23.py 展開先。診断欄の allOf・共有定義・件数と内容の維持を照合。"""
from collections import Counter
from copy import deepcopy
from itertools import product
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory
if not __debug__:
    raise SystemExit("最適化なしで実行してください")
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / "schema"))
from patch_ref import R24, V62, VERSION_KEYS, FILES, write_pair
from test_ref import DIALECT_CASES
from test_migration11 import source, answer

def props(**fields):
    return {"properties": fields}

def setup(doc, defs, name):
    def link(key):
        return {"$ref": f"#/{defs}/{key}"}
    field = "validation_issues"
    codes = {"items": {"type": "object", "required": ["code", "refs"],
                       **props(refs={"type": "array", "minItems": 1})}}
    doc[defs] = {
        "floor": {"description": "旧診断件数", "minItems": 1},
        "floor_alias": link("floor"),
        "limits": {"allOf": [link("floor_alias"), {"allOf": [codes, {"maxItems": 2}]}]},
        "loop": {"allOf": [link("loop")]}
    }
    # 参照の共有元と、その別用途を変更しない。
    doc["properties"]["archived"] = link("limits")
    rule = {"allOf": [True, {"minItems": 1}, link("limits")], "uniqueItems": True}
    active = props(selection_enabled={"const": True})
    if name == "primary":
        doc["properties"][field] = rule
    elif name == "shared":
        doc["allOf"] = [props(validation_issues=rule)]
    elif name == "both":
        doc.update({"if": active, "then": props(validation_issues=rule),
                    "else": {"patternProperties": {"^validation_issues$": deepcopy(rule)}}})
    elif name == "limit_five":
        doc.update({"if": props(role_cap={"const": 5}), "then": props(validation_issues=rule)})
    elif name == "empty":
        doc.update({"if": active, "then": props(validation_issues=rule),
                    "else": props(validation_issues={"allOf": [{"maxItems": 0}]})})
    elif name == "loop":
        doc.update({"if": active, "then": props(validation_issues=link("loop"))})
    else:
        raise AssertionError(name)

def run(d, ids, name, counts):
    uri, engine, defs = d
    with TemporaryDirectory() as td:
        src = Path(td)
        dst = src / "migrated"
        saved = {}
        for rec, filename in enumerate(FILES):
            sch = source(d, rec, "base")
            for field, value in zip(VERSION_KEYS, ids):
                sch["properties"][field]["const"] = value
            if not rec:
                setup(sch, defs, name)
                before = deepcopy(sch)
            engine.check_schema(sch)
            for role, state in product(("1st", "2nd"), ("full",) if rec else ("full", "stop")):
                pkt = answer(rec, 16, role, state)
                pkt.update(zip(VERSION_KEYS, ids))
                if not rec:
                    del pkt["validation_issues"]
                engine(sch).validate(pkt)
                counts["old"] += 1
            saved[filename] = json.dumps(sch).encode()
            (src / filename).write_bytes(saved[filename])
        try:
            write_pair(src, dst, require_full=True)
        except ValueError as exc:
            assert name == "loop" and "循環" in str(exc) and not dst.exists(), str(exc)
            counts["cycle_blocked"] += 1
            return
        finally:
            assert all((src / f).read_bytes() == raw for f, raw in saved.items())
        assert name != "loop"
        counts["written"] += 1
        sch, recovery = [json.loads((dst / f).read_bytes()) for f in FILES]
        for doc in (sch, recovery):
            engine.check_schema(doc)
        assert sch[defs] == before[defs]
        assert sch["properties"]["archived"] == before["properties"]["archived"]
        v = engine(sch)
        for role in ("1st", "2nd"):
            engine(recovery).validate(answer(True, 18, role, "full"))
            counts["recovery"] += 1
            for state in ("full", "stop"):
                a = answer(False, 18, role, state)
                empty_only = name == "empty" and state == "stop"
                five = name == "limit_five" and a["role_cap"] == 5
                constrained = name != "limit_five" or five
                first, second = (dict(code="ok", refs=[n]) for n in (1, 2))
                for issues, ok in (([], not five), ([first], not empty_only),
                                   ([first, second], not empty_only),
                                   ([first, second, dict(code="third", refs=[3])], not constrained),
                                   ([first, first], not constrained), ([{}], not constrained),
                                   ([dict(code="ok", refs=[])], not constrained)):
                    actual = v.is_valid(dict(a, validation_issues=issues))
                    assert actual == ok, (uri, name, role, state, issues, actual)
                    counts["accepted" if ok else "rejected"] += 1

totals = Counter()
for d, ids, name in product(DIALECT_CASES, (V62, R24),
                            ("primary", "shared", "both", "limit_five", "empty", "loop")):
    run(d, ids, name, totals)
print("診断件数・共有参照・要素の検査", dict(totals))
assert totals["cycle_blocked"] == 6 and totals["written"] == 30
assert totals["accepted"] + totals["rejected"] == 840
