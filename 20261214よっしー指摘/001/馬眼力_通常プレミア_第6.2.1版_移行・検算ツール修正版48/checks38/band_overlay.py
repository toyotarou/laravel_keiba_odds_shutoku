"""修正版37。既定値の裏に隠れた⑧を、帯の結合手順で検出するか。"""
from collections import ChainMap, defaultdict, Counter
from pathlib import Path
from types import MappingProxyType
import sys
sys.path.insert(0, str(Path(sys.argv[1] if len(sys.argv)>1 else Path(__file__).resolve().parents[1]/'orig').resolve()))
import yellow_621 as y
B = y.project({h:h+1 for h in range(1,10)})['groups']['B']
def overlay(kind):
    front={7:B[7],9:B[9]}
    return ChainMap(defaultdict(lambda:None,front) if kind=='missing' else Counter(front),B)

def check(action,source):
    x=B.copy()
    try:
        if action=='direct': x=source
        elif action=='update': x.update(source)
        elif action=='ior': x |= source
        elif action=='or': x=x|source
        elif action=='items': x.update(source.items())
        elif action=='proxy': x.update(MappingProxyType(source))
        verdict,order,points=y.compare(x,[7,8,9],[70]*3,1)
        return (verdict['decision'],order,points)
    except ValueError:
        return 'REJECT'
if __name__=='__main__':
    errors = 0
    for kind in ('missing','zero'):
        print(kind,'⑧の実際の読出値',overlay(kind)[8])
        for action in ('direct','update','ior','or','items','proxy'):
            src=overlay(kind)
            result=check(action,src)
            print(kind,action,result)
            errors += (result!='REJECT' or 8 in src.maps[0])
    print('期待する拒否と不一致',errors,'/ 12')
    sys.exit(bool(errors))
