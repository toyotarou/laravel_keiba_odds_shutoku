"""python3 -B checks43/schema43.py 展開先　根拠、事実、系統の出典とIDを厳密移行で照合する。"""
from collections import Counter
from itertools import product
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit('python3 -B checks43/schema43.py 展開先')
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / 'checks35'))
from schema_extra import template, R24, V62, FILES, DIALECT_CASES
from patch_ref import patch


def arrange(doc, case, control):
    row = doc['properties']['horses']['items']['properties']
    family = 'market' if case == '支持加速' else 'ability'
    review = {'status': {'const': 'SUPPORTED'}}
    row['family_review'] = {'properties': {family: {'properties': review}}}
    entry = {'family': {'const': family}}
    row['evidence']['items'] = {'properties': entry}
    if case == '逆順':
        key = 'prefixItems' if '2020-12' in doc['$schema'] else 'items'
        entry['source_refs'] = {'const': ['a', 'b']}
        entry['facts'] = {key: [{'properties': {'source_ref': {'const': ref}}}
                                for ref in ('b', 'a' if control else 'c')]}
    elif case == '重複':
        entry['source_refs'] = {'minItems': 2}
        ref = {'enum': ['a', 'b'] if control else ['a']}
        entry['facts'] = {'items': {'properties': {'source_ref': ref}}}
    elif case == '出典候補':
        entry['source_refs'] = {'items': {'enum': ['a', 'b']}}
        ref = {'enum': ['c', 'b' if control else 'd']}
        entry['facts'] = {'items': {'properties': {'source_ref': ref}}}
    elif case == '系統の出典':
        entry['source_refs'] = {'const': ['a', 'b']}
        review['source_refs'] = {'const': ['b', 'c', 'a' if control else 'd']}
    elif case == '支持加速':
        entry['market_claim'] = {'properties': {'kind': {'const': 'ACCELERATION'}}}
        review['source_refs'] = {'maxItems': 3 if control else 2}
    elif case == '根拠ID':
        entry['evidence_id'] = {'const': 'e1'}
        review['evidence_ids'] = {'const': ['e1' if control else 'e2']}
    elif case == '元値の型':
        types = ['number', 'string'] + ([] if control else ['boolean'])
        entry['facts'] = {'items': {'properties': {'value': {'not': {'type': types}}}}}
    elif case == '元値の範囲':
        limit = {'type': 'integer', 'minimum': 1.5, 'maximum': 2 if control else 1.9}
        entry['facts'] = {'items': {'properties': {'value': limit}}}
    else:
        raise ValueError(case)


def check(dialect, version, case, control):
    recovery = version == V62
    doc = template(dialect, version, recovery)
    arrange(doc, case, control)
    if case != '逆順':
        try:
            patch(doc, recovery=recovery, strict=True)
        except ValueError as exc:
            if 'evidence' not in str(exc):
                raise
            return False
        return True
    # 両方の設定を移行して、どちらの原本も変更せず、成功時に限り2本そろうことを確認。
    with TemporaryDirectory() as tmp:
        source, target = Path(tmp) / 'src', Path(tmp) / 'dst'
        source.mkdir()
        originals = {}
        for rec, name in enumerate(FILES):
            rule = doc if rec == recovery else template(dialect, version, bool(rec))
            dialect[1].check_schema(rule)
            originals[name] = json.dumps(rule).encode()
            (source / name).write_bytes(originals[name])
        result = subprocess.run([sys.executable, '-B', root/'schema'/'patch_ref.py', '--strict',
                                 source, target], text=True, capture_output=True)
        assert all((source / name).read_bytes() == originals[name] for name in FILES)
        if result.returncode:
            assert result.returncode == 2 and 'evidence' in result.stderr and not target.exists(), result.stderr
            return False
        assert sorted(p.name for p in target.iterdir()) == sorted(FILES)
        for name in FILES:
            json.loads((target / name).read_bytes())
        return True


cases = ('逆順', '重複', '出典候補', '系統の出典', '支持加速', '根拠ID', '元値の型', '元値の範囲')
counts = Counter()
for d, v, case, ok in product(DIALECT_CASES, (R24, V62), cases, (False, True)):
    actual = check(d, v, case, ok)
    counts['作成' if actual else '停止'] += 1
    if actual != ok:
        counts['不一致'] += 1
        print(d[0], '通常' if v == R24 else '復旧', case, '作成期待', ok, '実際', actual)
print('設定の照合', counts['作成'] + counts['停止'], '作成', counts['作成'],
      '停止', counts['停止'], '不一致', counts['不一致'])
raise SystemExit(int(bool(counts['不一致'])))
