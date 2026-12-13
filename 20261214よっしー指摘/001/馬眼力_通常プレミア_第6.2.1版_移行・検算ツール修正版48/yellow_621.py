"""第6.2.1版の検算用関数。凍結単勝から全頭算出し、役割別の末席を比較する。"""
from collections import ChainMap
from collections.abc import Mapping, ItemsView
from dataclasses import dataclass, field, replace
from decimal import (Context, Decimal as D, localcontext, ROUND_FLOOR, ROUND_CEILING,
                     ROUND_HALF_EVEN, InvalidOperation, DivisionByZero, Overflow, Inexact)
from fractions import Fraction as F
from functools import cmp_to_key, lru_cache
from types import MappingProxyType
import json
import re
import unicodedata

from quota_checks import band, checked_horse_set, checked_layers, registered_value, require

# 第24稿の元表から独立に固定。仕様書自身から読んだ値を正解としない。
BETA = D("1.102903301455")
MEDIANS = "3.20 4.60 6.30 8.40 10.90 14.30 16.30 20.20 24.90 29.30 38.00 55.10 71.40 81.00 118.75 146.05 153.55 197.20"
RATES = "31/52 21/52 19/52 15/52 11/51 11/51 5/26 5/26 5/26 5/26 5/52 11/156 11/156 11/156 1/23 1/23 1/23 1/23"
TABLE = {r: (D(m), F(p)) for r, (m, p) in
         enumerate(zip(MEDIANS.split(), RATES.split(), strict=True), 1)}
CAPS = dict(H1=26, H2=17, H3=12, H4=11, H5=6, V2=10, V5=4)
BANDS = ('A', 'B', 'D')

# 呼出側が公開辞書を作業用に変更しても、再検算の基準自体は変えない。
# 従来の辞書型と summary(CAPS) は維持する。
_FIXED_TABLE = MappingProxyType(TABLE.copy())
_FIXED_BETA = BETA
_FIXED_CAPS = MappingProxyType(CAPS.copy())


def _coefficients(r):
    require(type(r) is int and r in _FIXED_TABLE, '固定人気の範囲外')
    row = TABLE.get(r) if type(TABLE) is dict else None
    require(type(row) is tuple and len(row) == 2 and type(row[0]) is D and row[0].is_finite()
            and type(row[1]) is F and row == _FIXED_TABLE[r]
            and type(BETA) is D and BETA.is_finite() and BETA == _FIXED_BETA,
            f'{r}番人気の中央値・基準率または係数が第6.2.1版と不一致')
    return _FIXED_TABLE[r]


def unique_keys(pairs):
    result = {}
    for key, value in pairs:
        require(key not in result, f'JSONのキーが重複　{key}')
        result[key] = value
    return result


def bad_number(value):
    raise ValueError(f'不正な数値　{value}')


def decode(raw):
    # Decimal は文字列を丸めずに読むが、表現不能な指数では演算設定の
    # InvalidOperation を使う。読込時も呼出元の例外設定・フラグから切り離す。
    with localcontext(_context(160)):
        try:
            return json.loads(raw, parse_float=D, parse_constant=bad_number, object_pairs_hook=unique_keys)
        except InvalidOperation as exc:
            raise ValueError('JSONの十進数を表現できません') from exc


def odds_value(v):
    """保存用の正規十進文字列、JSONの整数または十進数。boolを1や0に変換しない。"""
    if type(v) is str:
        require(re.fullmatch(r'(?:0|[1-9][0-9]*)(?:\.[0-9]+)?', v) is not None,
                f'単勝の表記不正　{v!r}')
    else:
        require(type(v) in (int, D), '単勝の型不正')
    o = D(v)
    require(o.is_finite() and o >= 1, '単勝が有限の1倍以上でない')
    # 検算ファイルの桁数を制限し、極端な指数を整数比に展開しない。
    require(len(o.as_tuple().digits) <= 128 and o.adjusted() < 128, '検算入力の桁数超過')
    return o


def _race_id_valid(value):
    """出典IDと同様に不可視文字だけのIDを除外。原文のままUTF-8で保存できること。"""
    if type(value) is not str:
        return False
    visible = False
    for ch in value:
        category = unicodedata.category(ch)
        if category == 'Cs':  # JSON中の対をなさないサロゲート
            return False
        if (category[0] not in ('Z', 'M') and category not in ('Cc', 'Cf')
                and ch not in '\u115f\u1160\u2800\u3164\uffa0'):
            visible = True
    return visible


def parse_cases(raw):
    """正式な0頭だけは、空の単勝表・人気列に status=NO_RUNNERS の明示が必要。"""
    data = decode(raw)
    require(type(data) is list and data, 'レース配列が空または形式不正')
    result = {}
    keys = {'race_id','win6_by_horse','rank_order'}
    for case in data:
        require(type(case) is dict and set(case) in (keys, keys | {'status'}),
                '検算データの必須キー不一致')
        rid, prices, order = (case[k] for k in ('race_id','win6_by_horse','rank_order'))
        require(_race_id_valid(rid) and rid not in result, 'レースIDが空・表記不正または重複')
        if 'status' in case:
            require(case['status'] == 'NO_RUNNERS' and prices == {} and order == [],
                    f'{rid} 0頭の明示と単勝表・人気順が不一致')
            result[rid] = {}
            continue
        require(type(prices) is dict and 1 <= len(prices) <= 18, f'{rid} 単勝の頭数不正')
        odds = {}
        for key, value in prices.items():
            require(re.fullmatch(r'(?:[1-9]|1[0-8])', key) is not None,
                    f'{rid} 馬番の表記または範囲が不正　{key!r}')
            h = int(key)
            require(h not in odds, f'{rid} 馬番の重複')
            odds[h] = odds_value(value)
        require(type(order) is list and len(order) == len(odds)
                and all(type(h) is int and 1 <= h <= 18 for h in order)
                and len(set(order)) == len(order) and set(order) == set(odds),
                f'{rid} 人気順の馬番集合または型が不正')
        require(order == sorted(odds, key=lambda h: (odds[h], h)), f'{rid} 単勝順または同値順不正')
        result[rid] = {h: odds[h] for h in order}
    return result


@dataclass(frozen=True)
class Value:
    ratio: F     # M / O の厳密な有理数
    p: F
    c: D         # 照合・表示用。表示桁から順位を付けない。
    win_rank: int
    # 辞書のコピーや結合後も、帯全頭が残っているかを照合する。強化値の比較には使わない。
    frozen: tuple = field(default=(), repr=False, compare=False)
    # 固定後の欠測を別の計算結果で埋めない。帯を通常の辞書に変えても既知行に残す。
    missing: frozenset = field(default=frozenset(), repr=False, compare=False)
    # 帯の items() から明示的に取り出した馬番付きの行。外部表が値だけを
    # 一括転記した場合と区別する。強化値・比較・キャッシュキーには含めない。
    row_horse: int | None = field(default=None, repr=False, compare=False)


def score(r, odds):
    m, p = _coefficients(r)
    o = odds_value(odds)
    # vars(value) を出力用に整形しても、再計算や照合用の値まで書き換わらないようにする。
    # キャッシュには数値の組だけを残し、呼出しごとに独立した行を返す。
    return Value(*_score(r, o, m, p, _FIXED_BETA))


def _context(precision):
    """計算の精度・丸め・指数範囲・例外を呼出側の設定から分離する。"""
    return Context(prec=precision, rounding=ROUND_HALF_EVEN, Emin=-999999, Emax=999999,
                   clamp=0, flags=[], traps=[InvalidOperation, DivisionByZero, Overflow])


@lru_cache(maxsize=4096, typed=True)
def _score(r, o, m, p, beta):
    # 型・単勝の検査後にだけ参照する。係数もキーに含め、呼出側の丸め設定に依存させない。
    with localcontext(_context(160)):
        k = (m / o) ** beta
        a, b = p.numerator, p.denominator
        c = 100 * a * k / (b - a + a*k)
    return F(m) / F(o), p, c, r


class UnknownOrder(ArithmeticError):
    pass


def log_bounds(ratio, precision=36):
    # lnの前後の表現可能値で囲む。差と積の端点は外側に丸める。
    with localcontext(_context(precision)) as ctx:
        x, y = D(ratio.numerator).ln(), D(ratio.denominator).ln()
        ctx.rounding = ROUND_FLOOR
        lo = x.next_minus() - y.next_plus()
        ctx.rounding = ROUND_CEILING
        hi = x.next_plus() - y.next_minus()
    return lo, hi


def _compare_values(i, j):
    # 比較後に出力用の行が編集されても、キャッシュのキーは変わらない。
    return _compare_ratios(i.ratio, i.p, j.ratio, j.p)


@lru_cache(maxsize=4096)
def _compare_ratios(ri, pi, rj, pj):
    """正ならiが上位。pが同じなら正確な交差積。異なるpでは対数の区間を比較。"""
    if pi == pj:
        return int(ri > rj) - int(ri < rj)
    prior = pi * (1-pj) / (pj * (1-pi))
    ratio = ri / rj
    if prior > 1 and ratio >= 1:
        return 1
    if prior < 1 and ratio <= 1:
        return -1
    for precision in (36, 90, 180, 360, 720):
        with localcontext(_context(precision)) as ctx:
            a, b = log_bounds(prior, precision)
            c, d = log_bounds(ratio, precision)
            ctx.rounding = ROUND_FLOOR
            if a + _FIXED_BETA*c > 0:
                return 1
            ctx.rounding = ROUND_CEILING
            if b + _FIXED_BETA*d < 0:
                return -1
    raise UnknownOrder('近接値を確定できないため順位を保留')


def compare_values(i, j):
    """強化値2個の大小だけを照合する。馬番・同一レース内の人気順は rank2 で確認する。"""
    # 凍結情報は Value の等値判定に含めない。キャッシュ参照前に毎回元データを照合する。
    for value in (i, j):
        _check_value(value)
        r = value.win_rank
        if value.frozen:
            _check_frozen(value.frozen)
            require(r <= len(value.frozen), '固定人気が出走頭数を超過')
            h, price = value.frozen[r - 1]
            _check_missing(value.missing, value.frozen, {h})
        else:
            require(not value.missing, '単体値に出走集合のない欠測情報あり')
            price = _direct_odds(value)
        _verify_value(value, price, f'{r}番人気')
    return _compare_values(i, j)


# 従来どおり、独立照合の前に比較キャッシュを初期化できる。
compare_values.cache_clear = _compare_ratios.cache_clear
compare_values.cache_info = _compare_ratios.cache_info
compare_values.cache_parameters = _compare_ratios.cache_parameters


def _rank2(values):
    """検証済みの集団で順位の2倍を返す。値が欠けた集団だけ全行未確定。"""
    unknown = dict.fromkeys(values)
    if any(x is None for x in values.values()):
        return unknown
    try:
        compare = lambda a,b: -_compare_values(values[a],values[b])
        order = sorted(values,key=cmp_to_key(compare))
        ranks = {}
        a = 0
        while a < len(order):
            b = a + 1
            while b < len(order) and compare(order[a],order[b]) == 0:
                b += 1
            for h in order[a:b]:
                ranks[h] = (a+1)+b
            a = b
        return ranks
    except UnknownOrder:
        return unknown


def _check_band_front(front):
    """ChainMap 左辺の外部辞書で、帯全体の転記前の履歴が消えていれば停止。"""
    # ChainMap | 読取専用帯 は最初の辞書の copy() に直接 update する。
    # このとき元の欠測は帯の __ror__ に届かず、単なる全件コピーと区別不能。
    # dict.copy を継承した派生型は copy() 後は通常の dict になる。
    if not isinstance(front, dict) or (type(front) is not dict and type(front).copy is dict.copy):
        return
    for h, v in dict.items(front):
        if type(v) is not Value or not v.frozen or v.row_horse == h:
            continue
        _check_value(v)
        _check_frozen(v.frozen)
        label = band(v.win_rank)
        members = [k for r,(k,_) in enumerate(v.frozen, 1) if band(r) == label]
        if members and all(dict.__contains__(front, k) and dict.__getitem__(front, k) is not None
                           for k in members):
            raise ValueError('結合表の先頭で帯全体の上書き履歴が不明。'
                             '結合前の帯を複製し、更新元を順に update してください')


def _band_layers(source):
    return checked_layers(source, (_BandPool,), check_front=_check_band_front,
                          normalize=_registered_score)


def _band_view(source):
    """読取専用の表も元の帯と同じ馬番・欠測・凍結単勝で照合する。"""
    layers = _band_layers(source)
    seed = next((part for part in layers if isinstance(part, _BandPool)), None)
    if len(layers) <= 1:
        if layers and layers[0] is not source:
            return _snapshot_values(layers[0])
        return source
    if seed is None:
        # 通常の辞書を重ねても、行に凍結情報が残っていれば各層の欠測を照合できる。
        layers = [_snapshot_values(part) for part in layers]
        frozen = next((v.frozen for part in layers for v in part.values()
                       if type(v) is Value and v.frozen), None)
        if frozen is None:
            # score() だけで組んだ比較でも、手前の値で欠測や別単勝を隠せない。
            # 欠測を手前に重ねたときは、従来どおり順位を未確定にする。
            merged = {}
            for part in layers:
                _checked_values(part, ranking=True)
                for h, v in part.items():
                    require(h not in merged or v is None or merged[h] == v,
                            '単体値の結合で欠測を上書き、または固定単勝・人気が不一致')
                    merged[h] = v
            return merged
        _check_frozen(frozen)
        result = _BandPool(None, frozen, {})  # 初めの馬番を追加したときに所属を確定
    else:
        result = seed.copy()
        result.clear()
    for part in layers:
        result.update(part)
    return result


def _require_fields(value):
    # frozen と missing には単体計算用の既定値がある。行から削除すると属性参照や
    # replace() では空の既定値に戻るため、実際に保存されていることを先に確かめる。
    require(type(value) is Value and {'win_rank', 'ratio', 'p', 'c', 'frozen', 'missing'}
            <= vars(value).keys(), '強化値の必須項目が欠落')


def _copy_row(value, horse=None):
    # frozen=True の行でも vars() から表示用に書き換えられるため、行を共有しない。
    # 不変の数値・凍結単勝・欠測集合はそのまま保持する。
    if type(value) is not Value:
        return value
    _require_fields(value)
    return replace(value, row_horse=horse)


class _BandItems(ItemsView):
    def __iter__(self):
        for h, v in self._mapping._rows.items():
            yield h, _copy_row(v, h)

    @property
    def mapping(self):
        return MappingProxyType(self._mapping)


class _BandPool(ChainMap):
    # dict の派生型だと OrderedDict や defaultdict の左辺が履歴確認前に
    # 上書きを完了する。単一の表を持つ ChainMap 派生型にして、通常の
    # ChainMap を左辺にした場合も帯の __ror__ で両表を受け取る。
    """全頭が欠測でも固定帯と出走集合を保持する。"""
    def __new__(cls, *args, **kwargs):
        # 旧版の pickle は空帯のときにも __init__ を通らず復元する。
        result = super().__new__(cls)
        result._rows = {}
        return result

    def __init__(self, label, frozen, values):
        self.label, self.frozen = label, frozen
        self.missing = frozenset(h for h, v in values.items() if v is None)
        self._consistent = True
        self._rows = {h: values[h] for r, (h, _) in enumerate(frozen, 1) if band(r) == label}
        # 欠測とは別に、合流した全馬番を保持する。片方の帯を丸ごと削除すると
        # 残りだけで正常な1帯に見えるため、現在のキーだけからは検出できない。
        self._members = frozenset(self)

    def copy(self):
        """全頭欠測でも照合に必要な所属と固定入力を落とさない。"""
        result = object.__new__(type(self))
        result.__dict__.update(vars(self))
        result._rows = {h: _copy_row(v) for h, v in self._rows.items()}
        return result

    __copy__ = copy

    @property
    def maps(self):
        return (MappingProxyType(self._rows),)

    def __getitem__(self, key):
        return self._rows[key]

    def __contains__(self, key):
        return key in self._rows

    def __iter__(self):
        return iter(self._rows)

    def __reversed__(self):
        return reversed(self._rows)

    def __len__(self):
        return len(self._rows)

    def __delitem__(self, key):
        del self._rows[key]

    def pop(self, key, *args):
        return self._rows.pop(key, *args)

    def popitem(self):
        return self._rows.popitem()

    def clear(self):
        self._rows.clear()

    def items(self):
        return _BandItems(self)

    def _members_checked(self):
        members = getattr(self, '_members', None)
        require(type(members) is frozenset, '固定馬番の履歴なし。凍結単勝から再計算してください')
        return members

    def _record_missing(self, h):
        # 後から届いた欠測も、転記時に残る既知行に記録する。別の帯や更新元が
        # 同じ行を参照している可能性があるので、必要な行だけを置き換える。
        row = self._rows[h]
        if type(row) is Value:
            _check_value(row)
            if not self.missing <= row.missing:
                self._rows[h] = replace(row, missing=row.missing | self.missing)

    def _remember(self, frozen, missing):
        """上書きで元の行が消えても、出走集合の違いと欠測の履歴を残す。"""
        if not self._consistent:
            return
        if frozen is not self.frozen:
            try:
                _check_frozen(frozen)
                _check_frozen(self.frozen)
                self._consistent = self.frozen == frozen
            except ValueError:
                self._consistent = False
        if type(missing) is not frozenset or type(self.missing) is not frozenset:
            self._consistent = False
        elif missing:
            if not all(type(k) is int for k in missing):
                self._consistent = False
            if self._consistent and not missing <= self.missing:
                self.missing |= missing
                for h in self._rows:
                    self._record_missing(h)

    def __setitem__(self, h, value):
        # 別の帯から明示的に取り出した行を保存しても、以後の値だけの
        # 読出しまで行単位の転記とみなさない。
        if type(value) is Value and value.row_horse is not None:
            value = _copy_row(value)
        self._rows[h] = value
        # pickle の復元では辞書の行が先、属性は後で復元される。
        if not hasattr(self, '_consistent'):
            return
        if type(h) is not int or not 1 <= h <= 18:
            # True や 1.0 による馬番①の上書きは、辞書のキーの型だけでは分からない。
            self._consistent = False
            return
        members = self._members_checked()
        # 元から空の帯へ行単位で集めた場合も、最初の馬番で所属を確定する。
        # 全馬欠測でも判定できる。後で全行を削除しても所属を振り直さない。
        if not members:
            _check_frozen(self.frozen)
            self.label = next((band(r) for r, (k, _) in enumerate(self.frozen, 1) if k == h),
                              self.label)
        if h not in members:
            self._members |= {h}
        if value is None:
            self._remember(self.frozen, frozenset((h,)))
        elif self._consistent:
            # 最後に残る行だけを検査すると、別馬の値や不正な行を重ねても
            # 後から正しい行を戻すだけで混入を見落とす。各行の受入時にも照合する。
            try:
                _check_value(value)
                self._remember(value.frozen, value.missing)
                if self._consistent:
                    require(value.win_rank <= len(value.frozen), '固定人気が出走頭数を超過')
                    horse, price = value.frozen[value.win_rank - 1]
                    require(horse == h, '固定人気と馬番が不一致')
                    _verify_value(value, price, f'馬番{h}')
                    # 欠測が先に届き、その後に別馬の既知行が追加された場合。
                    if self.missing:
                        self._record_missing(h)
            except ValueError:
                self._consistent = False

    def setdefault(self, h, default=None, /):
        if h not in self:
            self[h] = default
        return self[h]

    def update(self, other=(), /, **kwargs):
        # dict.update は __setitem__ を通さない。辞書・行の列とも上書き前に
        # 各行を記録し、同じ馬番が続いたときの欠測も後の値で消さない。
        # 層ごとに転記すると、手前の既定値で隠れる行まで採用してしまう。
        # 更新元全体を直接比較と同じ条件で検査し、異常なら転記前に止める。
        parts = _band_layers(other)
        # 複数の表に分かれていても、馬番列と実際の行が一致するか転記前に調べる。
        # 転記先が結合元にも含まれる場合は、必ず更新前の行を使う。
        for i, part in enumerate(parts):
            if part is self:
                parts[i] = self.copy()
            elif isinstance(part, Mapping) and type(part) is not dict and not isinstance(part, _BandPool):
                parts[i] = _snapshot_values(part)
        for part in parts:
            self._update_part(part)
        for h, value in kwargs.items():
            self[h] = value

    def _update_part(self, other):
        if isinstance(other, _BandPool):
            self._consistent = self._consistent and other._consistent
            before, incoming = self._members_checked(), other._members_checked()
            self._members = before | incoming
            self._remember(other.frozen, other.missing)
            # 初めて馬番履歴を受け取った時点で所属も引き継ぐ。結合元の全行が
            # 一時的に消えていても、後で同じ馬を1頭ずつ戻せるようにする。
            # 履歴のある帯は clear 後も所属を維持。双方に履歴がない場合だけ、
            # 空のREF単独と、通常帯も含む空の集計を区別する。
            if self._consistent and not before and (incoming or self.label == 'REF'):
                self.label = other.label
        rows = ((h, other[h]) for h in other.keys()) if hasattr(other, 'keys') else other
        for h, value in rows:
            self[h] = value

    def __ior__(self, other):
        self.update(other)
        return self

    def __or__(self, other):
        if not isinstance(other, Mapping):
            return NotImplemented
        result = self.copy()
        result.update(other)
        # update と行代入は受け取った行の参照を維持する。新しい表を返す | では
        # 右辺から追加された行も分離し、結果の表示加工が元表に戻らないようにする。
        return result.copy()

    def __ror__(self, other):
        if not isinstance(other, Mapping):
            return NotImplemented
        result = self.copy()
        result.clear()
        result.update(other)
        result.update(self)
        return result.copy()


def _odds_rows(ordered):
    """1枚分の馬番と単勝を、ほかの表との合成前に確定する。"""
    require(isinstance(ordered, Mapping) and len(ordered) <= 18, '出走集合の形式不正')
    keys = tuple(ordered)
    require(len(keys) == len(ordered) and all(type(h) is int and 1 <= h <= 18 for h in keys),
            '出走集合の馬番または頭数が不正')
    odds = {}
    for h, o in ordered.items():
        require(type(h) is int and h not in odds, '出走集合の馬番の型不正または重複')
        odds[h] = odds_value(o)
        stored = registered_value(ordered, h, o)
        require(stored is o or odds_value(stored) == odds[h], '登録単勝と項目一覧が不一致')
    require(tuple(odds) == keys, '単勝表と馬番列が不一致')
    return odds


def project(ordered, missing=()):
    """orderedは検証済みの固定人気順。missingは強化値だけの欠測を試す馬番。"""
    require(isinstance(ordered, Mapping), '出走集合の形式不正')
    # ChainMap を先に1枚の表として読むと、True や 1.0 のキーが馬番①に
    # 見えたり、別の更新によって無効な単勝が補われたりする。各層を先に
    # 読み、同じ馬番があれば十進数として同値の単勝だけを許す。
    odds = {}
    layers = checked_layers(ordered, (_BandPool,), normalize=lambda h, o: odds_value(o))
    for part in layers:
        for h, price in _odds_rows(part).items():
            require(h not in odds or odds[h] == price, f'馬番{h}の固定単勝が複数の表で不一致')
            odds[h] = price
    if len(layers) != 1 or layers[0] is not ordered:
        # 未登録キーに既定値を返す表が混ざると、結合後の読出し値が変わり得る。
        require(tuple(odds.items()) == tuple(_odds_rows(ordered).items()),
                '単勝表の結合前後で馬番順または単勝が不一致')
    require(list(odds) == sorted(odds,key=lambda h:(odds[h],h)), '未検証の人気順')
    # 通知列の読出し中に元の一覧が更新されても固定馬・人気・単勝は変えない。
    missing = frozenset(checked_horse_set(missing, odds, '欠測'))
    pop = {h:r for r,h in enumerate(odds,1)}
    frozen = tuple(odds.items())
    values = {h:None if h in missing else replace(score(pop[h], o), frozen=frozen, missing=missing)
              for h, o in frozen}
    groups = {b:_BandPool(b, frozen, values) for b in (*BANDS,'REF')}
    ranks = {b:_rank2(groups[b]) for b in BANDS}
    global_ranks = _rank2(values)
    ready = bool(odds) and None not in global_ranks.values()
    top = sorted(odds,key=lambda h:(global_ranks[h],pop[h]))[:6] if ready else None
    tied = None if not ready else (len(odds)>6 and
        any(global_ranks[h]==global_ranks[top[-1]] for h in odds if h not in top))
    rows = []
    for h,r in pop.items():
        rx = ranks.get(band(r),{}).get(h)
        rows.append(dict(horse_no=h,win_rank=r,status='READY' if rx is not None else 'UNAVAILABLE',
                         rank_x2=rx))
    return dict(groups=groups, rows=rows, ranks=ranks, pop=pop, global_ranks=global_ranks,
                top=top, boundary_tie=tied, count=sum(v is not None for v in values.values()),
                valid_counts={b:sum(x is not None for x in ranks[b].values()) for b in BANDS},
                reason='NO_RUNNERS' if not odds else None if ready else 'INCOMPLETE')


def summary(scores):
    require(type(CAPS) is dict and all(type(v) is int for v in CAPS.values())
            and CAPS == _FIXED_CAPS, '7項目の上限が第6.2.1版と不一致')
    require(type(scores) is dict and scores.keys() == _FIXED_CAPS.keys(), '採点キー不正')
    known = {k:v for k,v in scores.items() if v is not None}
    require(all(type(v) is int and 0 <= v <= _FIXED_CAPS[k] for k,v in known.items()), '採点の型または範囲不正')
    complete = len(known) == len(_FIXED_CAPS)
    return dict(score_status='complete' if complete else 'partial',
                total_score=sum(known.values()) if complete else None,
                observed_sum=sum(known.values()), observed_cap=sum(_FIXED_CAPS[k] for k in known))


def _check_frozen(frozen):
    """project が作る (馬番, 十進単勝) の人気順タプル。真偽値と整数の同一視を防ぐ。"""
    require(type(frozen) is tuple and len(frozen) <= 18, '固定入力の形式または頭数が不正')
    seen = set()
    previous = None
    for row in frozen:
        require(type(row) is tuple and len(row) == 2, '固定入力の馬行が不正')
        h, o = row
        require(type(h) is int and 1 <= h <= 18 and h not in seen and type(o) is D,
                '固定入力の馬番・単勝の型または重複が不正')
        current = (odds_value(o), h)
        require(previous is None or previous < current, '固定入力の単勝順または同値順不正')
        seen.add(h)
        previous = current


def _direct_odds(value):
    """単体用の M/O から、検算可能な128桁以内の有限十進単勝だけを復元する。"""
    median, prior = _coefficients(value.win_rank)
    require(0 < value.ratio <= F(median) and value.p == prior,
            '固定人気と強化値の元データが不一致')
    price = F(median) / value.ratio
    # 1倍以上・128桁以内なら、既約分数の分子は128桁以下、分母は10の127乗以下。
    require(price.numerator < 10**128 and price.denominator <= 10**127,
            '復元した単勝の桁数超過')
    with localcontext(_context(128)) as ctx:
        ctx.traps[Inexact] = True
        try:
            return D(price.numerator) / D(price.denominator)
        except Inexact as exc:
            raise ValueError('単勝を128桁以内の有限十進数に復元できません') from exc


def _registered_score(h, value):
    # Valueの等値判定には固定単勝や欠測が含まれない。登録行と一覧で両方を検査する。
    _check_value(value)
    _check_frozen(value.frozen)
    _check_missing(value.missing, value.frozen, {h})
    return value, value.frozen, value.missing


def _snapshot_values(values):
    """馬番の重複・欠落を辞書化の前に検査。project の固定情報は欠測時も残す。"""
    snapshot = _band_view(values)
    if snapshot is not values:
        return snapshot
    if type(values) is dict or isinstance(values, _BandPool):
        return values.copy()
    require(isinstance(values, Mapping) and len(values) <= 18, '強化値表の形式または頭数が不正')
    keys = tuple(values)
    require(len(keys) == len(values) and all(type(h) is int and 1 <= h <= 18 for h in keys)
            and len(keys) == len(set(keys)), '強化値表の馬番または頭数が不正')
    rows = {}
    for h, v in values.items():
        require(type(h) is int and h in keys and h not in rows, '強化値表の馬番不一致または重複')
        stored = registered_value(values, h, v)
        if stored is not v:
            require(_registered_score(h, stored) == _registered_score(h, v),
                    '登録強化値と項目一覧が不一致')
        rows[h] = v
    require(len(rows) == len(keys), '強化値表の馬番の欠落')
    return rows


def _verify_value(v, price, label):
    canonical = score(v.win_rank, price)
    require((v.ratio, v.p, v.c) == (canonical.ratio, canonical.p, canonical.c),
            f'{label}の強化値が固定単勝・基準率・係数と不一致')


def _verify_scores(known, prices):
    for h, v in known.items():
        _verify_value(v, prices[h], f'馬番{h}')


def _check_value(v):
    _require_fields(v)
    require(type(v.win_rank) is int and v.win_rank in _FIXED_TABLE
            and type(v.ratio) is F and type(v.p) is F and type(v.c) is D and v.c.is_finite()
            and type(v.frozen) is tuple and type(v.missing) is frozenset, '強化値の形式不正')


def _check_missing(missing, frozen, known):
    require(type(missing) is frozenset and all(type(h) is int for h in missing),
            '固定時の欠測馬番の型が不正')
    if missing:
        require(missing <= {h for h, _ in frozen} and missing.isdisjoint(known),
                '固定時の欠測馬に別の計算値を混入、または未知の欠測馬あり')


def _check_direct_order(known, prices, pool):
    """人気が飛び飛びの単体例でも、既知の馬同士で固定人気が成立するかを確認する。"""
    previous_rank, previous_price, previous_horse = 0, D(1), 0
    slots = []
    spare = set(range(1, 19)) - known.keys()
    for h in sorted(known, key=lambda h: known[h].win_rank):
        rank, price = known[h].win_rank, prices[h]
        require(previous_rank < rank and (previous_price, previous_horse) < (price, h),
                '固定人気が重複、または単勝順・同値時の馬番順と不一致')
        gap = rank - previous_rank - 1
        if gap:
            # 単勝が等しければ間の馬番だけ。128桁で隣り合う単勝なら、
            # 直前の馬より大きい馬番で同値、または直後より小さい馬番で同値。
            if price == previous_price:
                candidates = {k for k in spare if previous_horse < k < h}
            elif price == previous_price.next_plus(_context(128)):
                candidates = {k for k in spare if k > previous_horse or k < h}
            else:
                candidates = spare
            slots.extend([candidates] * gap)
        previous_rank, previous_price, previous_horse = rank, price, h
    # 最大単勝の最終既知馬より小さい番号の欠測馬は、前の空き人気にしか入れない。
    required = ({k for k in pool if k not in known and k < previous_horse}
                if previous_price == D('9' * 128) else set())
    if not required and all(options is spare for options in slots):
        return
    slots.extend([spare - required] * (len(spare) - len(slots)))
    # 馬番を複数の空き人気に使い回さずに配置できるか、最大18頭の二部マッチングで確認。
    assigned = {}

    def place(index, seen):
        for k in slots[index]:
            if k in seen:
                continue
            seen.add(k)
            if k not in assigned or place(assigned[k], seen):
                assigned[k] = index
                return True
        return False

    for index in sorted(range(len(slots)), key=lambda t: len(slots[t])):
        require(place(index, set()), '固定単勝と人気順に必要な馬番が不足')


def _checked_values(pool, *, ranking=False):
    """凍結済みの馬行は1帯全頭、単独の順位計算では全出走馬も許す。"""
    require(isinstance(pool, (dict, _BandPool)) and len(pool) <= (18 if ranking else 6) and
            all(type(h) is int and 1 <= h <= 18 for h in pool), '比較対象の馬番または頭数が不正')
    known = {h:v for h,v in pool.items() if v is not None}
    for v in known.values():
        _check_value(v)
    whole = False
    if isinstance(pool, _BandPool):
        label, frozen = getattr(pool, 'label', None), getattr(pool, 'frozen', None)
        require(not pool or frozen, '固定入力の欠落')
        require(getattr(pool, '_consistent', False), '帯の結合・更新時の馬番、固定入力または欠測が不正')
        whole = ranking and type(frozen) is tuple and len(frozen) > 6 and len(pool) == len(frozen)
    elif ranking and not any(v.frozen for v in known.values()):
        # score() 単体の比較実験では帯をまたぐ任意の組合せを維持する。
        # 凍結表がない場合も、既知値ごとに単勝を復元してから順位を作る。
        require(not any(v.missing for v in known.values()), '単体値に出走集合のない欠測情報あり')
        prices = {h: _direct_odds(v) for h, v in known.items()}
        _check_direct_order(known, prices, pool)
        _verify_scores(known, prices)
        return
    elif known:
        first = next(iter(known.values()))
        label, frozen = band(first.win_rank), first.frozen
        require(not ranking or frozen, '凍結済みの値と単体用の値が混在')
        whole = ranking and len(pool) == len(frozen)
    else:
        # 通常の辞書に全頭欠測だけが残ると、REFや一部の馬の削除を検出できない。
        # 実在する全頭欠測の帯は project の groups またはその copy() を渡す。
        require(not pool, '全頭欠測の所属・母数が不明。projectの該当帯を使用してください')
        return
    _check_frozen(frozen)
    require(whole or label in BANDS, '比較対象外の帯')
    if isinstance(pool, _BandPool):
        require(pool._members_checked() == pool.keys(), '結合前後に固定馬番が欠落')
        _check_missing(getattr(pool, 'missing', None), frozen, known)
    for v in known.values():
        if v.frozen is not frozen:
            _check_frozen(v.frozen)
        require((whole or band(v.win_rank) == label) and v.frozen == frozen,
                '別帯・参考馬・異なる固定入力が混在')
        if v.missing:
            _check_missing(v.missing, frozen, known)
    if frozen:
        expected = {h:r for r, (h, _) in enumerate(frozen, 1) if whole or band(r) == label}
        require(pool.keys() == expected.keys() and
                all(expected[h] == v.win_rank for h,v in known.items()),
                '固定帯の全馬番または人気と不一致')
        prices = {h: frozen[r-1][1] for h, r in expected.items()}
    else:
        # score() のみで組んだ単体例でも、帯先頭から連続する人気を用いる。
        require(len(known) == len(pool), '欠測馬の所属が不明。projectの該当帯を使用してください')
        ranks = [v.win_rank for v in known.values()]
        first = {'A':1, 'B':7, 'D':13}[label]
        require(len(pool) <= (4 if label == 'D' else 6) and
                len(ranks) == len(set(ranks)) and all(r < first + len(pool) for r in ranks),
                '固定人気に重複・欠落あり')
        prices = {h: _direct_odds(v) for h, v in known.items()}
        _check_direct_order(known, prices, pool)
    # どちらの経路でも、比較対象外の馬も含めて全既知値を確認する。
    _verify_scores(known, prices)


def check_pool(pool):
    """帯内順位の母数は固定時の1帯全頭。適格馬、取消後の馬だけには縮めない。"""
    require(isinstance(pool, (dict, MappingProxyType, ChainMap)), '比較対象の形式不正')
    _checked_values(_snapshot_values(pool))


def rank2(values):
    """凍結した1帯全頭または全出走馬の順位の2倍。単体用の score() も受け付ける。"""
    require(isinstance(values, Mapping), '順位計算には馬番別の強化値を指定')
    values = _snapshot_values(values)
    _checked_values(values, ranking=True)
    return _rank2(values)


def compare(pool, order, marks, q, tier_ok=True, enabled=True):
    """一つの帯の全馬と、その役割の適格馬の基礎順を分けて受け取る。"""
    require(isinstance(pool, (dict, MappingProxyType, ChainMap)), '比較対象の形式不正')
    pool = _snapshot_values(pool)
    _checked_values(pool)
    require(type(marks) in (list, tuple), '点数は基礎順位に対応するリストかタプルで指定')
    marks = list(marks)
    require(type(order) is list and all(type(h) is int and 1<=h<=18 for h in order)
            and len(order)==len(marks)==len(set(order)) and set(order)<=set(pool),
            '基礎順位または点数の対応不正')
    require(type(enabled) is bool and type(tier_ok) is bool, '判定フラグ不正')
    require(all(s is None or (type(s) is int and 0<=s<=86) for s in marks), '素点不正')
    if None not in marks:
        require(sorted(marks,reverse=True)==marks, '合計点の降順不一致')
    selected = order.copy()
    i = j = None
    points = ()
    if not enabled:
        require(q is None, '停止時の役割枠はnull')
        decision = 'SELECTION_DISABLED'
    else:
        require(type(q) is int and 0<=q<=len(pool), '役割枠不正')
        if q==0 or len(order)<=q:
            decision = 'NO_BOUNDARY'
        else:
            i,j = order[q-1:q+1]
            if not tier_ok:
                decision = 'TIER_MISMATCH'
            elif None in marks:
                decision = 'EVIDENCE_BASIS'
            else:
                n, ranks = len(pool), _rank2(pool)
                if n < 2 or None in ranks.values():
                    decision = 'YELLOW_UNAVAILABLE'
                else:
                    points = tuple(18*(n-1)*marks[t]+86*(2*n-ranks[order[t]]) for t in (q-1,q))
                    decision = 'SWAP' if points[1]>points[0] else 'KEEP'
                    if decision=='SWAP':
                        selected[q-1:q+1] = [j,i]
    return dict(incumbent=i,challenger=j,decision=decision),selected,points
