"""修正版7。単体用の強化値の整合性と、十進演算の環境に依存しない順位を検証する。"""
import sys
from dataclasses import replace
from decimal import Decimal as D, Inexact, Rounded, ROUND_UP, localcontext
from fractions import Fraction as F
from pathlib import Path

if not __debug__:
    raise SystemExit("試験時に -O は使用できません")
sys.dont_write_bytecode = True
root = Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else Path(__file__).resolve().parents[1]
sys.path.insert(0, str(root))
import yellow_621 as y


def reject(pool, *args, **kwargs):
    try:
        y.compare(pool, *args, **kwargs)
    except ValueError:
        return
    raise AssertionError("不正な強化値または復元単勝を受理しました")


def direct_checks(prices):
    projected = y.project(prices)
    fixed = projected['groups']['D']
    direct = {h: y.score(projected['pop'][h], prices[h]) for h in fixed}
    args = ([1, 15], [69, 66], 1)
    other = y.score(13, '42')
    count = 0
    for pool in (direct, fixed):
        review, picks, points = y.compare(pool, *args)
        assert (review['decision'], picks, points) == ('SWAP', [15, 1], (4070, 4080))
        for h, change in [(15, dict(ratio=other.ratio)), (15, dict(c=other.c)),
                          (15, dict(p=F(1, 4))), (6, dict(c=D('0')))]:
            bad = pool.copy()
            bad[h] = replace(bad[h], **change)
            reject(bad, *args)
            reject(bad, [], [], 0)
            reject(bad, [], [], None, enabled=False)
            count += 3
    # 単勝1倍以上で、整数部分または小数部分を含め最大128桁。
    for o in ('1', '9'*128, '1.' + '0'*126 + '1', D('1E+127')):
        row = y.score(1, o)
        assert y._direct_odds(row) == D(o)
        assert y.compare({4: row}, [4], [60], 1)[0]['decision'] == 'NO_BOUNDARY'
    for price in (F(4, 3), F(10**128), 1 + F(1, 10**128), 1 + F(1, 2**180)):
        bad = replace(y.score(1, 1), ratio=F('3.2')/price)
        try:
            y._direct_odds(bad)
        except ValueError:
            pass
        else:
            raise AssertionError("表現できない単勝を丸めて受理しました")
        reject({4: bad}, [4], [60], 1)
    print(f"直接計算・凍結表の強化値不一致{count}件を拒否、復元単勝の境界8件　合格")


def context_checks(cases):
    # 基準率の異なる2・3番人気が同点となる単勝を高精度で挟み、再計算を要する順位を作る。
    with localcontext() as ctx:
        ctx.prec = 210
        boundary = D(8)*D('6.3')/D('4.6') * (D(19*31)/D(33*21))**(1/y.BETA)
        close = [(sign, boundary.quantize(D('1e-120')) + sign*D('1e-119')) for sign in (-1, 1)]
    bounds = y.log_bounds(F(5, 13))
    expected = {rid: y.project(prices) for rid, prices in cases.items()}
    total = 0
    for traps in [(Inexact,), (Rounded,), (Inexact, Rounded)]:
        for warm in (False, True):
            y.compare_values.cache_clear()
            y._score.cache_clear()
            if warm:
                for prices in cases.values():
                    y.project(prices)
            with localcontext() as ctx:
                for trap in traps:
                    ctx.traps[trap] = True
                if len(traps) == 2:
                    ctx.prec, ctx.Emin, ctx.Emax, ctx.rounding, ctx.clamp = 2, -2, 2, ROUND_UP, 1
                ctx.clear_flags()
                before = repr(ctx)
                for rid, prices in cases.items():
                    actual = y.project(prices)
                    assert actual == expected[rid], (rid, traps, warm)
                    for label in y.BANDS:
                        group = actual['groups'][label]
                        pool = {h: y.score(actual['pop'][h], prices[h]) for h in group}
                        args = (list(group), [60]*len(group), min(1, len(group)))
                        assert y.compare(pool, *args) == y.compare(expected[rid]['groups'][label], *args)
                    total += 1
                assert y.log_bounds(F(5, 13)) == bounds
                for sign, o in close:
                    assert y.compare_values(y.score(2, 8), y.score(3, o)) == sign
                assert repr(ctx) == before and not any(ctx.flags.values()), "呼出側の演算設定が変化"
    assert total == 90
    print(f"十進演算の例外・精度・丸め設定と事前計算の有無を変えた{total}件、異なる基準率の近接順位　合格")


if __name__ == '__main__':
    cases = y.parse_cases((root/'odds_15.json').read_text(encoding='utf-8'))
    direct_checks(cases['20261108-5-05-2-11'])
    context_checks(cases)
