"""Python・JSON Schema・PHPを一括照合する。単勝と人気以外は試験データ。"""
import argparse
import json
from pathlib import Path
import subprocess
import sys
from copy import deepcopy
from itertools import combinations, islice, product

if not __debug__:
    raise SystemExit('-O を外してください')
sys.dont_write_bytecode=True
import verify_62 as core
from yellow_621 import BANDS, CAPS, compare, parse_cases, project, summary
import quota_checks as qc
ROOT=Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT/'schema'))
import test_ref
import test_migration7
import test_migration8
import test_migration9
import test_migration10
import test_patterns10
import test_migration11
from patch_ref import NORMAL_KEYS, patch, V621, need


def trial(rid, yellow, q, role, partial):
    """対応する馬行と順位を合成する。送信用の完全な応答を作る処理ではない。"""
    on=q is not None
    quota=dict(zip(BANDS,q,strict=True)) if on else None
    runners=[dict(horse_no=h,win_rank=r,band=qc.band(r)) for h,r in yellow['pop'].items()]
    frozen=dict(race_id=rid,N=len(runners),ai_role=role,selection_enabled=on,role_quota=quota,runners=runners)
    common=dict(schema_version=core.SCHEMA,prompt_version=core.VERSION,ai_role=role,race_id=rid)
    reply=dict(**common,selection_enabled=on,role_quota=quota,shortfalls=[],validation_issues=[],
               public_candidates=[],band_ranks={},evidence_band_ranks={},selection_ranks={},yellow_reviews={})
    horses={}
    for b,group in yellow['groups'].items():
        order=list(group)
        if role=='2nd':
            order.reverse()
        for i,h in enumerate(order):
            # H4のみ欠測のケースと全点復元後のケースを分離。全馬に試験用根拠を与える。
            points=dict(H1=21-i,H2=10,H3=0,H4=6,H5=3,V2=5,V5=2)
            if partial and b=='B' and i==len(order)-1:
                points['H4']=None
            is_ref=b=='REF'
            basis='NOT_RANKED' if is_ref else 'EVIDENCE' if partial and b=='B' else 'SCORE'
            tier='A' if is_ref and rid=='20261108-5-08-2-6' else 'B'
            ev=[dict(evidence_id='e1')]
            if tier=='A':
                ev.append(dict(evidence_id='e2'))
            horses[h]=dict(horse_no=h,band=b,tier=tier,eligibility='ELIGIBLE',scores=points,
                           score_evidence={k:{} for k in CAPS},evidence=ev,rank_basis=basis,
                           evidence_rank_evidence_ids=[] if is_ref else ['e1'], **summary(points))
        if b=='REF':
            continue
        marks=[horses[h]['total_score'] for h in order]
        rev, selected, _ = compare(group,order,marks,quota[b] if on else None,enabled=on)
        reply['band_ranks'][b]=order
        reply['evidence_band_ranks'][b]=order.copy()
        reply['selection_ranks'][b]=selected
        reply['yellow_reviews'][b]=rev
        if on: reply['public_candidates']+=selected[:quota[b]]
    rec=dict(**common,horses=deepcopy(list(horses.values())),base_ranks=reply['band_ranks'],
             rank_sources=dict.fromkeys(BANDS))
    reply['horses']=list(horses.values())
    for h,t in horses.items():
        yes=h in reply['public_candidates']
        code='SELECTION_DISABLED' if not on else 'REFERENCE_ONLY' if t['band']=='REF' else 'BAND_QUOTA'
        t.update(public_candidate=yes,nonselect_reason=None if yes else dict(code=code,reason='試験用'))
    return [frozen,reply,rec]


def cross():
    need((core.SCHEMA,core.VERSION)==V621,'版の不一致')
    schemas=[patch(test_ref.sample(bool(i)),bool(i)) for i in range(2)]
    validators=[test_ref.Validator(s) for s in schemas]
    table,limit=qc.read_policy(next(ROOT.glob('*第6.2.1版.txt')).read_text(encoding='utf-8'))
    for rid,odds in parse_cases((ROOT/'odds_15.json').read_text(encoding='utf-8')).items():
        yellow=project(odds)
        for mode,partial in [(0,False),(1,False),(2,False),(1,True),(None,False)]:
            first=qc.allocate(table,len(odds),mode)[1] if mode is not None else None
            second=qc.second(first,limit) if first is not None else None
            for role,q in (('1st',first),('2nd',second)):
                data=trial(rid,yellow,q,role,partial)
                for obj,sch,validator in zip(data[1:],schemas,validators,strict=True):
                    # 部分定義に存在するキーだけを投影。PHPには元の検査用データを渡す。
                    sub={k:obj[k] for k in sch['properties']}
                    fields=sch['properties']['horses']['items']['properties']
                    sub['horses']=[{k:row[k] for k in fields} for row in obj['horses']]
                    validator.validate(sub)
                yield json.dumps(data,ensure_ascii=False,separators=(',',':'))


def merge_cases():
    """片役、帯内は固定人気順。全選出対象馬を適格とし、固定後の取消だけを変える。"""
    def cases(frozen, removed):
        runners = [dict(horse_no=h, win_rank=i, band=qc.band(i)) for i,h in enumerate(frozen,1)]
        active = [h for h in frozen if h not in removed]
        groups = (frozen[:6], frozen[6:12], frozen[12:16], frozen[16:])
        role = dict(zip(BANDS,groups[:3],strict=True))
        order = {b:[h for h in g if h in active] for b,g in role.items()}
        caps = [sum(h in active for h in g) for g in groups]
        for mode, label in enumerate(('FIRM','MIXED','VOLATILE')):
            target,q,short = qc.reference(caps, mode)
            expected = tuple(h for b,n in zip(BANDS,q,strict=True) for h in order[b][:n])
            got = qc.merge_example(frozen,[role],q,iter(removed*2),mode=mode)
            need(got == (expected,(0,0,0)) and len(expected)+short == target,
                 f'統合後の頭数または候補が不正 {label} {caps}')
            result = dict(public_candidates=expected, actual_quota=dict(zip(BANDS,q,strict=True)),
                          fill=[],shortfalls=[],band_order=order)
            yield json.dumps([runners,active,result,label],separators=(',',':'))

    odds = parse_cases((ROOT/'odds_15.json').read_text(encoding='utf-8'))
    for prices in odds.values():
        for count in (1,2):
            for removed in combinations(prices,count):
                yield from cases(tuple(prices),removed)
    # 元18頭から、A・B・D・参考の各残数が取り得る全組合せ。全取消と参考馬だけの残存も含む。
    frozen = tuple(odds['20261108-5-05-2-11'])
    groups = (frozen[:6],frozen[6:12],frozen[12:16],frozen[16:])
    for caps in product(*(range(len(g)+1) for g in groups)):
        removed = tuple(h for g,n in zip(groups,caps,strict=True) for h in g[n:])
        yield from cases(frozen,removed)


def eligibility_cases():
    """18頭の各帯から先頭順に残し、適格数・補充・欠員を変えて1役の統合と照合する。"""
    odds = parse_cases((ROOT/'odds_15.json').read_text(encoding='utf-8'))
    frozen = tuple(odds['20261108-5-05-2-11'])
    groups = (frozen[:6],frozen[6:12],frozen[12:16],frozen[16:])
    runners = [dict(horse_no=h,win_rank=i,band=qc.band(i)) for i,h in enumerate(frozen,1)]
    filled_count = short_count = 0
    for caps in product(*(range(len(g)+1) for g in groups)):
        active = [h for g,n in zip(groups,caps,strict=True) for h in g[:n]]
        removed = [h for h in frozen if h not in active]
        for mode, label in enumerate(('FIRM','MIXED','VOLATILE')):
            target, quota, physical = qc.reference(caps, mode)
            q = dict(zip(BANDS,quota,strict=True))
            for eligible in product(*(range(n+1) for n in caps[:3])):
                order = {b:g[:n] for b,g,n in zip(BANDS,groups[:3],eligible,strict=True)}
                picks = {b:list(order[b][:q[b]]) for b in BANDS}
                reserve = {b:list(order[b][q[b]:]) for b in BANDS}
                fills, gaps = [], []
                remaining = dict.fromkeys(BANDS,0)
                for dest, donors in (('D','B'),('B','D'),('A','BD')):
                    # 他帯の補充に出した馬は、元の帯の使用枠には含めない。
                    gap = max(0, q[dest] - len(order[dest]))
                    for donor in donors:
                        while gap and reserve[donor]:
                            h = reserve[donor].pop(0)
                            picks[donor].append(h)
                            fills.append(dict(horse_no=h, actual=donor, requested=dest))
                            gap -= 1
                    if gap:
                        remaining[dest] = gap
                        gaps.append(dict(band=dest, requested=q[dest], filled=q[dest]-gap, missing=gap))
                expected = tuple(h for b in BANDS for h in picks[b])
                missing = tuple(remaining[b] for b in BANDS)
                got = qc.merge_example(frozen,[order],quota,removed,mode=mode)
                need(got == (expected,missing) and len(expected)+sum(missing)+physical == target,
                     f'補充・欠員の不一致 {label} {caps} {eligible}')
                filled_count += bool(fills)
                short_count += bool(gaps)
                result = dict(public_candidates=expected, band_order=order, fill=fills,
                              shortfalls=gaps, actual_quota={b:len(picks[b]) for b in BANDS})
                yield json.dumps([runners,active,result,label],separators=(',',':'))
    need((filled_count,short_count)==(53650,50042),'補充・欠員の試験数が不正')


def check_merges(php, cases, expected):
    """大きい試験集合を一括でメモリに載せず、同じ入力をPHPの3・4引数で確認する。"""
    count = 0
    while rows := list(islice(cases, 2048)):
        p = subprocess.run([php,str(ROOT/'php'/'cross.php'),'--merge'],
                           input=('\n'.join(rows)+'\n').encode(),stdout=subprocess.PIPE,check=True)
        need(p.stdout.strip()==str(len(rows)).encode(),'統合後のPHP照合数不正')
        count += len(rows)
    need(count==expected,'統合試験件数が不正')


def run(php, matrix=False):
    need(test_ref.Validator is not None,'一括試験にはjsonschema 4系が必要です')
    core.main()
    test_ref.check()
    test_migration7.check()
    test_migration8.check()
    test_migration9.check()
    need(",".join(NORMAL_KEYS) == core.TOP and len(set(NORMAL_KEYS)) == 23, "通常用の最上位必須項目が本文と不一致")
    test_migration10.check()
    test_patterns10.check()
    test_migration11.check()
    sys.stdout.flush()
    subprocess.run([php,str(ROOT/'php'/'test_bands621.php')],check=True)
    extra = ROOT / "checks"
    for name in ("check_numeric8.py", "check_numeric9.py", "check_results8.py", "check_roles8.py"):
        subprocess.run([sys.executable, "-B", str(extra/name), str(ROOT), php], check=True)
    subprocess.run([php, str(extra/"check_integration8.php"), str(ROOT)], check=True)
    subprocess.run([php, str(extra/"check_modes9.php"), str(ROOT)], check=True)
    subprocess.run([php, str(extra/"check_original10.php"), str(ROOT)], check=True)
    subprocess.run([php, str(extra/"check_tier11.php"), str(ROOT)], check=True)
    subprocess.run([sys.executable, '-B', str(extra/'check_shared11.py'), str(ROOT), '--php', php], check=True)
    subprocess.run([php, str(extra/"check_tier12.php"), str(ROOT)], check=True)
    subprocess.run([sys.executable, "-B", str(extra/"check_nested12.py"), str(ROOT)], check=True)
    subprocess.run([sys.executable, "-B", str(extra/"check_layers13.py"), str(ROOT)], check=True)
    for name in ("check_required14.py", "check_adjacent14.py", "check_limits14.py", "check_nullable14.py"):
        subprocess.run([sys.executable, "-B", str(extra/name), str(ROOT)], check=True)
    subprocess.run([php, str(extra/"check_mode_copy15.php"), str(ROOT)], check=True)
    for name in ("check_presence15.py", "check_names15.py", "check_shape15.py", "check_more15.py"):
        subprocess.run([sys.executable, "-B", str(extra/name), str(ROOT)], check=True)
    for name in ("check_policy16.php", "check_types16.php"):
        subprocess.run([php, str(extra/name), str(ROOT)], check=True)
    for name in ("check_tier16.py", "check_mixed16.py", "check_exclusion16.py", "check_array_branch17.py", "check_array_branch18.py"):
        subprocess.run([sys.executable, "-B", str(extra/name), str(ROOT)], check=True)
    rows=list(cross())
    need(len(rows)==150,'組合せ数の不一致')
    p=subprocess.run([php,str(ROOT/'php'/'cross.php')],input=('\n'.join(rows)+'\n').encode(),
                     stdout=subprocess.PIPE,check=True)
    need(p.stdout.strip()==b'150','PHP照合数不正')
    print('保存15レース × 両役 × 5状態（本命・混戦・荒れ・混戦の部分欠測・選出停止）')
    print('合成した150組を通常・復旧の部分スキーマとPHP追加検査で照合　合格')
    check_merges(php,merge_cases(),4764+2205)
    print('保存15レースの1頭・2頭取消4,764通り、18頭からの残数2,205通り。PHPの3・4引数で照合　合格')
    if matrix:
        check_merges(php,eligibility_cases(),105840)
        print('有効頭数・適格頭数・3モードの105,840通り（補充あり53,650、欠員あり50,042、重複あり）をPythonとPHPの3・4引数で照合　合格')
        sys.stdout.flush()
        for name in ("check_yellow.py", "check_points.py", "check_numeric7.py", "check_selection7.py"):
            subprocess.run([sys.executable, "-B", str(extra/name), str(ROOT)], check=True)
        subprocess.run([sys.executable, "-B", str(extra/"check_guards.py"), str(ROOT), php], check=True)
        subprocess.run([php, str(extra/"check_reply.php"), str(ROOT)], check=True)
        subprocess.run([php, str(extra/"check_structure7.php"), str(ROOT)], check=True)
        for name in ("check_migration12.py", "check_annotated13.py"):
            subprocess.run([sys.executable, "-B", str(extra/name), str(ROOT)], check=True)
        subprocess.run([sys.executable, "-B", str(extra/"check_enclosing14.py"), str(ROOT)], check=True)
        for name in ("check_ranges13.py", "check_ranges14.py", "check_stop14.py"):
            subprocess.run([sys.executable, "-B", str(extra/name), str(ROOT), php], check=True)
        for name in ("check_repeat15.py", "check_null15.py"):
            subprocess.run([sys.executable, "-B", str(extra/name), str(ROOT)], check=True)
        subprocess.run([sys.executable, "-B", str(extra/"check_cross15.py"), str(ROOT), php], check=True)
        for name in ("check_cancel14.php", "check_disable14.php"):
            subprocess.run([php, str(extra/name), str(ROOT)], check=True)
    print('一括試験完了。実際のサーバーやAI回答の確認は含みません。')


if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php',default='php',help='PHP CLIの実行ファイル')
    parser.add_argument('--matrix',action='store_true',help='適格頭数と補充・欠員の105,840通り、強化値・末席・診断の追加試験も実施')
    args=parser.parse_args()
    try:
        run(args.php, args.matrix)
    except (ValueError,OSError,subprocess.CalledProcessError) as exc:
        sys.exit('一括試験未完了　'+str(exc))
