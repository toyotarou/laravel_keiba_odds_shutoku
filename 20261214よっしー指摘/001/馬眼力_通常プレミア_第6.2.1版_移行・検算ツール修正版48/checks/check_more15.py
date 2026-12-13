"""python3 -B checks/check_more15.py <展開先>。重複した判定と任意の監査欄を同時に確認する。"""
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


def fixture(dialect, rec, case):
    doc = source(dialect, rec, "combined")
    fields = doc["properties"]["horses"]
    row = fields["items"]
    p = row["properties"]
    defs = dialect[2]
    dep = "dependencies" if defs == "definitions" else "dependentSchemas"

    def ref(name, rule):
        doc.setdefault(defs, {})[name] = deepcopy(rule)
        return {"$ref": f"#/{defs}/{name}", "description": name}

    # 任意の旧監査欄があるときだけ課す制限。REFに合わせて緩めない。
    p["audit"] = {"type": "boolean"}
    row[dep] = {"audit": {"properties": {IDS: ref("ids", {"minItems": 1})}}}
    if case in ("tier", "joint"):
        dup = deepcopy(row["allOf"][0])
        dup["if"]["properties"]["tier"] = {
            "allOf": [{"type": "string"}, ref("tiers", {"enum": ["B", "A"]})]}
        dup["then"]["properties"][IDS] = {"$ref": f"#/{defs}/ids"}
        row[dep]["tier"] = {"allOf": [ref("sameTier", dup)]}

    if not rec:
        nr = p["nonselect_reason"]
        obj = nr["anyOf"][1]
        obj["required"].append("reason")
        obj["properties"]["reason"] = {"type": "string", "minLength": 1}
        nr["oneOf"] = nr.pop("anyOf")
        p["audit_reason"] = ref("oldReason", nr)
        prior = deepcopy(p["audit_reason"])
        if case in ("reason", "joint"):
            # 主定義で必須の reason に、別の場所から同じ列挙を重ねる。
            cond = {"if": {"required": ["reason"]}, "then": prior}
            extra = {"properties": {"nonselect_reason": {"allOf": [cond]}}}
            doc[dep] = {"horses": {"properties": {"horses": {"items": extra}}}}
        if case in ("flag", "joint"):
            # true 側が公開候補。非公開の旧列挙は else 側だけで使う。
            test = {"allOf": [{"type": "boolean"}, ref("selected", {"enum": [True]})]}
            row["allOf"].append({"if": {"properties": {"public_candidate": test}},
                                 "else": {"properties": {"nonselect_reason": prior}}})
    return doc


def reply(rec, n, role, on):
    x = answer(rec, n, role, "full" if on else "stop")
    for h in x["horses"]:
        if h.get("nonselect_reason") is not None:
            h["nonselect_reason"]["reason"] = "確認用"
    if role == "2nd":
        x["horses"].reverse()
    return x


def check(d, case, stats):
    _, engine, defs = d
    docs = [fixture(d, rec, case) for rec in (False, True)]
    with TemporaryDirectory() as tmp:
        src = Path(tmp)
        dst = src / "new"
        raw = {}
        for i, name in enumerate(FILES):
            engine.check_schema(docs[i])
            old = reply(i, 16, "1st", True)
            old.update(zip(VERSION_KEYS, V62))
            if not i:
                del old["validation_issues"], old["shortfalls"]
            engine(docs[i]).validate(old)
            raw[name] = json.dumps(docs[i]).encode()
            (src / name).write_bytes(raw[name])
        write_pair(src, dst, require_full=True)
        for i, name in enumerate(FILES):
            assert (src / name).read_bytes() == raw[name]
            schema = json.loads((dst / name).read_bytes())
            engine.check_schema(schema)
            assert schema[defs] == docs[i][defs]
            validator = engine(schema)
            for n, role, on in product((17, 18), ("1st", "2nd"), (True,) if i else (True, False)):
                x = reply(i, n, role, on)
                ref, active = (-1, 0) if role == "1st" else (0, -1)
                x["horses"][active]["audit"] = True
                if not i:
                    x["horses"][ref]["audit_reason"] = {"code": "BAND_QUOTA", "reason": "監査"}
                err = next(validator.iter_errors(x), None)
                if err:
                    if not stats["refused"]:
                        print(case, d[0], err.json_path, err.message[:160])
                    stats["refused"] += 1
                    continue
                stats["recovery" if i else "normal"] += 1

                def reject(index, key, value):
                    rows = x["horses"].copy()
                    rows[index] = {**rows[index], key: value}
                    if key == IDS:
                        rows[index].pop("audit", None)
                    assert not validator.is_valid(dict(x, horses=rows)), (case, n, role, on, key)
                    stats["blocked"] += 1

                reject(active, IDS, [])
                reject(ref, IDS, ["e"])
                reject(ref, "audit", False)
                if not i:
                    wrong = "SELECTION_DISABLED" if on else "REFERENCE_ONLY"
                    reject(ref, "nonselect_reason", {"code": wrong, "reason": "確認"})
                    reject(ref, "audit_reason", {"code": "REFERENCE_ONLY", "reason": "監査"})
                    reject(ref, "public_candidate", True)


if __name__ == "__main__":
    total = Counter()
    for case in ("control", "tier", "reason", "flag", "joint"):
        current = Counter()
        for d in DIALECT_CASES:
            check(d, case, current)
        print(case, dict(current), flush=True)
        total.update(current)
    print("合計", dict(total))
    sys.exit(int(total != dict(normal=120, recovery=60, blocked=900)))
