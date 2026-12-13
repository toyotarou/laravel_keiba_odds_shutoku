"""修正版17: 実際の移行CLIで必須配列に反する条件と正常な対照を照合する。"""
from itertools import product
from pathlib import Path
import json
import subprocess
import sys
import tempfile

assert __debug__, '最適化なしで実行してください'
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / 'schema'))
from patch_ref import FILES, V62, VERSION_KEYS
from test_migration11 import source, answer
from test_ref import DIALECT_CASES

stops = passes = accepted = 0
for d, name, variant in product(DIALECT_CASES,
        ('validation_issues', 'public_candidates', 'shortfalls'),
        ('array', 'union', 'not_string', 'control', 'value_sensitive')):
    dialect, engine, _ = d
    primary = source(d, False, 'base' if name == 'validation_issues' else name)
    recovery = source(d, True, 'base')
    test = {
        'array': {'type': 'array'},
        'union': {'type': ['array', 'null'], 'description': '試験用'},
        'not_string': {'type': 'string'},
        'control': {'type': ['string', 'null']},
        'value_sensitive': {'type': 'array', 'const': [None]},
    }[variant]
    condition = {'required': [name], 'properties': {name: test}}
    if variant == 'not_string':
        # 省略時は正常。移行後だけ配列が必須なので else の禁止が確定する。
        condition = {'anyOf': [{'not': {'required': [name]}}, condition]}
        primary['allOf'] = [{'if': condition, 'else': False}]
    else:
        primary['allOf'] = [{'if': condition, 'then': False}]
    for schema in (primary, recovery):
        engine.check_schema(schema)
    old = answer(False, 16, '1st', 'full')
    old.update(zip(VERSION_KEYS, V62))
    old.pop(name)
    old.pop('validation_issues', None)
    engine(primary).validate(old)

    with tempfile.TemporaryDirectory() as folder:
        src = Path(folder)
        dst = src / 'migrated'
        raw = {filename: json.dumps(schema).encode() for filename, schema in zip(FILES, (primary, recovery))}
        for filename, data in raw.items():
            (src / filename).write_bytes(data)
        run = subprocess.run([sys.executable, '-B', str(root / 'schema' / 'patch_ref.py'),
                              str(src), str(dst)], capture_output=True, text=True)
        assert all((src / filename).read_bytes() == data for filename, data in raw.items())
        if variant in ('array', 'union', 'not_string'):
            assert run.returncode == 2 and not dst.exists(), (dialect, name, variant, run.stdout, run.stderr)
            assert '必須23項目を同時に許可しません' in run.stderr, run.stderr
            stops += 1
        else:
            assert run.returncode == 0 and sorted(p.name for p in dst.iterdir()) == sorted(FILES), run.stderr
            schemas = [json.loads((dst / f).read_text()) for f in FILES]
            for schema in schemas:
                engine.check_schema(schema)
            for rec, role, state in product((False, True), ('1st', '2nd'), ('full', 'short', 'stop')):
                engine(schemas[rec]).validate(answer(rec, 16, role, state))
                accepted += 1
            passes += 1

assert (stops, passes, accepted) == (27, 18, 216), (stops, passes, accepted)
print(f'必須配列との矛盾 {stops} 構成は通常・復旧とも未出力。対照 {passes} 構成を移行、正常回答 {accepted} 件を受理。全構成で原本不変。')
