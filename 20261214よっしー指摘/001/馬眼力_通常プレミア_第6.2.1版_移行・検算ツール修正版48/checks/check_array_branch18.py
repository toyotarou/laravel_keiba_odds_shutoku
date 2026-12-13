"""修正版18: 実際の移行CLIで必須配列に反する条件と正常な対照を照合する。"""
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

stops = passes = accepted = rejected = 0
for d, name, variant in product(DIALECT_CASES,
        ('validation_issues', 'public_candidates', 'shortfalls'),
        ('zero', 'allof', 'anyof', 'oneof', 'any_items', 'nested_not',
         'positive_min', 'genuine_allof', 'value_sensitive', 'oneof_overlap')):
    dialect, engine, _ = d
    primary = source(d, False, 'base' if name == 'validation_issues' else name)
    recovery = source(d, True, 'base')
    test = {
        'zero': {'type': 'array', 'minItems': 0},
        'allof': {'allOf': [{'type': 'array'}, {'minItems': 0}]},
        'anyof': {'anyOf': [{'type': 'string'}, {'allOf': [{'type': 'array'}, {'minItems': 0}]}]},
        'oneof': {'oneOf': [{'type': 'array', 'minItems': 0}, {'type': ['string', 'null']}]},
        'any_items': {'type': 'array', 'minItems': 0, 'items': True, 'uniqueItems': False},
        'nested_not': {'not': {'anyOf': [{'type': 'string'}, {'type': 'number'}]}},
        'positive_min': {'type': 'array', 'minItems': 1},
        'genuine_allof': {'allOf': [{'type': 'array'}, {'minItems': 1}]},
        'value_sensitive': {'type': 'array', 'const': [None]},
        'oneof_overlap': {'oneOf': [{'type': ['string', 'array']}, {'type': 'array', 'minItems': 0}]},
    }[variant]
    condition = {'required': [name], 'properties': {name: test}}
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
        if variant in ('zero', 'allof', 'anyof', 'oneof', 'any_items', 'nested_not'):
            assert run.returncode == 2 and not dst.exists(), (dialect, name, variant, run.stdout, run.stderr)
            assert '必須23項目を同時に許可しません' in run.stderr, run.stderr
            stops += 1
        else:
            assert run.returncode == 0 and sorted(p.name for p in dst.iterdir()) == sorted(FILES), run.stderr
            schemas = [json.loads((dst / f).read_text()) for f in FILES]
            for schema in schemas:
                engine.check_schema(schema)
            for rec, role, state in product((False, True), ('1st', '2nd'), ('full', 'short', 'stop')):
                packet = answer(rec, 16, role, state)
                allowed = rec or not engine(condition).is_valid(packet)
                assert engine(schemas[rec]).is_valid(packet) == allowed, (dialect, name, variant, role, state)
                accepted += allowed
                rejected += not allowed
            passes += 1

assert (stops, passes, accepted, rejected) == (54, 36, 384, 48), (stops, passes, accepted, rejected)
print(f'必須配列との矛盾 {stops} 構成では両設定未出力。対照 {passes} 構成で {accepted} 件を受理、値が禁止条件に合う {rejected} 件を拒否。原本不変。')
