"""python3 -B validate.py 展開先 [PHP]. 出力スキーマを18頭の合成回答で検査。PHPへ変更後の回答は渡さない。"""
import os, copy
from probe import *
raw = subprocess.check_output([sys.argv[2] if len(sys.argv)>2 else 'php',str(root/'checks38/regression.php'),str(root)],env=dict(os.environ,SAMPLE37_JSON='1'))
samples=[(a,r) for tag,f,a,r in map(json.loads,raw.splitlines()) if tag=='complete']
assert len(samples)==2 and all(len(r['horses'])==18 for p in samples for r in p)
def replies(case):
    for normal,recovery in copy.deepcopy(samples):
        for reply in [normal,recovery]:
            if case=='policy':
                reply['mode_policy_id']={'id':1,'version':1}
            for row in reply['horses']:
                if case=='gap':
                    row['family_review']['ability'].update(status='NO_SUPPORT',evidence_ids=[])
                    row['family_review']['gap'].update(status='SUPPORTED',evidence_ids=['e1'],source_refs=['x','y'])
                    row['evidence'][0].update(family='gap',source_refs=['x','y'],dependency_group='gap',facts=[{'source_ref':'x','value':2},{'source_ref':'y','value':1}])
                elif case=='citations':
                    row['score_evidence']['H2']['source_refs']=['a','b']
        yield normal,recovery
d=next(d for d in DIALECT_CASES if '2020-12' in d[0])
for version,case,ok in itertools.product((R24,V62),('policy','type','gap','citations'),(False,True)):
    with tempfile.TemporaryDirectory() as td:
        src,dst=Path(td)/'src',Path(td)/'dst'
        src.mkdir()
        for s,filename in zip(pair(d,version,case,ok),FILES):
            (src/filename).write_text(json.dumps(s),encoding='utf-8')
        result=subprocess.run([sys.executable,'-B',str(root/'schema'/'patch_ref.py'),'--strict',str(src),str(dst)],capture_output=True,text=True)
        if result.returncode:
            assert not ok and result.returncode==2 and not dst.exists()
            print('停止',case);continue
        validators=[d[1](json.loads((dst/f).read_text(encoding='utf-8'))) for f in FILES]
        for pair_of_replies in replies(case):
            errs=[]
            for v,reply in zip(validators,pair_of_replies):
                err=next(v.iter_errors(reply),None)
                errs.append('OK' if err is None else err.json_path+' '+str(err.validator))
            assert ok==all(r=='OK' for r in errs),errs
            print('24' if version==R24 else '6.2',case, 'control' if ok else 'invalid', pair_of_replies[0]['ai_role'], *errs,sep='\t',flush=True)
