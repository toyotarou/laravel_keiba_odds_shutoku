"""移行の複数条件、元版、参考馬の位置を同時に変える独立の追加試験。"""
import json
import sys
from collections import Counter
from copy import deepcopy
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory
if not __debug__:
    raise SystemExit("最適化は無効にしてください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / "schema"))
from patch_ref import FILES, IDS, R24, V62, V621, VERSION_KEYS, PREVIOUS, write_pair
from test_migration11 import source, answer
from test_ref import DIALECT_CASES


def make(dialect, rec, version, variant):
    doc = source(dialect, rec, 'combined')
    dep = "dependencies" if dialect[2] == "definitions" else "dependentSchemas"
    doc['patternProperties']['_version$']['maxLength'] = len(version[1])
    for name, literal in zip(VERSION_KEYS, version):
        doc['properties'][name]['const'] = literal
    # 既知の版IDの複製・旧上限・空配列・停止枠の制限が同時に存在。
    fields = {'prompt_version': {'const': version[1], 'maxLength': len(version[1])}}
    if not rec:
        fields.update(quota={'type':'object'}, role_quota={'type':'object'}, role_cap={'minimum':1},
                      shortfalls={'minItems':1}, validation_issues={'minItems':1})
    doc.setdefault('allOf', []).append({dep: {'horses': {'allOf': [
        {dep: {'schema_version': {'properties': fields}}}]}}})
    row = doc['properties']['horses']['items']
    row['allOf'][-1]['if']['properties']['eligibility'] = {
        'description':'有効な根拠あり', 'type':'string',
        **({'const':'ELIGIBLE'} if variant=='anyOf' else {'enum':['ELIGIBLE']})}
    repeat = {'band':{'maxLength':1}, IDS:{'minItems':1}}
    if not rec:
        nr = row['properties']['nonselect_reason']
        if variant == 'oneOf':
            nr['oneOf'] = nr.pop('anyOf')
        nr['properties'] = {'code':{'enum': sorted(PREVIOUS)}}
        nr['allOf'] = [{'properties':{'code':{'enum':sorted(PREVIOUS)}}}]
        repeat['nonselect_reason'] = deepcopy(nr)
    row[dep] = {'tier':{'allOf':[{'properties':repeat}]}}
    return doc


def test(dialect, version, variant, counts):
    engine = dialect[1]
    old = [make(dialect, rec, version, variant) for rec in (False, True)]
    with TemporaryDirectory() as tmp:
        src=Path(tmp)
        out=src/'review'
        for i,name in enumerate(FILES):
            engine.check_schema(old[i])
            example=answer(bool(i),16,'1st','full')
            example.update(zip(VERSION_KEYS,version))
            if not i:
                del example['shortfalls'], example['validation_issues']
            engine(old[i]).validate(example)
            (src/name).write_text(json.dumps(old[i]),encoding='utf-8')
        write_pair(src,out,require_full=True)
        counts['pairs']+=1
        for i,name in enumerate(FILES):
            doc=json.loads((out/name).read_text(encoding='utf-8'))
            engine.check_schema(doc)
            validator=engine(doc)
            for n,role,st in product((16,17,18),('1st','2nd'),('full',) if i else ('full','empty','short','stop')):
                data=answer(bool(i),n,role,st)
                data['horses'].reverse()
                validator.validate(data)
                counts['recovery' if i else 'normal']+=1
                if n==16:
                    continue
                # 参考馬が先頭にいても、誤ったID・所属・通常/停止の理由を拒否する。
                wrong=[{IDS:['e']}, {'band':'C'}, {'rank_basis':'EVIDENCE'}]
                if not i:
                    bad='REFERENCE_ONLY' if st=='stop' else 'SELECTION_DISABLED'
                    wrong.append({'nonselect_reason':{'code':bad}})
                for change in wrong:
                    bad=dict(data,horses=[{**data['horses'][0],**change}]+data['horses'][1:])
                    assert not validator.is_valid(bad), (n,role,st,change)
                    counts['rejected']+=1
                assert not validator.is_valid(dict(data,prompt_version=V62[1]))
                counts['rejected']+=1
        for src2,dst2 in ((src,out),(out,src/'again')):
            try:
                write_pair(src2,dst2,require_full=True)
            except ValueError:
                counts['safe_stop']+=1
            else:
                raise AssertionError('既存出力または変換済みの再適用を許可')
        assert not (src/'again').exists()


totals=Counter()
for setting in product(DIALECT_CASES,(R24,V62,V621),('anyOf','oneOf')):
    test(*setting,totals)
assert totals==dict(pairs=18,normal=432,recovery=108,rejected=18*4*(4*5+4),safe_stop=36), totals
print('3規格・3版・2分岐形式の同時試験',dict(totals),'合格')
