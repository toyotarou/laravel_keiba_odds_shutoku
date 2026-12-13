"""python3 -B schema_edges.py 展開先　方針ID・根拠・出典の境界条件を検査する。"""
import sys
from collections import Counter
from itertools import product
from pathlib import Path

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit('python3 -B schema_edges.py 展開先')
sys.path.insert(0, str(Path(sys.argv[1]).resolve() / 'checks35'))
from schema_extra import template, R24, V62, DIALECT_CASES
from patch_ref import check_strict_state, reference_index, patch


def policy(d, e):
    # 通常用は4キー、値1だけを許す。復旧用との共通候補を全列挙する。
    vals = [{k: 1 for k, used in zip('abcd', mask) if used} for mask in product((0, 1), repeat=4)]
    for floor, ceiling, edge, external in product(range(5), range(5), ('loop', 'tail', 'pair'), (False, True)):
        if floor > ceiling:
            continue
        left = {'type': 'object', 'properties': {k: {'const': 1} for k in 'abcd'}, 'additionalProperties': False,
                'minProperties': floor, 'maxProperties': ceiling}
        req = {'a': ['b'], 'b': ['c'], 'c': ['a']}
        if edge == 'tail':
            req['d'] = ['a']
        if edge == 'pair':
            req = {'a': ['b'], 'b': ['a'], 'c': ['d'], 'd': ['c']}
        if external:
            req['c'].append('e')
        key = 'dependencies' if 'draft-07' in e[0] else 'dependentRequired'
        right = {'type': 'object', key: req}
        ls, rs = d[1](left), e[1](right)
        expected = any(ls.is_valid(v) and rs.is_valid(v) for v in vals)
        entries = [{'$schema': dialect[0], 'properties': {'mode_policy_id': rule}}
                   for dialect, rule in ((d, left), (e, right))]
        refs = {}
        for doc in entries:
            reference_index(doc, array_dialects=refs)
        try:
            check_strict_state(entries, {'mode_policy_id'}, refs, True, '1st')
            actual = True
        except ValueError as exc:
            if 'mode_policy_id' not in str(exc):
                raise
            actual = False
        yield ('方針ID', d[0], e[0], floor, ceiling, edge, external), expected, actual


def rows(d, version):
    # 位置別の候補に同一の出典を割り当てられない場合と、後続に自由度がある場合を区別。
    def sequence(prefix, tail, count):
        items = [{'enum': list(names)} for names in prefix]
        if '2020-12' in d[0]:
            rule = {'prefixItems': items, 'items': tail}
        else:
            rule = {'items': items, 'additionalItems': tail}
        return dict(rule, minItems=count, uniqueItems=True)

    cases = [('型併記', {'type': ['integer', 'object']}, True),
             ('型不一致', {'type': ['integer', 'string']}, False),
             ('空の根拠可', {'type': 'string'}, True),
             ('断層の出典1種', {'properties': {'source_refs': {'items': {'enum': ['a']}}}}, False),
             ('断層の出典2種', {'properties': {'source_refs': {'items': {'enum': ['a', 'b']}}}}, True),
             ('断層の事実1件', {'properties': {'facts': {'maxItems': 1}}}, False),
             ('断層の事実2件', {'properties': {'facts': {'maxItems': 2}}}, True)]
    for prefix, tail, size in [(('a', 'a', 'bc'), False, 3), (('ab', 'a', 'bc'), False, 3),
                               (('a',), True, 3), (('a',), {'const': 'b'}, 3),
                               (('ab', 'a'), {'enum': ['a', 'b', 'c']}, 3)]:
        rule = sequence(prefix, tail, size)
        # 最小長での候補がないとき、条件を追加しても解はない。
        expected = any(d[1](rule).is_valid(list(v)) for v in product('abc', repeat=size))
        cases.append(('出典' + str(prefix) + str(tail), rule, expected))
    cases.append(('欠測で空の出典可', {'maxItems': 0, 'uniqueItems': True}, True))

    recovery = version == V62
    for label, rule, expected in cases:
        doc = template(d, version, recovery)
        row = doc['properties']['horses']['items']['properties']
        if label.startswith(('出典', '欠測')):
            row['scores']['properties']['H2'] = {'const': None if label.startswith('欠測') else 0}
            row['score_evidence']['properties']['H2'] = {'properties': {'source_refs': rule}}
        else:
            row['tier']['const'] = 'C' if label == '空の根拠可' else 'B'
            row['evidence']['items'] = rule
            if label.startswith('断層'):
                row['family_review'] = {'properties': {'gap': {'properties': {'status': {'const': 'SUPPORTED'}}}}}
        d[1].check_schema(doc)
        try:
            patch(doc, recovery=recovery, strict=True)
            actual = True
        except ValueError as exc:
            if 'evidence' not in str(exc):
                raise
            actual = False
        yield ('馬行', d[0], '6.2' if recovery else '24', label), expected, actual


summary = Counter()
mismatch = 0
for fn, other in ((policy, DIALECT_CASES), (rows, (R24, V62))):
    for d, e in product(DIALECT_CASES, other):
        for context, expected, actual in fn(d, e):
            summary[context[0], '許可' if expected else '停止'] += 1
            if expected != actual:
                mismatch += 1
                print(*context, '期待', expected, '実際', actual)
print('合計', sum(summary.values()), dict(summary), '不一致', mismatch)
raise SystemExit(int(bool(mismatch)))
