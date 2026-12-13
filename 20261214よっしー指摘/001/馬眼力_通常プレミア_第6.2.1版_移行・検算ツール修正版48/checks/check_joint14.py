"""4修正の同時適用。展開先から python3 -B checks/check_joint14.py ."""
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory
import json
import sys

if not __debug__:
    raise SystemExit("最適化を外して実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "schema"))
from check_adjacent14 import fixture, record
from test_ref import DIALECT_CASES
from patch_ref import FILES, V62, VERSION_KEYS, write_pair


def settings(d, recovery, cap):
    doc = fixture(d, recovery, "combined")
    defs = d[2]
    row = doc["properties"]["horses"]["items"]

    def ref(name, rule):
        assert name not in doc[defs]
        doc[defs][name] = deepcopy(rule)
        return {"$ref": f"#/{defs}/{name}", "description": "照合用"}

    if not recovery:
        doc["allOf"].append({
            "if": ref("hasHorses", {"required": ["horses"]}),
            "then": {"allOf": [ref("limit", {"maxProperties": cap})]},
        })
        for key in ("quota", "role_quota", "allocation_mode"):
            mode = key == "allocation_mode"
            active = {"pattern": "^(FIRM|MIXED|VOLATILE)$"} if mode else {"required": ["A", "B", "D"]}
            doc["properties"][key] = {"type": "string" if mode else "object",
                                       "oneOf": [{"const": None}, ref("active_" + key, active)]}
        # public_candidate が true の時の else にも既知の旧制約がある。
        old = {"properties": {"nonselect_reason": {"$ref": f"#/{defs}/why"}}}
        row["allOf"].append({"if": {"properties": {"public_candidate": {"const": True}}},
                            "else": ref("notPicked", old)})
        branch = {"properties": {"horses": {"items": old}}}
        doc["allOf"].append({"if": {"properties": {"selection_enabled": {"const": True}}},
                             "then": ref("activeRow", branch), "else": deepcopy(branch)})
    return doc


def check(d, cap, counts):
    _, engine, defs = d
    with TemporaryDirectory() as directory:
        src = Path(directory)
        dst = src / "new"
        docs = [settings(d, rec, cap) for rec in (False, True)]
        saved = {}
        for i, name in enumerate(FILES):
            engine.check_schema(docs[i])
            old = record(i, 16, "1st", "full")
            old.update(zip(VERSION_KEYS, V62))
            if not i:
                del old["shortfalls"], old["validation_issues"]
            engine(docs[i]).validate(old)
            saved[name] = json.dumps(docs[i]).encode()
            (src / name).write_bytes(saved[name])
        try:
            write_pair(src, dst, require_full=True)
        except ValueError as err:
            assert cap == 22 and FILES[0] in str(err) and "maxProperties" in str(err) and not dst.exists(), str(err)
            counts["stopped"] += 1
            return
        finally:
            assert all((src / f).read_bytes() == b for f, b in saved.items())
        assert cap == 23
        counts["written"] += 1
        for i, name in enumerate(FILES):
            migrated = json.loads((dst / name).read_bytes())
            engine.check_schema(migrated)
            assert docs[i][defs] == migrated[defs]
            v = engine(migrated)
            for n, role, state in product((16, 17, 18), ("1st", "2nd"),
                                           ("full",) if i else ("full", "short", "empty", "stop")):
                data = record(i, n, role, state)
                v.validate(data)
                counts["recovery" if i else "normal"] += 1
                if not i:
                    for key in ("quota", "role_quota", "allocation_mode"):
                        invalid = {} if state == "stop" else None
                        assert not v.is_valid({**data, key: invalid})
                        counts["blocked"] += 1


result = Counter()
for dialect, limit in product(DIALECT_CASES, (22, 23)):
    check(dialect, limit, result)
assert result == dict(written=3, stopped=3, normal=72, recovery=18, blocked=216), result
print("4点同時の検査", dict(result))
