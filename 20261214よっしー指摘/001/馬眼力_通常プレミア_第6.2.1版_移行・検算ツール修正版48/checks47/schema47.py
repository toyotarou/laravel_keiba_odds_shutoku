"""python3 -B checks47/schema47.py 展開先　根拠・事実・系統別確認の出典を厳密移行で照合。"""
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
sys.path.insert(0, str(root / 'checks35'))
from schema_extra import template, R24, V62, FILES, DIALECT_CASES
from patch_ref import patch


def facts(names):
    return [{'source_ref': x, 'value': i + 1} for i, x in enumerate(names)]


def cases(d, ok):
    def slots(*items, tail=False):
        if '2020-12' in d[0]:
            return {'prefixItems': list(items), 'items': tail}
        return {'items': list(items), 'additionalItems': tail}

    a, b, c = ({'const': x} for x in 'abc')
    either = {'enum': ['a', 'b']}
    src = {'const': ['a', 'b']}
    # 出典の和集合に a, b がそろっても、同時に記載できる候補がなければ停止。
    yield '確認欄の候補', src, {}, {'enum': [['a', 'c'], ['b', 'a' if ok else 'd']]}
    yield '根拠の候補', {'enum': [['a', 'b'], ['c', 'd']]}, {'const': facts('ba' if ok else 'ad')}, {}
    yield '事実の候補', src, {'enum': [facts('ac'), facts('ba' if ok else 'db')]}, {}
    yield '両方の列挙', {'enum': [['a', 'b'], ['c', 'd']]}, {
        'enum': [facts('ad'), facts('dc' if ok else 'cb')]}, {}
    # 確認欄は別の順序、追加の出典を許す。長さ制限を超える候補は使えない。
    yield '確認欄の長さ', src, {}, {'enum': [['a', 'c'], ['b', 'c', 'a']], 'maxItems': 3 if ok else 2}
    yield '位置の重複', src, {}, slots(either, b if ok else c)
    yield '可変長の末尾', src, {}, dict(slots(c, b, tail=a), maxItems=3 if ok else 2)
    yield '途中の禁止', src, {}, slots(c, b, True if ok else False, a)
    # 最後の a を使うために先行する c が重複すると、確認欄の一意制約に違反する。
    order = slots(c, b, a) if ok else slots(c, b, c, a)
    yield '補助出典の重複', src, {'const': facts('ba')}, dict(order, uniqueItems=True)
    # どの配列も固定していない。使える2位置が同じ出典だけに限られる場合も検出。
    yield '2か所の出典', {'minItems': 2, 'items': either}, {}, slots(a, b if ok else a)


def check(d, version, case):
    label, src_refs, observations, review = case
    recovery = version == V62
    doc = template(d, version, recovery)
    row = doc['properties']['horses']['items']['properties']
    row['evidence']['items'] = {'properties': {'family': {'const': 'ability'},
                                                'source_refs': src_refs, 'facts': observations}}
    row['family_review'] = {'properties': {'ability': {'properties': {
        'status': {'const': 'SUPPORTED'}, 'source_refs': review}}}}
    d[1].check_schema(doc)
    if label != '確認欄の候補':
        try:
            patch(doc, recovery=recovery, strict=True)
        except ValueError as exc:
            if 'evidence' not in str(exc):
                raise
            return False
        return True
    # 片方の設定だけに制約を置き、原本保持と出力の有無をコマンドから確認。
    with TemporaryDirectory() as folder:
        src, dst = Path(folder) / 'source', Path(folder) / 'output'
        src.mkdir()
        old = {}
        for rec, name in enumerate(FILES):
            rule = doc if rec == recovery else template(d, version, bool(rec))
            old[name] = json.dumps(rule).encode()
            (src / name).write_bytes(old[name])
        p = subprocess.run([sys.executable, '-B', root / 'schema' / 'patch_ref.py', '--strict', src, dst],
                           text=True, capture_output=True)
        assert all((src / name).read_bytes() == data for name, data in old.items())
        if p.returncode:
            assert p.returncode == 2 and 'evidence' in p.stderr and not dst.exists(), p.stderr
            return False
        assert sorted(f.name for f in dst.iterdir()) == sorted(FILES)
        for name in FILES:
            json.loads((dst / name).read_bytes())
        return True


counts = Counter()
for d, version, expected in product(DIALECT_CASES, (R24, V62), (True, False)):
    for case in cases(d, expected):
        actual = check(d, version, case)
        counts['作成' if actual else '停止'] += 1
        if expected != actual:
            counts['不一致'] += 1
            print(d[0], '通常' if version == R24 else '復旧', case[0], '作成期待', expected, '実際', actual)
print('出典の組合せ', '作成', counts['作成'], '停止', counts['停止'],
      '判定', counts['作成'] + counts['停止'], '不一致', counts['不一致'])
raise SystemExit(int(bool(counts['不一致'])))
