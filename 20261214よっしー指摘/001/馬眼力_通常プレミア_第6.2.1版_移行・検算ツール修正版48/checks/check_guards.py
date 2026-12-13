"""同梱のPHPによる再検査と、検算関数の入力形式の比較。外部送信なし。"""
import json
import subprocess
import sys
from pathlib import Path
if not __debug__:
    raise SystemExit("試験時に -O は使用できません")
sys.dont_write_bytecode = True
root = Path(sys.argv[1]).resolve()
php = sys.argv[2] if len(sys.argv) > 2 else "php"
sys.path.insert(0, str(root))
from verify_all import trial
from yellow_621 import parse_cases, project
from quota_checks import merge_example

code = r"""
use App\Support\Baganriki\Bands621 as C;
require $argv[1];
[$f, $r, $rec, $bad] = json_decode(stream_get_contents(STDIN), true, 64, JSON_THROW_ON_ERROR);
function rejectCase(callable $test, string $wanted) {
    try { $test(); } catch (InvalidArgumentException $e) {
        if ($e->getMessage() !== $wanted) throw $e;
        echo "拒否 ", $wanted, PHP_EOL;
        return;
    }
    throw new RuntimeException("拒否漏れ " . $wanted);
}
C::checkReply($f, $r);
C::checkRecovery($f, $rec);
echo "対照 通常・復旧を受理", PHP_EOL;
$r["role_quota"]["REF"] = 0;
$rec["base_ranks"]["REF"] = [];
rejectCase(fn()=>C::checkReply($f,$r), "BANDS621_REPLY_QUOTA");
rejectCase(fn()=>C::checkRecovery($f,$rec), "BANDS621_BASE_RANKS");
rejectCase(fn()=>C::checkMerge($f["runners"],array_column($f["runners"],"horse_no"),
    ["public_candidates"=>$bad,"fill"=>[],"shortfalls"=>[]],"MIXED"), "BANDS621_MERGED_HORSE");
"""
rid = "20261108-5-05-2-11"
odds = parse_cases((root / "odds_15.json").read_text(encoding="utf-8"))[rid]
out = project(odds)
assert out["pop"][10] == 17
role = [{"A": [2, 4, 5], "B": [10, 11, 12], "D": [15]}]
quota = (3, 3, 1)
try:
    merge_example(list(odds), role, quota, mode=1)
except ValueError as e:
    print("人気順の馬番リストでの対照　拒否", e)
else:
    raise AssertionError("REFを拒否しなかった")
bad = [2, 4, 5, 10, 11, 12, 15]
try:
    merge_example(dict(sorted(out["pop"].items())), role, quota, mode=1)
except ValueError as e:
    print("馬番順の辞書　拒否", e)
else:
    raise AssertionError("馬番順の辞書を拒否しなかった")
data = trial(rid, out, quota, "1st", False)
result = subprocess.run([php, "-r", code, str(root / "php" / "Bands621.php")],
                        input=json.dumps([*data, bad]), text=True, capture_output=True)
print(result.stdout, end="")
if result.returncode:
    sys.exit(result.stderr or "PHP試験失敗")
