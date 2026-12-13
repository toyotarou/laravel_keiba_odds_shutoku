"""PHPの2環境で8本の直接判定を比較。python3 -B check_php.py 展開先 php8.0 php8.4"""
from pathlib import Path
import sys,os,subprocess
home=Path(__file__).parent
root=Path(sys.argv[1]).resolve()
if not __debug__ or len(sys.argv)!=4: raise SystemExit(2)
env=dict(os.environ)
for k in ('ALIAS_JSON','MKT_JSON','ABILITY_JSON','SAMPLE37_JSON','H4_JSON'): env.pop(k,None)
def run(php):
    out={}
    print('PHP',subprocess.check_output([php,'-r','echo PHP_VERSION;'],text=True))
    for name in ('ability','alias','alias_v5','odds_case','ranges','roster','units','numerator_unit'):
        p=subprocess.run([php,str(home/(name+'.php')),str(root)],env=env,stdout=subprocess.PIPE,stderr=subprocess.STDOUT,text=True)
        if p.returncode not in (0,1) or 'Fatal error' in p.stdout or 'Warning:' in p.stdout: raise RuntimeError(p.stdout)
        out[name]=(p.returncode,p.stdout)
        print(name,p.stdout.strip().splitlines()[-1])
    return out
one=run(sys.argv[2])
two=run(sys.argv[3])
changed=[key for key in one if one[key]!=two[key]]
print('終了値または出力の異なる試験',len(changed),'/',len(one),*changed)
print('この比較での終了値0は環境間で一致したことだけを示します。個々の試験の不一致件数も確認してください。')
sys.exit(int(bool(changed)))
