"""通常・復旧の厳密スキーマとPHPを併用。保存9頭立ての単勝以外は合成。
使用例 python3 -B combined_extra.py 修正版35の展開先
実際の入力・AI・公開処理には接続しない。仕様上不成立の例が受理されたら終了値1。
"""
from pathlib import Path
import os
PHP35=os.environ.get("BAGANRIKI_PHP35","php")
import json,sys,subprocess,runpy,io,contextlib,hashlib
from tempfile import TemporaryDirectory
from copy import deepcopy
from collections import Counter
if not __debug__:
    raise SystemExit('最適化を解除してください')
root=Path(sys.argv[1]).resolve()
sys.path[:0]=[str(root),str(root/'schema')]
from patch_ref import FILES, ROW_FIELDS, VERSION_KEYS, R24, write_pair
from test_migration11 import source
from test_ref import DIALECT_CASES
from yellow_621 import project,summary
from quota_checks import merge_example

def engines():
    d=DIALECT_CASES[-1]
    with TemporaryDirectory() as tmp:
        src=Path(tmp)/'old'
        dst=Path(tmp)/'converted'
        src.mkdir()
        for rec,name in enumerate(FILES):
            doc=source(d,rec,'base')
            p=doc['properties']
            for key,value in zip(VERSION_KEYS,R24):
                p[key]={'const':value}
            if rec:
                p.update(rank_sources={},race_id={},ai_role={},snapshot_hash={})
                doc['required']=list(p)
            for key in ROW_FIELDS:
                p['horses']['items']['properties'].setdefault(key,{})
            (src/name).write_text(json.dumps(doc),encoding='utf-8')
        write_pair(src,dst,strict=True,require_full=True)
        print("規格",d[0],"第24稿相当の合成設定を変換")
        return [d[1](json.loads((dst/name).read_bytes())) for name in FILES]

def retrieve():
    args=sys.argv
    try:
        sys.argv=['recheck34.py','--php',PHP35]
        with contextlib.redirect_stdout(io.StringIO()):
            module=runpy.run_path(str(root/'verification/recheck34.py'))
    finally:
        sys.argv=args
    rid,odds=next((k,v) for k,v in module['cases'].items() if len(v)==9)
    view=project(odds)
    return rid,odds,view,module['fixture']

def refresh(f,a,r):
    f.pop('snapshot_hash',None)
    digest=hashlib.sha256(json.dumps(f,sort_keys=True).encode()).hexdigest()
    for obj in (f,a,r):
        obj['snapshot_hash']=digest
    r['base_ranks']=deepcopy(a['band_ranks'])
    r['horses']=[{k:row[k] for k in ROW_FIELDS} for row in a['horses']]

def build(role,case):
    f,a,r=fixture(rid,view,odds,role,'CONFIRMED')
    row=next(x for x in a['horses'] if x['horse_no']==h)
    finish=f'h{h}_finish'
    price=f'h{h}_win_odds_6'
    if case=='V2_PRICE_ONLY':
        row['score_evidence']['V2']['source_refs']=[price]
    if case=='V2_ABILITY_ONLY':
        row['score_evidence']['V2']['source_refs']=[finish]
    if case=='BAD_FACT' or case=='NO_SOURCES_BAD_FACT':
        row['evidence'][0]['facts'][0]['value']=1
    if case=='NO_SOURCES_BAD_FACT':
        for key in ('source_dict','source_table','source_registry'):
            f.pop(key,None)
    if case in ('MISSING','OTHER_SINGLE','OTHER_TWO'):
        # 7番人気だけ能力記録なし。6分前のみでは時系列変化も判断できない。
        if role=='1st':
            del f['source_dict']['entries'][finish]
        else:
            f['source_table']['rows']=[x for x in f['source_table']['rows'] if x[0]!=finish]
        row['scores'].update(H1=None,V2=None)
        for key in ('H1','V2'):
            row['score_evidence'][key]=dict(source_refs=[],reason='過去走なし')
        row['family_review']['ability'].update(status='DATA_MISSING',source_refs=[],evidence_ids=[],reason='過去走なし')
        rest=[v for v in a['band_ranks']['B'] if v!=h]
        if case=='MISSING':
            row.update(evidence=[],tier='UNVERIFIED',eligibility='UNVERIFIED',rank_basis='NOT_RANKED',
                       evidence_rank_evidence_ids=[],explanation='能力資料と比較時点が不足')
            order=rest
        else:
            refs=[price]
            facts=[dict(source_ref=price,value=float(odds[h]))]
            if case=='OTHER_TWO':
                prev=f'h{h}_win_odds_9'
                value=round(float(odds[h])+2,1)
                if role=='1st':
                    f['source_dict']['entries'][prev]=dict(f='win_odds',v=value,s=9,h=[h],scope='HORSE',unit='odds',dependency_role='SIGNAL')
                else:
                    f['source_table']['rows'].append([prev,'win_odds',value,9,[h],'HORSE','odds','SIGNAL'])
                refs.insert(0,prev)
                facts.insert(0,dict(source_ref=prev,value=value))
            row['evidence']=[dict(evidence_id='e1',family='market',dependency_group='単勝',source_refs=refs,facts=facts,
                observation='市場比較（支持加速を根拠にしない）',interpretation='9分前から6分前に単勝が短縮',
                market_claim=dict(kind='OTHER',metric=None))]
            row['family_review']['market'].update(status='SUPPORTED',source_refs=refs,evidence_ids=['e1'],reason='単勝短縮')
            row['scores']['H2']=8
            row['score_evidence']['H2']=dict(source_refs=refs,reason='単勝短縮')
            order=[h]+rest
        row.update(summary(row['scores']))
        for key in ('band_ranks','evidence_band_ranks','selection_ranks'):
            a[key]['B']=order.copy()
        a['yellow_reviews']['B']=dict(incumbent=order[1] if len(order)==3 else None,
              challenger=order[2] if len(order)==3 else None,decision='EVIDENCE_BASIS' if len(order)==3 else 'NO_BOUNDARY')
        a['public_candidates']=a['selection_ranks']['A'][:3]+order[:2]
        for item in a['horses']:
            if item['band']!='B': continue
            pick=item['horse_no'] in a['public_candidates']
            item.update(public_candidate=pick,nonselect_reason=None if pick else
              dict(code='UNVERIFIED' if item['tier']=='UNVERIFIED' else 'BAND_QUOTA',reason='資料不足' if item['tier']=='UNVERIFIED' else '枠外'))
    refresh(f,a,r)
    return f,a,r

program=r"""
use App\Support\Baganriki\Bands621 as B;
require $argv[1];
function probe($name, ...$args) {
    try { B::$name(...$args); return 'OK'; }
    catch(InvalidArgumentException $e) { return $e->getMessage(); }
}
while (($s=fgets(STDIN))!==false) {
    $pair=json_decode($s,true,64,JSON_THROW_ON_ERROR);
    $result=[probe('checkFrozenPair',$pair[0][0],$pair[1][0],true)];
    foreach ($pair as [$f,$a,$r]) $result[]=[
        probe('checkYellowInput',$f,true),probe('checkReply',$f,$a,true),probe('checkRecovery',$f,$r,true)];
    echo json_encode($result,JSON_THROW_ON_ERROR),PHP_EOL;
}
"""
rid,odds,view,fixture=retrieve()
h=next(no for no,rank in view['pop'].items() if rank==7)
print(rid,'9頭立て、7番人気は馬番',h,'6分前単勝',odds[h])
validators=engines()
tests={'BASE':True,'BAD_FACT':False,'NO_SOURCES_BAD_FACT':False,
       'V2_PRICE_ONLY':False,'V2_ABILITY_ONLY':False,'MISSING':True,'OTHER_TWO':True,'OTHER_SINGLE':False}
pairs={k:[build(role,k) for role in ('1st','2nd')] for k in tests}
for left,right in zip(pairs['MISSING'],pairs['OTHER_SINGLE'],strict=True):
    assert left[0]==right[0], '比較条件の違い'
    assert h not in left[1]['public_candidates'] and h in right[1]['public_candidates']
print('資料不足と1時点だけで支持を申告したケースは各役ごとに入力をハッシュまで同一にして比較')
out=subprocess.run([PHP35,'-r',program,str(root/'php/Bands621.php')],text=True,capture_output=True,
    input=''.join(json.dumps(p)+'\n' for p in pairs.values()),check=True)
count=Counter()
passed={name:[] for name in pairs}
for (case,expected),line in zip(tests.items(),out.stdout.splitlines(),strict=True):
    both,*result=json.loads(line)
    print(case,'両役入力',both)
    for packet,checks in zip(pairs[case],result,strict=True):
        f,a,r=packet
        print(' ',f['ai_role'],'B候補',a['public_candidates'][3:],'単独入力',checks[0])
        for kind,val,ans,php in zip(('通常','復旧'),validators,(a,r),checks[1:],strict=True):
            schema=val.is_valid(ans)
            actual=(both=='OK' and checks[0]=='OK' and php=='OK' and schema)
            passed[case].append(actual)
            if case=='OTHER_SINGLE':
                assert both==checks[0]=='OK' and schema and php=='BANDS621_MARKET_COMPARISON'
            if case=='NO_SOURCES_BAD_FACT':
                assert both==checks[0]==php=='BANDS621_SOURCE_REQUIRED'
            issue=expected!=actual
            count['不一致' if issue else '一致']+=1
            print('  ',kind,'設定',schema,'PHP',php,'受理期待',expected,'不一致' if issue else '一致')
# 各馬は独立した根拠1件、一致加点0。好順位が同じなら馬番昇順の試験条件で両役を統合。
mergeprogram=r"""
use App\Support\Baganriki\Bands621 as M;
require $argv[1];
while (($line=fgets(STDIN))!==false) {
    [$runners,$active,$out]=json_decode($line,true,64,JSON_THROW_ON_ERROR);
    M::checkMerge($runners,$active,$out,'MIXED');
    echo "OK",PHP_EOL;
}
"""
payload=[]
print('以下は合成回答での統合実験。1頭1系統・一致加点0の場合のみ。')
for case in ('MISSING','OTHER_TWO','OTHER_SINGLE'):
    assert len(passed[case])==4
    if not all(passed[case]):
        assert case=='OTHER_SINGLE' and not any(passed[case])
        print(case,'4回答とも根拠検査で拒否。統合しない。')
        continue
    packets=pairs[case]
    f=packets[0][0]
    ranks=[t[1]['selection_ranks'] for t in packets]
    q=tuple(f['quota'][b] for b in 'ABD')
    candidates,shortfalls=merge_example(list(odds),ranks,q,mode=1)
    assert shortfalls==(0,0,0)
    final={}
    for b in 'ABD':
        best={}
        for data in ranks:
            for i,no in enumerate(data[b],1):
                best[no]=min(best.get(no,99),i)
        final[b]=sorted(best,key=lambda no:(best[no],no))
    assert tuple(no for b,n in zip('ABD',q) for no in final[b][:n])==candidates
    merged=dict(public_candidates=candidates,band_order=final,selection_enabled=True,
                actual_quota=f['quota'],allocation_mode='MIXED',shortfalls=[],fill=[])
    assert tuple(candidates[3:])=={'MISSING':(1,5),'OTHER_TWO':(4,1)}[case]
    print(case,'統合候補',candidates,'B帯',candidates[3:])
    payload.append(json.dumps([f['runners'],list(odds),merged]))
probe=subprocess.run([PHP35,'-r',mergeprogram,str(root/'php/Bands621.php')],text=True,capture_output=True,
                     input='\n'.join(payload)+'\n',check=True)
assert len(payload)==2 and probe.stdout.splitlines()==['OK']*2 and sum(count.values())==32
print('統合処理で形式と枠を確認',len(payload),'件すべて通過。回答の根拠は統合前に検査する必要あり。')
print('合計',sum(count.values()),dict(count))
sys.exit(int(bool(count['不一致'])))
