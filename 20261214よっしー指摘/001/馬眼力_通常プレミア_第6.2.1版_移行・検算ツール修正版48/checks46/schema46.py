"""python3 -B checks46/schema46.py 展開先　通常・復旧の採点状態と順位方式を照合。"""
from collections import Counter
from itertools import product
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit(__doc__)
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root/'checks35'))
from schema_extra import template, R24, V62, FILES, DIALECT_CASES
from patch_ref import patch


def row(basis, status=None, tier='B', band=None):
    conditions = {'tier': {'const': tier}, 'rank_basis': {'pattern': '^' + basis + '$'}}
    if status:
        conditions['score_status'] = {'const': status}
    if band:
        conditions['band'] = {'pattern': '^' + band + '$'}
    return {'properties': conditions}


def cases(ok):
    yield '全頭点数順位', [row('SCORE', 'complete' if ok else 'partial')], 3, 3
    yield '全頭根拠順位', [row('EVIDENCE', 'partial' if ok else 'complete')], 3, 3
    # 採点状態を明記しなくても、7項目の値・既知満点・系統の状態で方式が決まる。
    for key, values in [('scores', {'properties': {'H1': {'const': 0 if ok else None}}}),
                        ('observed_cap', {'const': 86 if ok else 69}),
                        ('family_review', {'properties': {'market': {'properties': {
                            'status': {'const': 'NO_SUPPORT' if ok else 'DATA_MISSING'}}}}})]:
        item = row('SCORE')
        item['properties'][key] = values
        yield key, [item], 3, 3
    # 適格馬の一部欠測があれば、完了した同じ帯の適格馬も根拠順位。
    complete = row('EVIDENCE', 'complete', band='A')
    partial = row('EVIDENCE', 'partial', band='A')
    missing = row('EVIDENCE', 'partial', tier='UNVERIFIED', band='A')
    yield '非適格馬の欠測', [complete, partial if ok else missing], 2, 2
    yield '方式の混在', [complete if ok else row('SCORE', 'complete'), partial], 2, 2
    # 3行目が任意なら成立する頭数が1つでもある限り出力できる。
    yield '任意の3行目', [complete, missing, partial], 2, 3 if ok else 2
    # 別帯の部分欠測だけではA帯の根拠順位を許可しない。
    last = row('EVIDENCE', 'partial', band='B')
    yield '部分欠測の所属', [complete, partial if ok else missing, *([missing] * 4), last], 7, 7


def check(d, version, case):
    label, profiles, lo, hi = case
    recovery = version == V62
    doc = template(d, version, recovery)
    horses = doc['properties']['horses']
    horses.update(minItems=lo, maxItems=hi)
    if len(profiles) == 1:
        extra = {'items': profiles[0]}
    else:
        key = 'prefixItems' if '2020-12' in d[0] else 'items'
        extra = {key: profiles}
    doc['allOf'] = [{'properties': {'horses': extra}}]
    d[1].check_schema(doc)
    if label != '全頭根拠順位':
        try:
            patch(doc, recovery=recovery, strict=True)
        except ValueError as exc:
            if 'rank_basis' not in str(exc):
                raise
            return False
        return True
    # 原本の保持と、矛盾がある設定を一方だけでも出力しないことを確認する。
    with TemporaryDirectory() as folder:
        src, dst = Path(folder)/'src', Path(folder)/'dst'
        src.mkdir()
        before = {}
        for rec, name in enumerate(FILES):
            original = doc if rec == recovery else template(d, version, bool(rec))
            before[name] = json.dumps(original).encode()
            (src/name).write_bytes(before[name])
        result = subprocess.run([sys.executable, '-B', root/'schema'/'patch_ref.py', '--strict', src, dst],
                                text=True, capture_output=True)
        assert all((src/name).read_bytes() == data for name, data in before.items())
        if result.returncode:
            assert result.returncode == 2 and 'rank_basis' in result.stderr and not dst.exists(), result.stderr
            return False
        assert sorted(p.name for p in dst.iterdir()) == sorted(FILES)
        for name in FILES:
            json.loads((dst/name).read_bytes())
        return True


counts = Counter()
for dialect, version, expected in product(DIALECT_CASES, (R24, V62), (False, True)):
    for case in cases(expected):
        actual = check(dialect, version, case)
        counts['作成' if actual else '停止'] += 1
        if actual != expected:
            counts['不一致'] += 1
            print(dialect[0], '通常' if version == R24 else '復旧', case[0], '作成期待', expected, '実際', actual)
print('採点と順位方式', '作成', counts['作成'], '停止', counts['停止'],
      '判定', counts['作成'] + counts['停止'], '不一致', counts['不一致'])
raise SystemExit(int(bool(counts['不一致'])))
