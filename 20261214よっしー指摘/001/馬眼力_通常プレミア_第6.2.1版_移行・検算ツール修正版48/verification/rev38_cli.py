"""厳密移行コマンドの単独再検査。展開先で python3 -B verification/rev38_cli.py . を実行。"""
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit("python3 -B verification/rev38_cli.py .")
base = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(base / "checks35"))
from schema_extra import DIALECT_CASES, FILES, R24, V62, template


def run(src, dst, expected):
    before = {p.name: p.read_bytes() for p in src.iterdir()}
    result = subprocess.run([sys.executable, "-B", str(base / "schema/patch_ref.py"),
                             "--strict", str(src), str(dst)], text=True, capture_output=True)
    assert result.returncode == expected, (result.stdout, result.stderr)
    if expected:
        assert "作成中止" in result.stderr and "Traceback" not in result.stderr
    assert before == {p.name: p.read_bytes() for p in src.iterdir()}


for dialect in DIALECT_CASES:
    for version in [R24, V62]:
        with TemporaryDirectory(prefix="馬眼力 38 ") as folder:
            src = Path(folder) / "原本"
            src.mkdir()
            dst = Path(folder) / "移行後"
            for k in ["方針ID", "既知点", "部分欠測", "正常"]:
                regular, recovery = [template(dialect, version, rec) for rec in (False, True)]
                if k == "方針ID":
                    regular["properties"]["mode_policy_id"] = {"type":"array", "minItems":1,
                                                                 "items":{"type":"integer"}}
                    recovery["properties"]["mode_policy_id"] = {"type":"array", "items":{"type":"string"}}
                    recovery["required"].append("mode_policy_id")
                elif k == "既知点":
                    row = regular["properties"]["horses"]["items"]["properties"]
                    row["observed_cap"], row["observed_sum"] = {"const":0}, {"const":86}
                elif k == "部分欠測":
                    row = recovery["properties"]["horses"]["items"]["properties"]
                    row["score_status"], row["total_score"] = {"const":"partial"}, {"type":"integer"}
                for filename, doc in zip(FILES, [regular,recovery]):
                    (src/filename).write_text(json.dumps(doc), encoding="utf-8")
                if k != "正常":
                    run(src, dst, 2)
                    assert not dst.exists()
                    continue
                run(src, dst, 0)
                files = {p.name:p.read_bytes() for p in dst.iterdir()}
                assert set(files)==set(FILES)
                for payload in files.values():
                    dialect[1].check_schema(json.loads(payload))
                run(src, dst, 2)
                assert files == {p.name:p.read_bytes() for p in dst.iterdir()}
                print(dialect[0],version[0],"矛盾3組で停止、正常1組で2本生成、上書き防止、原本保持", flush=True)
print("厳密移行コマンド 30回、異常18・正常6・既存出力先6、全件一致")
