"""修正版18の追加回帰試験。展開先を引数に python3 -B verify_branches18.py . で実行。
同梱の合成回答と一時フォルダーを使用。移行対象の原本や本番には接続しない。
予期しない移行成功・正常回答拒否があれば終了コード1を返す。
"""
import json
import subprocess
import sys
import tempfile
from collections import Counter
from itertools import product
from pathlib import Path

if not __debug__:
    sys.exit('最適化せずに実行してください。')
root = Path(sys.argv[1] if len(sys.argv) > 1 else '.').resolve()
sys.path.insert(0, str(root / 'schema'))
from patch_ref import FILES, V62, VERSION_KEYS
from test_migration11 import source, answer
from test_ref import DIALECT_CASES

# 各試験で移行対象を単独で差し替える。最初の3件は既知の対照。
cases = ['直接禁止', '対照57字', '対照1件', '旧版57字', '旧版1件',
         '項目名禁止', '文書内参照', 'anyOf', 'oneOf', 'not-allOf']
names = ('validation_issues', 'public_candidates', 'shortfalls')
migrate = {'対照57字', '対照1件', '旧版57字', '旧版1件'}
failed = 0
for case in cases:
    totals = Counter()
    for dialect, field in product(DIALECT_CASES, names):
        _, validator, defs = dialect
        primary = source(dialect, False, 'base' if field == 'validation_issues' else field)
        recovery = source(dialect, True, 'base')
        predicate = {'type': 'array', 'minItems': 0}
        intervals = [{'maxItems': 0}, {'minItems': 1}]
        if case == '文書内参照':
            primary.setdefault(defs, {})['arr'] = predicate
            predicate = {'$ref': '#/' + defs + '/arr'}
        elif case in ('anyOf', 'oneOf'):
            predicate = {'type': 'array', case: intervals}
        elif case == 'not-allOf':
            predicate = {'type': 'array', 'not': {'allOf': intervals}}
        when = {'required': [field]}
        if not case.startswith('対照'):
            when['properties'] = {field: predicate}
        then = False
        if case.endswith('57字'):
            then = {'properties': {'prompt_version': {'maxLength': 57}}}
        elif case.endswith('1件'):
            then = {'properties': {field: {'minItems': 1}}}
        elif case == '項目名禁止':
            then = {'propertyNames': {'not': {'const': field}}}
        primary['allOf'] = [{'if': when, 'then': then}]
        for schema in (primary, recovery):
            validator.check_schema(schema)
        old = answer(False, 16, '1st', 'full')
        old.update(zip(VERSION_KEYS, V62))
        old.pop(field)
        old.pop('validation_issues', None)
        validator(primary).validate(old)
        totals['旧回答受理'] += 1
        with tempfile.TemporaryDirectory() as folder:
            src = Path(folder)
            dst = src / 'out'
            raw = {f: json.dumps(s).encode() for f, s in zip(FILES, (primary, recovery))}
            for file, data in raw.items():
                (src / file).write_bytes(data)
            run = subprocess.run([sys.executable, '-B', str(root / 'schema' / 'patch_ref.py'),
                                  str(src), str(dst)], text=True, capture_output=True)
            assert all((src / f).read_bytes() == v for f, v in raw.items())
            if run.returncode:
                assert run.returncode == 2 and not dst.exists(), run.stderr
                totals['移行停止'] += 1
                if case in migrate:
                    totals['不適合構成'] += 1
                continue
            assert sorted(p.name for p in dst.iterdir()) == sorted(FILES)
            result = json.loads((dst / FILES[0]).read_text())
            validator.check_schema(result)
            validator.check_schema(json.loads((dst / FILES[1]).read_text()))
            totals['両出力'] += 1
            invalid = False
            for role, state in product(('1st','2nd'), ('full','short','empty','stop')):
                packet = answer(False, 16, role, state)
                if validator(result).is_valid(packet):
                    totals['新回答受理'] += 1
                else:
                    totals['新回答拒否'] += 1
                    invalid = True
            if invalid or case not in migrate:
                totals['不適合構成'] += 1
    failed += totals['不適合構成']
    print(case, ' '.join(f'{k}={n}' for k, n in totals.items()), flush=True)
print(f'全{len(cases)*len(names)*len(DIALECT_CASES)}構成中、不適合{failed}構成。全構成で原本不変。')
sys.exit(1 if failed else 0)
