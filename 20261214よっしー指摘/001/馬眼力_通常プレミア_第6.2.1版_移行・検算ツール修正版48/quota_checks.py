"""通常プレミアの配分検算。run(spec) に仕様書の全文を渡す。通信・ファイル入出力なし。"""

from collections import ChainMap, Counter, OrderedDict, UserDict, defaultdict
from collections.abc import ItemsView, Mapping, MappingView, Sequence, Set
from copy import deepcopy
from gc import get_referents
from itertools import product
from types import MappingProxyType
import re


# 第24稿の承認済み基本配分。各値は本命、混戦、荒れの順でA/B/Dを示す。
BASE = {
    4: ((3, 1, 0), (2, 2, 0), (2, 1, 1)),
    5: ((4, 1, 0), (3, 2, 0), (2, 2, 1)),
    6: ((4, 2, 0), (3, 2, 1), (3, 2, 1)),
    7: ((5, 2, 0), (3, 3, 1), (3, 3, 1)),
}
# 呼出側の配分表や BASE の更新によって検算の基準まで変化させない。
_APPROVED_ROWS = tuple(BASE[k] for k in range(4, 8))
RANGES = (("1〜3頭", "N頭"), ("4〜8頭", "4頭"), ("9〜13頭", "5頭"),
          ("14〜15頭", "6頭"), ("16〜18頭", "7頭"))
BANDS = ("A", "B", "D")
CAPACITY_MOVES = (("D", "BA"), ("B", "DA"), ("A", "BD"))
ELIGIBLE_FILL = (("D", "B"), ("B", "D"), ("A", "BD"))


def require(ok, message):
    if not ok:
        raise ValueError(message)


_CHAIN_DEFAULT = object()
_BUILTIN_ITEM_VIEWS = (type({}.items()), type(OrderedDict().items()))


def _layers(source, seen, preserve, check_front, audits):
    """ChainMap を下から順に展開する。標準の items()・読取専用ビューの元表も調べる。"""
    # OrderedDict の odict_items も .mapping で元表に戻す。単なる行の列と
    # みなすと、登録値と実際の参照結果が異なる表の検査を通らない。
    proxy = source.mapping if isinstance(source, _BUILTIN_ITEM_VIEWS) else source
    if isinstance(source, ItemsView):
        owner = getattr(source, '_mapping', None)
        if isinstance(owner, Mapping):
            yield from _layers(owner, seen, preserve, check_front, audits)
            return
    # copy() では独自の参照処理や欠測履歴が脱落する。元の表のまま検証する。
    if isinstance(proxy, MappingProxyType):
        proxy = _lookup_owner(proxy)
    if isinstance(proxy, preserve):
        # 帯は1枚の履歴付き表。内部の行だけに展開しない。
        yield proxy
        return
    if isinstance(proxy, ChainMap):
        require(id(proxy) not in seen, '結合表が循環')
        seen.add(id(proxy))
        # 独自の既定値は内側の全表を探した後、外側の次の表を探す前に働く。
        # 下から展開するため、その境界を子の手前に残す。
        # 独自の参照順を持つ表は、各層の項目だけから読出し結果を再現できない。
        require(type(proxy).__getitem__ is ChainMap.__getitem__, '結合表の参照順を確認できません')
        if check_front is not None and len(proxy.maps) > 1:
            check_front(proxy.maps[0])
        if type(proxy).__missing__ is not ChainMap.__missing__:
            yield _CHAIN_DEFAULT
        # 結合表独自の一覧は、展開後に各層だけを検査しても矛盾を検出できない。
        # 読出しにより未登録行が追加されないことを確認してから照合する。
        audit = audits is not None and (
            type(proxy).items is not ChainMap.items or type(proxy).__iter__ is not ChainMap.__iter__
            or type(proxy).__len__ is not ChainMap.__len__)
        if audit:
            children = []
        for part in reversed(proxy.maps):
            require(isinstance(part, Mapping), '結合表の要素が辞書ではありません')
            rows = _layers(part, seen, preserve, check_front, audits)
            if audit:
                children.extend(rows)
            else:
                yield from rows
        if audit:
            audits.append((proxy, children))
            yield from children
        seen.remove(id(proxy))
    else:
        yield proxy


def _lookup_owner(part):
    """未登録キーは参照せず、読取専用ビューの裏にある辞書の型を確認する。"""
    while isinstance(part, MappingProxyType):
        # proxy.copy() は dict 派生型の __missing__ を落とす。試し読みでは
        # 元表に欠測が書き込まれる場合がある。参照先を特定できなければ停止。
        refs = [obj for obj in get_referents(part) if isinstance(obj, Mapping)]
        require(len(refs) == 1, '読取専用の表の既定値を確認できません')
        part = refs[0]
    return part


def _check_registered(part):
    """登録済みの行も、照合に使う項目と実際の参照値が同一であることを確かめる。"""
    # items() は dict 派生型が独自の __getitem__ を持っていても格納値を返し得る。
    # 元表への書き込みを避け、複製上で参照する。凍結情報を省く値の == は使わない。
    try:
        trial = deepcopy(part)
        require(type(trial) is type(part) and trial is not part, '結合元の表を複製できません')
        for k, value in trial.items():
            require(trial[k] is value, '登録行と参照値が一致しません')
    except (KeyError, AttributeError, TypeError, RuntimeError) as exc:
        raise ValueError('登録行と参照値を確認できません') from exc


def _check_registered_keys(part):
    """独自の列挙処理で登録馬や欠測行が消えたり、キーの型が変わったりしていないか。"""
    stored = part.data if isinstance(part, UserDict) else part
    if not isinstance(stored, dict) or type(part) is dict:
        return
    # len・反復・items が同じ抽出結果を返すと、一覧にない行は値の照合だけでは分からない。
    # OrderedDict の並べ替えは有効。順序は単勝の検査に任せ、ここではキーと型だけを比べる。
    actual = {(type(k), k) for k in dict.__iter__(stored)}
    keys = tuple(part)
    require(len(actual) == len(part) == len(keys)
            and all(type(k) in (int, str) for k in keys)
            and {(type(k), k) for k in keys} == actual,
            '辞書の登録キーと一覧で件数・内容または型が不一致')


def registered_value(part, key, value):
    """項目一覧だけを独自に作る辞書でも、格納中の値を行ごとに照合する。"""
    # UserDict の標準 items() は __getitem__ を呼ぶ。古い作業用の値が
    # 両方から返る場合も、data に登録された元の欠測・順位を見落とさない。
    if isinstance(part, UserDict) and isinstance(part.data, dict):
        part = part.data
    elif not isinstance(part, dict) or type(part).items in (dict.items, OrderedDict.items):
        return value
    # deepcopy が items() から表を組み立て直すと、古い一覧が格納値まで
    # 上書きする。元の登録行を直接確認し、未登録キーの自動追加も防ぐ。
    require(dict.__contains__(part, key), '項目一覧に未登録のキーがあります')
    return dict.__getitem__(part, key)


def _check_chain_rows(source, steps, normalize, preserve):
    """独自の一覧と、内側の登録行を優先順どおりに重ねた値を照合する。"""
    layers = [part for part in steps if part is not _CHAIN_DEFAULT]
    _check_defaults(steps, layers, None, preserve)
    stored = {}
    for part in layers:
        for k, v in part.items():
            require(type(k) in (int, str), '結合表のキーの型が不正')
            stored[k] = v
    # 標準の items() は反復で得たキーを参照する。未登録のキーを試し読みしない。
    keys = tuple(source)
    require(len(source) == len(keys) == len(stored)
            and all(type(k) in (int, str) for k in keys) and set(keys) == stored.keys(),
            '結合表と各層のキーが不一致')
    seen = set()
    for k, v in source.items():
        require(type(k) in (int, str) and k in stored and k not in seen,
                '結合表の項目一覧に未知のキーまたは重複あり')
        seen.add(k)
        value = stored[k]
        require(value is v or normalize(k, value) == normalize(k, v), '結合表の登録行と項目一覧が不一致')
    require(len(seen) == len(stored), '結合表の項目一覧に欠落あり')


def checked_layers(source, preserve=(), *, key=None, check_front=None, normalize=None):
    """既定値に隠れるキーを読出し前に拒否。単勝・強化値・役割順位・配分で共通。"""
    if type(source) is dict:
        return [source]
    audits = [] if normalize is not None else None
    steps = list(_layers(source, set(), preserve, check_front, audits))
    layers = [part for part in steps if part is not _CHAIN_DEFAULT]
    for part in layers:
        _check_registered_keys(part)
        if (isinstance(part, Mapping) and not isinstance(part, preserve)
                and type(part).__getitem__ is not dict.__getitem__):
            _check_registered(part)
    _check_defaults(steps, layers, key, preserve)
    if audits:
        for chain, children in audits:
            _check_chain_rows(chain, children, normalize, preserve)
    return layers


def _check_defaults(steps, layers, key, preserve):
    if len(layers) < 2:
        return
    remaining = {key} if key is not None else {k for part in layers for k in part}
    for part in reversed(steps):
        if part is _CHAIN_DEFAULT:
            require(not remaining, '結合表の既定値で別の表の行が隠れる可能性があります')
            continue
        remaining.difference_update(part)
        if not remaining:
            break
        if isinstance(part, preserve):
            continue
        if isinstance(part, defaultdict) and type(part).__missing__ is defaultdict.__missing__:
            require(part.default_factory is None, '未登録キーへの既定値で別の表の行が隠れます')
        elif hasattr(type(part), '__missing__'):
            # Counter や、未登録行を自動追加する独自辞書は試し読みもしない。
            raise ValueError('未登録キーへの既定値で別の表の行が隠れる可能性があります')
        if type(part).__getitem__ is not dict.__getitem__ and not isinstance(part, preserve):
            # 独自の __getitem__ も未登録行を書き込む場合がある。原表では試さない。
            try:
                trial = deepcopy(part)
            except (AttributeError, TypeError, ValueError, RecursionError) as exc:
                raise ValueError('結合元の表の既定値を確認できません') from exc
            require(trial is not part and type(trial) is type(part),
                    '結合元の表の既定値を確認できません')
            for k in remaining:
                try:
                    trial[k]
                except KeyError:
                    continue
                raise ValueError('未登録キーへの既定値で別の表の行が隠れます')


def _number_iterator(numbers, label):
    """バイト列を馬番・人気の列と誤認しない。使い切りの通知列も一度だけ読む。"""
    require(not isinstance(numbers, (str, bytes, bytearray, memoryview)), f"{label}の一覧が不正")
    try:
        return iter(numbers)
    except TypeError as exc:
        raise ValueError(f"{label}の一覧が不正") from exc


def checked_horse_set(numbers, frozen, label):
    """取消・欠測馬を一度だけ読み、型と所属を検査してから再通知をまとめる。"""
    # {15: False} を反復しても 15 だけが得られる。キーだけで取消・欠測を決めない。
    require(not isinstance(numbers, (Mapping, MappingView)),
            f"{label}は該当する馬番の一覧で指定。辞書・辞書ビューは不可")
    result = set()
    for h in _number_iterator(numbers, f"{label}馬番"):
        # True や 1.0 は集合に入れると 1 と区別できなくなる。
        require(type(h) is int and 1 <= h <= 18, f"{label}馬番の型または範囲が不正")
        require(h in frozen, f"未知の{label}馬")
        result.add(h)
    return result


def read_policy(spec):
    """表・2ndの式を本文から取得。承認済みの条件と一致する場合だけ検算する。"""
    lines = [line.split() for line in spec.splitlines() if line.strip()]
    title = ["1.2", "通常プレミアの基本配分"]
    heading = ["頭数", "目標", "本命", "FIRM", "混戦", "MIXED", "荒れ", "VOLATILE"]
    require(lines.count(title) == lines.count(heading) == 1, "第1.2節の配分表の見出しが不正")
    start = lines.index(heading) + 1
    require(lines.index(title) < start - 1 and len(lines) > start + 5, "配分表の位置・行数が不正")
    table = {}
    for pos, (span, target) in enumerate(RANGES):
        row = lines[start + pos]
        require(len(row) == 5 and row[:2] == [span, target], f"配分表の頭数・目標が不正 {span}")
        if pos == 0:
            require(row[2:] == ["N・0・0"] * 3, "1〜3頭の配分が不正")
            continue
        require(all(re.fullmatch(r"[0-7]・[0-7]・[0-7]", v) for v in row[2:]),
                f"配分値の表記が不正 {span}")
        quotas = tuple(tuple(map(int, v.split("・"))) for v in row[2:])
        k = int(target[0])
        require(quotas == _APPROVED_ROWS[k - 4], f"承認済み配分と不一致 {span} {quotas}")
        table[k] = quotas
    require(lines[start + 5][0].startswith("・"), "配分表の行数が不正")
    section = spec.split("通常プレミアの基本配分", 1)[1].split("【2", 1)[0]
    formula = re.findall(r"2ndは目標([0-9]+)頭以下なら1stと同じ。([0-9]+)頭以上なら"
                         r"B・D枠を保ち、A枠を([0-9]+)−B枠−D枠にする。", section)
    require(formula == [("5", "6", "5")], "2ndの配分条件またはA枠の式が不正")
    require("Dの不足はB→A、Bの不足はD→A、Aの不足はB→Dの順" in section
            and "D、B、Aの順に処理" in section, "実在頭数不足時の移動規則が不正")
    require("Dの欠員をB、Bの欠員をD、Aの欠員をB→Dの順" in section,
            "適格馬不足時の補充規則が不正")
    return table, int(formula[0][2])


def band(rank):
    require(type(rank) is int and 1 <= rank <= 18, "固定人気の範囲外")
    return "A" if rank <= 6 else "B" if rank <= 12 else "D" if rank <= 16 else "REF"


def _check_quota(values, label):
    require(isinstance(values, (tuple, list)), f"{label}の形式不正")
    values = tuple(values)
    require(len(values) == len(BANDS)
            and all(type(q) is int and q >= 0 for q in values), f"{label}の形式不正")
    return values


def _quota_row(table, key, mode=None):
    # defaultdict 等で目標・モードの未登録行を自動生成しない。
    def selected(row):
        return _quota_row(row, mode) if mode is not None else _check_quota(row, "基本配分")

    if not isinstance(table, Mapping):
        return selected(table[key])
    layers = checked_layers(table, key=key)
    matches = [(part, k) for part in layers for k in part if k == key]
    require(matches and all(type(k) is int for _, k in matches), '目標頭数またはモードの未登録・型不正')
    value = table[key]
    result = selected(value)
    # ChainMap の手前で有効な登録行だけを調べる。別モードの配分は参照しない。
    part = matches[-1][0]
    if type(part) is not dict:
        shown = [v for k, v in part.items() if type(k) is int and k == key]
        require(len(shown) == 1, '配分表の目標頭数またはモードが欠落・重複')
        for candidate in (shown[0], registered_value(part, key, shown[0])):
            require(candidate is value or selected(candidate) == result, '登録配分と参照値が不一致')
    return result


def allocate(table, n, mode, removed=()):
    """取消は固定人気で指定する。戻り値は残存頭数での目標、調整枠、物理的な不足数。"""
    require(type(n) is int and 0 <= n <= 18, "固定頭数の範囲外")
    require(type(mode) is int and 0 <= mode <= 2, "選出可能な3モードだけが対象")
    live = set(range(1, n + 1))
    require(not isinstance(removed, (Mapping, MappingView)),
            "取消人気は数値の一覧で指定。辞書・辞書ビューは不可")
    for r in _number_iterator(removed, "取消人気"):
        require(type(r) is int and 1 <= r <= n, "取消対象が固定人気の範囲外")
        live.discard(r)
    left = len(live)
    capacity = Counter(band(r) for r in live)
    target = min(left, 4) if left <= 8 else 5 if left <= 13 else 6 if left <= 15 else 7
    try:
        row = _quota_row(table, target, mode) if target >= 4 else (target, 0, 0)
    except (KeyError, IndexError, TypeError) as exc:
        raise ValueError("目標頭数とモードに対応する配分がない") from exc
    require(sum(row) == target, "基本配分と目標頭数が不一致")
    require(target < 4 or row == _APPROVED_ROWS[target - 4][mode],
            "基本配分が目標頭数・選出モードの承認済み配分と不一致")
    q = dict(zip(BANDS, row, strict=True))
    for source, receivers in CAPACITY_MOVES:
        for dest in receivers:
            move = min(max(0, q[source] - capacity[source]), max(0, capacity[dest] - q[dest]))
            q[source] -= move
            q[dest] += move
        q[source] = min(q[source], capacity[source])
    missing = target - sum(q.values())
    require(missing == max(0, target - (left - capacity["REF"])), "実在頭数不足の記録が不正")
    require(all(0 <= q[b] <= capacity[b] for b in BANDS), "配分が帯の実在頭数を超過")
    return target, tuple(q[b] for b in BANDS), missing


def reference(caps, mode):
    """比較用に承認済み配分から1枠ずつ移動。capsは参考馬を含む4区分の残数。"""
    require(type(mode) is int and 0 <= mode <= 2, "照合用の選出モードが不正")
    require(isinstance(caps, Sequence) and not isinstance(caps, (str, bytes, bytearray, memoryview)),
            "照合用の残数はA・B・D・参考の順に指定")
    caps = tuple(caps)
    require(len(caps) == 4 and all(type(k) is int and 0 <= k <= limit
                                  for k, limit in zip(caps, (6, 6, 4, 2), strict=True)),
            "照合用の残数の型・件数または範囲が不正")
    n = sum(caps)
    target = n if n <= 3 else 4 + (n >= 9) + (n >= 14) + (n >= 16)
    q = list(_APPROVED_ROWS[target - 4][mode]) if target >= 4 else [target, 0, 0]
    missing = 0
    for source, receivers in ((2, (1, 0)), (1, (2, 0)), (0, (1, 2))):
        while q[source] > caps[source]:
            q[source] -= 1
            for dest in receivers:
                if q[dest] < caps[dest]:
                    q[dest] += 1
                    break
            else:
                missing += 1
    return target, tuple(q), missing


# 役割枠を決めるのは固定時。固定後の取消を反映した統合枠からは再計算しない。
_FIRST_QUOTAS = frozenset(allocate(BASE, n, mode)[1] for n in range(19) for mode in range(3))


def second(first, limit):
    row = _check_quota(first, "1st枠")
    require(row in _FIRST_QUOTAS, "固定時の1st枠として成立しない配分")
    a, b, d = row
    require(type(limit) is int and limit == 5, "通常プレミアの2nd上限は5頭")
    # 5頭以下で枠数が同じでも、リストを両役で共有しない。
    if a + b + d <= limit:
        return list(row) if isinstance(first, list) else row
    return limit - b - d, b, d


def _role_sequence(b, order, by_horse):
    require(isinstance(order, Sequence) and not isinstance(order, (str, bytes, bytearray, memoryview)),
            f"{b}帯の順位は馬番の配列で指定")
    order = tuple(order)
    require(all(type(h) is int and by_horse.get(h) == b for h in order),
            "順位表に別帯・REF・未知の馬が混入")
    require(len(set(order)) == len(order), "順位表に重複あり")
    return order


def _role_orders(role, by_horse):
    """1役の固定順位表。複数の表に同じ帯がある場合は同じ順位だけを認める。"""
    require(isinstance(role, Mapping), "順位表の形式が不正")
    orders = {}
    for part in checked_layers(role, normalize=lambda b, order: _role_sequence(b, order, by_horse)):
        keys = set(part)
        require(len(part) == len(keys) and keys <= set(BANDS), "順位表の帯が不正")
        seen = set()
        for b, given in part.items():
            require(type(b) is str and b in keys and b not in seen, "順位表の帯が不正または重複")
            seen.add(b)
            # 所属確認と統合に同一の行を使う。可変の順位表を二度読まない。
            stored = registered_value(part, b, given)
            order = _role_sequence(b, given, by_horse)
            require(stored is given or _role_sequence(b, stored, by_horse) == order,
                    f"{b}帯の登録順位と項目一覧が不一致")
            require(b not in orders or orders[b] == order, f"同じ役の{b}帯の順位に食い違い")
            orders[b] = order
        require(seen == keys, "順位表の帯が欠落")
    require(orders.keys() == set(BANDS), "順位表の帯が欠落")
    return orders


def merge_example(frozen, ranks, quotas, cancelled=(), *, mode=None):
    """合成試験用。独立根拠数同一・一致加点ゼロ。modeは本命0、混戦1、荒れ2。

    frozenは固定人気順の馬番、cancelledは馬番。統合枠は取消反映後のものを渡す。
    旧呼出しでmodeを省いたときも、どのモードにも合わない枠は拒否する。
    """
    require(isinstance(ranks, (list, tuple)), "採用役割の形式が不正")
    ranks = tuple(ranks)
    require(1 <= len(ranks) <= 2, "採用役割の数が不正")
    # 馬番→人気の辞書は、キーの登録順と人気順が違っていても反復できてしまう。
    require(not isinstance(frozen, (Mapping, MappingView, Set)),
            "固定馬番は人気順の馬番列で指定。辞書・辞書ビュー・集合は不可")
    frozen = tuple(_number_iterator(frozen, "固定馬番"))
    require(all(type(h) is int and 1 <= h <= 18 for h in frozen) and len(set(frozen)) == len(frozen),
            "固定馬番が不正")
    by_horse = {h: band(i) for i, h in enumerate(frozen, 1)}
    quotas = _check_quota(quotas, "統合枠")
    # 取消通知を読む前に、両役とも固定時の順位を確定する。
    best = {b: {} for b in BANDS}
    for role in ranks:
        for b, order in _role_orders(role, by_horse).items():
            for rank, h in enumerate(order, 1):
                best[b][h] = min(rank, best[b].get(h, rank))
    cancelled = checked_horse_set(cancelled, by_horse, "取消")
    removed = [r for r, h in enumerate(frozen, 1) if h in cancelled]
    modes = range(3) if mode is None else (mode,)
    require(any(quotas == allocate(BASE, len(frozen), m, removed)[1] for m in modes),
            "取消反映後の統合枠と不一致")
    picks, rest, shortage = {}, {}, {}
    for b, q in zip(BANDS, quotas, strict=True):
        order = sorted((h for h in best[b] if h not in cancelled), key=lambda h: (best[b][h], h))
        picks[b], rest[b] = order[:q], order[q:]
        shortage[b] = q - len(picks[b])
    for dest, donors in ELIGIBLE_FILL:
        for donor in donors:
            count = min(shortage[dest], len(rest[donor]))
            picks[donor].extend(rest[donor][:count])
            del rest[donor][:count]
            shortage[dest] -= count
    chosen = tuple(h for b in BANDS for h in picks[b])
    require(len(chosen) == len(set(chosen)) == sum(quotas) - sum(shortage.values()),
            "補充後の候補数または重複が不正")
    return chosen, tuple(shortage[b] for b in BANDS)


def check_merges(table):
    frozen = (7, 9, 4, 5, 2, 8, 11, 3, 17, 14, 16, 12, 15, 1, 18, 6, 10, 13)
    q = allocate(table, 18, 1)[1]
    one = {"A": [9, 4, 5], "B": [14, 17, 16], "D": [15, 18]}
    two = {"A": [7, 8, 2, 5, 9, 4], "B": [14, 17, 16], "D": [18, 15]}
    full = (0, 0, 0)
    require(merge_example(frozen, [one, two], q) == ((7, 9, 4, 14, 17, 16, 15), full),
            "異なる適格集合の両役統合が不正")
    require(merge_example(frozen, [two], q) == ((7, 8, 2, 14, 17, 16, 18), full),
            "2ndだけの統合で全適格順位を利用できていない")
    # ⑨取消後、④は元の2位のまま。1位へ詰めると⑦を不当に追い越す。
    require(merge_example(frozen, [one, two], q, [9]) == ((7, 4, 8, 14, 17, 16, 15), full),
            "取消後に役割順位を詰めている")
    tests = [
        ({"A": [7, 9, 4], "B": [14, 17, 16, 11], "D": []}, (7, 9, 4, 14, 17, 16, 11)),
        ({"A": [7, 9, 4], "B": [14, 17], "D": [18, 15]}, (7, 9, 4, 14, 17, 18, 15)),
        ({"A": [7], "B": [14, 17, 16, 11], "D": [18, 15]}, (7, 14, 17, 16, 11, 18, 15)),
    ]
    for order, expected in tests:
        require(merge_example(frozen, [order], q) == (expected, full), "適格馬補充の順序が不正")
    short = {"A": [5, 4, 3, 2, 1], "B": [], "D": []}
    q7 = allocate(table, 7, 1)[1]
    require(merge_example(range(1, 8), [short], q7) == ((5, 4, 3), (0, 1, 0)),
            "7頭立てのB欠員をAで補充している")
    for invalid in ({**one, "D": [15, 10]}, {**one, "REF": [13]}, {**one, "A": [7, 7]}):
        try:
            merge_example(frozen, [invalid], q)
        except ValueError:
            continue
        raise AssertionError("REF混入、帯追加または重複を見逃した")


def run(spec: str):
    table, limit = read_policy(spec)
    singles = combinations = roles = 0
    for n in range(1, 19):
        groups = [list(range(1, n + 1))[s] for s in
                  (slice(0, 6), slice(6, 12), slice(12, 16), slice(16, 18))]
        require(all(band(r) == b for b, group in zip((*BANDS, "REF"), groups) for r in group),
                "固定人気帯が不正")
        for mode in range(3):
            for r in range(n + 1):
                caps = [len(g) - (r in g) for g in groups]
                got = allocate(table, n, mode, [r] if r else [])
                require(got == reference(caps, mode), f"単独取消の不一致 N={n} mode={mode} r={r}")
                singles += 1
            target, first, _ = allocate(table, n, mode)
            q2 = second(first, limit)
            require(q2 == (first[0] - max(0, target - 5), first[1], first[2])
                    and min(q2) >= 0 and sum(q2) == min(5, target), "2nd配分の不一致")
            roles += 1
            for caps in product(*(range(len(group) + 1) for group in groups)):
                removed = [r for group, count in zip(groups, caps) for r in group[count:]]
                expected = reference(caps, mode)
                require(allocate(table, n, mode, removed) == expected
                        == allocate(table, n, mode, removed * 2),
                        f"残存配分または二重取消の不一致 N={n} mode={mode} 残数={caps}")
                combinations += 1
    require((singles, combinations, roles) == (567, 6381, 54), "試験条件数が不正")
    require(allocate(table, 0, 0) == (0, (0, 0, 0), 0), "0頭の扱いが不正")
    require(allocate(table, 12, 2) == allocate(table, 13, 2, [13]) == (5, (2, 3, 0), 0)
            and allocate(table, 13, 2, [1]) == (5, (2, 2, 1), 0), "13頭の取消例が不正")
    require(allocate(table, 14, 1)[1] == (3, 2, 1)
            and allocate(table, 14, 1, [4])[1] == (3, 2, 0), "14頭の取消例が不正")
    require(allocate(table, 18, 1) == allocate(table, 18, 1, [17, 18]) == (7, (3, 3, 1), 0)
            and allocate(table, 18, 1, range(1, 17)) == (2, (0, 0, 0), 2), "参考馬の扱いが不正")
    check_merges(table)
    print(f"配分表・2nd枠 {roles}条件、取消なしと単独取消 {singles}条件、"
          f"帯別残数・二重通知 {combinations:,}条件（条件に重複あり） 合格")
    print("合成例の両役・片役統合、取消順位、適格馬不足、補充、REF・重複の排除 合格")
