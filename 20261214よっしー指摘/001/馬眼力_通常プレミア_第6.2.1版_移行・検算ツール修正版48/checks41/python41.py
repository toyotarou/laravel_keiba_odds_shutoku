"""修正版41　帯の左右結合と登録済みの参照値、辞書ビュー、複製、保持情報を照合。"""
import sys
import pickle
from collections import ChainMap, OrderedDict, UserDict, defaultdict, Counter
from copy import copy, deepcopy
from pathlib import Path
from types import MappingProxyType as proxy

if not __debug__:
    raise SystemExit("最適化を外してください")
root=Path(sys.argv[1]).resolve()
sys.path.insert(0,str(root))
import yellow_621 as y
import quota_checks as q

counts=Counter()

def check(tag, expected, f, *args, **kwargs):
    try:
        got=f(*args, **kwargs)
    except ValueError:
        got='拒否'
    assert got==expected, (tag,expected,got)
    counts[tag]+=1

def judge(table,order):
    review,after,_=y.compare(table,order,[70]*len(order),1 if order else 0)
    return review['decision'],after

def same(x):
    return x

def save(x):
    return pickle.loads(pickle.dumps(x))

def union(left, right, order):
    return judge(left|right,order)

class Masked(dict):
    def __getitem__(self,key):
        if key==8: return None
        if key=='B': return ()
        return super().__getitem__(key)

class HiddenChain(ChainMap):
    def __getitem__(self,key):
        if key==8: return None
        if key=='B': return ()
        return super().__getitem__(key)

for n in range(19):
    odds={h:h+1 for h in range(1,n+1)}
    projected=y.project(odds)
    for b in y.BANDS:
        pool=projected['groups'][b]
        order=list(pool)
        baseline=judge(pool,order)
        for wrap in (copy,deepcopy,save,lambda a:a.copy()):
            table=wrap(pool)
            check('複製の判定',baseline,judge,table,order)
            table.clear()
            check('複製後の原表保持',baseline,judge,pool,order)
            if order:
                check('削除履歴の保持','拒否',y.rank2,table)
        for wrap in (proxy,lambda a:a.items().mapping):
            check('読取専用',baseline,judge,wrap(pool),order)
        for h in pool:
            marked={h:None}
            want=judge(y.project(odds,[h])['groups'][b],order)
            for shape in (dict,ChainMap,OrderedDict,lambda x:defaultdict(None,x),UserDict):
                for wrap in (same,proxy):
                    front=wrap(shape(marked))
                    check('左の欠測を保持して拒否','拒否',union,front,pool,order)
                    check('右の欠測を採用',want,union,pool,front,order)
                    check('同じ固定値の結合',baseline,union,wrap(shape({h:pool[h]})),pool,order)
                    check('元の表を保持',baseline,judge,pool,order)
                    assert dict(front)==marked
odds={h:h+1 for h in range(1,10)}
full=y.project(odds)['groups']['B']
role={'A':list(range(1,7)),'B':[7,8,9],'D':[]}
for cls in (Masked,HiddenChain):
    for wrap in (same,proxy):
        for combine in (lambda d,s:ChainMap(d,s),lambda d,s:ChainMap({},d,s),lambda d,s:ChainMap(d)):
            src=wrap(combine(cls(full),full))
            check('参照矛盾を比較前に拒否','拒否',judge,src,list(full))
            check('参照矛盾を順位計算前に拒否','拒否',y.rank2,src)
            for variant in (src,src.items()):
                target=full.copy()
                check('参照矛盾を転記前に拒否','拒否',target.update,variant)
                assert target==full and target.missing==full.missing
            bad=wrap(combine(cls(role),role))
            check('参照矛盾を統合前に拒否','拒否',q.merge_example,list(odds),[bad],(3,2,0),mode=1)
print(dict(counts),'合計',sum(counts.values()),'不一致 0')
