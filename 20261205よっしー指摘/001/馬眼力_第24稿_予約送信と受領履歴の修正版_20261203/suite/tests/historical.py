"""Run regression checks from the three original text reports and both old W2 ZIP files."""
import argparse
from collections import Counter, defaultdict
from dataclasses import dataclass
from decimal import Decimal as D, localcontext
from fractions import Fraction as F
from itertools import groupby, product
import json
from math import exp, log
from pathlib import Path
import re
from statistics import median
from zipfile import ZipFile


@dataclass(frozen=True)
class Horse:
    no: int
    rank: int
    odds: D
    raw_opi: D
    corrected_opi: D
    result: str
    payout: int

    @property
    def hit(self):
        return self.result in ('1', '2', '3')


def historical(source_dir):
    races, comparisons = {}, {}
    for line in next(source_dir.glob('*補正OPI*86*')).read_text(encoding='utf-8-sig').splitlines():
        header = re.match(r'■ (\S+)\s+(\S+R)\s+', line)
        if header:
            key = header.groups()
            assert key not in races
            rows = races[key] = []
        if re.match(r'\d+｜', line):
            no, _, rank, odds, _, raw, corrected, result, payout = line.split('｜')
            rows.append(Horse(int(no), int(rank), D(odds), D(raw), D(corrected), result, int(payout.replace(',', ''))))
    for line in next(source_dir.glob('*黄色期待値数の改良式*')).read_text(encoding='utf-8-sig').splitlines():
        header = re.fullmatch(r'(直接比較28|追加104)\s+(\S+)\s+(\S+R)', line)
        if header:
            group, *race = header.groups()
            key = group, tuple(race)
            assert key not in comparisons
            rows = comparisons[key] = {}
        record = re.fullmatch(r'(人気|新式|黄色)\s+([\d・]+)\s+入着(\d+)頭\s+複勝([\d,]+)円', line)
        if record:
            method, numbers, hits, payout = record.groups()
            numbers = [int(n) for n in numbers.split('・')]
            assert len(set(numbers)) == len(numbers) == 6 and method not in rows
            rows[method] = numbers, int(hits), int(payout.replace(',', ''))
    return races, comparisons


def calibrated(h, table, beta):
    _, _, m, fraction = table[h.rank]
    p = D(fraction.numerator) / D(fraction.denominator)
    k = (m / h.odds) ** beta
    return 100 * p*k / (1-p+p*k)


def market_checks(races, prompt):
    assert len(races) == 86
    entire = [h for horses in races.values() for h in horses]
    assert (len(entire), sum(h.hit for h in entire), sum(h.hit and h.payout > 0 for h in entire)) == (1185, 259, 254)
    assert [(h.result, h.payout) for h in entire if h.result == '除外'] == [('除外', 100)]
    assert [h.payout for h in entire if h.result == '中止'] == [0]*3
    ties = Counter()
    for horses in races.values():
        ranked = sorted(horses, key=lambda h: (h.odds, h.no))
        assert [h.rank for h in ranked] == list(range(1, len(ranked)+1))
        for _, tied in groupby(ranked, key=lambda h: h.odds):
            cluster = list(tied)
            if len(cluster) > 1:
                ties['groups'] += 1
                ties['boundary'] += any(cluster[0].rank <= b < cluster[-1].rank for b in (6, 10))
    assert ties == {'groups':9, 'boundary':0}
    for attr, direction, expected in [('corrected_opi',1,'68.3'),('raw_opi',1,'80.4'),('corrected_opi',-1,'105.9'),('raw_opi',-1,'101.1')]:
        top3 = [h for pack in races.values() for h in sorted(pack, key=lambda h:(direction*getattr(h, attr),h.rank,h.no))[:3]]
        assert f'{sum(h.payout for h in top3)/len(top3):.1f}' == expected and expected+'％' in prompt
    print('86 races: 1185 listed, 1184 starters, 259 top 3, 254 paid places, 1 refund, 3 DNF, 9 price ties, 0 band ties; all 4 OPI returns reproduced')
    regex = r'^ *(\d+)\s+(\d+)\s+(\d+)\s+([\d.]+)\s+(\d+/\d+)$'
    table = {int(r):(int(n),int(h),D(m),F(p)) for r,n,h,m,p in re.findall(regex,prompt,re.M)}
    assert set(table) == set(range(1,19))
    beta = D(re.search(r'β＝(\d+\.\d+)', prompt)[1])
    train = [horses for (day,_), horses in races.items() if day in ('2026-09-26','2026-09-27') and 14 <= len(horses) <= 18]
    obs = [h for horses in train for h in horses if h.result != '除外']
    assert (len(train),len(obs),sum(h.hit for h in obs)) == (25,391,75)
    blocks = []
    for rank in table:
        group = [h for h in obs if h.rank == rank]
        n, hits, m, _ = table[rank]
        assert (n,hits,m) == (len(group),sum(h.hit for h in group),median(h.odds for h in group))
        blocks.append(([rank], F(hits)+F(1,2), n+1))
        while len(blocks)>=2 and blocks[-2][1]/blocks[-2][2] < blocks[-1][1]/blocks[-1][2]:
            rhs, hr, nr = blocks.pop()
            lhs, hl, nl = blocks.pop()
            blocks.append((lhs+rhs,hl+hr,nl+nr))
    assert all(table[r][3] == hits/n for ranks, hits, n in blocks for r in ranks)
    def gradient(b):
        value = b
        for h in obs:
            _, _, m, p = table[h.rank]
            x = log(float(m/h.odds))
            z = log(float(p/(1-p))) + b*x
            value += x*(1/(1+exp(-z))-h.hit)
        return value
    lo, hi = 0., 5.
    assert gradient(lo) < 0 < gradient(hi)
    for _ in range(70):
        mid = (lo+hi)/2
        if gradient(mid)<0:
            lo = mid
        else:
            hi = mid
    assert D(f'{(lo+hi)/2:.12f}') == beta
    holdout = [pack for (day,_),pack in races.items() if day in ('2026-10-03','2026-10-04') and 14 <= len(pack) <= 18]
    assert (len(holdout),sum(map(len,holdout))) == (29,470)
    kyo = {h.no:h for h in races['2026-10-03','京都3R']}
    assert [calibrated(kyo[n],table,beta).quantize(D('.00001')) for n in (2,13)] == [D('29.11802'),D('23.82415')]
    totals = defaultdict(Counter)
    changed = 0
    return_diffs = []
    for pack in holdout:
        for band, low, high in [('A',1,6),('B',7,10),('D',11,18)]:
            group = sorted((h for h in pack if low <= h.rank <= high),key=lambda h:h.rank)
            new = sorted(group,key=lambda h:(-calibrated(h,table,beta),h.rank,h.no))
            for label, order in [('new',new),('market',group)]:
                for count in ([1,2] if band=='A' else [1]):
                    total = totals[band,count,label]
                    for h in order[:count]:
                        total['hits'] += h.hit
                        total['payout'] += h.payout
            if band == 'A':
                assert group[0] == new[0]
                changed += set(group[:2]) != set(new[:2])
                return_diffs.append(sum(h.payout for h in new[:2])-sum(h.payout for h in group[:2]))
    for key, expected in [(('A',1),[(17,2220),(17,2220)]),(('B',1),[(8,4080),(6,3210)]),(('D',1),[(0,0),(1,510)]),(('A',2),[(32,4870),(34,5340)])]:
        assert [tuple(totals[key+(name,)].values()) for name in ('new','market')] == expected
    assert changed == 16
    assert (sum(d>0 for d in return_diffs),return_diffs.count(0),sum(d<0 for d in return_diffs),sum(return_diffs)) == (5,16,8,-470)
    print('25 training races, 391 starters: all 18 n/h/M/p rows, beta and 2 example scores match; all 29 holdout races / 470 horses match A/B/D top1 and A top2, 16 top2 changes')
    return table, beta


def compare(races, comparisons, table, beta):
    overlap = Counter()
    for group, methods, n, targets in [('直接比較28',('人気','新式','黄色'),28,[(64,12880),(64,13170),(36,11310)]),('追加104',('人気','新式'),104,[(224,46230),(226,48670)])]:
        cohort = {race:v for (label,race),v in comparisons.items() if label==group}
        assert len(cohort) == n
        assert all(set(row) == set(methods) for row in cohort.values())
        assert [(sum(row[m][1] for row in cohort.values()),sum(row[m][2] for row in cohort.values())) for m in methods] == targets
        for race, row in cohort.items():
            if race not in races:
                continue
            by_no = {h.no:h for h in races[race]}
            overlap[group] += 1
            assert row['人気'][0] == [h.no for h in sorted(by_no.values(),key=lambda h:h.rank)[:6]]
            assert row['新式'][0] == [h.no for h in sorted(by_no.values(),key=lambda h:(-calibrated(h,table,beta),h.rank,h.no))[:6]]
            for numbers, hits, payout in row.values():
                assert hits == sum(by_no[no].hit for no in numbers)
                assert payout == sum(by_no[no].payout for no in numbers)
        if group == '直接比較28':
            maxima = {m:{race for race,v in cohort.items() if v[m][2] == max(r[m][2] for r in cohort.values())} for m in methods}
            assert maxima == {'人気':{('2026-10-04','京都9R')},'黄色':{('2026-10-03','東京3R')},'新式':{('2026-10-03','京都7R')}}
            for m, expected in [('人気',(73.6,79.8,68.3)),('黄色',(77.7,79.4,54.7)),('新式',(77.2,73.8,63.5))]:
                removed, = maxima[m]
                assert tuple(round(sum(v[k][2] for race,v in cohort.items() if race!=removed)/162,1) for k in methods)==expected
    print('28 + 104 comparison-record totals match; independent horse-level checks of rankings, hits, payouts in overlapping races:', dict(overlap))


def screen_comparison(source_dir, races, comparisons):
    records = {}
    path = next(source_dir.glob('*上位6頭の入着率*'))
    for line in path.read_text(encoding='utf-8-sig').splitlines():
        header = re.fullmatch(r'(\d{4}-\d\d-\d\d)\s+(\S+R)', line)
        if header:
            key = header.groups()
            assert key not in records
            race = records[key] = {}
        elif line.startswith('確定　'):
            race['placed'] = {int(no) for no in re.findall(r'[123]着\s*(\d+)番',line)}
        elif line.startswith(('黄色6頭','指数6頭')):
            sets = []
            for numbers,hits in re.findall(r'([\d・]+)（3着以内(\d+)頭）',line):
                selected = {int(no) for no in numbers.split('・')}
                assert len(selected) == 6 and len(selected & race['placed']) == int(hits)
                sets.append(selected)
            assert sets
            race[line[:2]] = sets
    assert (len(records),sum(len(v['placed']) for v in records.values())) == (52,157)
    groups = [(r['placed'],r['黄色'],r['指数']) for r in records.values()]
    assert sum(len(u&y[0]) for u,y,_ in groups)==72
    assert [sum(len(u&i[b]) for u,_,i in groups) for b in (0,-1)]==[55,56]
    cross = 0
    for key, data in records.items():
        if key in races:
            assert data['placed'] == {h.no for h in races[key] if h.hit}
            cross += 1
    direct = {race:v for (group,race),v in comparisons.items() if group=='直接比較28'}
    assert direct.keys() <= records.keys()
    for key, data in direct.items():
        assert set(data['黄色'][0]) == records[key]['黄色'][0]
        for numbers, hits, _ in data.values():
            assert hits == len(set(numbers)&records[key]['placed'])
    print(f'52 screen/index comparison races: yellow 72 and index 55–56 of 312; {cross} match individual 86-race result sheets; all 28 direct-comparison top-three counts match')


def boundary():
    seen, ties = 0,0
    for n in range(2,9):
        for delta, x, y in product(range(87),range(2,2*n+1),range(2,2*n+1)):
            frac = F(90*delta,86)+F(10*(y-x),2*(n-1))
            integer = 18*(n-1)*delta + 86*(y-x)
            assert (frac>0,frac==0) == (integer>0,integer==0)
            seen += 1
            ties += integer==0
    print(f'90/10 exact fraction vs integer: {seen} cases incl. {ties} exact ties')
    configs = 0
    for n in range(1,9):
        for row in product((None,0,1,2), repeat=n):
            valid = sorted((x for x in row if x is not None),reverse=True)
            rank = [None if x is None else 1+2*sum(y>x for y in valid)+valid.count(x) for x in row]
            assert rank == [None if x is None else 2+valid.index(x)+len(valid)-1-valid[::-1].index(x) for x in row]
            configs += 1
    assert configs==87380
    print(f'{configs} missing/tied yellow configurations cross-checked')


class DuplicateKey(ValueError):
    pass


def unique_keys(pairs):
    result = {}
    for k,v in pairs:
        if k in result:
            raise DuplicateKey(k)
        result[k] = v
    return result


def archived(archives):
    counts, responses = Counter(), Counter()
    publications_by_race = []
    for path in archives:
        with ZipFile(path) as z:
            for frozen in (n for n in z.namelist() if n.endswith('/00_frozen_input_1st.json')):
                folder = frozen.rsplit('/',1)[0]+'/'
                def read(name):
                    return json.loads(z.read(folder+name),parse_float=D)
                basis = read('00_frozen_input_1st.json')
                runners = basis['runners']
                numbers = {r['horse_no'] for r in runners}
                counts['races'] += 1
                counts['horse'] += len(numbers)
                reg = basis['source_registry']
                def val(key):
                    return D(str(reg[key]['value']))
                ranked = sorted(runners,key=lambda r:(val(f'h{r["horse_no"]}_win_odds_6'),r['horse_no']))
                assert [(r['win_rank'],r['band']) for r in ranked] == [(i,'A' if i<=6 else 'B' if i<=10 else 'D') for i in range(1,len(ranked)+1)]
                for h in numbers:
                    for t in (21,18,15,12,9,6):
                        assert val(f'h{h}_win_odds_{t}')>=1 and 1<=val(f'h{h}_place_min_{t}')<=val(f'h{h}_place_max_{t}')
                        counts['odds']+=3
                    rate=f'h{h}_past_top3_rate'
                    if rate in reg:
                        places=[val(k) for k in reg if re.fullmatch(f'h{h}_past_finish_[0-9]+',k) and val(k)>0]
                        assert (D(sum(p<=3 for p in places))/len(places)).quantize(D('.0001')) == val(rate)
                        counts['rates']+=1
                        counts['places']+=len(places)
                for a,b in zip(ranked,ranked[1:]):
                    i,j = a['horse_no'],b['horse_no']
                    for kind,metric in [('win','win_odds'),('place','place_min')]:
                        x,y=val(f'h{i}_{metric}_6'),val(f'h{j}_{metric}_6')
                        key=f'g{i}_{j}_{kind}_ratio_6'
                        assert abs(val(key)-y/x) < D('0.000000000001') and (y>=2*x)==(val(key)>=2)
                        counts['ratios']+=1
                for usage in read('40_usage_and_cost.json')['usage']:
                    counts['initial_calls'] += 1
                    resend = usage['diagnostics'].get('resent')
                    if resend:
                        if 'sends' in resend:
                            assert len(resend['sends']) == 2 and resend['done']
                            counts['detailed_retries'] += 1
                        else:
                            assert 'first_horses' in resend and 'second_horses' in resend
                            counts['legacy_retries'] += 1
                for role,seq in [('1st','10'),('2nd','20')]:
                    fr=read(f'00_frozen_input_{role}.json')
                    assert fr['runners']==runners
                    wire = read(f'{seq}_{role}_send_user.json')
                    assert wire['snapshot_hash'] == fr['snapshot_hash'] and wire['runners'] == runners
                    if 'source_dict' in wire:
                        encoded = {key:v['v'] for key,v in wire['source_dict']['entries'].items()}
                    else:
                        st = wire['source_table']
                        col = st['columns']
                        encoded = {v[col.index('source_ref')]:v[col.index('value')] for v in st['rows']}
                        assert len(encoded) == len(st['rows'])
                    assert encoded == {k:v['value'] for k,v in fr['source_registry'].items()}
                    counts['sources']+=len(encoded)
                    raw=z.read(folder+f'{seq}_{role}_reply_raw.txt').decode().strip().splitlines()
                    assert raw[0].endswith('BEGIN>>>') and raw[-1].endswith('END>>>')
                    try:
                        reply=json.loads('\n'.join(raw[1:-1]),object_pairs_hook=unique_keys)
                    except DuplicateKey:
                        responses['duplicate']+=1
                        continue
                    except json.JSONDecodeError:
                        responses['syntax']+=1
                        continue
                    reply_nos=[h['horse_no'] for h in reply['horses']]
                    if len(reply_nos)!=len(numbers) or set(reply_nos)!=numbers:
                        responses['roster']+=1
                        continue
                    responses['passed']+=1
                    counts['accepted_horses']+=len(reply_nos)
                variants=[]
                for p in read('30_publications.json'):
                    roster = [c['horse_no'] for c in p['candidates']]
                    assert len(roster)==len(set(roster)) and set(roster)<=numbers
                    assert all(c['band']==next(h['band'] for h in runners if h['horse_no']==c['horse_no']) for c in p['candidates'])
                    variants.append(set(roster))
                    counts['both']+=sum(c['both_public'] for c in p['candidates'])
                    counts['bonus']+=sum(c['bonus']!=0 for c in p['candidates'])
                publications_by_race.append(variants)
    assert dict(responses)=={'duplicate':1,'syntax':4,'roster':4,'passed':21}
    assert counts=={'races':15,'horse':207,'odds':3726,'ratios':384,'rates':178,'places':668,'accepted_horses':287,'sources':24194,'both':17,'bonus':0,'initial_calls':30,'detailed_retries':6,'legacy_retries':2}
    pubs=publications_by_race
    assert (sum(map(len,pubs)),sum(len(s) for v in pubs for s in v),sum(len(set.union(*v)) for v in pubs))==(19,99,82)
    assert {sum(map(len,v)) for v in product(*pubs)}=={78,79,80,81}
    print('Nov 8 frozen archives:',dict(counts),dict(responses),'19 publications / 99 rows / 82 unique race-horse pairs; 78–81 per one-publication selection')


def documented_claims(prompt):
    # Guard against edited figures in the document while keeping whitespace and punctuation flexible.
    compact = re.sub(r'\s+', '', prompt)
    for claim in (
        '画面黄色72/312頭、馬眼力指数55～56/312頭', '25R・実出走391頭', 'C≒29.11802', 'C≒23.82415',
        '改良式64/168頭、画面黄色36/168頭、発走6分前人気64/168頭',
        '78.4％、67.3％、76.7％', '改良式226/624頭・78.0％、人気順224/624頭・74.1％',
        '29R・470頭', 'A帯17頭／2,220円17頭／2,220円',
        'B帯8頭／4,080円6頭／3,210円', 'D帯0頭／0円1頭／510円',
        '32/58頭、6分前人気順は34/58頭', '4,870円、5,340円', '集合が変わったのは16R',
        '黄色が上の5R、同額16R、下の8Rで合計−470円',
        '京都7R（新式の最大）73.8％77.2％63.5％',
        '京都9R（人気順の最大）79.8％73.6％68.3％',
        '東京3R（画面黄色の最大）79.4％77.7％54.7％',
        '15R・207頭', '24,194件の出典', '全馬番一致かつ重複キーのないJSONは21件',
        '構文不良4、構文は読めるが全馬番不一致4、全馬番があってもキー重複1',
        '初回30回と再送8回の計38回（再送明細あり6、旧形式の再送記録2）',
        '19公開は、正式候補を全公開で延べ99頭', '重複を消しても82頭', '78～81頭',
        '87,380配置', 'J(h)=18×(n−1)×total_score(h)＋86×[2n−rank_x2(h)]',
    ):
        assert claim in compact, f'Published claim changed: {claim}'


def main():
    root=Path(__file__).resolve().parents[1]
    ap=argparse.ArgumentParser(description=__doc__)
    ap.add_argument('--prompt',type=Path)
    ap.add_argument('--sources',type=Path,default=root/'sources')
    ap.add_argument('--archives',type=Path,default=root/'archives')
    args=ap.parse_args()
    prompt_path=args.prompt or max((root/'prompt').glob('*第*稿*.txt'),key=lambda p:int(re.search(r'第(\d+)稿',p.name)[1]))
    print(prompt_path.name)
    with localcontext() as ctx:
        ctx.prec=60
        races, comparisons=historical(args.sources)
        prompt=prompt_path.read_text(encoding='utf-8-sig')
        documented_claims(prompt)
        table,beta=market_checks(races,prompt)
        compare(races,comparisons,table,beta)
        screen_comparison(args.sources,races,comparisons)
        boundary()
        archived(sorted(args.archives.glob('*.zip')))


if __name__=='__main__':
    main()
