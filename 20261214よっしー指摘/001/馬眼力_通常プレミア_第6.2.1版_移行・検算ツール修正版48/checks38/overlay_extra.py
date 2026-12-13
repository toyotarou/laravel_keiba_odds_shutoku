"""修正版38。既定値で隠れる行の検査、更新失敗時の不変性、正常な重ね合わせ。"""
from collections import ChainMap, Counter, defaultdict
from itertools import product
from pathlib import Path
import sys
from types import MappingProxyType as readonly

if not __debug__:
    raise SystemExit('最適化なしで実行してください')
root = Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else Path(__file__).resolve().parents[1]
sys.path.insert(0, str(root))
import yellow_621 as y


def apply(target, source, operation):
    if operation == 'update':
        target.update(source)
    elif operation == 'items':
        target.update(source.items())
    elif operation == 'proxy':
        target.update(readonly(source))
    elif operation == 'proxy.items':
        target.update(readonly(source).items())
    elif operation == '|=':
        target |= source
    elif operation == '|':
        return target | source
    else:
        raise AssertionError(operation)
    return target


def state(group):
    return tuple(group.items()), vars(group).copy()


def main():
    full = y.project({h: h+1 for h in range(1, 10)})['groups']['B']
    args = ([7, 8, 9], [70]*3, 1)
    expected = y.compare(full, *args)
    assert expected[0]['decision'] == 'SWAP' and expected[1] == [8, 7, 9]
    counts = Counter()
    subsets = [{h: v for i, (h, v) in enumerate(full.items()) if mask & (1 << i)}
               for mask in range(8)]
    paths = ('update', 'items', 'proxy', 'proxy.items', '|=', '|')
    for mode, upper, middle, method, alias in product(
            ('欠測', 'ゼロ', '既定値なし'), subsets, subsets, paths, (False, True)):
        calls = []

        def default():
            calls.append(True)
            return None

        layer = (Counter(middle) if mode == 'ゼロ' else
                 defaultdict(default if mode == '欠測' else None, middle))
        # 最上位の表ですでに読める馬にも、中間の表で同じ行を要求しない。
        excluded = mode != '既定値なし' and bool(full.keys() - upper.keys() - middle.keys())
        target = full.copy()
        if not alias:
            target.clear()  # 拒否前に下の表から転記していないことを確認
        source = ChainMap(upper, readonly(ChainMap(readonly(layer), target if alias else full)))
        before = state(target)
        info = (mode, list(upper), list(middle), method, alias)
        try:
            result = apply(target, source, method)
        except ValueError:
            assert excluded, info
            assert state(target) == before, info
            counts['更新前に拒否'] += 1
        else:
            assert not excluded, info
            assert y.compare(result, *args) == expected, info
            counts['正常受理'] += 1
        assert not calls and dict(layer) == middle, info
        if method == '|':
            assert state(target) == before, info
    assert counts == {'更新前に拒否': 888, '正常受理': 1416}, counts
    print('帯の結合・既定値・入力不変性', dict(counts), '合計', sum(counts.values()))


if __name__ == '__main__':
    main()
