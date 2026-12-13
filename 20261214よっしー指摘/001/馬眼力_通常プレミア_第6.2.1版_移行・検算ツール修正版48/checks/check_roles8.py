"""役割別上限と配分を、保存15レース・合成1〜18頭の通常回答と選出停止で照合する。
展開先から python3 -B checks/check_roles8.py . php を実行する。
"""
import json
import subprocess
import sys
from collections import Counter
from itertools import islice
from pathlib import Path

if not __debug__:
    raise SystemExit("試験時に -O は使用できません")
sys.dont_write_bytecode = True
root = Path(sys.argv[1] if len(sys.argv) > 1 else ".").resolve()
php = sys.argv[2] if len(sys.argv) > 2 else "php"
sys.path.insert(0, str(root))
from verify_all import trial
from yellow_621 import parse_cases, project

PHP = r"""
use App\Support\Baganriki\Bands621 as C;
require $argv[1];
while (($line = fgets(STDIN)) !== false) {
    [$f, $r] = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
    try {
        C::checkReply($f, $r);
        echo "OK", PHP_EOL;
    } catch (InvalidArgumentException $e) {
        echo $e->getMessage(), PHP_EOL;
    }
}
"""

MODES = ("FIRM", "MIXED", "VOLATILE")
ROLES = ("1st", "2nd")


def race_quota(n, mode):
    """仕様1.2から固定時の実在頭数調整後の値を独立に列挙。順に本命・混戦・荒れ。"""
    if n <= 6:
        return min(4, n), 0, 0
    if n == 7:
        return 3, 1, 0
    if n == 8:
        row = ("310", "220", "220")
    elif n <= 12:
        row = ("410", "320", "230")
    elif n == 13:
        row = ("410", "320", "221")
    elif n <= 15:
        row = ("420", "321", "321")
    else:
        row = ("520", "331", "331")
    return tuple(map(int, row[MODES.index(mode)]))


def role_quota(q, role):
    if role == "1st" or sum(q) <= 5:
        return q
    return 5 - q[1] - q[2], q[1], q[2]


def cases():
    prices = parse_cases((root / "odds_15.json").read_text(encoding="utf-8"))
    assert len(prices) == 15
    # 馬番と人気を逆順にして小頭数でも馬番18を残す。
    for n in range(1, 19):
        prices[f"TEST-{n}"] = {19 - rank: 2 * rank for rank in range(1, n + 1)}
    assert len(prices) == 33
    for rid, odds in prices.items():
        n = len(odds)
        field = project(odds)
        for role in ROLES:
            other = "2nd" if role == "1st" else "1st"
            f, r, _ = trial(rid, field, None, role, False)
            for obj in (f, r):
                obj.update(role_cap=0, target_count=None, quota=None)
            assert r["public_candidates"] == [] and r["shortfalls"] == []
            yield "停止", True, f, r
            yield "停止時の上限", False, dict(f, role_cap=1), dict(r, role_cap=1)
            yield "停止時の役割", False, f, dict(r, ai_role=other)

            for mode in MODES:
                q = race_quota(n, mode)
                target = sum(q)
                cap = target if role == "1st" else min(5, target)
                own = role_quota(q, role)
                meta = dict(quota=dict(zip("ABD", q)), target_count=target,
                            role_cap=cap, allocation_mode=mode)

                def make(chosen):
                    # 誤配分の試験でも馬別フラグ・末席比較・公開候補は誤配分に合わせて再生成。
                    a, b, _ = trial(rid, field, chosen, role, False)
                    assert len(b["public_candidates"]) == sum(chosen)
                    return dict(a, **meta), dict(b, **meta)

                f, r = make(own)
                assert sum(own) == cap
                yield "通常", True, f, r
                # 転記違いと、凍結入力と回答の両方が誤っている場合を別々に検査する。
                diff_mode = MODES[(MODES.index(mode) + 1) % 3]
                for key, value in (("ai_role", other), ("role_cap", cap - 1),
                                   ("target_count", target + 1), ("allocation_mode", diff_mode)):
                    yield key + "転記", False, f, dict(r, **{key: value})
                for key, value in (("role_cap", cap + 1), ("target_count", target + 1),
                                   ("ai_role", "other"), ("allocation_mode", "UNKNOWN")):
                    change = {key: value}
                    yield key + "両側", False, dict(f, **change), dict(r, **change)
                for key, value in (("role_cap", float(cap)), ("target_count", str(target))):
                    change = {key: value}
                    yield key + "型", False, dict(f, **change), dict(r, **change)
                if race_quota(n, diff_mode) != q:
                    yield "配分と異なるモード", False, dict(f, allocation_mode=diff_mode), dict(r, allocation_mode=diff_mode)
                if target > 5:
                    # 1stに2ndの枠を割り当てる例と、2ndが1stの全枠を使う例。
                    yield "相手役の枠", False, *make(role_quota(q, other))
                if n >= 7:
                    # BからAへ1頭移動。実在頭数と上限を守っていても配分が違う。
                    wrong = (own[0] + 1, own[1] - 1, own[2])
                    assert sum(wrong) == cap and wrong[0] <= 6 and wrong[1] >= 0
                    yield "同数の役割別誤配分", False, *make(wrong)
                    a, b = make(wrong)
                    wrong_race = dict(A=q[0] + 1, B=q[1] - 1, D=q[2])
                    yield "全体枠も同じ誤配分", False, dict(a, quota=wrong_race), dict(b, quota=wrong_race)


def run():
    tally, failed = Counter(), Counter()
    stream = cases()
    while batch := list(islice(stream, 128)):
        raw = "".join(json.dumps([f, r], separators=(",", ":")) + "\n" for _, _, f, r in batch)
        result = subprocess.run([php, "-r", PHP, str(root / "php" / "Bands621.php")],
                                input=raw, text=True, stdout=subprocess.PIPE, check=True)
        for (label, valid, f, r), verdict in zip(batch, result.stdout.splitlines(), strict=True):
            assert verdict == "OK" or verdict.startswith("BANDS621_"), verdict
            tally[label] += 1
            if valid != (verdict == "OK"):
                if failed[label] == 0:
                    print("期待と不一致", label, f["race_id"], f["ai_role"], f.get("allocation_mode"), verdict)
                failed[label] += 1
    assert tally["通常"] == 33 * 3 * 2 and tally["停止"] == 33 * 2
    if failed:
        raise AssertionError(f"役割別試験で期待と不一致 {dict(failed)}")
    invalid = sum(tally.values()) - tally["通常"] - tally["停止"]
    print(f"保存15レースと合成1〜18頭、3モード・両役で通常{tally['通常']}件、停止{tally['停止']}件を受理。"
          f"役割・上限・目標・モード・配分の異常{invalid:,}件を拒否"
          f"（うち相手役の枠{tally['相手役の枠']}件、同数の役割別誤配分{tally['同数の役割別誤配分']}件）　合格")


if __name__ == "__main__":
    run()
