"""異常な指数は ValueError で拒否し、呼出元の十進演算設定と正常値を保持する。"""
from decimal import Decimal as D, InvalidOperation, Inexact, Rounded, ROUND_UP, localcontext
from pathlib import Path
import sys

if not __debug__:
    raise SystemExit("試験時に -O は使用できません")
sys.dont_write_bytecode = True
root = Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else Path(__file__).resolve().parents[1]
sys.path.insert(0, str(root))
import yellow_621 as y


def race(token):
    return '[{"race_id":"R","win6_by_horse":{"1":' + token + '},"rank_order":[1]}]'


def run():
    large = '9' * 19
    bad = ['1e' + large, '1E+' + large, '1.5e-' + large, '1e128', '1e-128', '1e' + '9' * 5000]
    valid = [('3.20', '3.20'), ('32e-1', '3.2'), ('1E+127', '1E+127'),
             ('1.' + '0' * 126 + '1', '1.' + '0' * 126 + '1')]
    raw = (root / 'odds_15.json').read_text(encoding='utf-8')
    expected = {rid: y.project(odds) for rid, odds in y.parse_cases(raw).items()}
    assert len(expected) == 15 and sum(v['count'] for v in expected.values()) == 207
    rejected = accepted = saved = 0
    for trap in (True, False):
        for preexisting in (False, True):
            with localcontext() as ctx:
                ctx.prec, ctx.Emin, ctx.Emax, ctx.rounding = 2, -2, 2, ROUND_UP
                ctx.traps[InvalidOperation] = trap
                ctx.traps[Inexact] = ctx.traps[Rounded] = True
                ctx.clear_flags()
                if preexisting:
                    ctx.flags[Inexact] = True
                before = repr(ctx)
                for number in bad:
                    try:
                        y.parse_cases(race(number))
                    except ValueError:
                        rejected += 1
                    else:
                        raise AssertionError('異常な指数の単勝を受理')
                    assert repr(ctx) == before, '異常入力後に十進演算設定またはフラグが変化'
                for token, value in valid:
                    price = y.parse_cases(race(token))['R'][1]
                    assert type(price) is D and price.as_tuple() == D(value).as_tuple()
                    accepted += 1
                y._score.cache_clear()
                y.compare_values.cache_clear()
                actual = {rid: y.project(odds) for rid, odds in y.parse_cases(raw).items()}
                assert actual == expected
                saved += len(actual)
                assert repr(ctx) == before, '正常入力後に十進演算設定またはフラグが変化'
    assert (rejected, accepted, saved) == (24, 16, 60)
    print(f'異常な指数{rejected}件をValueErrorで拒否。正常な十進値{accepted}件・保存入力{saved}件の再計算と呼出元の設定保持　合格')


if __name__ == '__main__':
    run()
