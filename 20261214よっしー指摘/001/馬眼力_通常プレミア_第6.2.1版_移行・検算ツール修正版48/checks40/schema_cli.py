"""合成した旧設定を、移行コマンドの引数 --strict で処理する。python3 -B schema_cli.py 展開先"""
import json, sys, subprocess
from pathlib import Path
from tempfile import TemporaryDirectory
from schema_probe import CASES, DIALECT_CASES, R24, V62, FILES, make_inputs, root
d=next(item for item in DIALECT_CASES if '2020-12' in item[0])
n=err=0
print("旧版\t条件\t期待\t終了値\t出力数\t原本不変\t結果")
for version in (R24,V62):
    for case in CASES:
        for ok in (True,False):
            models,_=make_inputs(d,version,case,ok,({},{}))
            with TemporaryDirectory() as tmp:
                src,dst=Path(tmp)/'src',Path(tmp)/'dst'
                src.mkdir()
                original=[json.dumps(m).encode() for m in models]
                for name,data in zip(FILES,original):
                    (src/name).write_bytes(data)
                p=subprocess.run([sys.executable,'-B',str(root/'schema/patch_ref.py'),'--strict',str(src),str(dst)],
                                 capture_output=True)
                same=all((src/name).read_bytes()==b for name,b in zip(FILES,original))
                files=sorted(x.name for x in dst.iterdir()) if dst.exists() else []
                match=same and ((p.returncode==0 and files==sorted(FILES)) if ok
                                else (p.returncode==2 and not dst.exists() and '作成中止'.encode() in p.stderr))
                n+=1
                err+=int(not match)
                print('第24稿' if version==R24 else '第6.2版',case,'作成' if ok else '停止',p.returncode,
                      len(files),same,'一致' if match else '不一致',sep='\t',flush=True)
print(n,'組、不一致',err,file=sys.stderr)
sys.exit(int(bool(err)))
