"""python3 -B checks44/schema44.py 展開先　通常・復旧のID、理由、反証を照合。"""
from collections import Counter
from itertools import product
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

if not __debug__ or len(sys.argv) != 2:
    raise SystemExit('python3 -B checks44/schema44.py 展開先')
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / 'checks35'))
from schema_extra import template, R24, V62, FILES, DIALECT_CASES
from patch_ref import IDS, patch

CASES = ('Tier_A', '確認欄のID', '3系統', '順位用の一部', '順位用の逆順',
         '採点理由', '確認理由', '順位理由', '反証の出典', '反証の理由', '反証の任意性')


def arrange(doc, case, ok):
    row = doc['properties']['horses']['items']['properties']
    if case == 'Tier_A':
        row['tier']['const'] = 'A'
        rule = {'enum': ['e1', 'e2'] if ok else ['e1']}
        row['evidence']['items'] = {'properties': {'evidence_id': rule}}
    elif case in ('確認欄のID', '3系統', '順位用の一部', '順位用の逆順'):
        # 同じ馬の支持系統ごとに別のIDを必要とする。順位用には一部だけでもよい。
        candidates = {'ability': ['a'], 'market': ['b']}
        if case == '確認欄のID' and not ok:
            candidates['market'] = ['a']
        elif case == '3系統':
            candidates['ability'] = ['a', 'b']
            candidates['win_place'] = ['a', 'c'] if ok else ['a', 'b']
        elif case.startswith('順位用'):
            row['evidence']['maxItems'] = 2
            first = {'const': 'b' if ok else 'z'}
            if case == '順位用の一部':
                row[IDS].update(items=first, maxItems=1)
            else:
                key = 'prefixItems' if '2020-12' in doc['$schema'] else 'items'
                row[IDS] = {'type': 'array', key: [first, {'const': 'a'}], 'maxItems': 2}
                # 根拠欄は a → b。順位欄は2つ目の根拠 b から記載してもよい。
                row['evidence'][key] = [{'properties': {'family': {'const': f}}}
                                        for f in ('ability', 'market')]
        row['family_review'] = {'properties': {
            f: {'properties': {'status': {'const': 'SUPPORTED'},
                               'evidence_ids': {'enum': [[v] for v in ids]}}}
            for f, ids in candidates.items()}}
    elif case == '採点理由':
        row['score_evidence']['properties']['H2'] = {'properties': {'reason': {'const': '未取得' if ok else '　 '}}}
    elif case == '確認理由':
        values = ['\u200b', '確認済み'] if ok else ['\u200b', ' ']
        row['family_review'] = {'properties': {'ability': {'properties': {'reason': {'enum': values}}}}}
    elif case == '順位理由':
        row['evidence_rank_reason'] = {'const': '末席' if ok else '\t'}
    elif case.startswith('反証'):
        item = {'properties': {'source_refs': {'maxItems': int(ok)}}}
        if case == '反証の理由':
            item = {'properties': {'reason': {'const': '不利' if ok else ' '}}}
        elif case == '反証の任意性':
            item = False
        row['counterevidence'] = {'minItems': 0 if case == '反証の任意性' and ok else 1, 'items': item}
    else:
        raise AssertionError(case)


def check(d, version, case, ok):
    recovery = version == V62
    doc = template(d, version, recovery)
    arrange(doc, case, ok)
    if case != '確認欄のID':
        try:
            patch(doc, recovery=recovery, strict=True)
        except ValueError as exc:
            if 'evidence' not in str(exc) and 'reason' not in str(exc):
                raise
            return False
        return True
    # --strict の実行。両原本の保持、正常なら両出力、矛盾なら出力先なし。
    with TemporaryDirectory() as tmp:
        src, dst = Path(tmp) / 'src', Path(tmp) / 'dst'
        src.mkdir()
        originals = {}
        for rec, name in enumerate(FILES):
            model = doc if rec == recovery else template(d, version, bool(rec))
            d[1].check_schema(model)
            originals[name] = json.dumps(model).encode()
            (src / name).write_bytes(originals[name])
        cmd = [sys.executable, '-B', root/'schema'/'patch_ref.py', '--strict', src, dst]
        result = subprocess.run(cmd, text=True, capture_output=True)
        assert all((src / name).read_bytes() == originals[name] for name in FILES)
        if result.returncode:
            assert result.returncode == 2 and 'evidence' in result.stderr and not dst.exists(), result.stderr
            return False
        assert sorted(p.name for p in dst.iterdir()) == sorted(FILES)
        for name in FILES:
            json.loads((dst / name).read_bytes())
        return True


counts = Counter()
for d, v, case, ok in product(DIALECT_CASES, (R24, V62), CASES, (False, True)):
    actual = check(d, v, case, ok)
    counts['作成' if actual else '停止'] += 1
    if actual != ok:
        counts['不一致'] += 1
        print(d[0], '通常' if v == R24 else '復旧', case, '作成期待', ok, '実際', actual)
print('設定の照合', '作成', counts['作成'], '停止', counts['停止'],
      '判定', counts['作成'] + counts['停止'], '不一致', counts['不一致'])
raise SystemExit(int(bool(counts['不一致'])))
