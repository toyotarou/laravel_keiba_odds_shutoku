"""修正版35の厳密移行。実行例 python3 -B schema_extra.py 展開先
必要環境 Python 3.10+、jsonschema 4系。原本は同梱の合成データから一時作成。
期待と実際が異なると終了値1。想定外の実行エラーは不一致と区別する。
"""
import json
import sys
from collections import Counter
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit('最適化なしで実行してください')
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / 'schema'))
from patch_ref import FILES, ROW_FIELDS, R24, V62, VERSION_KEYS, write_pair
from test_migration11 import source
from test_ref import DIALECT_CASES


def template(d, version, recovery):
    doc = source(d, recovery, 'base')
    p = doc['properties']
    for k, value in zip(VERSION_KEYS, version):
        p[k] = {'const': value}
    if recovery:
        p.update(rank_sources={}, race_id={}, ai_role={}, snapshot_hash={})
        doc['required'] = list(p)
    for key in ROW_FIELDS:
        p['horses']['items']['properties'].setdefault(key, {})
    return doc


def pair(d, version, case, control):
    a, b = [template(d, version, rec) for rec in (False, True)]
    def roles(one, two):
        a['allOf'] = [{'if': {'properties': {'ai_role': {'const': '1st'}}},
                       'then': {'properties': one}, 'else': {'properties': two}}]
    if case == '馬番集合':
        def horses(lo):
            limits = {'horse_no': {'minimum': lo, 'maximum': lo+7}}
            return {'horses': {'minItems': 8, 'maxItems': 8, 'items': {'properties': limits}}}
        # 8頭必須。対照はどちらも1〜8。異常例は2ndだけ9〜16で共通の馬がいない。
        roles(horses(1), horses(1 if control else 9))
    elif case == '数値方針ID':
        # 1stで7固定。2ndで最小7なら共通値7、最小8では共通値なし。
        roles({'mode_policy_id': {'const': 7}},
              {'mode_policy_id': {'type': 'integer', 'minimum': 7 if control else 8}})
    elif case == '停止専用の復旧':
        # 通常は選出時8頭以上、停止時7頭以下。復旧は7頭でUNRESOLVEDのみ。
        # UNRESOLVED自体が選出停止を意味する。対照だけ同義のfalseを明示する。
        a['allOf'] = [{'if': {'properties': {'selection_enabled': {'const': True}}},
                       'then': {'properties': {'horses': {'minItems': 8}}},
                       'else': {'properties': {'horses': {'maxItems': 7}}}}]
        p = b['properties']
        p.update(N={'const': 7}, mode_status={'const': 'UNRESOLVED'})
        if control:
            p['selection_enabled'] = {'const': False}
        b['required'] = list(p)
    return a, b


def check(d, version, case, control):
    with TemporaryDirectory() as t:
        src, dst = Path(t) / 'src', Path(t) / 'dst'
        src.mkdir()
        before = [json.dumps(doc).encode() for doc in pair(d, version, case, control)]
        for name, data in zip(FILES, before):
            (src / name).write_bytes(data)
        try:
            write_pair(src, dst, require_full=True, strict=True)
        except ValueError as exc:
            assert not dst.exists()
            written, message = False, str(exc)
        else:
            assert sorted(f.name for f in dst.iterdir()) == sorted(FILES)
            for name in FILES:
                json.loads((dst / name).read_bytes())
            written, message = True, ''
        assert before == [(src / f).read_bytes() for f in FILES]
        return written, message


def main():
    errors = Counter()
    count = 0
    for d, v, c, control in product(DIALECT_CASES, (R24, V62),
                                    ('馬番集合', '数値方針ID', '停止専用の復旧'), (True, False)):
        expected = control or c == '停止専用の復旧'
        actual, reason = check(d, v, c, control)
        count += 1
        tag = '対照' if control else '再現'
        if actual != expected:
            errors[c, tag] += 1
        print(d[0], '第24稿' if v == R24 else '6.2版', c, tag,
              '作成期待', expected, '実際', actual, reason)
    print('検査', count, '不一致', sum(errors.values()), dict(errors))
    return int(bool(errors))


if __name__ == '__main__':
    raise SystemExit(main())
