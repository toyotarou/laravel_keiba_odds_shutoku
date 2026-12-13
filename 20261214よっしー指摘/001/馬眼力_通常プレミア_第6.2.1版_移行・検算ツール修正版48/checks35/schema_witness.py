"""ペア移行の事前検査と個別に変換した設定の実際の判定を分離。schema_extra.py と同じフォルダで使う。"""
from pathlib import Path
import os
PHP35=os.environ.get("BAGANRIKI_PHP35","php")
import sys,subprocess,json,runpy,io,contextlib,tempfile
from itertools import product
if not __debug__:
    raise SystemExit('最適化を解除してください')
from schema_extra import pair,DIALECT_CASES,R24,V62,root,FILES
from patch_ref import patch
sys.path.insert(0,str(root))
from yellow_621 import project
args=sys.argv
try:
    sys.argv=['recheck34.py','--php',PHP35]
    with contextlib.redirect_stdout(io.StringIO()):
        fixture=runpy.run_path(str(root/'verification/recheck34.py'))['fixture']
finally:
    sys.argv=args

def example(role,lo=1,n=8,on=True):
    prices={k:1+k for k in range(lo,lo+n)}
    f,a,r=fixture('例',project(prices),prices,role,'CONFIRMED' if on else 'UNRESOLVED')
    a['mode_policy_id']=7
    r.update(mode_status=f['mode_status'],N=f['N'])
    return a,r
tests=0
for d,version,case in product(DIALECT_CASES,(R24,V62),('馬番集合','数値方針ID','停止専用の復旧')):
    docs=pair(d,version,case,False)
    with tempfile.TemporaryDirectory() as work:
        current=Path(work)/'current'
        current.mkdir()
        target=Path(work)/'new'
        for name,doc in zip(FILES,docs):
            (current/name).write_text(json.dumps(doc),encoding='utf8')
        p=subprocess.run([sys.executable,'-B',str(root/'schema'/'patch_ref.py'),'--strict',str(current),str(target)],
                         text=True,capture_output=True)
        made=p.returncode==0
        assert made==(case=='停止専用の復旧'), (d[0],version,case,p.stderr[:300])
        if made:
            models=[d[1](json.loads((target/name).read_bytes())) for name in FILES]
        else:
            assert '作成中止' in p.stderr and not target.exists()
            models=[d[1](patch(doc,bool(i),strict=True)) for i,doc in enumerate(docs)]
        print(d[0],'第24稿' if version==R24 else '6.2版',case,'一括変換',made)
        normal,recovery=models
        if case=='馬番集合':
            for role,lo in (('1st',1),('2nd',9)):
                own=normal.is_valid(example(role,lo)[0])
                other=normal.is_valid(example(role,10-lo)[0])
                print(' ',role,'自分の範囲',own,'相手の範囲',other)
                assert own and not other
                tests+=2
        elif case=='数値方針ID':
            for role in ('1st','2nd'):
                result=[normal.is_valid(dict(example(role)[0],mode_policy_id=k)) for k in (7,8)]
                print(' ',role,'ID 7,8 受理',result)
                assert result==[role=='1st',role=='2nd']
                tests+=2
        else:
            for role in ('1st','2nd'):
                eight=example(role)[0]
                seven,rec=example(role,n=7,on=False)
                result=[normal.is_valid(eight),normal.is_valid(seven),recovery.is_valid(rec)]
                print(' ',role,'通常8頭選出、通常7頭停止、復旧7頭停止',result)
                assert all(result)
                tests+=3
assert tests==84
print('個別の応答確認',tests,'件、一括変換18組、すべて一致。')
