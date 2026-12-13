"""python3 -B checks45/schema45.py 展開先　採点・系統別確認・既知満点を厳密移行で照合。"""
from collections import Counter
from itertools import product
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit('python3 -B checks45/schema45.py 展開先')
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / 'checks35'))
from schema_extra import template, DIALECT_CASES, R24, V62, FILES
from patch_ref import patch


def cases(ok):
    for family, key in (('ability', 'H1'), ('market', 'H2'), ('gap', 'H3'), ('win_place', 'H5')):
        yield key + '欠測', {family: 'DATA_MISSING'}, {key: None if ok else 0}, {}
        yield key + '支持なし', {family: 'NO_SUPPORT'}, {key: 0 if ok else 1}, {}
    # 有効な資料は必須。出典を1件も置けないと欠測しか選べない。
    yield '能力の出典', {'ability': 'SUPPORTED'}, {}, {
        'score_evidence': {'properties': {'H1': {'properties': {'source_refs': {'maxItems': int(ok)}}}}}}
    yield '市場の支持', {'market': 'SUPPORTED'}, {'H2': 4 if ok else None}, {}
    yield 'V2の条件', {}, {'H1': None, 'V2': None if ok else 0}, {}
    yield 'V5の条件', {}, {'H4': 0, 'V5': 0 if ok else None}, {}
    yield '複勝両端のみ', {'similar_value': 'DATA_MISSING'}, {'H4': None if ok else 0, 'V5': 1}, {}
    yield '未補正OPI', {'similar_value': 'SUPPORTED'}, {'H4': None, 'V5': 0}, {
        'score_status': {'const': 'partial' if ok else 'complete'}}
    # 7項目全て既知で能力のみ支持ありなら、H1以外の加点はH4・V2・V5だけ。
    yield '合計上限', {'ability': 'SUPPORTED', 'market': 'NO_SUPPORT', 'gap': 'NO_SUPPORT',
                      'win_place': 'NO_SUPPORT'}, {}, {
        'score_status': {'const': 'complete'}, 'total_score': {'const': 51 if ok else 52}}
    # 別の系統に支持があっても欠測の有無で既知満点が変わる。
    yield '既知満点', {'ability': 'SUPPORTED', 'market': 'DATA_MISSING'}, {}, {
        'observed_cap': {'const': 69 if ok else 86}}
    # 支持なしを強制せず、選択肢の一つが成立すればよい。
    yield '選択可能', {'market': ['NO_SUPPORT', 'DATA_MISSING']}, {'H2': 0 if ok else 2}, {}
    yield 'Tierと点数', {}, {'H2': 1}, {'tier': {'const': 'B' if ok else 'C'}}
    yield '能力欠測と価格', {'ability': 'DATA_MISSING'}, {}, {
        'observed_cap': {'const': 50 if ok else 60}}


def check(d, version, case):
    label, statuses, points, fields = case
    recovery = version == V62
    doc = template(d, version, recovery)
    row = doc['properties']['horses']['items']['properties']
    for k, x in points.items():
        row['scores']['properties'][k] = {'const': x}
    row['family_review'] = {'properties': {
        f: {'properties': {'status': {'enum': s if isinstance(s, list) else [s]}}}
        for f, s in statuses.items()}}
    for k, v in fields.items():
        if k == 'score_evidence':
            row[k]['properties'].update(v['properties'])
        else:
            row[k].update(v)
    if label != 'H2支持なし':
        try:
            patch(doc, recovery=recovery, strict=True)
        except ValueError as exc:
            if not any(key in str(exc) for key in ('scores', 'score_status', 'family_review')):
                raise
            return False
        return True
    # 原本保持、成功時に両ファイルを生成、矛盾時は出力先を作らない。
    with TemporaryDirectory() as tmp:
        src, dst = Path(tmp) / 'src', Path(tmp) / 'dst'
        src.mkdir()
        before = {}
        for rec, filename in enumerate(FILES):
            model = doc if rec == recovery else template(d, version, bool(rec))
            d[1].check_schema(model)
            before[filename] = json.dumps(model).encode()
            (src / filename).write_bytes(before[filename])
        result = subprocess.run([sys.executable, '-B', root/'schema'/'patch_ref.py', '--strict', src, dst],
                                text=True, capture_output=True)
        assert all((src / name).read_bytes() == before[name] for name in FILES)
        if result.returncode:
            assert result.returncode == 2 and 'family_review' in result.stderr and not dst.exists(), result.stderr
            return False
        assert sorted(p.name for p in dst.iterdir()) == sorted(FILES)
        for name in FILES:
            json.loads((dst / name).read_bytes())
        return True


counts = Counter()
for d, version, ok in product(DIALECT_CASES, (R24, V62), (False, True)):
    for case in cases(ok):
        actual = check(d, version, case)
        counts['作成' if actual else '停止'] += 1
        if actual != ok:
            counts['不一致'] += 1
            print(d[0], '通常' if version == R24 else '復旧', case[0], '作成期待', ok, '実際', actual)
print('設定の照合', '作成', counts['作成'], '停止', counts['停止'],
      '判定', counts['作成'] + counts['停止'], '不一致', counts['不一致'])
raise SystemExit(int(bool(counts['不一致'])))
