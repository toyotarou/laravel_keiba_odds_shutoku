"""標準時からの時差、秒未満と日付境界を変え、凍結上限と15,000件の利用時刻を照合。"""
import os,sys
from pathlib import Path
from datetime import datetime,timedelta,timezone
import json,subprocess,random
rng=random.Random(62139)
def make(t,ns):
    shift=rng.choice([-1380,-780,-600,-240,-30,-15,-1,0,1,45,180,330,480,540,600,720,765,840,1320])
    x=t.astimezone(timezone(timedelta(minutes=shift)))
    dt=x.strftime(rng.choice(['%Y%m%d','%Y-%m-%d']))+rng.choice(['T',' ','t'])+x.strftime(rng.choice(['%H%M%S','%H:%M:%S']))
    off=x.strftime('%z')
    if not shift and rng.randrange(2): off=rng.choice('zZ')
    elif shift%60==0 and rng.randrange(2): off=off[:3]
    elif rng.randrange(2): off=off[:3]+':'+off[3:]
    frac=rng.choice('.,')+str(ns).zfill(9)+'0'*rng.randrange(8)
    return rng.choice(['','\t',' '])+dt+frac+rng.choice(['',' '])+off+rng.choice(['',' ','\r\n'])
def examples():
    for i in range(15000):
        t=rng.choice([1709251199,1797141840,1798761599,1798761600,1803772799,1803772800,1835395200])*10**9+rng.randrange(10**9)
        delta=rng.choice([-10**9-1,-2,-1,0,1,2,10**9+1])
        def stamp(n):
            sec,ns=divmod(n,10**9)
            return make(datetime.fromtimestamp(sec,tz=timezone.utc),ns)
        yield json.dumps([stamp(t),stamp(t+delta),delta<=0])
data='\n'.join(examples())+'\n'
code=r"""
require 'php/Bands621.php';
$fn=new ReflectionMethod('App\\Support\\Baganriki\\Bands621','absoluteTime');
if(PHP_VERSION_ID<80100)$fn->setAccessible(true);
$n=$m=0;
while($line=fgets(STDIN)){
    [$a,$b,$ok]=json_decode($line,true,64,JSON_THROW_ON_ERROR);
    $p=$fn->invoke(null,$a); $q=$fn->invoke(null,$b); $n++;
    if ($p===null||$q===null||$ok!==($q[0]<$p[0]||($q[0]===$p[0]&&strcmp($q[1],$p[1])<=0))) {
        if ($m<4) var_dump($a,$b,$p,$q,$ok);
        $m++;
    }
}
echo PHP_VERSION," ",$n," cases, ",$m," mismatches",PHP_EOL;
exit((int)($m>0));
"""
subprocess.run([os.environ.get('CHECK_PHP','php'),'-r',code],input=data,text=True,
               check=True, cwd=Path(sys.argv[1]).resolve())
