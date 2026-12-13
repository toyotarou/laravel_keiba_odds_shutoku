"""移行先での参考馬と共有定義の照合。python3 -B checks/check_adjacent14.py <展開先>"""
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
from test_ref import DIALECT_CASES
from test_migration11 import source, answer

VALID = ("direct", "list", "root", "conditional", "dependent", "notes", "nested_notes", "combined")
INVALID = ("code_limit", "data_key", "data_value")


def fixture(d, rec, kind):
    s = source(d, rec, "combined")
    h = s["properties"]["horses"]
    row = h["items"]
    fields = row["properties"]
    tier = row["allOf"][0]["then"]["properties"]
    defs = d[2]
    deps = "dependencies" if defs == "definitions" else "dependentSchemas"

    def ref(name, schema):
        s.setdefault(defs, {})[name] = deepcopy(schema)
        return {"$ref": f"#/{defs}/{name}", "description": name}

    fields["audit_band"] = ref("band", fields["band"])
    p = {"band": deepcopy(fields["audit_band"]), IDS: ref("idList", {"minItems": 1})}
    if not rec:
        nr = fields["nonselect_reason"]
        obj = nr["anyOf"][1]
        obj["required"].append("reason")
        obj["properties"]["reason"] = {"type": "string", "minLength": 1}
        fields["audit_reason"] = ref("why", nr)
        reason = deepcopy(fields["audit_reason"])
        p["nonselect_reason"] = reason
        if kind in ("dependent", "combined"):
            nr[deps] = {"reason": {"allOf": [deepcopy(reason)]}}
        if kind in ("conditional", "combined"):
            row["allOf"].append({
                "if": {"properties": {"public_candidate": {"const": False}}},
                "then": {"allOf": [{"properties": {"nonselect_reason": deepcopy(reason)}}]}})
        if kind == "notes":
            fields["nonselect_reason"] = dict(reason, description="本体")
            tier["nonselect_reason"] = dict(reason, description="役割内")
        if kind in ("nested_notes", "combined", *INVALID):
            obj["properties"]["code"]["title"] = "本体"
            other = deepcopy(nr)
            other_fields = other["anyOf"][1]["properties"]
            other_fields["code"]["title"] = "役割内"
            if kind == "code_limit":
                other_fields["code"]["maxLength"] = 19
            if kind == "data_key":
                other_fields["description"] = {"type": "integer"}
            if kind == "data_value":
                obj["properties"]["audit"] = {"const": {"description": False}}
                other_fields["audit"] = {"const": {"description": 0}}
            tier["nonselect_reason"] = other
    if kind in ("notes", "combined"):
        fields["band"] = dict(fields["audit_band"], description="本体")
        tier["band"] = dict(fields["audit_band"], description="役割内")
    if kind == "direct":
        row["allOf"].append({"properties": p})
    if kind in ("root", "list", "combined"):
        strip = {"items": {"allOf": [ref("checks", {"properties": p})]}}
        if kind in ("list", "combined"):
            h["allOf"] = [{"allOf": [deepcopy(strip)]}]
        if kind in ("root", "combined"):
            extra = {"properties": {"horses": {"allOf": [deepcopy(strip)]}}}
            s.setdefault("allOf", []).append(ref("limits", extra))
    return s


def record(rec, n, role, mode):
    x = answer(rec, n, role, mode)
    for horse in x["horses"]:
        if horse.get("nonselect_reason") is not None:
            horse["nonselect_reason"]["reason"] = "確認用"
    if role == "2nd":
        x["horses"].reverse()
    return x


def run(d, kind, c):
    _, engine, defs = d
    docs = [fixture(d, i, kind) for i in (0, 1)]
    with TemporaryDirectory() as folder:
        src = Path(folder)
        dst = src / "new"
        raw = {}
        for i, name in enumerate(FILES):
            s = docs[i]
            engine.check_schema(s)
            old = record(i, 16, "1st", "full")
            old.update(zip(VERSION_KEYS, V62))
            if not i:
                del old["shortfalls"], old["validation_issues"]
            engine(s).validate(old)
            raw[name] = json.dumps(s).encode()
            (src / name).write_bytes(raw[name])
        try:
            write_pair(src, dst, require_full=True)
        except ValueError as err:
            assert not dst.exists()
            if kind in INVALID:
                assert FILES[0] in str(err) and "nonselect_reason" in str(err)
                c["stopped"] += 1
            else:
                c["unexpected_stop"] += 1
                print(kind, d[0], str(err)[:200])
            return
        finally:
            assert all((src / name).read_bytes() == payload for name, payload in raw.items())
        if kind in INVALID:
            c["unsafe"] += 1
            return
        c["written"] += 1
        for i, name in enumerate(FILES):
            new = json.loads((dst / name).read_bytes())
            engine.check_schema(new)
            assert new[defs] == docs[i][defs]
            row = new["properties"]["horses"]["items"]
            base = row["properties"]
            orig = docs[i]["properties"]["horses"]["items"]["properties"]
            assert base["audit_band"] == orig["audit_band"]
            tier = row["allOf"][0]["then"]["properties"]
            if kind in ("notes", "combined"):
                assert base["band"]["description"] == "本体"
                assert tier["band"]["description"] == "役割内"
            if not i:
                assert base["audit_reason"] == orig["audit_reason"]
                if kind in ("notes", "nested_notes", "combined"):
                    def label(fields):
                        nr = fields["nonselect_reason"]
                        if kind == "notes":
                            return nr["description"]
                        return nr["anyOf"][1]["properties"]["code"]["title"]
                    assert (label(base), label(tier)) == ("本体", "役割内")
            check = engine(new)
            modes = ("full",) if i else ("full", "short", "empty", "stop")
            for n, role, mode in product((16, 17, 18), ("1st", "2nd"), modes):
                x = record(i, n, role, mode)
                err = next(check.iter_errors(x), None)
                if err is not None:
                    if not c["refused"]:
                        print(kind, d[0], err.json_path, err.message[:150])
                    c["refused"] += 1
                    continue
                c["recovery" if i else "normal"] += 1
                if n != 18 or role != "2nd" or mode not in ("full", "stop"):
                    continue

                def reject(index, key, value):
                    rows = x["horses"].copy()
                    rows[index] = {**rows[index], key: value}
                    assert not check.is_valid(dict(x, horses=rows)), (kind, i, key)
                    c["blocked"] += 1

                check.validate(dict(x, horses=[dict(x["horses"][0], audit_band="B")] + x["horses"][1:]))
                reject(0, "audit_band", "REF")
                reject(0, IDS, ["e"])
                reject(-1, IDS, [])
                if not i:
                    wrong = "REFERENCE_ONLY" if mode == "stop" else "SELECTION_DISABLED"
                    reject(0, "nonselect_reason", {"code": wrong, "reason": "確認用"})
                    reject(0, "public_candidate", True)
                    reject(0, "audit_reason", {"code": "REFERENCE_ONLY", "reason": "確認用"})
                    reject(0, "nonselect_reason", {**x["horses"][0]["nonselect_reason"], "reason": ""})


if __name__ == "__main__":
    total = Counter()
    for kind in VALID + INVALID:
        c = Counter()
        for d in DIALECT_CASES:
            run(d, kind, c)
        print(kind, dict(c), flush=True)
        total.update(c)
    print("合計", dict(total))
    sys.exit(int(total != dict(written=24, stopped=9, normal=576, recovery=144, blocked=408)))
