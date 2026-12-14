"""通常プレミア6.2.1 修正版48の追加確認。python3 -B check_scoring.py 展開先 [php] [--canonical]
本番データ不要。修正版48の検査関数と合成データだけを使用。外部通信・公開処理なし。
終了値0は全条件一致、1は想定と差がある場合、2は実行エラー。
"""
import json
import os
import subprocess
import sys
from pathlib import Path
from tempfile import TemporaryDirectory
from copy import deepcopy
from collections import Counter
import traceback

normalize = "--canonical" in sys.argv[1:]
if normalize:
    sys.argv.remove("--canonical")
if len(sys.argv) not in (2,3) or not __debug__:
    print(__doc__)
    sys.exit(2)
root=Path(sys.argv[1]).resolve()
php=sys.argv[2] if len(sys.argv)>2 else "php"
sys.path[:0]=[str(root),str(root/"checks35")]
from schema_extra import template, DIALECT_CASES, V62, FILES, write_pair
import quota_checks as quota
import yellow_621 as yellow

def validators():
    dialect=next(d for d in DIALECT_CASES if "2020-12" in d[0])
    with TemporaryDirectory() as tmp:
        src=Path(tmp)/"orig"
        dst=Path(tmp)/"test"
        src.mkdir()
        for idx,name in enumerate(FILES):
            (src/name).write_text(json.dumps(template(dialect,V62,bool(idx))),encoding="utf-8")
        write_pair(src,dst,strict=True,require_full=True)
        return [dialect[1](json.loads((dst/name).read_bytes())) for name in FILES]

def sample_packets():
    env=dict(os.environ,SAMPLE37_JSON="1")
    data=subprocess.check_output([php,root/"checks38/regression.php",root],env=env)
    return {(label,f["ai_role"]):[f,a,r] for label,f,a,r in map(json.loads,data.splitlines())}

def build(db, case, condition):
    pair=[deepcopy(db[case,role]) for role in ("1st","2nd")]
    first,second=[p[0] for p in pair]
    entries=first["source_dict"]["entries"]
    if condition.startswith("H2"):
        for k in ("w7","t7"):
            if k in entries:
                entries[k]["unit"]="odds"
        if condition=="H2表記違い":
            entries["t7"]["f"]=" WIN_ODDS "
    if condition.startswith("H4"):
        entries["n7"]["unit"]={"H4標準":"count","H4件":"件","H4回":"回"}[condition]
        # 母数10、3着内0、率0。母数単位だけ変えた同じ派生集計を試す。
        entries["a7"].update(source_kind="DERIVED",p=["hits7","n7"])
        entries["hits7"]=dict(entries["n7"],f="top3_count",v=0,unit="count")
    if normalize:
        # ここでは実験用に意味を確かめた2項目だけを、入力を生成する段階で統一する。
        # 実システムの凍結済み資料やハッシュは書き換えない。
        if condition=="H2表記違い" and entries["t7"]["f"]==" WIN_ODDS ":
            entries["t7"]["f"]="win_odds"
        if condition=="H4回" and entries["n7"]["unit"]=="回":
            entries["n7"]["unit"]="count"
    names=["f","v","s","scope","h","dependency_role","source_kind","p","unit","o","a"]
    assert second["source_table"]["columns"]==["source_ref","field","value","slot_offset","scope",
          "horse_nos","dependency_role","source_kind","parents","unit","observed_at","available_at"]
    second["source_table"]["rows"]=[[ref]+[entry[k] for k in names] for ref,entry in entries.items()]
    for f,a,r in pair:
        assert f["yellow_expected_v2"]["rows"]==yellow.project({i:i+5 for i in range(1,19)})["rows"]
    return pair

def combined(pair):
    ranks=[a["selection_ranks"] for f,a,r in pair]
    picks,missing=quota.merge_example(list(range(1,19)),ranks,(3,3,1),mode=1)
    assert missing==(0,0,0)
    order={b:sorted(ranks[0][b],key=lambda h:(min(d[b].index(h) for d in ranks),h)) for b in "ABD"}
    return dict(selection_enabled=True,allocation_mode="MIXED",buy_recommended=False,
                public_candidates=picks,band_order=order,fill=[],shortfalls=[],actual_quota=pair[0][0]["quota"])

def main():
    checks=validators()
    db=sample_packets()
    errors=0
    counts=Counter()
    print("合成入力の表記を統一した対照試験" if normalize else "表記違いを含む再現試験")
    print("18頭・混戦、両役の通常/復旧の4経路。⑦のみを対象に条件を変更。")
    print("想定は出典の意味を照合し、単位「回」を件数、空白と英字大小の異なる単勝名を同指標として扱う場合。")
    print("条件","⑦の点","想定","1st通常","1st復旧","2nd通常","2nd復旧","統合検査を通ったB帯馬番","不一致数",sep="\t")
    for condition in ("H2標準","H2表記違い","H4標準","H4件","H4回","H2実欠測"):
        key=condition[:2]
        frozen=None
        for case in (("H2_GENUINE",) if condition=="H2実欠測" else ("complete",key)):
            pair=build(db,case,condition)
            current=[p[0] for p in pair]
            if frozen is not None:
                assert current==frozen, "採点済みと未採点の入力が一致しない"
            frozen=current
            for f,a,r in pair:
                for v,reply in zip(checks,(a,r)):
                    v.validate(reply)
                    counts["形式"]+=1
            result=combined(pair)
            out=subprocess.check_output([php,root/"checks42/saved_case.php",root],
                    input=json.dumps([pair,result]).encode())
            statuses,merged=json.loads(out)
            assert len(statuses)==4 and merged==all(s=="受理" for s in statuses)
            wanted="受理" if case in ("complete","H2_GENUINE") else "BANDS621_FALSE_MISSING_"+key
            diff=sum(status!=wanted for status in statuses)
            errors+=diff
            counts["判定"]+=4
            counts["統合"]+=int(merged)
            nums=",".join(str(h) for h in result["public_candidates"] if 7<=h<=12) if merged else "統合前停止"
            print(condition,"0" if case=="complete" else "null",wanted,*statuses,nums,diff,sep="\t")
    print("合成スキーマでの形式確認",counts["形式"],"経路、PHP判定",counts["判定"],"経路、想定との差",errors,"経路。統合検査通過",counts["統合"],"組。")
    return int(errors!=0)
if __name__=="__main__":
    try:
        status=main()
    except Exception:
        traceback.print_exc()
        sys.exit(2)
    sys.exit(status)
