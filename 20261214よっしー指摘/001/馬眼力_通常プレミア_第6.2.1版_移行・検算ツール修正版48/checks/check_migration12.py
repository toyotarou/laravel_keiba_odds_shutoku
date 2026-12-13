"""修正版11で誤拒否を再現した移行CLIの試験。python3 -B checks/check_migration12.py .
第2引数を指定すると、拒否例を新規JSONLファイルに書き出す。部分定義は試験専用。
"""
from collections import Counter
from copy import deepcopy
from itertools import product
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root / 'schema'))
from test_migration11 import source, answer
from test_ref import DIALECT_CASES
from patch_ref import FILES, PREVIOUS, VERSION_KEYS, V62, IDS

def make(dialect, case):
    normal, recovery = [source(dialect, rec, 'combined') for rec in (False, True)]
    dep = 'dependencies' if dialect[2] == 'definitions' else 'dependentSchemas'
    def linked(key, field, cond):
        return {dep:{key:{'properties':{field:cond}}}}
    nrow = normal['properties']['horses']['items']
    nr = nrow['properties']['nonselect_reason']
    if case in ('diag_direct','diag_nested'):
        extra = linked('race_id','validation_issues',{'minItems':1})
        if case == 'diag_direct':
            normal.update(extra)
        else:
            normal['allOf'].append(extra)
    elif case == 'short_nested':
        normal['allOf'].append(linked('selection_enabled','shortfalls',{'minItems':1}))
    elif case == 'quota_nested':
        normal['allOf'].append(linked('race_id','quota',{'type':'object'}))
    elif case == 'version_recovery':
        recovery.update(linked('horses','prompt_version',{'maxLength':57}))
    elif case == 'version_normal':
        normal['allOf'].append(linked('race_id','prompt_version',{'maxLength':57}))
    elif case == 'band_linked':
        for doc in (normal,recovery):
            doc['properties']['horses']['items'].update(linked('tier','band',{'maxLength':1}))
    elif case in ('eligible_type','eligible_description'):
        for doc in (normal,recovery):
            row = doc['properties']['horses']['items']
            cond = row['allOf'][-1]['if']['properties']['eligibility']
            assert cond=={'const':'ELIGIBLE'}
            if case=='eligible_type':
                cond.update(type='string')
            else:
                cond.update(description='有効な根拠あり')
    elif case == 'code_outer':
        nr['properties'] = {'code':{'enum':sorted(PREVIOUS)}}
    elif case == 'reason_duplicate':
        nrow['allOf'].append({'properties':{'nonselect_reason':deepcopy(nr)}})
    elif case!='control':
        raise ValueError(case)
    return normal,recovery

def run_case(dialect, case, tmp, details):
    uri, validator, _ = dialect
    counts = Counter()
    cases=make(dialect,case)
    with TemporaryDirectory(dir=tmp) as work:
        src = Path(work) / 'old'
        out = src.parent / 'new'
        src.mkdir()
        before={}
        for i, (name,doc) in enumerate(zip(FILES,cases)):
            validator.check_schema(doc)
            for role in ('1st','2nd'):
                old = answer(bool(i),16,role,'full')
                old.update(zip(VERSION_KEYS,V62))
                if not i:
                    del old['shortfalls'],old['validation_issues']
                validator(doc).validate(old)
                counts['old_valid']+=1
            before[name]=json.dumps(doc,ensure_ascii=False).encode()
            (src/name).write_bytes(before[name])
        p = subprocess.run([sys.executable,'-B',str(root/'schema'/'patch_ref.py'),str(src),str(out)],
                          capture_output=True,text=True)
        assert all((src/f).read_bytes()==b for f,b in before.items())
        if p.returncode:
            print(case,uri,'STOP',p.returncode,p.stderr[-240:])
            counts['stopped']+=1
            return counts
        counts['written']+=1
        for i,name in enumerate(FILES):
            new=json.loads((out/name).read_bytes())
            validator.check_schema(new)
            check=validator(new)
            states=('recovery',) if i else ('full','empty','short','stop')
            for n,role,state in product((16,17,18),('1st','2nd'),states):
                data=answer(bool(i),n,role, 'full' if i else state)
                k = 'recovery' if i else 'normal'
                counts[k]+=1
                error=next(check.iter_errors(data),None)
                if error is not None:
                    counts[k+'_rejected']+=1
                    counts['n'+str(n)]+=1
                    counts['state_'+state]+=1
                    details.append(dict(test=case,dialect=uri,file=name,n=n,role=role,state=state,
                                        path=error.json_path,validator=error.validator,
                                        schema_path=list(error.absolute_schema_path),message=error.message[:220]))
                if case in ('control','diag_direct'):
                    # A non-empty rank-ID list on a REF horse is invalid, as is a missing rank ID on a ranked horse.
                    for index,wrong in [(0,['e'] if state=='empty' else [])] + ([(16,['e'])] if n>=17 else []):
                        bad=deepcopy(data)
                        bad['horses'][index][IDS]=wrong
                        assert not check.is_valid(bad), (case,n,role,state,index,wrong)
                        counts['invalid_rejected']+=1
    return counts

if not __debug__:
    raise SystemExit('Please run without -O')
totals=Counter()
all_details=[]
stopped=0
with TemporaryDirectory() as tmp:
    for case in ('control','diag_direct','diag_nested','short_nested','quota_nested','version_normal',
                 'version_recovery','band_linked','eligible_type','eligible_description','code_outer','reason_duplicate'):
        details=[]
        counts=sum((run_case(d,case,tmp,details) for d in DIALECT_CASES),Counter())
        totals.update(counts)
        print(case,dict(counts),flush=True)
        for i in FILES:
            error=next((r for r in details if r['file']==i),None)
            if error:
                print('  ',i,error['path'],error['message'][:165],flush=True)
        all_details.extend(details)
        stopped+=counts['stopped']
if len(sys.argv)>2:
    with Path(sys.argv[2]).open('x',encoding='utf-8') as f:
        for row in all_details:
            print(json.dumps(row,ensure_ascii=False),file=f)
print(f"出力停止 {stopped}件、正常例の拒否 {len(all_details)}件。")
if all_details or stopped:
    raise SystemExit(1)
assert totals == dict(old_valid=144, written=36, normal=864, recovery=216, invalid_rejected=300), totals
print("修正版12の移行CLI　3規格36構成。通常864件、復旧216件を受理。対照の不正な順位用IDを300件拒否。")
