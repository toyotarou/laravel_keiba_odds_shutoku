"""厳密移行で1st・2ndに共通する判定方針IDを検査する。
展開したフォルダで python3 -B checks35/policy_more.py . を実行する。
合成した通常・復旧の原本に対し、移行と事前照合をメモリ上で行う。
"""
from collections import Counter
from decimal import Decimal
from itertools import product
import sys

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit('実行例　python3 -B checks35/policy_more.py .')
from schema_extra import DIALECT_CASES, R24, V62, template
from patch_ref import check_shared_input, patch


def cases(valid):
    # 1st側の制約を固定し、2nd側の制約だけを変えて共通値の有無を確認する。
    return (
        ('整数の定数', {'const': 7}, {'type': 'integer' if valid else 'string'}),
        ('数と整数の型', {'type': 'number'}, {'type': 'integer' if valid else 'string'}),
        ('列挙の否定', {'enum': [7, 8]}, {'not': {'enum': [7, 9 if valid else 8]}}),
        ('小数の倍数', {'const': Decimal('7.25')},
         {'multipleOf': Decimal('0.25' if valid else '0.5')}),
        ('真偽と数', {'enum': [7, False]}, {'const': False if valid else 0}),
        ('選択と下限', {'anyOf': [{'const': 5}, {'const': 7}]},
         {'exclusiveMinimum': 6 if valid else 7}),
        ('配列の定数', {'const': [7, 8]}, {'const': [7, 8] if valid else [7, 9]}),
        ('オブジェクトの値', {'const': {'key': 7}},
         {'properties': {'key': {'const': 7 if valid else 8}}}),
    )


def accepts(dialect, version, first, second):
    normal, recovery = [template(dialect, version, rec) for rec in (False, True)]
    normal['allOf'] = [{
        'if': {'properties': {'ai_role': {'const': '1st'}}},
        'then': {'properties': {'mode_policy_id': first}},
        'else': {'properties': {'mode_policy_id': second}},
    }]
    pair = []
    for rec, doc in enumerate((normal, recovery)):
        patch(doc, bool(rec), strict=True, _pair=pair)
    try:
        check_shared_input(pair)
    except ValueError as exc:
        # 他の検査の失敗で偶然止まった場合は成功に数えない。
        if 'mode_policy_id' not in str(exc):
            raise
        return False
    return True


def main():
    counts = Counter()
    errors = 0
    for d, v, valid in product(DIALECT_CASES, (R24, V62), (True, False)):
        for label, one, two in cases(valid):
            result = accepts(d, v, one, two)
            counts['受理' if result else '拒否'] += 1
            if result != valid:
                print('不一致', d[0], '第24稿' if v == R24 else '6.2版',
                      label, '受理期待', valid, '実際', result)
                errors += 1
    print('判定方針ID', sum(counts.values()), dict(counts), '不一致', errors)
    return int(bool(errors) or counts != {'受理': 48, '拒否': 48})


if __name__ == '__main__':
    raise SystemExit(main())
