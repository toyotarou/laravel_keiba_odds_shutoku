"""第6.2.1版の独立検算。Python 3.10以上。配備・通信・投票なし。"""
import sys
import re
import hashlib
import json
from collections import Counter, UserDict
from dataclasses import replace
from decimal import Decimal as D, localcontext
from fractions import Fraction as F
from itertools import permutations, product
from pathlib import Path

if not __debug__:
    raise SystemExit("検査のため、-O と PYTHONOPTIMIZE を外して実行してください。")
sys.dont_write_bytecode = True
import quota_checks as qc
from yellow_621 import (BANDS, BETA, CAPS, TABLE, compare, parse_cases,
                        project, rank2, score, summary)

ROOT = Path(__file__).resolve().parent
SCHEMA = 'baganriki-v041-r12-2-w2-score7-yellow-v2-bands621'
VERSION = SCHEMA + '-20261213'
REVISION = 'SCORE7_YELLOW_BANDS621_20261213'
MARKET_HASH = '696fd26c9fd8dbf55737bab77fec2c16ed714b2e240f35d38786665d757134b0'
TOP = ('schema_version,prompt_version,ai_role,race_id,snapshot_hash,selection_enabled,mode,'
       'mode_status,allocation_mode,mode_policy_id,target_count,role_cap,quota,role_quota,'
       'learning_stage,horses,band_ranks,evidence_band_ranks,selection_ranks,yellow_reviews,'
       'public_candidates,shortfalls,validation_issues')
HORSE = ('horse_no,band,tier,eligibility,family_review,evidence,counterevidence,scores,score_evidence,'
         'score_status,total_score,observed_sum,observed_cap,rank_basis,rank_reason,'
         'evidence_rank_evidence_ids,evidence_rank_reason,public_candidate,nonselect_reason,explanation')


def reject(fn, *args, **kwargs):
    try:
        fn(*args, **kwargs)
    except ValueError:
        return
    raise AssertionError('拒否すべき入力を受理　'+fn.__name__)


def texts(spec, prompts):
    need = qc.require
    block = spec.split('―― 共通本文開始 ――\n')
    need(len(block)==2 and block[1].count('―― 共通本文終了 ――')==1,'共通本文の目印不正')
    common = block[1].split('\n―― 共通本文終了 ――')[0]
    values = re.findall(r'(?m)^ *(\d+) +(\d+\.\d+) +(\d+/\d+)$',spec)
    need([(int(r),D(m),F(p)) for r,m,p in values] ==
         [(r,m,p) for r,(m,p) in TABLE.items()], '固定係数表の不一致')
    need(re.findall(r'β ＝ ([0-9.]+)',spec)==[str(BETA)], 'β不一致')
    for key,value in [('schema_version',SCHEMA),('prompt_version',VERSION),('prompt_text_revision',REVISION)]:
        need(re.findall(rf'(?m)^　{key}　(\S+)$',spec)==[value],key+'不一致')
    for part in ('k ＝ (M[r] ÷ O)^β','100 × p[r] × k ÷ (1 − p[r] ＋ p[r] × k)',
                 '0.90 × B100 ＋ 0.10 × Y','18 × (n−1) × total_score ＋ 86 × (2n−rank_x2)',
                 '100 × (n−R) ÷ (n−1)','J(j)＞J(i)ならSWAP','同点または低ければKEEP'):
        need(part in spec, '式または判定の不一致　'+part)
    qc.read_policy(spec)
    shared = []
    for role,p in prompts.items():
        need(p.startswith('あなたは'+role+' AI') and p.count(common)==1, role+' 本文不一致')
        wire = 'SOURCE_DICT_V3' if role=='1st' else 'SOURCE_TABLE_V1'
        need(re.findall(r'(?m)^【送信形式 (\w+)】$',p)==[wire], role+' 付録不正')
        need(re.findall(r'(?m)^schema_version="([^"]+)"。$',p)==[SCHEMA] and
             re.findall(r'(?m)^prompt_version="([^"]+)"。$',p)==[VERSION],role+' 版不正')
        need(('role_cap=target_count、role_quota=quota' if role=='1st'
              else 'role_cap=min(5,target_count)、role_quotaはLaravel指定') in p,role+' 役割枠不正')
        caps = re.findall(r'([HV][1-5]) [^、0-9]*([0-9]+)',next(x for x in p.splitlines() if x.startswith('H1 能力・')))
        need([(k,int(n)) for k,n in caps]==list(CAPS.items()) and sum(CAPS.values())==86,role+' 採点上限不正')
        for token in ('A=1〜6番人気、B=7〜12番人気、D=13〜16番人気、REF=17・18番人気',
                      '6→7・12→13','16→17・17→18','少なくとも一方の凍結値が2.00以上',
                      'REFは根拠があればTier A/B・ELIGIBLEおよびevidenceを保持する',
                      '順位用の根拠IDを1件以上求めるのは、A・B・D所属かつELIGIBLEの馬に限る',
                      'REFERENCE_ONLY','CAL_3IN_ALL_V6','validation_issuesは必ず出力し、問題がなければ[]',
                      'トップレベル必須：'+TOP+'。','各horses必須：'+HORSE+'。',
                      '<<<BAGANRIKI_V041_R8_BEGIN>>>\n{JSON}\n<<<BAGANRIKI_V041_R8_END>>>'):
            need(token in p,role+' 必須条件なし　'+token)
        for old in ('D=11番人気以下','B=7～10','CAL_3IN_14_18','SCREEN_MEDIAN','20261201-r24',
                    '20261108-5-05-2-11','高配当の比較用','validation_issues は本当に問題があるときだけ'):
            need(old not in p,role+' 旧条件が残存　'+old)
        shared.append(p[p.index('【目的】'):p.index('【送信形式 ')])
    need(len(shared)==2 and shared[0]==shared[1],'両役の共通規定の相違')


def test_texts(spec,prompts):
    texts(spec,prompts)
    changes = [(None,'31/52','32/52'), (None,'5・2・0','6・1・0'),
               (None,'5−B枠−D枠','6−B枠−D枠'), ('2nd','min(5,target_count)','min(6,target_count)'),
               ('1st','H2 同馬の支持推移17','H2 同馬の支持推移18'),
               ('1st','少なくとも一方の凍結値が2.00以上','少なくとも一方の凍結値が3.00以上'),
               ('1st','validation_issuesは必ず出力し、問題がなければ[]','validation_issues は本当に問題があるときだけ。')]
    for role, old, new in changes:
        base = prompts[role] if role else spec
        assert base.count(old)==1
        edited = base.replace(old,new)
        reject(texts, spec if role else edited, {**prompts,role:edited} if role else prompts)
    print(f'両本文・7項目・版・固定表の照合、意図的な変更{len(changes)}件の検出　合格')


def test_invalid():
    def example(prices='{"1":"2.0","18":"2.0"}', order='[1,18]'):
        return '[{"race_id":"r","win6_by_horse":'+prices+',"rank_order":'+order+'}]'
    assert list(parse_cases(example())['r'])==[1,18]
    assert parse_cases(example('{"18":1,"1":1.25}','[18,1]'))['r'][1]==D('1.25')
    bad = [example('{"1":'+s+',"18":"2.0"}') for s in
           ('true','false','null','"0.9"','"0"','"-1"','"NaN"','NaN','Infinity','""','" 1"','{}','[]')]
    bad += [example('{"19":"2.0","18":"2.0"}','[18,19]'),example('{"0":"1","18":"2"}','[0,18]'),
            example('{"1":"4","01":"1","18":"2"}'),example('{"1":"4","1":"1","18":"2"}'),
            example('{"1":"4","\\u0031":"1","18":"2"}'),example().replace('"r"', '"q","race_id":"r"'),
            example()[:-1]+','+example()[1:]]
    bad += [example(order=o) for o in ('[true,18]','[1.0,18]','[1e0,18]','[18,1]','[1,1]','[1,17]','[1]')]
    for item in bad:
        reject(parse_cases,item)
    for o in (True,False,None,0,-1,D('NaN'),D('Infinity'),'0.9'):
        reject(score, 1, o)
    print(f'単勝・馬番・人気順・重複キー等の異常入力{len(bad)}件を拒否　合格')


def test_zero_cases():
    """正式な0頭と取得失敗の区別。正常な前後のレースを一緒に検算できる。"""
    normal = dict(race_id='R1',win6_by_horse={'2':'3.2'},rank_order=[2])
    empty = dict(race_id='R0',win6_by_horse={},rank_order=[])
    zero = empty | {'status':'NO_RUNNERS'}
    after = normal | {'race_id':'R2'}
    parsed = parse_cases(json.dumps([normal,zero,after]))
    assert list(parsed) == ['R1','R0','R2'] and parsed['R0'] == {}
    assert project(parsed['R0'])['reason'] == 'NO_RUNNERS'
    assert parsed['R1'] == parsed['R2'] == {2:D('3.2')}
    assert parse_cases(json.dumps([zero])) == {'R0':{}}
    bad = [empty, zero | {'status':None}, zero | {'status':'MISSING'}, zero | {'status':True},
           zero | {'win6_by_horse':[]}, zero | {'rank_order':{}}, zero | {'rank_order':[2]},
           zero | {'win6_by_horse':{'2':'3.2'}}, zero | {'other':1},
           after | {'status':'NO_RUNNERS'}, after | {'status':'READY'}, zero | {'race_id':'R1'},
           {k:v for k,v in zero.items() if k != 'rank_order'}]
    for case in bad:
        reject(parse_cases, json.dumps([normal,case]))
    reject(parse_cases, json.dumps([zero,zero]))
    print(f'明示した0頭の単独・混在を受理。未確認の空入力・状態矛盾・重複等{len(bad)+1}件を拒否　合格')


def test_formula():
    for r,(m,p) in TABLE.items():
        with localcontext() as ctx:
            ctx.prec = 160
            assert score(r,m).c == D(100*p.numerator)/D(p.denominator)
    for r,o,val in [(1,'3.2','59.615385'),(13,'71.4','7.051282'),(6,20,'15.963073'),
                    (9,22,'21.441469'),(17,140,'4.791836'),(18,150,'5.790476'),
                    (7,'32.6','9.979011'),(8,'40.4','9.979011')]:
        assert f'{score(r,o).c:.6f}'==val
    assert project({})['reason']=='NO_RUNNERS'
    for n in range(1,19):
        data=project({i:str(i+2) for i in range(1,n+1)})
        assert len(data['rows'])==data['count']==n and len(data['top'])==min(6,n)
        assert data['valid_counts']==dict(A=min(6,n),B=max(0,min(n,12)-6),D=max(0,min(n,16)-12))
        if n==13:
            assert data['ranks']['D']=={13:2} and data['rows'][12]['status']=='READY'
    tied = {7:score(7,'32.6'),8:score(8,'40.4'),9:score(9,60)}
    assert rank2(tied)=={7:3,8:3,9:6}
    assert compare(tied,[7,8,9],[70,70,62],1)[0]['decision']=='KEEP'
    # 前版の60桁丸めでは同順位になった、同じpを持つ2頭の境界例。
    near = {**tied,7:score(7,'32.6'+'0'*58+'1')}
    assert rank2(near)=={8:2,7:4,9:6} and compare(near,[7,8,9],[70,70,62],1)[0]['decision']=='SWAP'
    # 全体6・7位同値なら順位は6.5のまま、表示上の参考上位は人気順で切る。
    edge=project({1:'1',2:'2',3:'3',4:'4',5:'32.7',6:'42.9',7:'43',8:'43'})
    assert edge['boundary_tie'] and edge['global_ranks'][5]==edge['global_ranks'][6]==13
    assert 5 in edge['top'] and 6 not in edge['top']
    # 式を分数で直接計算し、整数判定の大小と同点を比較。
    count=0
    for n in range(2,7):
        for gap,ri,rj in product(range(87),range(2,2*n+1),range(2,2*n+1)):
            diff=F(-90*gap,86)+F(5*(ri-rj),n-1)
            j=-18*(n-1)*gap+86*(ri-rj)
            assert (diff>0,diff==0)==(j>0,j==0)
            count+=1
    print(f'全18係数・0〜18頭・同値・近接値・上位6頭の境界・整数比較{count:,}通り　合格')


def saved_data(spec):
    raw=(ROOT/'odds_15.json').read_bytes()
    cases=parse_cases(raw.decode('utf-8'))
    qc.require(hashlib.sha256(raw).hexdigest()==MARKET_HASH,'保存単勝ファイルが照合済み原本と異なります')
    assert len(cases)==15
    totals=Counter()
    for rid,odds in cases.items():
        out=project(odds)
        assert out['count']==len(odds)==len(out['rows'])
        assert all(0<v.c<100 for group in out['groups'].values() for v in group.values())
        totals.update({b:len(group) for b,group in out['groups'].items()})
        for row in out['rows']:
            ref=row['win_rank']>=17
            assert (row['rank_x2'] is None)==ref and row['status']==('UNAVAILABLE' if ref else 'READY')
        # 照合用の別計算。保存入力には表示桁で切らず全体と各帯を確認。
        with localcontext() as ctx:
            ctx.prec=95
            check={}
            for h,r in out['pop'].items():
                m,p=TABLE[r]
                l=(D(p.numerator)/D(p.denominator-p.numerator)).ln()+BETA*(m.ln()-odds[h].ln())
                check[h]=100/(1+(-l).exp())
                assert abs(check[h]-out['groups'][qc.band(r)][h].c)<D('1e-85')
            for ranks in [out['global_ranks'],*out['ranks'].values()]:
                for h,rx in ranks.items():
                    assert rx==1+sum((check[k]>=check[h])+(check[k]>check[h]) for k in ranks)
    assert totals=={'A':90,'B':82,'D':31,'REF':4}
    print('保存単勝15レース・207頭の照合と再計算　合格　A90頭 B82頭 D31頭 参考4頭')
    test_horse_notices(cases)
    test_pool_and_quota(cases)
    odds=cases['20261108-5-05-2-11']
    test_rank_inputs(odds)
    test_revision4_inputs(odds)
    test_revision6_inputs(odds)
    test_saved_comparisons(cases)
    test_missing_groups(cases)
    assert [odds[k] for k in range(1,19)]==[D(x) for x in spec.split('馬番①から⑱の順の単勝（倍）\n')[1].splitlines()[0].strip().split('、')]
    return odds


def test_horse_notices(cases):
    """欠測・取消の馬番一覧を通常のリスト、使い切りの列、再通知で照合する。"""
    missing = cancelled = rejected = 0
    for rid, odds in cases.items():
        frozen = list(odds)
        full = project(odds)
        # 混戦、片役。A・B・D全馬を適格とし、帯内は固定人気順。
        order = dict(A=frozen[:6], B=frozen[6:12], D=frozen[12:16])
        for rank, h in enumerate(frozen, 1):
            affected = qc.band(rank)
            out = project(odds, [h])
            assert out == project(odds, iter([h])) == project(odds, iter([h,h])), (rid,h,'欠測')
            assert out['count'] == len(frozen)-1 and out['groups'][affected][h] is None
            assert out['top'] is None and out['global_ranks'] == dict.fromkeys(frozen)
            for b in BANDS:
                expected = dict.fromkeys(order[b]) if b==affected else full['ranks'][b]
                assert out['ranks'][b] == expected
                assert out['valid_counts'][b] == (0 if b==affected else len(order[b]))
            missing += 1

            if affected == 'REF':
                continue
            # 枠の再計算には固定人気、候補からの除外には馬番を使う。
            live = [[x for x in order[b] if x!=h] for b in BANDS]
            capacities = [len(g) for g in live] + [len(frozen[16:])]
            target, quota, short = qc.allocate(qc.BASE, len(frozen), 1, [rank])
            assert (target,quota,short) == qc.reference(capacities, 1)
            picks = tuple(x for g,q in zip(live,quota,strict=True) for x in g[:q])
            assert len(picks)==target and h not in picks
            for notices in ([h], iter([h]), iter([h,h])):
                got = qc.merge_example(frozen, [order], quota, notices, mode=1)
                assert got == (picks,(0,0,0)), (rid,h,'取消',got)
            cancelled += 1
    assert (missing,cancelled)==(207,203)

    # ①とTrueや1.0を先に集合化すると混在を見逃す。②は正しい範囲内だが欠番。
    odds = {1:'2',9:'3',16:'4'}
    args = (list(odds), [dict(A=list(odds), B=[], D=[])], (1,0,0))
    bad = ([True],[1.0],[9.0],[1,True],[1,1.0],[1,D('1')],['1'],[None],[0],[19],[2],[1,2])
    for values in bad:
        for form in (list,iter):
            reject(project, odds, form(values))
            reject(qc.merge_example, *args, form(values))
            rejected += 2
    assert qc.merge_example(*args, iter([1,9,1])) == ((16,),(0,0,0))
    assert project(odds, iter([1,9,1])) == project(odds,[1,9])
    print(f'欠測{missing}件・取消{cancelled}件でリストとイテレータ、再通知が一致。'
          f'不正馬番の入力{rejected}件を拒否　合格')


def test_pool_and_quota(cases):
    """再点検で見つかった誤入力を拒否し、正しい取消枠と帯内比較は維持する。"""
    f = list(cases['20261108-5-08-2-1'])
    assert len(f) == 14 and f[11] == 4
    roles = [dict(A=f[:6], B=f[6:12], D=f[12:16])]
    q = qc.allocate(qc.BASE, 14, 1, [12])[1]
    assert q == (3,2,0)
    assert qc.merge_example(f, roles, q, iter([4,4]), mode=1) == ((2,13,5,1,3),(0,0,0))
    assert qc.merge_example(f, roles, list(q), [4])[0] == (2,13,5,1,3)
    assert qc.merge_example(f, roles, (3,2,1), mode=1)[0] == (2,13,5,1,3,10)
    for wrong in ((3,2,1), (3,2,False), (3,2,0.0), (3,2,-1), (3,2), None):
        reject(qc.merge_example, f, roles, wrong, [4])
    reject(qc.merge_example, f, roles, (3,2,1), [4], mode=1)
    reject(qc.merge_example, f, roles, (4,1,0), [4], mode=1)
    reject(qc.merge_example, f, roles, q, [4], mode=True)
    assert qc.merge_example(f, roles, (4,1,0), [4], mode=0)[0] == (2,13,5,7,1)

    odds = cases['20261108-5-05-2-11']
    groups = project(odds)['groups']
    d, ref = groups['D'], groups['REF']
    assert set(d) == {15,1,18,6} and set(ref) == {10,13}
    for pool in (d, dict(d)):
        rv, selected, points = compare(pool, [1,15], [69,66], 1)
        assert (rv['decision'], selected, points) == ('SWAP', [15,1], (4070,4080))
    for bad in (d | ref, d | {10:None}, {1:d[1],15:d[15]}, d | {6:ref[10]},
                d | {6:d[1]}, d | {6:groups['B'][17]}, {1:score(13,45),15:score(17,100)}):
        reject(compare, bad, [1,15], [69,66], 1)
    reject(compare, ref, [10,13], [69,66], 1)
    reject(compare, project(odds,list(ref))['groups']['REF'], [10,13], [69,66], 1)
    missing = project(odds,list(d))['groups']['D']
    assert compare(missing,[1,15],[69,66],1)[0]['decision'] == 'YELLOW_UNAVAILABLE'
    del missing[6]
    reject(compare, missing, [1,15], [69,66], 1)
    empty = project({1:'2'})['groups']['D']
    assert compare(empty,[],[],0)[0]['decision'] == 'NO_BOUNDARY'
    print('取消後の統合枠・モード・D帯の母数・参考馬混入の追加検査　合格')


def test_rank_inputs(odds):
    """空配列だけが正しい空順位。壊れた順位から補充馬を作らない。"""
    frozen = tuple(odds)
    role = dict(A=[7,9,4], B=[11,3,17,14], D=[15])
    q = (3,3,1)
    def merge(row):
        return qc.merge_example(frozen, [row], q, mode=1)
    assert merge(role) == ((7,9,4,11,3,17,15),(0,0,0))
    assert merge({b:tuple(v) for b,v in role.items()}) == merge(role)
    assert merge(role | {'D':[]}) == ((7,9,4,11,3,17,14),(0,0,0))
    count = 0
    for b,order in role.items():
        for bad in ('', {}, {order[0]:1}, set(), set(order), frozenset(order), None,
                    bytes(order), bytearray(order), memoryview(bytes(order)), [[]], [False]):
            reject(merge, role | {b:bad})
            count += 1
    for invalid in (None, {}, ['ABD'], [None], [['A','B','D']]):
        reject(qc.merge_example, frozen, invalid, q, mode=1)
        count += 1
    for removed in (None, '', {}, {1:1}, b'', bytes([1]), bytearray([1]), memoryview(bytes([1]))):
        reject(qc.allocate, qc.BASE, 14, 1, removed)
        count += 1
    assert qc.allocate(qc.BASE,14,1,iter([1,1])) == (5,(3,2,0),0)
    print(f'順位表・役割・取消人気の異常入力{count}件を拒否。正しい空配列での補充と取消再通知　合格')


def test_revision4_inputs(odds):
    """誤った通知・固定人気・素点の形式で、選出や比較の結果を変えない。"""
    # 辞書のキーだけを読むと、{15:False} でも⑮が消え、⑭が補充される。
    args = (tuple(odds), [dict(A=[7,9,4], B=[11,3,17,14], D=[15])], (3,3,1))
    for notices in ({}, {15:False}, {15:True}, UserDict(), UserDict({15:False})):
        reject(qc.merge_example, *args, cancelled=notices, mode=1)
        reject(project, odds, missing=notices)
    for notices, last, decision in (([],15,'SWAP'), ([15,15],14,'YELLOW_UNAVAILABLE')):
        assert qc.merge_example(*args, cancelled=notices, mode=1) == ((7,9,4,11,3,17,last),(0,0,0))
        pool = project(odds, missing=notices)['groups']['D']
        assert compare(pool, [1,15], [69,66], 1)[0]['decision'] == decision

    # 直接作った帯でも、単勝が同じなら⑦が⑧より上位。辞書への登録順は問わない。
    pool = {8:score(8,20), 7:score(7,20)}
    review, selected, points = compare(pool, [8,7], [68,67], 1)
    assert (review['decision'], selected, points) == ('KEEP', [8,7], (1396,1206))
    reject(compare, {8:score(7,20), 7:score(8,20)}, [8,7], [68,67], 1)
    reject(compare, {7:score(7,21), 8:score(8,20)}, [8,7], [68,67], 1)
    assert compare({8:score(7,20), 7:score(8,21)}, [8,7], [68,67], 1)[0]['decision'] == 'SWAP'
    # 表示桁では同じでも、元値に差があれば馬番よりオッズ順を優先する。
    near = '20.' + '0'*60 + '1'
    assert compare({8:score(7,20), 7:score(8,near)}, [8,7], [68,67], 1)[0]['decision'] == 'SWAP'
    reject(compare, {7:score(7,near), 8:score(8,20)}, [8,7], [68,67], 1)

    # 部分欠測も馬ごとの対応が必要。順序のない集合等を根拠順位に読み替えない。
    d = project(odds)['groups']['D']
    for marks, decision in (([69,66],'SWAP'), ([69,None],'EVIDENCE_BASIS')):
        result = compare(d, [1,15], marks, 1)
        assert result[0]['decision'] == decision
        assert compare(d, [1,15], tuple(marks), 1) == result
    for bad in ({None,69}, frozenset([None,69]), {None:69,66:66}, {1:69,15:66},
                '69', bytes([69,66]), iter([69,66]), None, (66,69), (69,False)):
        reject(compare, d, [1,15], bad, 1)
    print('取消・欠測の辞書、単勝順・同値順の逆転、素点の形式不正を拒否。リストとタプルの比較結果が一致　合格')


def test_revision6_inputs(odds):
    """固定人気の渡し間違い、凍結記録と内部計算値の不一致を拒否する。"""
    data = project(odds)
    by_horse = dict(sorted(data['pop'].items()))
    assert by_horse[10] == 17
    q = (3,3,1)
    invalid = [dict(A=[2,4,5], B=[10,11,12], D=[15])]
    valid = [dict(A=[2,4,5], B=[17,11,12], D=[15])]
    reject(qc.merge_example, list(odds), invalid, q, mode=1)
    bad_sources = (by_horse, UserDict(by_horse), by_horse.keys(), by_horse.values(),
                   set(by_horse), frozenset(by_horse))
    for bad in bad_sources:
        reject(qc.merge_example, bad, invalid, q, mode=1)
    # 登録順が偶然合っていても辞書は辞書として拒否する。
    reject(qc.merge_example, data['pop'], valid, q, mode=1)
    for ok in (list(odds),tuple(odds),iter(odds)):
        assert qc.merge_example(ok, valid, q, mode=1) == ((2,4,5,17,11,12,15),(0,0,0))

    pool = data['groups']['D']
    row = pool[15]
    frozen = row.frozen
    args = ([1,15],[69,66],1)
    altered = replace(score(13,'42'), frozen=frozen)
    # ⑮の固定単勝は33.5、①の馬番の True は通常のタプル比較で 1 と等しくなる。
    assert frozen[12:14] == ((15,D('33.5')),(1,D('43.2')))
    bad_rows = [altered, replace(row,ratio=altered.ratio), replace(row,p=F(1,4)),
                replace(row,c=altered.c), replace(row,c=D('NaN')), replace(row,c=F(row.c)),
                replace(row,ratio=D('1')), replace(row,p=D('0.1')), replace(row,win_rank=13.0),
                replace(row,frozen=()), replace(row,frozen=list(frozen)),
                replace(row,frozen=frozen[:13]+((True,D('43.2')),)+frozen[14:]),
                replace(row,frozen=frozen[:12]+((15,33.5),)+frozen[13:])]
    rejected = 0
    for original in (pool,dict(pool)):
        for bad in bad_rows:
            broken = original.copy()
            broken[15] = bad
            reject(compare, broken, *args)
            rejected += 1
        # 非適格の⑥も順位の母数。比較する2頭だけの検査では不十分。
        broken = original.copy()
        broken[6] = replace(pool[6], c=D('0'))
        reject(compare, broken, *args)
        rejected += 1
        assert compare(original,*args)[1:] == ([15,1],(4070,4080))
    # 全頭欠測時にも、固定表そのものの型・頭数・単勝順・重複を確認する。
    missing = project(odds,missing=list(pool))['groups']['D']
    for bad in (None, (), list(frozen), frozen+frozen[:1], (None,)+frozen[1:],
                ((1,D('1')),)+frozen[1:], ((7,D('0.9')),)+frozen[1:],
                ((7,D('NaN')),)+frozen[1:], ((7,5.5),)+frozen[1:],
                (frozen[1],frozen[0])+frozen[2:]):
        broken = missing.copy()
        broken.frozen = bad
        reject(compare, broken, *args)
        rejected += 1
    assert compare(missing,*args)[0]['decision'] == 'YELLOW_UNAVAILABLE'
    print(f'固定人気順の辞書・ビュー・集合{len(bad_sources)+1}件、凍結表・強化値の不整合{rejected}件を拒否　合格')

    # False の馬を .keys() 等で取り出してしまう前に、フラグ表とそのビューを拒否する。
    count = 0
    for flags in ({}, {15: False}, {15: True}, UserDict({15: False}), {1: 15}):
        for view in (flags.keys(), flags.items(), flags.values()):
            reject(qc.merge_example, list(odds), valid, q, cancelled=view, mode=1)
            reject(qc.allocate, qc.BASE, len(odds), 1, removed=view)
            reject(project, odds, missing=view)
            count += 3
    assert count == 45
    print(f'取消・欠測・取消人気の辞書ビュー{count}件を拒否　合格')


def test_saved_comparisons(cases):
    """同一Tierで2頭が適格と仮定。帯全頭の順位を使い、90％＋10％を分数で照合する。"""
    decisions = Counter()
    for odds in cases.values():
        data = project(odds)
        for b in BANDS:
            pool, ranks = data['groups'][b], data['ranks'][b]
            n = len(pool)
            direct = {h:score(data['pop'][h],odds[h]) for h in reversed(pool)}
            for i,j in permutations(pool,2):
                advantage = F(5 * (ranks[i]-ranks[j]), n-1)
                for gap in range(12):
                    swap = advantage > F(90 * gap, 86)
                    order, marks = [i,j], [70,70-gap]
                    result = compare(pool,order,marks,1)
                    assert result == compare(direct,order,tuple(marks),1)
                    review, selected, _ = result
                    assert selected == ([j,i] if swap else [i,j])
                    assert review['decision'] == ('SWAP' if swap else 'KEEP')
                    decisions[review['decision']] += 1
    assert decisions == {'KEEP':8634,'SWAP':2190}
    print('保存単勝と仮の採点10,824通りで全頭計算・直接比較・分数判定が一致（KEEP 8,634、SWAP 2,190） 合格')


def test_missing_groups(cases):
    """強化値の全頭欠測と所属不明を区別。異常入力は判定や補充に進めない。"""
    checked = 0
    for odds in cases.values():
        groups = project(odds, missing=iter(odds))['groups']
        for b in BANDS:
            pool = groups[b]
            order = list(pool)
            marks = [60] * len(pool)
            q = min(1,len(pool))
            for valid in (pool, pool.copy()):
                rv, selected, points = compare(valid,order,marks,q)
                assert rv['decision'] == ('YELLOW_UNAVAILABLE' if len(pool)>1 else 'NO_BOUNDARY')
                assert selected == order and points == ()
            if pool:
                reject(compare, dict(pool), order, marks, q)
                reject(compare, dict(pool), [], [], None, enabled=False)
                altered = pool.copy()
                altered.pop(order[-1])
                reject(compare, altered, [], [], 0)
                assert list(pool) == order
            checked += 1
        ref = groups['REF']
        if ref:
            for invalid in (ref.copy(),dict(ref),groups['D'] | ref):
                reject(compare, invalid, list(ref), [60]*len(ref), 1)
    reject(compare, {1:None,15:None}, [1,15], [69,66], 1)
    reject(compare, {15:score(13,40),10:None}, [15,10], [69,66], 1)
    assert compare({},[],[],0)[0]['decision'] == 'NO_BOUNDARY'
    assert checked == 45
    print(f'全頭欠測と空帯を含む{checked}帯で元データ・コピーを照合。所属不明、母数変更、参考馬混入を拒否　合格')


def test_boundary(spec,odds):
    out=project(odds)
    a,b,d,ref=(out['groups'][k] for k in (*BANDS,'REF'))
    pop=out['pop']
    assert set(ref)=={10,13} and pop[17]==9 and pop[18]==15
    for key,expected in [('A',[7,4,9,5,8,2]),('B',[14,17,11,3,16,12]),('D',[15,1,18,6])]:
        ranks=out['ranks'][key]
        assert sorted(ranks,key=ranks.get)==expected
        assert ''.join(chr(i+9311) for i in expected) in spec
    assert out['valid_counts']=={'A':6,'B':6,'D':4}
    ref_missing=project(odds,[10])
    assert ref_missing['top'] is None and ref_missing['count']==17 and ref_missing['ranks']==out['ranks']
    broken=project(odds,[16])
    assert broken['valid_counts']==dict(A=6,B=0,D=4) and broken['count']==17
    assert broken['ranks']['D']==out['ranks']['D'] and set(broken['ranks']['B'].values())=={None}
    table,limit=qc.read_policy(spec)
    q1=qc.allocate(table,18,1)[1]
    q2=qc.second(q1,limit)
    assert q1==(3,3,1) and q2==(1,3,1)
    events=set()
    def trial(pool,order,marks,q,decision,**kw):
        before=order.copy()
        rev,after,points=compare(pool,order,marks,q,**kw)
        pair=(None,None) if decision in ('NO_BOUNDARY','SELECTION_DISABLED') else (order[q-1],order[q])
        assert rev==dict(decision=decision,incumbent=pair[0],challenger=pair[1])
        assert before==order
        if decision=='SWAP':
            before[q-1:q+1]=reversed(before[q-1:q+1])
        assert before==after
        assert bool(points)==(decision in ('KEEP','SWAP'))
        events.add(decision)
        return after,points
    am=[69,66,60,50,40,30]
    o1=[9,4,5,8,7,2]
    o2=[8,7,2,5,9,4]
    trial(a,o1,am,q1[0],'KEEP')
    swapped,js=trial(a,o2,am,q2[0],'SWAP')
    assert swapped==[7,8,2,5,9,4] and js==(6382,6800)
    trial(a,o2,am,0,'NO_BOUNDARY')
    trial(a,o2[:1],am[:1],1,'NO_BOUNDARY')
    trial(a,o2,am,None,'SELECTION_DISABLED',enabled=False)
    trial(a,o2,am[:-1]+[None],1,'TIER_MISMATCH',tier_ok=False)
    trial(a,o2,am[:-1]+[None],1,'EVIDENCE_BASIS')
    trial(a|{4:None},o2[:-1],am[:-1],1,'YELLOW_UNAVAILABLE')
    trial(a,o2[:-1],am[:-1],1,'SWAP')
    def merged(o):
        return sorted(o1,key=lambda h:(min(o1.index(h),o.index(h)),h))[:q1[0]]
    assert merged(swapped)==[7,9,4] and merged(o2)==[8,9,4]
    o3=[9,7,4,2,5,8]
    assert merged(o3)==[9,4,7] and merged(trial(a,o3,am,1,'SWAP')[0])==[7,9,4]
    bm=[76,74,69,68,65,60]
    base=[14,17,12,16,11,3]
    # ⑨取消で⑦④⑧。別の試験で⑯の強化値が欠測なら⑫を維持する。
    roles = [dict(A=[9,4,5], B=[14,17,16], D=[15,18]),
             dict(A=[7,8,2,5,9,4], B=[14,17,16], D=[18,15])]
    for notices in ([9], iter([9]), iter([9,9])):
        assert qc.merge_example(list(odds),roles,q1,notices)==((7,4,8,14,17,16,15),(0,0,0))
    unavailable = project(odds,iter([16]))['groups']['B']
    assert trial(unavailable,base,bm,3,'YELLOW_UNAVAILABLE')==(base,())
    complete=dict(H1=18,H2=12,H3=9,H4=7,H5=4,V2=7,V5=3)
    part=summary(complete|{'H4':None})
    assert part==dict(score_status='partial',total_score=None,observed_sum=53,observed_cap=75)
    trial(b,base,bm[:-1]+[part['total_score']],3,'EVIDENCE_BASIS')
    assert summary(complete)['total_score']==60
    assert trial(b,base,bm[:-1]+[summary(complete)['total_score']],3,'SWAP')==([14,17,16,12,11,3],(6210,6292))
    assert summary(dict.fromkeys(CAPS))['observed_cap']==0
    for field in CAPS:
        for invalid in (True,-1,CAPS[field]+1):
            reject(summary, complete|{field:invalid})
    b0=[14,17,11,16,12,3]
    assert trial(b,b0,bm,3,'KEEP')==(b0,(6726,6292))
    def split(order):
        lo=[h for h in order if 7<=pop[h]<=10]
        hi=[h for h in order if 11<=pop[h]<=12]
        if len(lo)<2 or not hi: return order[:3]
        return [h for h in order if h in lo[:2]+hi[:1]]
    assert split(b0)==[14,17,16] and split([14,17,11,3])==[14,17,11]
    assert trial(d,[1,15],[69,66],1,'SWAP')==([15,1],(4070,4080))
    assert len(events)==7
    print('7判定の優先順・両馬番・部分欠測・訂正後の再比較・両役の末席・統合例　合格')


def main():
    specfiles=list(ROOT.glob('*第6.2.1版.txt'))
    qc.require(len(specfiles)==1,'第6.2.1版の仕様書を一つだけ置いてください')
    spec=specfiles[0].read_text(encoding='utf-8')
    prompts={r:(ROOT/f'premium_{r}_6.2.1.txt').read_text(encoding='utf-8') for r in ('1st','2nd')}
    test_texts(spec,prompts)
    test_invalid()
    test_zero_cases()
    qc.run(spec)
    test_formula()
    test_boundary(spec,saved_data(spec))
    print('第6.2.1版の独立検算に合格。サーバーへの組込み、実際の予想・配信・成績は対象外です。')


if __name__=='__main__':
    try:
        main()
    except (ValueError, KeyError, IndexError, OSError, ArithmeticError) as exc:
        sys.exit('検算不合格　'+str(exc))
