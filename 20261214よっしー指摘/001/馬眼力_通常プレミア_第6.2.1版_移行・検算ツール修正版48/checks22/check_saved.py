"""python3 -B check_saved.py 展開先 [php]
保存単勝15レースから合成した回答をPHPと移行後のJSON Schemaで照合。
選出時・停止時を同数用意する。上限22はペア出力前に中止すべきケース。
旧任意の枠欄が停止時と矛盾する場合は、明示的に停止するか、正常な値を受け入れること。
"""
import json
import subprocess
import sys
from collections import Counter
from itertools import product
from pathlib import Path
from tempfile import TemporaryDirectory

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
php = sys.argv[2] if len(sys.argv)>2 else 'php'
sys.path[:0] = [str(root), str(root/'schema')]
import quota_checks as qc
from patch_ref import FILES, V62, VERSION_KEYS, NORMAL_KEYS
from test_ref import DIALECT_CASES
from test_migration11 import source, answer
from verify_all import trial
from yellow_621 import project, parse_cases


def build(rid, odds, role, active):
    q = qc.allocate(qc.BASE, len(odds), 1)[1]
    own = q if role == '1st' else qc.second(q, 5)
    f, a, r = trial(rid, project(odds), own if active else None, role, False)
    for obj in [f,a]:
        obj.update(snapshot_hash='0'*64, mode='MIXED' if active else 'UNKNOWN',
                   mode_status='CONFIRMED' if active else 'UNRESOLVED',
                   allocation_mode='MIXED' if active else None, mode_policy_id='review21',
                   target_count=sum(q), role_cap=sum(own) if active else 0,
                   quota=dict(zip('ABD',q)) if active else None, learning_stage='COLLECT_ONLY')
    for obj in [a,r]:
        for h in obj['horses']:
            for ev, family in zip(h['evidence'], ['ability','market']):
                ev['family'] = family
    assert set(a)==set(NORMAL_KEYS)
    return f,a,r


def fields(obj, doc):
    props = doc['properties']
    row_keys = props['horses']['items']['properties']
    part = {k:obj[k] for k in props}
    part['horses'] = [{k:h[k] for k in row_keys} for h in obj['horses']]
    return part


def props(**kw):
    return {'properties':kw}


def conditions():
    on = {'selection_enabled':{'const':True}}
    off = {'selection_enabled':{'const':False}}
    cap = {'maxProperties':22}
    ver = props(prompt_version={'maxLength':57})
    issues = props(validation_issues={'minItems':1})
    yield 'control_stop_cap', off, cap, 'block', None
    yield 'control_stop_version', off, ver, 'pass', None
    yield 'control_active_issues', on, issues, 'pass', None
    yield 'stop_cap', dict(off,role_cap={'const':0}), cap, 'block', None
    yield 'stop_version', dict(off,quota={'type':'null'}), ver, 'pass', None
    yield 'active_issues', dict(on,role_quota={'type':'object'}), issues, 'pass', None
    # 旧設定では値を持たない項目自体を省略できた。新版の停止時は項目が必須。
    for key, val in (('role_cap',{'minimum':1}), ('quota',{'type':'object'}), ('role_quota',{'type':'object'})):
        yield 'legacy_'+key, off, props(**{key:val}), 'check', key


def run(d, name, guard, restriction, expectation, optional, counts):
    uri, engine, _ = d
    with TemporaryDirectory() as temp:
        src = Path(temp)
        dest = src/'out'
        original = {}
        for rec,fn in enumerate(FILES):
            old = source(d,rec,'base')
            if not rec:
                old['allOf'] = [{'if':props(**guard),'then':restriction}]
                if optional: old['required'].remove(optional)
            engine.check_schema(old)
            before = engine(old)
            for role,state in product(('1st','2nd'), ('full',) if rec else ('full','stop')):
                packet = answer(rec,16,role,state)
                packet.update(zip(VERSION_KEYS,V62))
                if not rec:
                    packet.pop('validation_issues')
                    if optional and state=='stop': packet.pop(optional)
                before.validate(packet)
                counts['old_pass']+=1
            original[fn] = json.dumps(old).encode()
            (src/fn).write_bytes(original[fn])
        p = subprocess.run([sys.executable,'-B',str(root/'schema/patch_ref.py'),str(src),str(dest)],
                           capture_output=True,text=True)
        assert all((src/f).read_bytes()==b for f,b in original.items())
        if p.returncode:
            assert p.returncode==2 and FILES[0] in p.stderr and not dest.exists(),p.stderr
            if expectation=='block': assert 'maxProperties' in p.stderr,p.stderr
            counts['stopped' if expectation!='pass' else 'bad_stop']+=1
            return
        counts['written']+=1
        if expectation=='block': counts['bad_write']+=1
        assert sorted(p.name for p in dest.iterdir())==sorted(FILES)
        for rec,fn in enumerate(FILES):
            schema = json.loads((dest/fn).read_bytes())
            engine.check_schema(schema)
            after = engine(schema)
            for f,a,r in records:
                pkt = fields(r if rec else a, schema)
                if not rec: assert set(pkt)==set(NORMAL_KEYS)
                state = 'recovery' if rec else 'active' if a['selection_enabled'] else 'stop'
                err = next(after.iter_errors(pkt),None)
                if err and not counts['bad_'+state]:
                    print('例', name, uri, f['race_id'], f['ai_role'], err.json_path, err.validator, err.validator_value)
                counts[('bad_' if err else 'ok_')+state]+=1


odds = parse_cases((root/'odds_15.json').read_bytes())
assert len(odds)==15 and sum(map(len,odds.values()))==207
records = [build(rid, values, role, active) for (rid,values),role,active in
           product(odds.items(),('1st','2nd'),(True,False))]
test = subprocess.run([php,str(root/'php/cross.php')], input=''.join(json.dumps(v)+'\n' for v in records),
                      capture_output=True,text=True,check=True)
assert len(records)==int(test.stdout)==60
print('PHP 60組を受理。保存単勝15R・207頭、2役、選出時と停止時。採点・回答・旧設定は合成。')
failed = []
for case in conditions():
    counter = Counter()
    for dialect in DIALECT_CASES:
        run(dialect,*case,counter)
    good = not any(k.startswith('bad_') and n for k,n in counter.items())
    print('OK' if good else 'NG',case[0],dict(counter),flush=True)
    if not good: failed.append(case[0])
print('要確認', failed)
raise SystemExit(int(bool(failed)))
