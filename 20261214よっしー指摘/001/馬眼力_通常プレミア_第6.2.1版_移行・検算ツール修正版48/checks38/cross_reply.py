"""PHPで使用した合成回答を、同梱の合成原本から厳密移行して得た2設定で検査する。"""
from collections import Counter
from pathlib import Path
from tempfile import TemporaryDirectory
import json,sys,os,subprocess
if not __debug__ or len(sys.argv)!=2:
    raise SystemExit('python3 -B cross_reply.py 展開先')
root=Path(sys.argv[1]).resolve()
sys.path[:0]=[str(root/'checks35'),str(root)]
from schema_extra import template,DIALECT_CASES,FILES,V62,write_pair
from yellow_621 import project,compare
data=subprocess.check_output([os.environ.get('CHECK_PHP','php'),str(Path(__file__).with_name('regression.php')),str(root)],env=dict(os.environ,SAMPLE37_JSON='1'))
pairs=list(map(json.loads,data.splitlines()))
assert len(pairs)==20
book=project({i:i+5 for i in range(1,19)})
expected={h:x for d in book['ranks'].values() for h,x in d.items()}
print('B帯の正常時',compare(book['groups']['B'],list(range(7,13)),[20]*6,3))
for tag,f,a,r in pairs:
    assert all(expected.get(x['horse_no'])==x['rank_x2'] for x in f['yellow_expected_v2']['rows'])
    assert [dict((k,v) for k,v in row.items() if k not in ('public_candidate','nonselect_reason')) for row in a['horses']]==r['horses']
    if tag in ('H4','V2','H2','H3','H5'):
        assert f==next(ff for tt,ff,_,_ in pairs if tt=='complete' and ff['ai_role']==f['ai_role'])
        assert a['horses'][6]['scores'][tag] is None
counts=Counter()
for d in DIALECT_CASES:
    with TemporaryDirectory() as tmp:
        src=Path(tmp)/'src'
        src.mkdir()
        dst=Path(tmp)/'dst'
        for rec,name in enumerate(FILES):
            (src/name).write_text(json.dumps(template(d,V62,bool(rec))),encoding='utf8')
        write_pair(src,dst,require_full=True,strict=True)
        validators=[d[1](json.loads((dst/name).read_bytes())) for name in FILES]
        for tag,f,a,r in pairs:
            for name,model,obj in zip(FILES,validators,(a,r)):
                fault=next(model.iter_errors(obj),None)
                counts[tag,name,fault is None]+=1
                if fault:
                    print(d[0],tag,f['ai_role'],name,fault.json_path, fault.message[:140],flush=True)
print('構造検査の受理状況。元資料の内容はPHP側で別途検査')
for (tag,name,accepted),n in counts.items():
    print(tag,name,'受理' if accepted else '拒否',n)
assert sum(counts.values())==120
assert not any(not accepted and tag in ('complete','ACCEL_RAW','H2_GENUINE') for tag,name,accepted in counts)
