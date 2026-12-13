"""凍結上限と取得時刻を UTC から別々の時差と形式に展開し、PHP が期待結果に合うか調べる。"""
from datetime import datetime, timezone, timedelta
import json

def stamp(sec, offset, sep):
    t, ns = divmod(sec,10**9)
    cur = datetime.fromtimestamp(t, tz=timezone(timedelta(minutes=offset)))
    zone = cur.strftime('%z')
    if sep:
        zone = 'Z' if offset == 0 else zone[:3]+':'+zone[3:]
    frac = ('.'+str(ns).zfill(9)).rstrip('0').rstrip('.') if sep else '.'+str(ns).zfill(9)+'00'
    return cur.strftime('%Y-%m-%dT%H:%M:%S')+frac+zone

zones=[-720,-210,-1,0,1,345,540,840]
for base in (1709251199,1797141840,1798761599,1798761600,1803772799,1803772800,1835395200):
    for zero in (0,999999999):
        for a in zones:
            for b in zones:
                for d in (-10**9-1,-1,0,1,10**9+1):
                    t=base*10**9+zero
                    print(json.dumps([stamp(t,a,True),stamp(t+d,b,False),d<=0]))
