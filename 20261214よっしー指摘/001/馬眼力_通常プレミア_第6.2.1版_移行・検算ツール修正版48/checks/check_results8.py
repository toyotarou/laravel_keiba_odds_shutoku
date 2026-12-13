"""第6.2.1版の同梱PHP追加検査に、正常データと条件を1つ変えたデータを渡す。
使い方は python3 -B check_results8.py 修正版8の展開先 [phpのパス]。
終了値1は、追加検査単体で検出できない例が残ったことを示す。
"""
import json
import subprocess
import sys
from collections import Counter
from pathlib import Path
from copy import deepcopy
if not __debug__:
    raise SystemExit("-O を使わずに実行してください。")
sys.dont_write_bytecode = True
root = Path(sys.argv[1] if len(sys.argv)>1 else ".").resolve()
php = sys.argv[2] if len(sys.argv)>2 else "php"
sys.path.insert(0, str(root))
from verify_all import trial
from yellow_621 import project, parse_cases
from quota_checks import allocate, BASE, merge_example

PHP = r"""
use App\Support\Baganriki\Bands621 as C;
require $argv[1];
while (($line = fgets(STDIN)) !== false) {
    [$method, $payload] = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
    try {
        if ($method === "merge") C::checkMerge(...$payload);
        else C::checkReply(...$payload);
        echo "ACCEPT", PHP_EOL;
    } catch (InvalidArgumentException $err) {
        echo $err->getMessage(), PHP_EOL;
    }
}
"""
cases=[]
def send(label, valid, method, data):
    cases.append((label,valid,method,deepcopy(data)))

def merge(label, valid, n, mode, order, picks, fills=(), gaps=()):
    group = lambda h: "A" if h<=6 else "B" if h<=12 else "D" if h<=16 else "REF"
    active = list(range(1,n+1))
    runners = [dict(horse_no=h,win_rank=h,band=group(h)) for h in active]
    result = dict(band_order=order, public_candidates=list(picks),
                  actual_quota={b:sum(group(h)==b for h in picks) for b in "ABD"},
                  fill=[dict(horse_no=h,actual=group(h),requested=dest) for h,dest in fills],
                  shortfalls=list(gaps))
    send(label,valid,"merge",[runners,active,result,mode])

for n in range(1,19):
    all_h = list(range(1,n+1))
    order = dict(A=all_h[:6],B=all_h[6:12],D=all_h[12:16])
    for number,mode in enumerate(("FIRM","MIXED","VOLATILE")):
        target,q,physical = allocate(BASE,n,number)
        correct,gaps = merge_example(all_h,[order],q,mode=number)
        assert not physical and not any(gaps) and len(correct)==target
        merge("全対象馬が適格・正常",True,n,mode,order,correct)
        for b,capacity in zip("ABD",q):
            if capacity == 0:
                continue
            lost = order[b][capacity-1]
            fewer = [h for h in correct if h!=lost]
            gap = dict(band=b,requested=capacity,filled=capacity-1,missing=1)
            merge("架空欠員 "+b,False,n,mode,order,fewer,gaps=[gap])

# 18頭の混戦。馬番と固定人気が同じ、全馬有効。適格馬は band_order の全員。
def mixed(label,valid,ranked,picks,fills=(),gaps=()):
    merge(label,valid,18,"MIXED",ranked,picks,fills,gaps)
correct=[1,2,3,7,8,9,13]
mixed("不正な参考馬の対照",False,order,correct[:-1]+[17])
mixed("順位飛ばしの対照",False,order,correct[:-1]+[14])
mixed("不要なD枠補充",False,order,correct[:-1]+[10],[(10,"D")])
mixed("B・D相互補充",False,order,correct,[(9,"D"),(13,"B")])
short_a = dict(order, A=[1,2])
mixed("A欠員をBで正常補充",True,short_a,[1,2,7,8,9,10,13],[(10,"A")])
mixed("A補充のB優先違反",False,short_a,[1,2,7,8,9,13,14],[(14,"A")])
short_d = dict(order, B=[7,8,9],D=[])
mixed("Dの正当な欠員",True,short_d,correct[:-1],gaps=[dict(band="D",requested=1,filled=0,missing=1)])
# 同梱の回答抜粋を使う。凍結入力と回答に同じ誤配分がある場合だけを別に調べる。
rid="20261108-5-05-2-11"
prices=parse_cases((root/"odds_15.json").read_text(encoding="utf-8"))[rid]
for role,cap,role_quota,valid in (("1st",7,(3,3,1),True), ("2nd",5,(1,3,1),True), ("2nd",5,(3,3,1),False)):
    f,r,_=trial(rid,project(prices),role_quota,role,False)
    for row in (f,r):
        row.update(ai_role=role,role_cap=cap,target_count=7,quota=dict(A=3,B=3,D=1),allocation_mode="MIXED")
    assert len(r["public_candidates"])==sum(role_quota)
    send(role+" "+str(sum(role_quota))+"頭・上限"+str(cap),valid,"reply",[f,r])
    if valid and role=="1st":
        r["role_cap"]=5
        send("1st上限転記違い",False,"reply",[f,r])
assert len(cases)==166 and sum(valid for _,valid,_,_ in cases)==58
raw="".join(json.dumps([op,body])+"\n" for _,_,op,body in cases)
out=subprocess.run([php,"-r",PHP,str(root/"php"/"Bands621.php")], input=raw, text=True,
                   stdout=subprocess.PIPE,check=True).stdout.splitlines()
counts=Counter()
differences=0
for (label,valid,method,body),res in zip(cases,out,strict=True):
    assert res=="ACCEPT" or res.startswith("BANDS621_"), res
    accepted=(res=="ACCEPT")
    result="想定どおり" if valid==accepted else ("異常例を受理" if accepted else "正常例を拒否")
    counts[label,result,res]+=1
    differences+=int(valid!=accepted)
for (label,result,res),n in counts.items():
    print(f"{label}　{n}件　{result}　{res}")
print("計",len(cases),"件中、仕様上の期待と追加検査単体の結果が異なったもの",differences,"件")
print("既存サーバー側が別に行うチェックは含みません。")
sys.exit(int(differences>0))
