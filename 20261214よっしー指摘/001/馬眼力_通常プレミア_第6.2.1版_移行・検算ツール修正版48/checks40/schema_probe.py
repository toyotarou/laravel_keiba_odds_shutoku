"""修正版39の厳密移行に対する追加試験。python3 -B schema_probe.py 展開先
PHP の選択は CHECK_PHP 環境変数で行う。各試験は一時ファイルのみを使う。
標準出力は TSV 形式。期待通りなら終了値0、判定の不一致は1。
"""
import json
import os
import subprocess
import sys
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit("python3 -B schema_probe.py 展開先")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "checks35"))
from schema_extra import template, R24, V62, FILES, DIALECT_CASES, write_pair
from patch_ref import SUPPORTS

CASES = ("既知点_空配列のみ", "既知点_文字列禁止", "支持あり_ID上限", "支持なし_参照上限",
         "TierB_根拠要素", "適格_全系統ID上限", "支持あり_別系統限定", "方針ID_必須数", "方針ID_依存")


def make_inputs(dialect, version, case, ok, sample):
    a, b = (template(dialect, version, rec) for rec in (False, True))
    # 第24稿は通常側、第6.2版は復旧側に制約を加える。方針IDは両側を照合する。
    row = (a if version == R24 else b)["properties"]["horses"]["items"]["properties"]
    if case.startswith("既知点"):
        row["scores"]["properties"]["H2"] = {"const": 0}
        if case == "既知点_空配列のみ":
            # 配列で「1件以上でない」は空配列に限られる。
            rule = {"not": {"minItems": 3 if ok else 1}}
        else:
            rule = {"items": {"not": {"type": "number" if ok else "string"}}}
        row["score_evidence"]["properties"]["H2"] = {"properties": {"source_refs": rule}}
    elif case == "支持あり_ID上限":
        fields = {"status": {"const": "SUPPORTED"}, "evidence_ids": {"maxItems": int(ok)}}
        row["family_review"] = {"properties": {"ability": {"properties": fields}}}
    elif case == "支持なし_参照上限":
        fields = {"status": {"const": "NO_SUPPORT"}, "source_refs": {"maxItems": 2 if ok else 0}}
        row["family_review"] = {"properties": {"market": {"properties": fields}}}
    elif case == "TierB_根拠要素":
        row["tier"]["const"] = "B"
        row["evidence"]["items"] = ok
    elif case == "適格_全系統ID上限":
        row["eligibility"]["const"] = "ELIGIBLE"
        row["family_review"] = {"properties": {
            k: {"properties": {"evidence_ids": {"maxItems": int(ok)}}} for k in SUPPORTS}}
    elif case == "支持あり_別系統限定":
        row["family_review"] = {"properties": {"ability": {"properties": {"status": {"const": "SUPPORTED"}}}}}
        row["evidence"]["items"] = {"properties": {"family": {"const": "ability" if ok else "market"}}}
    elif case.startswith("方針ID"):
        if case == "方針ID_必須数":
            # 未登録キーは禁止で候補が1つだけ。minProperties=1なら id が必須になる。
            left = {"type": "object", "minProperties": 1, "properties": {"id": {"type": "integer"}},
                    "additionalProperties": False}
            name, policy = "id", {"id": 1}
        else:
            # 必須の id が version を要求する。
            keyword = "dependencies" if "draft-07" in dialect[0] else "dependentRequired"
            left = {"type": "object", "required": ["id"], "properties": {
                "id": {"type": "integer"}, "version": {"type": "integer"}}, keyword: {"id": ["version"]}}
            name, policy = "version", {"id": 1, "version": 1}
        a["properties"]["mode_policy_id"] = left
        b["properties"]["mode_policy_id"] = {
            "type": "object", "properties": {name: {"type": "number" if ok else "string"}}}
        b["required"].append("mode_policy_id")
        sample = tuple(dict(r, mode_policy_id=policy) for r in sample)
    else:
        raise AssertionError(case)
    return (a, b), sample


def run(dialect, version, case, ok, sample):
    models, replies = make_inputs(dialect, version, case, ok, sample)
    with TemporaryDirectory() as tmp:
        src, dst = (Path(tmp) / name for name in ("src", "dst"))
        src.mkdir()
        original = [json.dumps(model).encode() for model in models]
        for name, data in zip(FILES, original):
            (src / name).write_bytes(data)
        try:
            write_pair(src, dst, require_full=True, strict=True)
        except ValueError as exc:
            assert not dst.exists()
            detail = str(exc).replace("\n", " ")
            made, passed = False, not ok
        else:
            assert sorted(x.name for x in dst.iterdir()) == sorted(FILES)
            errors = []
            for name, data in zip(FILES, replies):
                schema = json.loads((dst / name).read_text(encoding="utf-8"))
                err = next(dialect[1](schema).iter_errors(data), None)
                if err:
                    errors.append(name + " " + err.json_path + " " + str(err.validator))
            detail = "、".join(errors) or "18頭の通常・復旧を受理"
            made, passed = True, ok and not errors
        assert original == [(src / name).read_bytes() for name in FILES]
        print(dialect[0], "24" if version == R24 else "6.2", case, "作成" if ok else "停止",
              "作成" if made else "停止", "一致" if passed else "不一致", detail, sep="\t", flush=True)
        return passed


if __name__ == "__main__":
    raw = subprocess.check_output([os.environ.get("CHECK_PHP", "php"), str(root / "checks38/regression.php"),
                                   str(root)], env=dict(os.environ, SAMPLE37_JSON="1"))
    sample = next((a, r) for tag, f, a, r in map(json.loads, raw.splitlines())
                  if tag == "complete" and f["ai_role"] == "1st")
    assert all(len(r["horses"]) == 18 for r in sample)
    print("規格", "旧版", "条件", "期待", "実際", "結果", "18頭の合成回答の検査または停止理由", sep="\t")
    results = [run(*args, sample) for args in product(DIALECT_CASES, (R24, V62), CASES, (True, False))]
    print(len(results), "組、不一致", results.count(False), file=sys.stderr)
    raise SystemExit(int(not all(results)))
