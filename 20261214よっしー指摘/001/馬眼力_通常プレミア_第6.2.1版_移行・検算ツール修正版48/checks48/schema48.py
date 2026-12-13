"""python3 -B checks48/schema48.py 展開先　根拠の固定行と配列の包含条件を照合する。"""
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


def entry(family='ability', key='a', cite='x', fact=None):
    return {'evidence_id': key, 'family': family, 'source_refs': [cite],
            'facts': [{'source_ref': cite if fact is None else fact, 'value': 7}],
            'dependency_group': 'g', 'observation': '記録', 'interpretation': '資料を確認'}


def support(key):
    return {'properties': {'status': {'const': 'SUPPORTED'}, 'evidence_ids': {'const': [key]}}}


def cases(d, ok):
    ability = {'properties': {'family': {'const': 'ability'}}}
    other = {'properties': {'family': {'const': 'win_place'}}}
    # 原則、能力の支持1件だけ。追加の系統を置ける例も別に調べる。
    yield '系統', {'contains': ability if ok else other}, {}, {}
    yield '2件目で満たす', {'maxItems': 2 if ok else 1, 'contains': other}, {}, {}
    yield '支持2件と必須系統', {'maxItems': 2, 'contains': other if ok else {
        'properties': {'family': {'const': 'market'}}}}, {}, {'win_place': support('b')}
    # 旧規格では上限を解釈しない。新規格では指定した系統だけに上限を適用する。
    if 'draft-07' in d[0]:
        limits = {'contains': other if ok else {'properties': {'family': {'const': 'gap'}}}, 'maxContains': 0}
    else:
        limits = {'contains': {'properties': {'family': {'enum': ['ability', 'win_place']}}},
                  'maxContains': 2 if ok else 1}
    yield '系統の上限', {'maxItems': 2, **limits}, {}, {'win_place': support('b')}
    yield '固定行の系統', {'items': {'const': entry('ability' if ok else 'win_place')}}, {}, {}
    yield '固定配列のID', {'const': [entry(key='a' if ok else 'b')]}, {}, {}
    yield '出典と事実', {'items': {'enum': [entry(fact='y'), entry(cite='z', fact='z' if ok else 'x')]}}, {}, {}
    # 一つの候補から系統とIDを選び、別候補から出典を補うことはできない。
    yield '行の列挙', {'items': {'enum': [entry(key='b'), entry(cite='x' if ok else 'z')]}}, {
        'source_refs': {'const': ['x']}}, {}
    # 1件目と2件目のIDは配列全体で照合。正常例は系統の並びを逆にする。
    arrays = [[entry(), entry('win_place', 'w', 'y')],
              [entry('win_place', 'b', 'y'), entry(key='a' if ok else 'c')]]
    yield '根拠配列の列挙', {'maxItems': 2, 'enum': arrays}, {}, {'win_place': support('b')}
    yield '事実の包含', {'items': {'properties': {'source_refs': {'const': ['x']},
        'facts': {'contains': {'properties': {'source_ref': {'const': 'x' if ok else 'y'}}}}}}}, {}, {}
    yield '根拠出典の包含', {'items': {'properties': {'facts': {'const': entry()['facts']},
        'source_refs': {'contains': {'const': 'x' if ok else 'y'}}}}}, {}, {}
    yield '補助出典', {'items': {'properties': {'source_refs': {'const': ['x']}}}}, {
        'source_refs': {'maxItems': 2 if ok else 1, 'contains': {'const': 'y'}}}, {}
    yield '系統別のID', {'items': {'properties': {'evidence_id': {'const': 'a'}}}}, {
        'evidence_ids': {'contains': {'const': 'a' if ok else 'b'}}}, {}
    # Draft 7 では minContains が解釈されず、contains が1件必要。
    old = 'draft-07' in d[0]
    yield '規格ごとの下限', {'contains': ability if ok and old else other,
                              'minContains': 0 if ok else 1}, {}, {}
    yield '必須の反証', {}, {}, {'counter': {'minItems': 1, 'items': {
        'const': {'reason': '懸念', 'source_refs': ['x'] if ok else []}}}}
    yield '反証の任意性', {}, {}, {'counter': {'minItems': 0 if ok else 1, 'items': {
        'enum': [{'reason': ' ', 'source_refs': ['x']}, {'reason': '懸念', 'source_refs': []}]}}}


def check(d, version, case):
    label, limits, detail, others = case
    recovery = version == V62
    doc = template(d, version, recovery)
    row = doc['properties']['horses']['items']['properties']
    row['evidence'].update({'maxItems': 1, **limits})
    family = support('a')
    family['properties'].update(detail)
    if 'counter' in others:
        row['counterevidence'] = others.pop('counter')
    row['family_review'] = {'properties': {'ability': family, **others}}
    d[1].check_schema(doc)
    if label != '系統':
        try:
            patch(doc, recovery=recovery, strict=True)
        except ValueError as exc:
            if 'evidence' not in str(exc):
                raise
            return False
        return True
    # 通常・復旧のどちらかだけに矛盾がある場合も原本を保持し、出力先を残さない。
    with TemporaryDirectory() as folder:
        source, target = Path(folder)/'source', Path(folder)/'output'
        source.mkdir()
        original = {}
        for rec, name in enumerate(FILES):
            schema = doc if rec == recovery else template(d, version, bool(rec))
            original[name] = json.dumps(schema).encode()
            (source/name).write_bytes(original[name])
        result = subprocess.run([sys.executable, '-B', root/'schema'/'patch_ref.py', '--strict', source, target],
                                text=True, capture_output=True)
        assert all((source/name).read_bytes() == body for name, body in original.items())
        if result.returncode:
            assert result.returncode == 2 and 'evidence' in result.stderr and not target.exists(), result.stderr
            return False
        assert sorted(p.name for p in target.iterdir()) == sorted(FILES)
        for name in FILES:
            json.loads((target/name).read_bytes())
        return True


total = mismatches = 0
for d, version, expected in product(DIALECT_CASES, (R24, V62), (False, True)):
    for case in cases(d, expected):
        total += 1
        mismatches += check(d, version, case) != expected
print('設定の照合 判定', total, '不一致', mismatches)
raise SystemExit(int(bool(mismatches)))
