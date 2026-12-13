"""保存された6分前単勝で両役の照合。凍結時刻・採点・根拠・ハッシュは検算専用。"""
from hashlib import sha256
from itertools import product
from pathlib import Path
import json
import subprocess
import sys

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
ROOT = Path(sys.argv[1]).resolve()
PHP = sys.argv[2] if len(sys.argv)>2 else "php"
sys.path.insert(0, str(ROOT))
from verify_all import trial
from verify_62 import REVISION
from yellow_621 import parse_cases, project
from quota_checks import BASE, allocate, second

MODES = ("FIRM","MIXED","VOLATILE")
STAMP = "2026-11-08T09:00:00+09:00"  # 全例共通の仮の値


def packet(rid, view, role, mode):
    n = len(view["rows"])
    on = mode is not None
    target, race, _ = allocate(BASE, n, mode if on else 0)
    own = race if role == "1st" else second(race,5)
    f, a, r = trial(rid,view,own if on else None,role,False)
    for obj in (f,a):
        obj.update(mode=MODES[mode] if on else "UNKNOWN",
                   mode_status="CONFIRMED" if on else "UNRESOLVED",
                   allocation_mode=MODES[mode] if on else None,mode_policy_id="test29",
                   target_count=target,role_cap=sum(own) if on else 0,learning_stage="COLLECT_ONLY",
                   quota=dict(zip("ABD",race)) if on else None)
    rows = view["rows"]
    if role=="2nd":
        rows = rows[::-1]
        f["runners"].reverse()
    f.update(input_freeze_at=STAMP,prompt_text_revision=REVISION,model_version=None,
             yellow_expected_v2=dict(basis="PREMIUM_YELLOW_ROUTED_6M_V2",race_id=rid,
                input_freeze_at=STAMP,method_by_band=dict.fromkeys("ABD","CAL_3IN_ALL_V6"),
                valid_counts=view["valid_counts"],rows=rows))
    digest = sha256(json.dumps(f, sort_keys=True).encode()).hexdigest()
    for obj in (f,a,r):
        obj["snapshot_hash"] = digest
    return f,a,r


probe = r'''
use App\Support\Baganriki\Bands621 as B;
require $argv[1];
$n = $diff = $gap = $checks = 0;
while (($line=fgets(STDIN))!==false) {
    $records=json_decode($line,true,64,JSON_THROW_ON_ERROR);
    [[$first],[$second]]=$records;
    B::checkFrozenPair($first,$second);
    ++$n;
    foreach ($records as [$f,$a,$r]) {
        B::checkReply($f,$a);
        B::checkRecovery($f,$r);
        ++$checks;
        // 最下位の根拠を試験用に2系統まで補って、H1からH3へ1点移す。合計は変わらない。
        foreach ($f['runners'] as $runner) if ($runner['win_rank']===$f['N']) $last=$runner['horse_no'];
        foreach (['checkReply'=>$a,'checkRecovery'=>$r] as $method=>$obj) {
            foreach ($obj['horses'] as &$h) if ($h['horse_no']===$last) {
                $h['family_review']=array_fill_keys(['ability','market','gap','win_place','similar_value'],
                    ['status'=>'NO_SUPPORT','source_refs'=>['ref'],'evidence_ids'=>[],'reason'=>'検算用']);
                foreach ($h['evidence'] as $i=>&$item) {
                    $family=$i?'similar_value':'ability';
                    $item['family']=$family;
                    $h['family_review'][$family]['status']='SUPPORTED';
                    $h['family_review'][$family]['evidence_ids']=[$item['evidence_id']];
                }
                unset($item);
                foreach ($h['score_evidence'] as &$ev) $ev=['source_refs'=>['ref'],'reason'=>'検算用'];
                unset($ev);
                $h['scores']['H1']--;
                $h['scores']['H3']++;
            }
            unset($h);
            try { B::$method($f,$obj); throw new RuntimeException('最下位の断層加点を受理'); }
            catch (InvalidArgumentException $e) {
                if ($e->getMessage()!=='BANDS621_GAP_SCORE') throw $e;
                ++$gap;
            }
        }
    }
    // 単独では妥当な入力にして、2ndの1帯だけ利用不能にする。
    $bad=$second;
    foreach ($bad['yellow_expected_v2']['valid_counts'] as $band=>$count) {
        if ($count<1) continue;
        $bad['yellow_expected_v2']['valid_counts'][$band]=0;
        $byNo=array_column($bad['runners'],'band','horse_no');
        foreach ($bad['yellow_expected_v2']['rows'] as &$y) if ($byNo[$y['horse_no']]===$band) {
            $y['status']='UNAVAILABLE';
            $y['rank_x2']=null;
        }
        unset($y);
        B::checkYellowInput($bad);
        try { B::checkFrozenPair($first,$bad); throw new RuntimeException('両役の食い違いを受理'); }
        catch (InvalidArgumentException $e) {
            if ($e->getMessage()!=='BANDS621_PAIR_YELLOW_ROWS') throw $e;
            ++$diff;
        }
        break;
    }
}
echo json_encode([$n,$checks,$diff,$gap]);
'''
totals = [0,0,0,0]
cases = parse_cases((ROOT/"odds_15.json").read_bytes())
assert len(cases)==15 and sum(map(len,cases.values()))==207
for rid,odds in cases.items():
    batch = []
    for missing,mode in product([(),*((h,) for h in odds)], (0,1,2,None)):
        view = project(odds,missing)
        records = [packet(rid,view,role,mode) for role in ("1st","2nd")]
        batch.append(json.dumps(records,ensure_ascii=False,separators=(",",":")))
    p = subprocess.run([PHP,"-r",probe,str(ROOT/"php"/"Bands621.php")],
                       input=("\n".join(batch)+"\n").encode(), capture_output=True)
    if p.returncode:
        raise RuntimeError((rid,p.returncode,(p.stdout+p.stderr).decode(errors="replace")[:700]))
    totals = [x+y for x,y in zip(totals,json.loads(p.stdout),strict=True)]
print("保存15レース・207頭　両役一致、通常と復旧、片役だけの欠測を拒否、最下位への断層加点を拒否", totals)
assert totals==[888,1776,888,3552]
