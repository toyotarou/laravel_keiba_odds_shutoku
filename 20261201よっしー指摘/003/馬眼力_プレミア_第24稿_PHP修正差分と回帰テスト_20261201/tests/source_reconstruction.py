"""Check the two R24 appendix descriptions against retained, independent frozen source registries.
Run from the unpacked package.
The archive inputs use the earlier release, but the two named wire formats are the same.
"""
import json
import re
from collections import Counter
from decimal import Decimal
from pathlib import Path
from zipfile import ZipFile

DEFAULT_KEYS = "unit dependency_role source_kind scope formula_id formula_version".split()
CLOCK_KEYS = ("observed_at", "available_at", "computed_at")


def check(condition, label):
    if not condition:
        raise ValueError(label)


def clock(index, times):
    if index is None:
        return None
    check(type(index) is int and 0 <= index < len(times), "clock index")
    return times[index]


def bytedep(ref, dependency):
    if type(dependency) is int:
        check(0 <= dependency <= len(ref.encode()), "dependency length")
        return ref.encode("utf-8")[:dependency].decode("utf-8")
    return dependency


def source_dict(data):
    out = {}
    times = data["time_dict"]
    for ref, entry in data["entries"].items():
        declared_horse = re.match(r"^h([1-9][0-9]*)_", ref)
        implicit_no = int(declared_horse[1]) if declared_horse else None
        slot = entry.get("s")
        field = re.sub(r"^h[1-9][0-9]*_", "", ref)
        if type(slot) is int:
            field = field.removesuffix(f"_{slot}")
        field = entry.get("f", field)
        auto = data["field_auto"].get(field, {})
        defaults = data["field_defaults"].get(field, {})
        observation = entry.get("o", auto.get("os", {}).get(str(slot), auto.get("o")))
        available = entry.get("a", auto.get("as", {}).get(str(slot), observation))
        dep_default = auto.get("d", ref)
        if implicit_no is not None:
            dep_default = dep_default.replace("{h}", str(implicit_no))
        row = {
            "race_id": data["race_id"], "source_ref": ref, "field": field, "value": entry["v"],
            "horse_nos": entry.get("h", [] if implicit_no is None else [implicit_no]),
            "applicable_horse_nos": entry.get("ah", []), "parents": entry.get("p", []), "slot_offset": slot,
            "dependency_key": bytedep(ref, entry.get("d", dep_default)),
            "observed_at": clock(observation, times), "available_at": clock(available, times),
            "computed_at": clock(entry.get("c"), times)
        }
        row.update({k: entry[k] if k in entry else defaults[k] for k in DEFAULT_KEYS})
        out[ref] = row
    return out


def source_table(data):
    rows = [dict(zip(data["columns"], row, strict=True)) for row in data["rows"]]
    out = {}
    for row in rows:
        ref = row["source_ref"]
        field_defaults = data["field_defaults"].get(row["field"], {})
        for k in DEFAULT_KEYS:
            if k not in row:
                row[k] = field_defaults[k]
        row["race_id"] = data["race_id"]
        row["parents"] = [rows[p]["source_ref"] if type(p) is int else p for p in row["parents"]]
        d = row["dependency_key"]
        row["dependency_key"] = ref if d is None else bytedep(ref, d)
        for k in CLOCK_KEYS:
            row[k] = clock(row[k], data["time_dict"])
        check(ref not in out, "duplicate source ref")
        out[ref] = row
    return out


def same(a,b):
    # Decimal and strings have distinct JSON types. JSON integer/decimal spellings
    # are retained in these archived files and checked too.
    if type(a) is not type(b):
        return False
    if isinstance(a, dict):
        return a.keys()==b.keys() and all(same(a[k],b[k]) for k in a)
    if isinstance(a,list):
        return len(a)==len(b) and all(same(x,y) for x,y in zip(a,b))
    return a==b


def verify(root):
    stats = Counter()
    prompt, = (root / 'prompt').glob('*.txt')
    text = prompt.read_text(encoding='utf-8')
    for role, kind in (("1st", "SOURCE_DICT_V3"), ("2nd", "SOURCE_TABLE_V1")):
        body = text.split(f"────────── {role} プロンプト開始 ──────────\n")[1].split(f"\n────────── {role} プロンプト終了 ──────────")[0]
        check(f"【送信形式 {kind}】" in body and "先頭 n バイト" in body, role + " appendix")
    with ZipFile(root / 'archives' / 'replay-1108.zip') as archive:
        load=lambda n: json.loads(archive.read(n), parse_float=Decimal)
        folders={n.rsplit("/",1)[0] for n in archive.namelist() if n.endswith("/00_frozen_input_1st.json")}
        for folder in folders:
            for role,prefix,wire,decoder in (("1st","10","source_dict",source_dict),("2nd","20","source_table",source_table)):
                expected=load(folder+f"/00_frozen_input_{role}.json")
                sent=load(folder+f"/{prefix}_{role}_send_user.json")
                result=decoder(sent[wire])
                for ref,expected_row in expected["source_registry"].items():
                    check(ref in result and same(expected_row,result[ref]), f"{folder}: {role}: {ref}")
                    stats["registry fields"] += len(expected_row)
                check(len(result)==len(expected["source_registry"]), "unbound registry row")
                catalog=sent["field_catalog"]
                if role=="1st":
                    for field,spec in catalog.items():
                        for name,default in (("display_label",field),("minimum",None),("maximum",None),("missing_allowed",True)):
                            spec.setdefault(name,default)
                check(same(catalog,expected["field_catalog"]), role+" catalog")
                for key,cov in sent["coverage"].items():
                    if "source_fields" in cov:
                        fields=cov.pop("source_fields")
                        cov["source_refs"]=sorted(ref for ref,row in result.items() if row["field"] in fields)
                    original=expected["coverage"][key].copy()
                    for item in (cov,original):
                        if "source_refs" in item:item["source_refs"]=sorted(item["source_refs"])
                    check(same(cov,original), role+" coverage "+key)
                check(same(sent["runners"],expected["runners"]),role+" roster")
                stats[role+" source rows"]+=len(result)
                stats["role inputs"]+=1
        stats["races"]=len(folders)
    check(stats['races'] == 15 and stats['role inputs'] == 30 and stats['registry fields'] == 435492, 'incomplete historical archive')
    print('PASS source reconstruction:', dict(stats))


if __name__ == "__main__":
    verify(Path(__file__).resolve().parents[1])
