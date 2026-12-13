"""修正版34。読取専用の順位表・馬番と強化値の対を渡したときの凍結情報を照合する。"""
from collections import Counter
from pathlib import Path
import sys
from types import MappingProxyType

if not __debug__:
    raise SystemExit("最適化なしで実行してください")
root = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(root))
import yellow_621 as y

counts, errors = Counter(), Counter()


def check(name, expected, fn, *args):
    try:
        actual = fn(*args)
    except ValueError:
        actual = "拒否"
    counts[name] += 1
    errors[name] += actual != expected


def views(group):
    return group.items(), MappingProxyType(group), MappingProxyType(group).items()


def updated(base, source):
    result = base.copy()
    result.update(source)
    return result


def test(odds):
    view = y.project(odds)
    groups = view["groups"]
    different = y.project({h: k+500 for k, h in enumerate(odds)}, list(odds))
    # 片側全欠測で馬番以外の行データがない場合も、凍結単勝の一致が必要。
    for label in y.BANDS:
        base = groups[label]
        args = (list(base), [70]*len(base), min(len(base), 1))
        check("正常な帯の順位", view["ranks"][label], y.rank2, MappingProxyType(base))
        if not base:
            continue
        for source in views(different["groups"][label]):
            pool = updated(base, source)
            check("別の固定単勝からの全欠測の混入拒否", "拒否", y.rank2, pool)
            check("別の固定単勝からの全欠測の混入拒否", "拒否", y.compare, pool, *args)
        partial = y.project(odds, list(base))["groups"][label]
        for source in views(partial):
            pool = updated(base, source)
            check("同じ固定単勝の全欠測を保持", dict.fromkeys(base), y.rank2, pool)
            check("同じ固定単勝の全欠測を保持", y.compare(partial, *args), y.compare, pool, *args)
        for other in groups.values():
            if other is base:
                continue
            if not other:
                for source in views(other):
                    pool = updated(base, source)
                    check("元から空の帯は結合可能", view["ranks"][label], y.rank2, pool)
                    check("元から空の帯は結合可能", y.compare(base, *args), y.compare, pool, *args)
                continue
            lost = other.copy()
            lost.clear()
            for source in views(lost):
                pool = updated(base, source)
                for fn, params in ((y.rank2, ()), (y.check_pool, ()), (y.compare, args)):
                    check("結合前の帯ごとの削除を拒否", "拒否", fn, pool, *params)
            merged = base | other
            for h in other:
                del merged[h]
            check("結合後の帯ごとの削除を拒否", "拒否", y.rank2, MappingProxyType(merged))
            # 一度削除した行を同じ凍結入力から全部戻せば全体順位は確定する。
            for group in groups.values():
                merged.update(group.items())
            check("同じ固定単勝で全頭に復元", view["global_ranks"], y.rank2, MappingProxyType(merged))
        # 欠測の上書きと馬番の型違いは、結果だけを読み取ると発見できない。
        h = next(iter(base))
        for invalid in (updated(partial, base), updated(base, [(float(h), base[h])])):
            check("欠測の上書き・馬番の型違いを拒否", "拒否", y.rank2, MappingProxyType(invalid))
            for source in views(invalid):
                check("欠測の上書き・馬番の型違いを拒否", "拒否", y.rank2, updated(base, source))
    check("参考帯だけの順位を拒否", "拒否", y.rank2, MappingProxyType(groups["REF"]))


if __name__ == "__main__":
    for n in range(19):
        test({18-k: k+1 for k in range(n)})
    for odds in y.parse_cases((root/"odds_15.json").read_bytes()).values():
        test(odds)
    for name, count in counts.items():
        print(name, "一致", count - errors[name], "/", count, "不一致", errors[name])
    print("合計", sum(counts.values()), "不一致", sum(errors.values()))
    if sum(errors.values()):
        raise SystemExit("帯をビューで渡したときの順位・末席比較で不一致あり")
