"""複数の結合表と読取専用ビューの既定値・転記・原表保持を検査。"""
from collections import ChainMap, defaultdict, Counter, UserDict, OrderedDict
from collections.abc import ItemsView
from itertools import product
from types import MappingProxyType as readonly
from pathlib import Path
import sys
sys.path.insert(0,str(Path(sys.argv[1]).resolve()))
import yellow_621 as y, quota_checks as q
class Missing(ChainMap):
    def __missing__(self, k):
        self[k]=None
        return None
class Cached(dict):
    def __missing__(self, k):
        self[k]=None
        return None
class CachedLookup(dict):
    def __getitem__(self, k):
        if k not in self:
            self[k]=None
        return dict.__getitem__(self,k)
class CachedUser(UserDict):
    def __getitem__(self, k):
        return self.data.setdefault(k)
wraps=(lambda x:x,readonly,lambda x:readonly(readonly(x)))
shapes=(ChainMap,dict,OrderedDict,UserDict,lambda d:defaultdict(None,d),Missing,Cached,CachedLookup,CachedUser,lambda d:defaultdict(list,d),Counter)
def attempt(fn,*args):
    try:
        return fn(*args)
    except ValueError:
        return 'reject'
def operation(data,action):
    pool=full.copy()
    if action=='direct':
        pool=data
    elif action=='update':
        pool.update(data)
    elif action=='items':
        pool.update(data.items())
    elif action=='view':
        pool.update(ItemsView(readonly(data)))
    elif action=='ior':
        pool |= data
    elif action=='or':
        pool=pool|data
    return y.compare(pool,[7,8,9],[70]*3,1)
totals=Counter()
odds={h:h+1 for h in range(1,10)}
full=y.project(odds)['groups']['B']
normal=y.compare(full,[7,8,9],[70]*3,1)
options=[{h:v for i,(h,v) in enumerate(full.items()) if m&(1<<i)} for m in range(8)]
for i,make in enumerate(shapes):
    for wrap,upper,mid in product(wraps,options,options):
        hidden=i>=5 and bool(full.keys()-upper.keys()-mid.keys())
        front=make(mid)
        source=readonly(ChainMap(upper,wrap(ChainMap(wrap(front), full))))
        for action in ('direct','update','items','view','ior','or'):
            status=attempt(operation,source,action)
            assert status==('reject' if hidden else normal),(i,action,upper.keys(),mid.keys(),status)
            assert dict(front)==mid
            totals['band_rej' if hidden else 'band_valid']+=1
for i,make in enumerate(shapes):
    for wrap,goal in product(wraps,(5,7)):
        n=9 if goal==5 else 18
        role=dict(A=list(range(1,7)),B=list(range(7,min(n,12)+1)),D=list(range(13,min(n,16)+1)))
        for tag,data,key,fn in [
            ('quota',q.BASE,goal,lambda table:q.allocate(table,n,1)),
            ('mode',dict(enumerate(q.BASE[goal])),1,lambda table:q.allocate({goal:table},n,1)),
            ('role',role,'B',lambda table:q.merge_example(range(1,n+1),[table],q.BASE[goal][1],mode=1)),
            ('odds',odds,8,lambda table:y.project(table)['top'])]:
            expected=fn(data)
            sparse={k:v for k,v in data.items() if k!=key}
            front=make(sparse)
            for upper in ({},{key:data[key]}):
                source=readonly(ChainMap(upper,wrap(ChainMap(wrap(front),data))))
                hidden=i>=5 and not upper
                result=attempt(fn,source)
                assert result==('reject' if hidden else expected),(i,tag,result)
                assert dict(front)==sparse
                totals[tag+('_rej' if hidden else '_valid')]+=1
print(dict(totals),sum(totals.values()))
