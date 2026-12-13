"""0〜18頭で各固定人気の取消・残存の全組合せを検査。実行例 python3 -B verification/rev39_cancellations.py"""
from itertools import product
from pathlib import Path
import sys

here = Path(__file__).resolve().parent.parent
sys.path.insert(0,str(here))
from quota_checks import BASE, allocate

# 第6.2.1版 第1.2節の基本配分を直接使用。実装の配分表や補充関数を参照せず再計算する。
POLICY = {
    4: [(3,1,0), (2,2,0), (2,1,1)],
    5: [(4,1,0), (3,2,0), (2,2,1)],
    6: [(4,2,0), (3,2,1), (3,2,1)],
    7: [(5,2,0), (3,3,1), (3,3,1)],
}
def expect(a,b,d,ref,mode):
    n=a+b+d+ref
    k=7 if n>=16 else 6 if n>=14 else 5 if n>=9 else min(n,4)
    q=POLICY[k][mode] if k>=4 else (k,0,0)
    caps=(a,b,d)
    old=[min(q[i],caps[i]) for i in range(3)]
    for i,others in ((2,(1,0)),(1,(2,0)),(0,(1,2))):
        for _ in range(max(0,q[i]-caps[i])):
            for j in others:
                if old[j]<caps[j]:
                    old[j]+=1
                    break
    return k,tuple(old),max(0,k-a-b-d)

def main():
    targets = {(a,b,d,r,m):expect(a,b,d,r,m) for a,b,d,r,m in product(range(7),range(7),range(5),range(3),range(3))}
    total=0
    for n in range(19):
        for active in range(1 << n):
            removed = [i+1 for i in range(n) if not active & (1<<i)]
            a=(active & 63).bit_count()
            b=((active>>6) & 63).bit_count()
            d=((active>>12) & 15).bit_count()
            ref=(active>>16).bit_count()
            for mode in range(3):
                want = targets[a,b,d,ref,mode]
                got = allocate(BASE,n,mode,removed)
                if got!=want:
                    raise AssertionError((n,removed,mode,got,want))
                total+=1
        print('固定',n,'頭',3*(1 << n),'条件、全件一致',flush=True)
    if total!=1572861:
        raise AssertionError(total)
    print('取消集合 524,287 通り × 3 モード、配分と不足数',total,'件、不一致 0')
if __name__=='__main__':
    main()
