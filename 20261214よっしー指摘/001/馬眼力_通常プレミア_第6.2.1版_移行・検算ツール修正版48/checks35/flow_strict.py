"""python3 -B flow_strict.py 展開先。PHPでの照合に加え同梱の合成原本から運用用設定を作る。"""
import json, subprocess, sys, collections
from pathlib import Path
import os
PHP35=os.environ.get("BAGANRIKI_PHP35","php")
root=Path(sys.argv[1]).resolve()
sys.path[:0]=[str(root),str(root/'schema')]
from test_ref import DIALECT_CASES
from test_migration11 import source
from patch_ref import ROW_FIELDS, VERSION_KEYS, R24, patch
data=json.loads(subprocess.check_output([PHP35,str(Path(__file__).with_name('flow_extra.php')),str(root),'--json']))
d=next(d for d in DIALECT_CASES if '2020-12' in d[0])
totals=collections.Counter()
for recovery in (False,True):
    old=source(d,recovery,'base')
    p=old['properties']
    for k,v in zip(VERSION_KEYS,R24,strict=True): p[k]={'const':v}
    for k in ROW_FIELDS:p['horses']['items']['properties'].setdefault(k,{})
    if recovery:
        p.update(rank_sources={},race_id={},ai_role={},snapshot_hash={})
        old['required']=list(p)
    validator=d[1](patch(old,recovery,strict=True))
    for case, role, method, result, packet in data:
        if recovery!=(method=='checkRecovery'): continue
        error=next(validator.iter_errors(packet),None)
        accepted=error is None
        parts=[case, role, method, result, 'strict_accept' if accepted else 'strict_reject']
        print(*parts, '' if accepted else (list(error.path),error.message[:120]))
        totals[(result,parts[-1])]+=1
print(dict(totals))

if totals != {('expected_pass','strict_accept'):6,('expected_reject','strict_reject'):4,
              ('expected_reject','strict_accept'):18}:
    raise SystemExit('厳密設定と運用検査の結果を確認してください')
print('両方の検査を適用して28件一致')
