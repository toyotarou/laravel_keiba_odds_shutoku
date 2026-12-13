"""馬眼力 6.2.1 修正版48。7項目版の通常・復旧設定を検査し、新規フォルダに一括出力する。"""
from __future__ import annotations

import argparse
import json
import re
import tempfile
from copy import deepcopy
from decimal import Decimal, InvalidOperation
from functools import lru_cache
from itertools import permutations, product
from pathlib import Path
from urllib.parse import unquote, urljoin

SCORES = {"H1", "H2", "H3", "H4", "H5", "V2", "V5"}
BANDS = {"A", "B", "D"}
IDS = "evidence_rank_evidence_ids"
PREVIOUS = {"BAND_QUOTA", "NO_EVIDENCE", "UNVERIFIED", "SELECTION_DISABLED"}
REFERENCE = "REFERENCE_ONLY"
FILES = ("output_schema.json", "recovery_schema.json")
MARK = "Baganriki 6.2.1 REF"
BASE = "baganriki-v041-r12-2-w2-score7-yellow-v2"
VERSION_KEYS = ("schema_version", "prompt_version")
MODES = ("FIRM", "MIXED", "VOLATILE")
FORMAL_MODES = MODES + ("UNKNOWN",)
MODE_STATES = ("CONFIRMED", "PROVISIONAL", "UNRESOLVED")
ROLE_CAPS = range(1, 8)
ROLES = ("1st", "2nd")
NORMAL_STATES = tuple(product((True, False), ROLES))
# 文字列自体の値は推測しない。帯をキーにした4欄は枠と同じく A/B/D が必須。
BAND_MAPS = frozenset(("band_ranks", "evidence_band_ranks", "selection_ranks", "yellow_reviews"))
NORMAL_TYPES = {"mode": "string", "mode_status": "string", "snapshot_hash": "string",
                "horses": "array", **dict.fromkeys(BAND_MAPS, "object")}
QUOTA_FIELDS = ("quota", "role_quota")
STOP_FIELDS = {"quota": None, "role_quota": None, "role_cap": 0, "allocation_mode": None}
ARRAY_ITEMS = {"public_candidates": "integer", "shortfalls": "object", "validation_issues": "object"}
ARRAY_FIELDS = tuple(ARRAY_ITEMS)
# 停止時に必ず空になる配列。診断欄は停止中も0件以上。
STOP_EMPTY = ("public_candidates", "shortfalls")
BRANCH_ISSUES = object()
R24 = (BASE, BASE + "-20261201-r24")
V62 = (BASE + "-bands62", BASE + "-bands62-20261213")
V621 = (BASE + "-bands621", BASE + "-bands621-20261213")
# 通常の1st・2nd本文に共通の最上位必須項目。復旧用・試験の部分定義とは分離する。
NORMAL_KEYS = (
    "schema_version,prompt_version,ai_role,race_id,snapshot_hash,selection_enabled,mode,"
    "mode_status,allocation_mode,mode_policy_id,target_count,role_cap,quota,role_quota,"
    "learning_stage,horses,band_ranks,evidence_band_ranks,selection_ranks,yellow_reviews,"
    "public_candidates,shortfalls,validation_issues"
).split(",")
DRAFT7 = "http://json-schema.org/draft-07/schema"
DIALECTS = {
    DRAFT7,
    "https://json-schema.org/draft/2019-09/schema",
    "https://json-schema.org/draft/2020-12/schema",
}


def need(ok, message):
    if not ok:
        raise ValueError(message)


def unique(pairs):
    result = {}
    for k, v in pairs:
        need(k not in result, f"JSONキー重複 {k!r}")
        result[k] = v
    return result


def load(path):
    def finite(value):
        try:
            x = Decimal(value)
        except InvalidOperation as exc:
            raise ValueError("十進数として保持できません") from exc
        need(x.is_finite(), "非有限値")
        return x
    return json.loads(path.read_text(encoding="utf-8-sig"), object_pairs_hook=unique,
                      parse_constant=finite, parse_float=finite)


def render(value, level=0, *, compact=None):
    """JSONの小数・指数表記を二進浮動小数に変換せずに出力する。"""
    if compact is not None and value is compact:
        # 自動追加した厳密規則だけはインデントを省く。原本の小数は従来のまま。
        return json.dumps(value, ensure_ascii=False, separators=(",", ":"), allow_nan=False)
    if isinstance(value, Decimal):
        need(value.is_finite(), "非有限値")
        return str(value)
    if isinstance(value, dict) and value:
        left, right = "{", "}"
        rows = [json.dumps(k, ensure_ascii=False) + ": " + render(v, level + 1, compact=compact)
                for k, v in value.items()]
    elif isinstance(value, list) and value:
        left, right = "[", "]"
        rows = [render(v, level + 1, compact=compact) for v in value]
    else:
        return json.dumps(value, ensure_ascii=False, allow_nan=False)
    space = "\n" + "  " * level
    return left + space + "  " + ("," + space + "  ").join(rows) + space + right


def same_json(a, b):
    """JSON の真偽値と数は別種。1 と 1.0 のように同値の数は等しい。"""
    if isinstance(a, bool) or isinstance(b, bool):
        return a is b
    if isinstance(a, dict):
        return isinstance(b, dict) and a.keys() == b.keys() and all(
            same_json(v, b[k]) for k, v in a.items())
    if isinstance(a, list):
        return isinstance(b, list) and len(a) == len(b) and all(map(same_json, a, b))
    return a == b


def pointer(path):
    return "#" + "".join("/" + str(k).replace("~", "~0").replace("/", "~1") for k in path)


def schema_children(node, dialect=""):
    """3規格のサブスキーマだけを辿る。examples・const・プロパティ名はデータ。"""
    for key in ("properties", "patternProperties", "definitions", "$defs",
                "dependencies", "dependentSchemas"):
        table = node.get(key)
        if isinstance(table, dict):
            for name, child in table.items():
                if isinstance(child, (dict, bool)):
                    yield (key, name), child
    for key in ("allOf", "oneOf", "anyOf", "prefixItems", "items"):
        # 規格が分からない部分定義の検査だけは従来どおり全位置を確認する。
        if key == "prefixItems" and dialect and "2020-12" not in dialect:
            continue
        children = node.get(key)
        if isinstance(children, list):
            for index, child in enumerate(children):
                yield (key, str(index)), child
    for key in ("if", "then", "else", "not", "propertyNames", "additionalProperties",
                "unevaluatedProperties", "items", "additionalItems", "unevaluatedItems",
                "contains", "contentSchema"):
        if key == "additionalItems" and "2020-12" in dialect:
            continue
        child = node.get(key)
        if isinstance(child, (dict, bool)):
            yield (key,), child


def _scoped_schemas(node, path=(), base="", dialect=""):
    """宣言された規格を子に引き継ぎ、その位置で有効な $id と基準URIを返す。"""
    if not isinstance(node, dict):
        return
    declared = node.get("$schema", dialect)
    need(isinstance(declared, str), f"{pointer(path)} の $schema が不正です")
    dialect = declared.removesuffix("#")
    ident = node.get("$id", "")
    need(isinstance(ident, str) and not any(c.isspace() for c in ident),
         f"{pointer(path)} の $id が不正です")
    # Draft 7 の参照オブジェクトでは、同じ階層の $id を参照の基準や
    # 新しいリソースとして使わない。2019-09 以降は併記した $id も有効。
    if dialect == DRAFT7 and "$ref" in node:
        ident = ""
    resource = ident.partition("#")[0]
    if resource:
        base = urljoin(base, resource)
    yield path, node, base, ident
    for suffix, child in schema_children(node, dialect):
        yield from _scoped_schemas(child, path + suffix, base, dialect)


def walk_schema(node, path=(), base=""):
    for here, child, uri, _ in _scoped_schemas(node, path, base):
        yield here, child, uri


def check_copyable(node, ref):
    # 元の共有定義は残る。別の $id やアンカーをその下から持ち込まない。
    for path, child, _ in walk_schema(node):
        for key in ("$id", "$anchor", "$dynamicAnchor", "$recursiveAnchor"):
            need(key not in child,
                 f"{ref}{pointer(path)[1:]} の {key} は複製できません。共有定義を確認してください")


REF_KEYS = ("$ref", "$dynamicRef", "$recursiveRef")
# 検証結果を変えない注釈に限る。$id や追加の検証キーワードは除外しない。
NOTES = frozenset({"title", "description", "$comment", "default", "examples",
                   "deprecated", "readOnly", "writeOnly"})


def validation_fields(rule):
    """直下の注釈だけを除く。const、enum、properties 等のデータ内部は変更しない。"""
    return {key: value for key, value in rule.items() if key not in NOTES}


def reference_index(doc, *, array_dialects=None):
    """同一文書のリソース、名前付きの位置、参照元を収集。外部取得はしない。"""
    resources, anchors, refs = {}, {}, []
    dialects, unnamed = {}, set()
    for path, node, base, ident in _scoped_schemas(doc):
        parent = path[:-1] if path[:-1] in dialects else path[:-2]
        outer = dialects.get(parent, "")
        dialect = dialects[path] = node.get("$schema", outer).removesuffix("#")
        # 固定の配列を照合する際、旧規格での prefixItems や minContains を有効にしない。
        if array_dialects is not None and ("prefixItems" in node or "contains" in node):
            array_dialects["array", id(node)] = dialect
        if array_dialects is not None and any(
                key in node for key in ("dependencies", "dependentRequired", "dependentSchemas")):
            # 通常と復旧が別規格でも各原本で有効な依存関係だけを使う。
            array_dialects["object", id(node)] = dialect
        if path:
            # 他規格用のキーワード内では、入れ子の名前もこの規格のアンカーにならない。
            key = path[len(parent)]
            if (parent in unnamed or (outer == DRAFT7 and key in {
                    "$defs", "dependentSchemas", "contentSchema", "unevaluatedItems", "unevaluatedProperties"})
                    or (outer != DRAFT7 and key == "dependencies")):
                unnamed.add(path)
        name, _, fragment = ident.partition("#")
        if not path or (name and not fragment):
            if base in resources:
                raise ValueError(f"{pointer(path)} の $id が重複しています {base!r}（{pointer(resources[base])}）")
            resources[base] = path
        # 対応する規格は宣言位置で決まる。非対応の語は名前の重複判定にも含めない。
        declarations = [("$id", fragment)] if dialect == DRAFT7 else [("$anchor", node.get("$anchor"))]
        if "2020-12" in dialect:
            declarations.append(("$dynamicAnchor", node.get("$dynamicAnchor")))
        for flag, anchor in declarations:
            if not anchor or path in unnamed:
                continue
            need(isinstance(anchor, str) and (base, anchor) not in anchors,
                 f"{pointer(path)} の {flag} が無効または重複しています {anchor!r}")
            anchors[base, anchor] = path
        for key in REF_KEYS:
            if key in node:
                ref = node[key]
                need(isinstance(ref, str), f"{pointer(path)} の {key} は文字列が必要です")
                refs.append((path, key, base, ref))
    return resources, anchors, refs


def target_path(resources, anchors, base, ref):
    resource, _, fragment = ref.partition("#")
    # URNを起点とするフラグメント参照でも、そのURNを失わない。
    uri = urljoin(base, resource) if resource else base
    if uri not in resources:
        return None   # 他の文書への参照は展開しない
    start = resources[uri]
    fragment = unquote(fragment, errors="strict")
    if not fragment:
        return start
    if not fragment.startswith("/"):
        return anchors.get((uri, fragment))
    need(not re.search(r"~(?![01])", fragment), f"参照先のエスケープが不正です {ref!r}")
    return start + tuple(token.replace("~1", "/").replace("~0", "~")
                         for token in fragment[1:].split("/"))


def at_path(doc, path):
    for key in path:
        if isinstance(doc, list):
            need(key.isascii() and key.isdecimal() and str(int(key)) == key and int(key) < len(doc),
                 f"参照先の配列添字が不正です {pointer(path)}")
            doc = doc[int(key)]
        else:
            need(isinstance(doc, dict) and key in doc, f"参照先がありません {pointer(path)}")
            doc = doc[key]
    return doc


def alternate_refs(doc):
    """検査器が条件直下の $id を参照の基準にしない場合の影響も検査する。"""
    scopes = {path: (base, ident) for path, _, base, ident in _scoped_schemas(doc)}

    def visit(path, node, base, dialect=""):
        dialect = node.get("$schema", dialect).removesuffix("#")
        canonical = scopes[path][0]
        if base != canonical:
            for key in REF_KEYS:
                if key in node:
                    yield path, key, base, node[key]
        for suffix, child in schema_children(node, dialect):
            if not isinstance(child, dict):
                continue
            here = path + suffix
            child_uri, ident = scopes[here]
            if suffix in (("if",), ("not",), ("contains",)):
                # 条件の内部の allOf や properties にある参照にも基準を引き継ぐ。
                child_uri = base
            elif base != canonical and suffix[0] not in ("$defs", "definitions"):
                # 未使用の定義そのものは評価せず、通常の参照先の照合に任せる。
                resource = ident.partition("#")[0]
                child_uri = urljoin(base, resource) if resource else base
            yield from visit(here, child, child_uri, dialect)

    yield from visit((), doc, scopes[()][0])


def check_schema_input(doc):
    """--strict 用の事前検査。実データ、注釈、const 等はスキーマとして辿らない。"""
    resources, anchors, refs = reference_index(doc)
    types = {"integer", "number", "string", "array", "object", "null", "boolean"}
    sizes = {"minItems", "maxItems", "minLength", "maxLength", "minProperties", "maxProperties"}
    numbers = {"multipleOf", "minimum", "maximum", "exclusiveMinimum", "exclusiveMaximum"}
    single = {"not", "if", "then", "else", "propertyNames", "additionalProperties", "contains", "items"}
    lists = {"oneOf", "anyOf", "allOf"}
    dialects = {}
    edges = {}
    # {} や true でも、例示・定数・定義の一覧自体は検査済みのスキーマではない。
    # 子のスキーマ位置を記録する。真偽スキーマは _scoped_schemas の訪問対象外。
    positions = {()}

    def names(seq):
        return isinstance(seq, list) and all(isinstance(x, str) for x in seq) and len(seq) == len(set(seq))

    def valid(rule):
        return isinstance(rule, (bool, dict))

    def regex(pattern):
        if not isinstance(pattern, str):
            return False
        try:
            re.compile(pattern)
        except (re.error, OverflowError, ValueError):
            return False
        return True

    def uri_text(text):
        # urljoin が空白制御文字を落とす場合や unquote が壊れた % を残す場合も停止。
        return (isinstance(text, str) and text.count("#") <= 1
                and not re.search(r"[\s\x00-\x1f\x7f]|%(?![0-9A-Fa-f]{2})", text))

    for path, node, _, _ in _scoped_schemas(doc):
        parent = path[:-1] if path[:-1] in dialects else path[:-2]
        dialect = node.get("$schema", dialects.get(parent, "")).removesuffix("#")
        dialects[path] = dialect
        need(dialect in DIALECTS, f"{pointer(path)} の未登録の $schema {dialect!r}")
        modern = dialect != DRAFT7
        latest = "2020-12" in dialect
        for key, value in node.items():
            ok = True
            if key == "type":
                seq = value if isinstance(value, list) else [value]
                ok = bool(seq) and names(seq) and set(seq) <= types
            elif key == "required":
                ok = names(value)
            elif key == "enum":
                ok = isinstance(value, list)
            elif key in sizes or (modern and key in ("minContains", "maxContains")):
                ok = (type(value) in (int, float, Decimal) and Decimal(value).is_finite()
                      and 0 <= value == Decimal(value).to_integral_value())
            elif key in numbers:
                ok = (type(value) in (int, float, Decimal) and Decimal(value).is_finite()
                      and (key != "multipleOf" or value > 0))
            elif key == "uniqueItems":
                ok = type(value) is bool
            elif key == "$id":
                ok = uri_text(value) and (not modern or "#" not in value.removesuffix("#"))
            elif key in REF_KEYS:
                ok = uri_text(value)
            elif (modern and key == "$anchor") or (latest and key in ("$dynamicAnchor", "$recursiveAnchor")):
                form = r"[A-Za-z_][-A-Za-z0-9._]*" if latest else r"[A-Za-z][-A-Za-z0-9.:_]*"
                ok = isinstance(value, str) and re.fullmatch(form, value) is not None
            elif modern and key == "$vocabulary":
                ok = isinstance(value, dict) and all(type(v) is bool for v in value.values())
            elif key in ("readOnly", "writeOnly") or (modern and key in ("deprecated", "$recursiveAnchor")):
                ok = type(value) is bool
            elif key in ("title", "description", "$comment", "format", "contentEncoding", "contentMediaType"):
                ok = isinstance(value, str)
            elif key == "examples":
                ok = isinstance(value, list)
            elif key in {"properties", "patternProperties", "definitions"} or (
                    modern and key in {"$defs", "dependentSchemas"}):
                ok = isinstance(value, dict) and all(valid(v) for v in value.values())
                if ok and key == "patternProperties":
                    ok = all(regex(pattern) for pattern in value)
            elif key == "dependencies" or (modern and key == "dependentRequired"):
                ok = isinstance(value, dict) and all(names(v) or (key == "dependencies" and valid(v))
                                                     for v in value.values())
            elif key in lists or (latest and key == "prefixItems") or (
                    key == "items" and not latest and isinstance(value, list)):
                ok = isinstance(value, list) and bool(value) and all(valid(v) for v in value)
            elif key in single or (modern and key in {"unevaluatedItems", "unevaluatedProperties", "contentSchema"}) or (
                    not latest and key == "additionalItems"):
                ok = valid(value)
            elif key == "pattern":
                ok = regex(value)
            if not ok:
                raise ValueError(f"{pointer(path + (key,))} のスキーマ定義が不正です")
        # インスタンスを一段も降りない参照の循環と、子要素への正当な再帰を区別する。
        for suffix, child in schema_children(node, dialect):
            positions.add(path + suffix)
            if not isinstance(child, dict) or (not modern and "$ref" in node):
                continue
            op = suffix[0]
            if (op in lists or op in ("not", "if")
                    or (op == "then" and "if" in node and node["if"] is not False)
                    or (op == "else" and "if" in node and node["if"] not in (True, {}))
                    or op == ("dependentSchemas" if modern else "dependencies")):
                edges.setdefault(path, []).append(path + suffix)

    for src, key, base, ref in refs:
        dialect = dialects[src]
        if key == "$dynamicRef" and "2020-12" not in dialect:
            continue
        if key == "$recursiveRef" and "2019-09" not in dialect:
            continue
        resource = ref.partition("#")[0]
        if resource and urljoin(base, resource) not in resources:
            continue  # 外部スキーマは取得しない。従来の編集対象ごとの検査を維持。
        label = f"{pointer(src)} の {key} {ref!r}"
        dest = target_path(resources, anchors, base, ref)
        need(dest is not None, f"{label} の参照先がありません")
        value = at_path(doc, dest)
        need(valid(value) and dest in positions, f"{label} の参照先は検査対象のスキーマではありません")
        edges.setdefault(src, []).append(dest)

    done, active = set(), set()
    def visit(path):
        if path in done:
            return
        need(path not in active, f"{pointer(path)} の $ref が同じ値を循環参照しています")
        active.add(path)
        for dest in edges.get(path, ()):
            visit(dest)
        active.remove(path)
        done.add(path)
    for path in edges:
        visit(path)


def check_other_uses(before, after, recovery, *, strict=False):
    """変更後も残る参照から、用途外の検査条件が変わらないことを確かめる。"""
    old_resources, old_anchors, _ = reference_index(before)
    links = {} if strict else None
    resources, anchors, refs = reference_index(after, array_dialects=links)
    need((resources, anchors) == (old_resources, old_anchors),
         "定義の識別子またはアンカーの位置が変わります。共有範囲を確認してください")
    # 通常の参照先と条件式内の代替参照先の両方を照合する。
    alternative = list(alternate_refs(after))
    checked = set()
    for src, key, base, ref in refs + alternative:
        dest = target_path(resources, anchors, base, ref)
        if dest is None or dest in checked:
            continue
        label = f"別用途の {key} {pointer(src)} → {pointer(dest)}（{ref!r}）"
        try:
            old, new = at_path(before, dest), at_path(after, dest)
        except ValueError as exc:
            raise ValueError(f"{label} を照合できません。{exc}") from exc
        need(same_json(old, new), f"{label} の制約が変わります。参照先を用途別に分けてください")
        checked.add(dest)
    if strict:
        # 規格ごとに参照の兄弟を扱い分ける。生成する規則には外部参照を追加しない。
        for path, key, base, ref in refs:
            if key != "$ref":
                continue
            dest = target_path(resources, anchors, base, ref)
            if dest is None:
                continue
            rule = at_path(after, path)
            scope = at_path(after, resources[base])
            draft = scope.get("$schema", after["$schema"]).removesuffix("#")
            links[id(rule)] = at_path(after, dest), draft
    states = check_top_level_count(after, resources, anchors, refs, recovery, strict_refs=links)
    return links, states


def ready_branches(waiting, required):
    """既知の必須欄だけで成立する then を一度ずつ返す。ELIGIBLE 等の値は仮定しない。"""
    ready, deferred = [], []
    for predicate, scope, location, branch in waiting:
        if applies_to_target(predicate, scope, required, False, location):
            ready.append(branch)
        else:
            deferred.append((predicate, scope, location, branch))
    waiting[:] = deferred
    return ready


def scalar_test(actual, key, value):
    """値が確定した枠、版、役割などに対する単純な条件。数と真偽は区別する。"""
    if key == "const":
        return same_json(actual, value)
    if key == "enum":
        return any(same_json(actual, option) for option in value)
    if key in ("minimum", "maximum", "exclusiveMinimum", "exclusiveMaximum", "multipleOf"):
        if type(actual) not in (int, Decimal, float):
            return True
        if type(actual) is float:
            actual = Decimal(str(actual))
        if type(value) is float:
            value = Decimal(str(value))
        if key == "minimum":
            return actual >= value
        if key == "maximum":
            return actual <= value
        if key == "exclusiveMinimum":
            return actual > value
        if key == "exclusiveMaximum":
            return actual < value
        if type(actual) is Decimal and abs(actual.adjusted()) >= 128:
            return None
        if ((type(value) is int and value > 0) or
                (type(value) is Decimal and value.is_finite() and value > 0 and abs(value.adjusted()) < 128)):
            a, b = actual.as_integer_ratio()
            numerator, denominator = value.as_integer_ratio()
            return (a * denominator) % (b * numerator) == 0
        return None
    if key in ("minLength", "maxLength", "pattern"):
        if not isinstance(actual, str):
            return True
        if key == "pattern":
            return re.search(value, actual) is not None
        return len(actual) >= value if key == "minLength" else len(actual) <= value
    # 型指定を伴わないオブジェクト制約は、停止時の null には適用されない。
    if key in ("properties", "patternProperties", "additionalProperties", "propertyNames",
               "minProperties", "maxProperties", "required", "dependencies", "dependentRequired",
               "dependentSchemas", "unevaluatedProperties", "items", "minItems", "maxItems",
               "uniqueItems", "contains", "minContains", "maxContains", "prefixItems"):
        return True
    return None


def definition_path(ref):
    """同一リソースの定義への参照だけを扱う。URI→JSON Pointer の順で各1回復号。"""
    if not isinstance(ref, str) or not ref.startswith("#"):
        return None
    if ref.count("#") != 1 or re.search(r"%(?![0-9A-Fa-f]{2})", ref):
        return None
    decoded = unquote(ref, errors="strict")
    if not decoded.startswith(("#/$defs/", "#/definitions/")) or re.search(r"~(?![01])", decoded):
        return None
    return tuple(k.replace("~1", "/").replace("~0", "~") for k in decoded[2:].split("/"))


def common_parts(rule, scope, dialect, seen=()):
    """判定の根拠に使える制約だけを集める。条件付きの枝は保証に使わない。"""
    if not isinstance(rule, dict) or id(rule) in seen:
        return
    seen += (id(rule),)
    draft7 = dialect.removesuffix("#") == DRAFT7
    here = scope if draft7 and "$ref" in rule else scope_of(scope, rule)
    if "$ref" in rule:
        path = definition_path(rule["$ref"])
        if path is not None:
            dest = here
            for key in path:
                dest = at_path(dest, (key,))
                if isinstance(dest, dict) and "$id" in dest:
                    break  # 参照先が別リソースの場合は推定しない
            else:
                yield from common_parts(dest, here, dialect, seen)
        if draft7:
            return
    yield rule, here
    for child in rule.get("allOf", ()):
        yield from common_parts(child, here, dialect, seen)


def member_parts(parts, name, dialect):
    """同じ欄にかかる properties と patternProperties の制約は全て同時に成立する。"""
    for part, here in parts:
        if name in part.get("properties", {}):
            yield from common_parts(part["properties"][name], here, dialect)
        for pattern, rule in part.get("patternProperties", {}).items():
            if re.search(pattern, name):
                yield from common_parts(rule, here, dialect)


def universal_items(parts, dialect):
    """全要素に適用される items だけを使う。先頭例外やタプルの条件は広げない。"""
    result = []
    for rule, here in parts:
        if "2020-12" in dialect and rule.get("prefixItems"):
            continue
        if isinstance(rule.get("items"), dict):
            result.extend(common_parts(rule["items"], here, dialect))
    return tuple(result)


def implied_member(rule, scope, facts):
    """判定側の1項目を全て展開し、各条件が共通定義から言える場合だけ承認する。"""
    def covered(key, wanted, actual):
        if key == "type":
            def names(value):
                return set(value if isinstance(value, list) else (value,))
            return names(actual) <= names(wanted)
        if key in ("minLength", "minItems", "minProperties"):
            return actual >= wanted
        if key in ("maxLength", "maxItems", "maxProperties"):
            return actual <= wanted
        if key == "enum":
            return all(any(same_json(x, y) for y in wanted) for x in actual)
        return key in ("pattern", "const") and same_json(actual, wanted)

    try:
        # common_parts は未解決の制約を保証に使わず読み飛ばすため、判定側では
        # 使用しない。参照先や allOf の一部でも不明なら個別条件として維持する。
        for part, _ in predicate_parts(rule, scope, "根拠要素の判定", guaranteed=facts):
            if part is True:
                continue
            if not isinstance(part, dict):
                return False
            for key, expected in part.items():
                if not any(key in common and covered(key, expected, common[key])
                           for common, _ in facts):
                    return False
    except ValueError:
        return False
    return True


def implied_item(key, value, parts, dialect, *, scope=None, context=None):
    """共通定義で保証された要素条件のみを認める。任意欄や特定値を必須と仮定しない。"""
    if key == "required":
        required = {k for part, _ in parts for k in part.get("required", ())}
        return True if set(value) <= required else None
    if key == "additionalProperties" and context is not None:
        if value is True or value == {}:
            return True
        # additionalProperties は同じ層の properties / patternProperties に限って
        # 名前を除外する。共通定義で許した名前が判定側でも全て許される場合のみ。
        if value is False:
            names = context.get("properties", {}).keys()
            patterns = context.get("patternProperties", {}).keys()
            if any(fact.get(key) is False and fact.get("properties", {}).keys() <= names
                   and fact.get("patternProperties", {}).keys() <= patterns for fact, _ in parts):
                return True
        return None
    if key == "properties":
        for member, rule in value.items():
            if rule is True:
                continue
            if not isinstance(rule, dict):
                return None
            facts = tuple(member_parts(parts, member, dialect))
            if scope is not None:
                if not implied_member(rule, scope, facts):
                    return None
                continue
            for k, v in validation_fields(rule).items():
                if k not in {"type", "minLength", "maxLength", "pattern", "enum", "const"}:
                    return None
                if not any(k in part and same_json(part[k], v) for part, _ in facts):
                    return None
        return True
    return None


def common_choices(parts, kind, lo, hi, dialect):
    """共通の列挙と定数の共通部分。条件分岐で初めて指定された値は候補に使わない。"""
    if kind not in ("string", "integer"):
        return None
    def candidates(branch, scope):
        # 同一文書内の参照や allOf から、枝に入るための必要条件を1つ得る。
        # 条件付きの枝や未解決の参照の値は推測しない。Draft 7 は参照の兄弟を無視。
        for layer, _ in common_parts(branch, scope, dialect):
            if "const" in layer:
                return [layer["const"]]
            if isinstance(layer.get("enum"), list):
                return layer["enum"]
        return None

    choices = None
    for part, scope in parts:
        groups = [[part["const"]]] if "const" in part else []
        if isinstance(part.get("enum"), list):
            groups.append(part["enum"])
        # 列挙が const や enum の選択として書かれた場合も候補を拾う。
        # 一つでも候補不明の枝があれば、この選択からは決めない。
        for key in ("oneOf", "anyOf"):
            if key not in part:
                continue
            union = []
            for branch in part[key]:
                options = candidates(branch, scope)
                if options is None:
                    break
                union.extend(options)
            else:
                groups.append(union)
        for group in groups:
            values = set()
            for item in group:
                if kind == "string":
                    if not isinstance(item, str):
                        continue
                    size = len(item)
                else:
                    # 真偽値と整数を区別する。JSONの1.0は1と等価。巨大な指数は展開しない。
                    if type(item) is Decimal:
                        if not item.is_finite() or item != item.to_integral_value():
                            continue
                        if item.adjusted() >= 128:
                            return None
                        item = int(item)
                    elif type(item) is float and item.is_integer():
                        item = int(item)
                    if type(item) is not int:
                        continue
                    size = item
                if (lo is None or lo <= size) and (hi is None or size <= hi):
                    values.add(item)
            choices = values if choices is None else choices & values
    return choices


def value_bounds(parts, kind, field):
    """仕様の範囲と無条件に適用される上下限を重ねる。"""
    if kind == "string":
        low, high = "minLength", "maxLength"
        lo, hi = (1 if field in ("mode", "mode_status") else 0), None
        if field == "snapshot_hash":
            # 通常回答のハッシュは64桁固定。特定の値や接頭辞までは推定しない。
            lo = hi = 64
    elif kind == "array":
        low, high = "minItems", "maxItems"
        lo, hi = (1, 18) if field == "horses" else (0, None)
        if isinstance(field, tuple) and field[0] in BAND_MAPS:
            hi = 4 if field[1] == "D" else 6
    elif kind == "integer":
        low, high = "minimum", "maximum"
        lo = hi = None
        if isinstance(field, tuple) and field[0] in QUOTA_FIELDS:
            lo, hi = 0, 4 if field[1] == "D" else 6
    else:
        return None
    for part, _ in parts:
        if low in part:
            lo = part[low] if lo is None else max(lo, part[low])
        if high in part:
            hi = part[high] if hi is None else min(hi, part[high])
    return low, high, lo, hi


def bounded_test(key, value, parts, kind, field, dialect):
    """範囲で判定できる条件だけを処理し、判定が分かれる場合は保留する。"""
    bounds = value_bounds(parts, kind, field)
    if bounds is None:
        return None
    low, high, lo, hi = bounds
    if lo is not None and hi is not None and lo > hi:
        return None
    if key == "pattern" and kind == "string":
        if field == "snapshot_hash" and value in ("^[0-9a-f]{64}$", "^[a-f0-9]{64}$"):
            return True
        if any(p.get(key) == value for p, _ in parts):
            return True
    choices = common_choices(parts, kind, lo, hi, dialect)
    if choices is not None:
        # 全候補の判定が同じときだけ確定。実データで真偽が変わる下限は維持する。
        if not choices:
            return None
        states = {scalar_test(item, key, value) for item in choices}
        return states.pop() if len(states) == 1 else None
    if key == low:
        return True if lo is not None and lo >= value else False if hi is not None and hi < value else None
    if key == high:
        return True if hi is not None and hi <= value else False if lo is not None and lo > value else None
    if kind == "integer":
        if key == "exclusiveMinimum":
            return True if lo is not None and lo > value else False if hi is not None and hi <= value else None
        if key == "exclusiveMaximum":
            return True if hi is not None and hi < value else False if lo is not None and lo >= value else None
        if key in ("const", "enum", "multipleOf") and lo is not None and hi is not None and 0 <= lo <= hi <= 7:
            states = {scalar_test(n, key, value) for n in range(8) if lo <= n <= hi}
            if len(states) == 1:
                return states.pop()
    return None


def normal_condition(rule, scope, dialect, *, enabled=None, role=None):
    """新版の通常回答で必ず成立する条件だけをTrue、必ず不成立ならFalseにする。

    固定の23項目・役割・選出可否・枠を同じ状態で評価する。未指定の役割や枠で
    結果が変わる場合は未確定。要素の具体的な値は補わない。
    """
    if enabled is None:
        # 状態を指定しない照会では両状態で同じ結果になる条件だけを確定する。
        active = normal_condition(rule, scope, dialect, enabled=True, role=role)
        if active is None:
            return None
        stopped = normal_condition(rule, scope, dialect, enabled=False, role=role)
        return active if active is stopped else None
    keys = frozenset(NORMAL_KEYS)
    cuts = {field: {0} for field in ARRAY_FIELDS}
    draft7 = dialect.removesuffix("#") == DRAFT7
    # 有限の候補を持つ欄は、条件に現れたものだけ列挙する。同じ欄を複数回
    # 参照しても同じ値で評価するため、否定や and/or の相関が失われない。
    declared = scope.get("properties", {}) if isinstance(scope, dict) else {}
    if not keys <= declared.keys():
        declared = {}
    # 局所的な if の条件を主定義の事実と混同しない。参照の共有元も変更しない。
    root_parts = tuple(common_parts(scope, scope, dialect)) if declared else ()
    facts = {}

    def quota_parts(parts):
        # 選出時の枠は必ずオブジェクト。null 専用などの枝を除外してなお
        # 1枝しか残らないときだけ、その中の A/B/D 制約も共通とみなす。
        def excludes_object(rule):
            kinds = rule.get("type", "object")
            return ("object" not in (kinds if isinstance(kinds, list) else [kinds])
                    or ("const" in rule and not isinstance(rule["const"], dict))
                    or ("enum" in rule and not any(isinstance(x, dict) for x in rule["enum"])))

        for rule, here in parts:
            yield rule, here
            for op in ("oneOf", "anyOf"):
                possible = []
                for branch in rule.get(op, ()):
                    layers = tuple(common_parts(branch, here, dialect))
                    if branch is not False and not any(excludes_object(part) for part, _ in layers):
                        possible.append(layers)
                if len(possible) == 1:
                    yield from possible[0]

    def field_parts(field):
        if field not in facts:
            if isinstance(field, tuple):
                parent = field_parts(field[0])
                if enabled and field[0] in QUOTA_FIELDS:
                    parent = quota_parts(parent)
                parts = member_parts(parent, field[1], dialect)
            else:
                parts = member_parts(root_parts, field, dialect)
            facts[field] = tuple(parts)
        return facts[field]

    kinds = NORMAL_TYPES.copy()
    # 仕様が型を固定しない転記欄では、移行元直下の明示された型だけを使う。
    for name in ("race_id", "mode_policy_id", "learning_stage"):
        entry = declared.get(name)
        if isinstance(entry, dict) and not (draft7 and "$ref" in entry):
            kind = entry.get("type")
            if isinstance(kind, list) and len(kind) == 1:
                kind = kind[0]
            if kind in ("boolean", "string", "integer", "null", "object", "array"):
                kinds[name] = kind
    def possible_value(actual, parts):
        # 条件側と同じ規則で共通定義の anyOf・oneOf・not・参照も照合。
        # 未解決の要素は候補から外さない。個別の if を共通の事実にしない。
        return all(evaluate(part, here, {}, literal=actual) is not False
                   for part, here in parts if part)

    # 選出停止時は目標頭数の転記のほか、0 または null もPHP側で許容する。
    candidates = ROLE_CAPS if enabled else (*range(8), None)
    domains = {"selection_enabled": (enabled,), "ai_role": ROLES if role is None else (role,),
               "role_cap": ROLE_CAPS if enabled else (STOP_FIELDS["role_cap"],),
               "allocation_mode": MODES if enabled else (*MODES, None),
               **{key: (v,) for key, v in zip(VERSION_KEYS, V621)}}
    # 本文で固定された学習段階。未知の独自型を持つ部分定義には値を足さない。
    if declared and kinds.get("learning_stage", "string") == "string":
        domains["learning_stage"] = ("COLLECT_ONLY",)
    if not enabled:
        domains.update({key: (STOP_FIELDS[key],) for key in QUOTA_FIELDS})
    # 同じ列挙欄を複数の枝が参照するときは、1回の判定中に同じ候補を使う。
    # 例：3値の oneOf を「各値だけでは未確定」として取りこぼさない。
    checked = set()
    choice_count = 1

    def register_choices(field):
        nonlocal choice_count
        if field in checked or field in domains:
            return
        checked.add(field)
        kind = "integer" if isinstance(field, tuple) and field[0] in QUOTA_FIELDS else kinds.get(field)
        if kind not in ("string", "integer"):
            return
        parts = field_parts(field)
        _, _, low, high = value_bounds(parts, kind, field)
        values = common_choices(parts, kind, low, high, dialect)
        if isinstance(field, tuple) and field[0] in QUOTA_FIELDS:
            # 帯別枠は 0〜6（D は 0〜4）の整数。同じ欄を oneOf 等で複数回読む
            # 場合も、共通制約の内側で同じ値を使う。境界を丸めず比較する。
            if values is None:
                values = {n for n in range(7) if low <= n <= high}
        if values and len(values) <= 4096:
            values = {v for v in values if possible_value(v, parts)}
        # 巨大な独自列挙の直積は展開せず、各条件単位の保守的な判定を残す。
        if values and choice_count * len(values) <= 4096:
            domains[field] = tuple(sorted(values))
            choice_count *= len(values)

    used = {}

    def both(states):
        return False if False in states else None if None in states else True

    unspecified = object()  # null 自体が検査する候補の一つ。
    scalar_types = {type(None): "null", bool: "boolean", int: "integer", str: "string"}

    def evaluate(node, base, sizes, *, field=None, name=None, item=False, chain=(), literal=unspecified):
        if isinstance(node, bool):
            return node
        if not isinstance(node, dict):
            return None
        rank_numbers = isinstance(field, tuple) and field[0] in (
            "band_ranks", "evidence_band_ranks", "selection_ranks")
        if item and (field == "public_candidates" or rank_numbers) and literal is unspecified:
            # 公開候補と3種の順位の各要素は馬番整数。欠番や人気を仮定せず、条件式全体を
            # 1〜18の各値で評価する。特定の馬番でだけ成立する条件は確定しない。
            answers = {evaluate(node, base, sizes, field=field, item=True,
                                chain=chain, literal=no) for no in range(1, 19)}
            return answers.pop() if len(answers) == 1 else None
        # 同一文書内の単純な参照だけを読む。別リソース、動的参照は推測しない。
        active = base if draft7 and "$ref" in node else scope_of(base, node)
        results = []
        if "$ref" in node:
            ref = node["$ref"]
            path = definition_path(ref)
            token = (id(active), path)
            if path is None or token in chain:
                return None
            dest = active
            for key in path:
                dest = at_path(dest, (key,))
                if isinstance(dest, dict) and "$id" in dest:
                    return None
            value = evaluate(dest, active, sizes, field=field, name=name, item=item,
                             chain=chain+(token,), literal=literal)
            if draft7:
                return value
            results.append(value)

        def child(part, **mode):
            return evaluate(part, active, sizes, chain=chain, literal=literal,
                            **(mode or {"field":field, "name":name, "item":item}))

        kind = "string" if name is not None else "object" if field is None else (
            "array" if field in cuts else None)
        if not item and field is not None and node:
            register_choices(field)
        if literal is not unspecified:
            actual = literal
            kind = scalar_types[type(literal)]
        elif item:
            kind = "object" if field == "horses" else ARRAY_ITEMS[field]
        elif field in domains:
            # 両方の欄を判定する場合も、同じ目標頭数から役割上限を求める。
            cap_from_goal = enabled and role is not None and field == "role_cap"
            axis = "target_count" if cap_from_goal else field
            values = domains[axis]
            actual = sizes.get(axis, values[0])
            if cap_from_goal and role == "2nd":
                actual = min(5, actual)
            kind = scalar_types[type(actual)]
            # A/B/D の各枠が既知の範囲をそのまま繰り返す場合、候補のどれを
            # 選んでも同じ判定になる。この欄で個別の条件が現れた時だけ直積へ加える。
            if len(values) > 1 and node and not (
                    isinstance(field, tuple) and field[0] in QUOTA_FIELDS
                    and all(k in NOTES or k == "type"
                            or (k == "minimum" and values[0] >= v)
                            or (k == "maximum" and values[-1] <= v)
                            for k, v in node.items())):
                used[axis] = values
        elif field in QUOTA_FIELDS:
            kind = "object"
        elif field in kinds:
            kind = kinds[field]
        elif isinstance(field, tuple):
            # 帯のキーが同じでも、枠数、帯内順位、末席比較では値の型が異なる。
            parent, _ = field
            kind = ("integer" if parent in QUOTA_FIELDS else
                    "object" if parent == "yellow_reviews" else "array")
        for key, value in node.items():
            if key in NOTES or key in ("$ref", "$id", "$schema", "$anchor", "$defs", "definitions", "then", "else"):
                continue
            state = None
            if key == "type" and kind:
                types = value if isinstance(value, list) else [value]
                state = kind in types or (kind == "integer" and "number" in types)
            elif key in ("allOf", "anyOf", "oneOf") and isinstance(value, list) and value:
                parts = [child(item) for item in value]
                if key == "allOf":
                    state = both(parts)
                elif key == "anyOf":
                    state = True if True in parts else None if None in parts else False
                else:
                    n = parts.count(True)
                    state = False if n > 1 else None if None in parts else n == 1
            elif key == "not":
                part = child(value)
                state = None if part is None else not part
            elif key == "if":
                match = child(value)
                yes, no = child(node.get("then", True)), child(node.get("else", True))
                state = yes if match is True else no if match is False else yes if yes is no else None
            elif item and literal is unspecified:
                # 診断や不足の内容は推定しない。馬行では全行の共通定義だけを参照する。
                if field == "horses":
                    state = implied_item(key, value, universal_items(field_parts(field), dialect), dialect)
            elif literal is not unspecified or field in domains:
                state = scalar_test(actual, key, value)
            elif isinstance(field, tuple) or (field in kinds and field not in BAND_MAPS):
                if field == "horses" and key == "items" and isinstance(value, (bool, dict)):
                    state = child(value, field=field, item=True)
                elif rank_numbers and key == "items" and isinstance(value, (bool, dict)):
                    # 全ての馬番が通る場合だけ全配列で成立する。一部の馬番だけを
                    # 許す条件や items:false も、空の順位表では成立し得る。
                    if child(value, field=field, item=True) is True:
                        state = True
                elif kind == "array" and key == "uniqueItems" and (value is False or rank_numbers):
                    state = True
                else:
                    state = bounded_test(key, value, field_parts(field), kind, field, dialect)
            elif kind == "object":
                # 配分の検査で回答最上位の23欄を用いない。選出時の帯キーは
                # A/B/D に限定し、個々の頭数を必要とする制約は保留する。
                names = keys if field is None else BANDS
                def member(k):
                    return k if field is None else (field, k)
                if key == "required":
                    state = set(value) <= names
                elif key == "properties":
                    state = both([child(rule, field=member(k)) for k, rule in value.items() if k in names])
                elif key == "patternProperties":
                    # 各キーに一致する全条件を適用する。複数の正規表現は論理積。
                    matches = []
                    for expression, part in value.items():
                        pattern = re.compile(expression)
                        matches.extend(child(part, field=member(k)) for k in names if pattern.search(k))
                    state = both(matches)
                elif key == "propertyNames":
                    state = both([child(value, name=k) for k in names])
                elif key in ("minProperties", "maxProperties"):
                    state = len(names) >= value if key == "minProperties" else len(names) <= value
                elif key in (("dependencies",) if draft7 else ("dependentRequired", "dependentSchemas")):
                    state = both([set(v) <= names if isinstance(v, list) else child(v)
                                  for k, v in value.items() if k in names])
                elif key == "additionalProperties":
                    patterns = [re.compile(k) for k in node.get("patternProperties", {})]
                    state = both([child(value, field=member(k))
                                  for k in names - node.get("properties", {}).keys()
                                  if not any(p.search(k) for p in patterns)])
                elif key in ("const", "enum"):
                    options = [value] if key == "const" else value
                    if not any(isinstance(v, dict) and v.keys() == names for v in options):
                        state = False
            elif kind == "string":
                state = scalar_test(name, key, value)
            elif kind == "array":
                if key in ("minItems", "maxItems"):
                    if type(value) is int or (type(value) is Decimal and value.is_finite()
                            and value.adjusted() < 128 and value == value.to_integral_value()):
                        edge = int(value) + (key == "maxItems")
                        if edge > 0:
                            cuts[field].add(edge)
                        state = sizes[field] >= edge if key == "minItems" else sizes[field] < edge
                elif key == "uniqueItems":
                    if value is False or (value is True and field == "public_candidates"):
                        state = True
                    elif value is True:
                        cuts[field].add(2)
                        state = True if sizes[field] < 2 else None
                elif key == "items" and isinstance(value, (dict, bool)):
                    cuts[field].add(1)
                    state = True if sizes[field] == 0 else child(value, field=field, item=True)
                elif key in ("contains", "minContains", "maxContains"):
                    # 空配列は要素の内容によらず一致数が0。非空では要素検査の
                    # 結果が確定するときに限り一致数を使う。
                    if key != "contains":
                        state = True  # 件数は contains 側でまとめて評価
                    else:
                        minimum = 1 if draft7 else node.get("minContains", 1)
                        maximum = None if draft7 else node.get("maxContains")
                        cuts[field].add(1)
                        if type(minimum) is int and (maximum is None or type(maximum) is int):
                            cuts[field].add(minimum)
                            if maximum is not None:
                                cuts[field].add(maximum + 1)
                            test = child(value, field=field, item=True) if sizes[field] else False
                            if test is not None:
                                count = sizes[field] if test else 0
                                state = count >= minimum and (maximum is None or count <= maximum)
                elif key in ("const", "enum"):
                    choices = [value] if key == "const" else value
                    if isinstance(choices, list):
                        # [] の一致は件数だけで判定できる。非空の配列の中身は推定しない。
                        cuts[field].add(1)
                        if sizes[field] == 0:
                            state = [] in choices
                        elif not any(isinstance(v, list) and v for v in choices):
                            state = False
            results.append(state)
        return both(results)

    # 1～3頭も仕様の候補。明示された原本の条件がある場合だけ範囲を縮める。
    # 全候補の矛盾は候補なしで真とせず、後の必須項目検査に渡す。
    limits = field_parts("target_count")
    domains["target_count"] = tuple(n for n in candidates if possible_value(n, limits)) or candidates
    # 全ての枝を一度たどり、各区間の最小件数を集める。巨大な配列は作らない。
    first = evaluate(rule, scope, dict.fromkeys(cuts, 0))
    if first is None:
        return None
    # 件数の上限は本文・共通定義で必ず守るものだけを用いる。選出時も
    # 2ndの候補は最大5頭、不足はA/B/Dの最大3帯。順位表には適用しない。
    # 移行中に緩和される旧下限1は使わず、0件の区間は必ず検査する。
    ranges = {}
    for key, points in cuts.items():
        if not enabled and key in STOP_EMPTY:
            ranges[key] = (0,)
            continue
        upper = [part["maxItems"] for part, _ in field_parts(key)
                 if type(part.get("maxItems")) in (int, Decimal) and part["maxItems"] >= 0]
        if key in STOP_EMPTY:
            cap = max(domains["target_count"])
            upper.append(min(cap, 5 if role == "2nd" else 7) if key == "public_candidates"
                         else min(cap, len(BANDS)))
        ceiling = min(upper, default=None)
        ranges[key] = sorted(n for n in points if ceiling is None or n <= ceiling)
    ranges.update(used)
    samples = product(*ranges.values())
    next(samples)  # 各欄の先頭の組合せは評価済み
    for sizes in samples:
        sample = dict(zip(ranges, sizes, strict=True))
        if enabled and role is not None:
            # 頭数や役割枠で分岐する場合も、その同じ目標の上限を使う。各件数は
            # 区間の最小値。候補1頭、不足1帯ごとに別の枠が少なくとも1つ必要。
            goal = sample.get("target_count", max(domains["target_count"]))
            cap = min(5, goal) if role == "2nd" else goal
            if sample["public_candidates"] + sample["shortfalls"] > cap:
                continue
        if evaluate(rule, scope, sample) is not first:
            return None
    return first


def object_dependencies(rule, refs):
    draft = refs.get(("object", id(rule)))
    if draft:
        for key in (("dependencies",) if draft == DRAFT7 else ("dependentRequired", "dependentSchemas")):
            yield from rule.get(key, {}).items()


def strict_matcher(refs):
    """既知の値に対する検査。未解決の条件は否定の中でも未確定として扱う。"""
    def both(states):
        return False if False in states else None if None in states else True

    def array_test(rule, key, value, data):
        # data は const・enum 等から値そのものが確定した配列。馬行の頭数の
        # 代用に使う range には、この検査を適用しない。
        dialect = refs.get(("array", id(rule)), "")
        latest = "2020-12" in dialect
        if key == "uniqueItems":
            return not value or all(not same_json(x, data[j])
                                    for i, x in enumerate(data) for j in range(i))
        if key == "prefixItems":
            return both([fits(r, x) for r, x in zip(value, data)]) if latest else True
        if key == "items":
            if isinstance(value, list):
                return both([fits(r, x) for r, x in zip(value, data)])
            start = len(rule.get("prefixItems", ())) if latest else 0
            return both([fits(value, x) for x in data[start:]])
        if key == "additionalItems":
            items = rule.get("items")
            if not isinstance(items, list):
                return True
            return both([fits(value, x) for x in data[len(items):]])
        if key in ("minContains", "maxContains"):
            return True  # contains と一緒に評価する。
        if key == "contains":
            tests = [fits(value, x) for x in data]
            least = tests.count(True)
            most = least + tests.count(None)
            low = 1 if dialect == DRAFT7 else rule.get("minContains", 1)
            high = len(data) if dialect == DRAFT7 else rule.get("maxContains", len(data))
            if most < low or least > high or low > high:
                return False
            return True if low <= least and most <= high else None
        return None

    def fits(rule, data):
        if isinstance(rule, bool):
            return rule
        states = []
        if id(rule) in refs:
            target, dialect = refs[id(rule)]
            states.append(fits(target, data))
            if dialect == DRAFT7:
                return states[0]
        # range(n) は長さだけが既知の馬行配列。要素の条件は未確定のまま残す。
        kind = {str: "string", int: "integer", bool: "boolean", type(None): "null",
                dict: "object", range: "array", list: "array", float: "number", Decimal: "number"}[type(data)]
        if kind == "number" and Decimal(str(data)) == Decimal(str(data)).to_integral_value():
            kind = "integer"
        for key, v in rule.items():
            if key in NOTES or key in ("$id", "$anchor", "$schema", "$defs", "definitions", "then", "else"):
                continue
            if key == "type":
                types = v if isinstance(v, list) else (v,)
                state = kind in types or (kind == "integer" and "number" in types)
            elif key == "not":
                value = fits(v, data)
                state = None if value is None else not value
            elif key in ("allOf", "anyOf", "oneOf"):
                results = [fits(r, data) for r in v]
                n = results.count(True)
                if key == "allOf":
                    state = both(results)
                elif key == "anyOf":
                    state = True if n else None if None in results else False
                else:
                    state = False if n > 1 else None if None in results else n == 1
            elif key == "if":
                match = fits(v, data)
                if match is None:
                    yes, no = fits(rule.get("then", True), data), fits(rule.get("else", True), data)
                    state = yes if yes is no else None
                else:
                    state = fits(rule.get("then" if match else "else", True), data)
            elif key == "$ref" and id(rule) in refs:
                continue
            elif kind == "array":
                if key == "minItems":
                    state = len(data) >= v
                elif key == "maxItems":
                    state = len(data) <= v
                elif key in ("const", "enum"):
                    values = [v] if key == "const" else v
                    if isinstance(data, list):
                        state = any(same_json(data, x) for x in values)
                    else:
                        state = None if any(isinstance(x, list) and len(x) == len(data) for x in values) else False
                elif isinstance(data, list):
                    state = array_test(rule, key, v, data)
                else:
                    state = None
            elif kind != "object" or key in ("const", "enum"):
                state = scalar_test(data, key, v)
            elif key == "minProperties":
                state = len(data) >= v
            elif key == "maxProperties":
                state = len(data) <= v
            elif key == "propertyNames":
                state = both([fits(v, k) for k in data])
            elif key == "required":
                state = set(v) <= data.keys()
            elif key in ("dependencies", "dependentRequired", "dependentSchemas"):
                state = both([set(child) <= data.keys() if isinstance(child, list) else fits(child, data)
                              for trigger, child in object_dependencies(rule, refs) if trigger in data])
            elif key == "properties":
                state = both([fits(r, data[k]) for k, r in v.items() if k in data])
            elif key == "patternProperties":
                state = both([fits(r, data[k]) for rx, r in v.items() for k in data if re.search(rx, k)])
            elif key == "additionalProperties":
                state = both([fits(v, data[k]) for k in data.keys() - rule.get("properties", {}).keys()
                              if not any(re.search(rx, k) for rx in rule.get("patternProperties", {}))])
            else:
                state = None
            states.append(state)
        return both(states)

    return fits


def strict_columns(entries, required, refs):
    """適用が確定した層から、指定した必須欄ごとの条件を取り出す。"""
    # 個別の監査条件は推測しない。対象は最上位で適用が確認できた層だけ。
    fields = {}
    for entry in entries:
        if not isinstance(entry, dict) or (id(entry) in refs and refs[id(entry)][1] == DRAFT7):
            continue
        for name in required:
            column = fields.setdefault(name, [])
            local = entry.get("properties", {})
            matched = name in local
            if matched:
                column.append(local[name])
            for pattern, rule in entry.get("patternProperties", {}).items():
                if re.search(pattern, name):
                    matched = True
                    column.append(rule)
            if not matched and "additionalProperties" in entry:
                column.append(entry["additionalProperties"])
    return fields


def array_layout(rule, refs):
    """規格ごとの位置別の制約と、その後ろの共通制約。"""
    items = rule.get("items", True)
    if isinstance(items, list):
        return items, rule.get("additionalItems", True)
    dialect = refs.get(("array", id(rule)), "")
    return (rule.get("prefixItems", ()) if "2020-12" in dialect else ()), items


def policy_array_possible(rules, refs, minimum, supports):
    """共通の配列に必須の各位置を検査する。同じ条件の末尾は1回だけ調べる。"""
    layouts, contains = [], []
    ceiling = min((r["maxItems"] for r in rules if "maxItems" in r), default=None)
    for rule in rules:
        dialect = refs.get(("array", id(rule)), "")
        layouts.append(array_layout(rule, refs))
        if "contains" in rule:
            count = 1 if dialect == DRAFT7 else rule.get("minContains", 1)
            if dialect != DRAFT7 and count > rule.get("maxContains", count):
                return False
            if count:
                minimum = max(minimum, count)
                contains.append((rule["contains"], count))
    if ceiling is not None and minimum > ceiling:
        return False
    limit = max((len(p) for p, _ in layouts), default=0)
    # 明示された位置と一様な末尾だけで、contains 各条件の最大候補数も数える。
    # 追加の位置を強制せず、minItems が非常に大きくてもその回数は展開しない。
    needed = [count for _, count in contains]
    for i in range(limit + 1):
        if (ceiling is not None and i >= ceiling) or (i >= minimum and not any(needed)):
            break
        column = [prefix[i] if i < len(prefix) else rest for prefix, rest in layouts]
        if not supports(column):
            return i >= minimum and not any(needed)
        for j, (part, _) in enumerate(contains):
            if needed[j] and supports([*column, part]):
                if i == limit:
                    if ceiling is not None and i + needed[j] > ceiling:
                        return False
                    needed[j] = 0
                else:
                    needed[j] -= 1
    return not any(needed)


def policy_key_count(valid, required, requires, minimum, maximum):
    """任意キーを選んだときに増える依存先も含め、許容件数に収まるか調べる。"""
    if len(valid) <= maximum or not requires:
        return True
    deps = {}
    for key, needed in requires:
        if key in valid and needed - {key}:
            deps.setdefault(key, set()).update(needed)
    # 依存先を要求しないキーだけで足りるときは、任意の依存を開始しなくてよい。
    free = valid - deps.keys()
    if len(free) >= minimum and not required & deps.keys():
        return True
    pending = [frozenset(required)]
    visited = set()
    while pending:
        chosen = set(pending.pop())
        todo = list(chosen)
        while todo and len(chosen) <= maximum:
            new = deps.get(todo.pop(), set()) - chosen
            todo.extend(new)
            chosen.update(new)
        if len(chosen) > maximum:
            continue
        if len(chosen | free) >= minimum:
            return True
        fixed = frozenset(chosen)
        if fixed in visited:
            continue
        visited.add(fixed)
        extra = deps.keys() - chosen
        if len(pending) + len(visited) + len(extra) > 4096:
            return True  # 大規模な独自制約は探索上限で不成立とは断定しない。
        pending.extend(fixed | {k} for k in extra)
    return False


def expanded_types(kind):
    """JSON Schema の number は整数にも適用する。"""
    subset = {kind} if isinstance(kind, str) else set(kind)
    if "number" in subset:
        subset.add("integer")
    return subset


def policy_possible(types, rules, allowed, *, array_check, object_check, string_minimum):
    """列挙のない方針IDでも、必須の上下限を重ねて共通値がない場合だけ止める。"""
    if "null" in types and allowed(None):
        return True
    if "boolean" in types and (allowed(True) or allowed(False)):
        return True
    # 型の併記では、数に掛かる上限を文字列などの制約に流用しない。
    for kind, floor, low, high in (
            ("string", string_minimum, "minLength", "maxLength"),
            ("array", 0, "minItems", "maxItems"),
            ("object", len(set().union(*(r.get("required", ()) for r in rules))),
             "minProperties", "maxProperties")):
        if kind in types:
            lo = max([floor] + [r[low] for r in rules if low in r])
            if all(r.get(high, lo) >= lo for r in rules):
                if kind == "array" and not (lo == 0 and allowed([])):
                    if not array_check(max(1, lo)):
                        continue
                if kind == "object" and not (lo == 0 and allowed({})):
                    if not object_check(max(1, lo)):
                        continue
                return True
    if not {"number", "integer"} & types:
        return False
    lower = [(r[k], k == "exclusiveMinimum") for r in rules
             for k in ("minimum", "exclusiveMinimum") if k in r]
    upper = [(r[k], k == "exclusiveMaximum") for r in rules
             for k in ("maximum", "exclusiveMaximum") if k in r]
    bounded = bool(lower and upper)
    lo, left_open = max(lower, default=(0, False))
    hi, right_open = min(upper, key=lambda x: (x[0], not x[1]), default=(0, False))
    if bounded and lo >= hi:
        return lo == hi and not (left_open or right_open) and allowed(lo)

    # 全ての倍数条件を同じ十進単位で表す。整数は 1 の倍数。広い区間でも
    # 倍数が一つもない場合や、残った候補が全て禁止された場合には停止する。
    steps = [r["multipleOf"] for r in rules if "multipleOf" in r]
    if "number" not in types:
        steps.append(1)
    if not steps:
        return True
    from math import lcm
    values = [Decimal(str(v)) if isinstance(v, float) else Decimal(v) for v in (lo, hi, *steps)]
    if any(abs(v.adjusted()) >= 128 or len(v.as_tuple().digits) > 256 for v in values):
        return True  # 巨大な指数・桁数を展開してまで不成立とは断定しない。
    digits = max(0, *(-v.as_tuple().exponent for v in values))
    scale = 10 ** digits
    left, right, *units = [n * scale // d for n, d in (v.as_integer_ratio() for v in values)]
    step = lcm(*units)
    # 整数を禁じているのに公倍数がすべて整数なら、片側の境界がなくても成立しない。
    if "integer" not in types and step % scale == 0:
        return False
    if not bounded:
        return True
    start = -((-(left + left_open)) // step)
    end = (right - right_open) // step
    if start > end:
        return False
    if end - start > 256:
        return True
    # Decimal の既定の丸め精度に依存しないように、係数と指数から復元する。
    for i in range(start, end + 1):
        atom = Decimal(i * step).as_tuple()
        if allowed(Decimal((atom.sign, atom.digits, -digits))):
            return True
    return False


def check_strict_state(entries, required, refs, enabled, role, *, seats=None, recovery=None, partner=()):
    """確定した共通条件が、厳密移行後の識別欄・配分を一つも許さない場合だけ止める。"""
    fields = strict_columns(entries, required, refs)
    if partner:
        # PHP の checkFrozenPair と同じ凍結条件。ハッシュ、役割、役割別の枠は
        # それぞれ異なってよい。馬番と所属の同時割当ては check_shared_input で照合する。
        shared = ("race_id", "mode", "mode_status", "mode_policy_id", "learning_stage",
                  "selection_enabled", "target_count", "allocation_mode", "quota", "horses")
        for name, rules in strict_columns(partner, shared, refs).items():
            fields.setdefault(name, []).extend(rules)

    def common(rule):
        if rule is False:
            yield {"enum": []}
        if isinstance(rule, dict):
            if id(rule) in refs:
                target, dialect = refs[id(rule)]
                yield from common(target)
                if dialect == DRAFT7:
                    return
            yield rule
            for part in rule.get("allOf", ()):
                yield from common(part)

    fits = strict_matcher(refs)

    def allowed(name, value):
        return all(fits(r, value) is not False for r in fields.get(name, ()))

    def layers(name):
        return [part for r in fields.get(name, ()) for part in common(r)]

    def finite_values(rules):
        # 定数・列挙が与える必要条件から候補を得る。候補を文字列化せず、
        # 真偽値と数を区別したまま他方の型・上限下限・否定・分岐まで再検査する。
        for r in rules:
            if "const" in r:
                return [r["const"]]
            if "enum" in r:
                return r["enum"]
            for op in ("oneOf", "anyOf"):
                if op not in r:
                    continue
                union = []
                for part in r[op]:
                    if part is False:
                        continue
                    group = finite_values(common(part))
                    if group is None:
                        break
                    union.extend(group)
                else:
                    return union
        return None

    def policy_values(columns, parents=frozenset()):
        """方針IDとその必須キー・配列要素に対して、各役の共通部分を検査する。"""
        signature = frozenset(map(id, columns))
        if signature in parents:
            return True  # 再帰的な要素定義の成立までは推定しない。
        rules = [part for r in columns for part in common(r)]

        def accepts(value):
            if not parents and isinstance(value, str) and not re.search(content_text()["pattern"], value):
                return False
            return all(fits(rule, value) is not False for rule in columns)

        choices = finite_values(rules)
        if choices is not None:
            return any(accepts(value) for value in choices)

        types = {"null", "boolean", "integer", "number", "string", "array", "object"}
        for rule in rules:
            if "type" in rule:
                types &= expanded_types(rule["type"])
            # 「not」に型以外の条件を伴う場合、型全体の否定とは限らない。
            negated = rule.get("not")
            if isinstance(negated, dict) and validation_fields(negated).keys() == {"type"}:
                types -= expanded_types(negated["type"])

        def check_array(minimum):
            return policy_array_possible(rules, refs, minimum,
                                         lambda parts: policy_values(parts, parents | {signature}))

        def check_object(minimum):
            # 必須キーの依存だけを展開する。キーを限定したオブジェクトでは、
            # 共通値があるキーの数が下限と等しければ、その全てが必須になる。
            local = list(rules)
            seen = set(map(id, local))
            names = set()
            while True:
                before = len(local), len(names)
                names.update(k for r in local for k in r.get("required", ()))
                for r in list(local):
                    for trigger, child in object_dependencies(r, refs):
                        if trigger not in names:
                            continue
                        if isinstance(child, list):
                            names.update(child)
                        elif child is False:
                            return False
                        else:
                            for part in common(child):
                                if id(part) not in seen:
                                    seen.add(id(part))
                                    local.append(part)
                if len(local) != before[0]:
                    options = finite_values(local)
                    if options is not None:
                        return any(isinstance(v, dict) and accepts(v) and all(
                            fits(r, v) is not False for r in local) for v in options)
                    continue
                minimum = max([minimum, len(names)] + [r.get("minProperties", 0) for r in local])
                pool = None
                for r in local:
                    if "object" not in expanded_types(r.get("type", "object")) or r.get("maxProperties", minimum) < minimum:
                        return False
                    if r.get("additionalProperties") is False and not r.get("patternProperties"):
                        keys = set(r.get("properties", ()))
                        pool = keys if pool is None else pool & keys
                keys = names if pool is None else pool
                valid = {k for k, parts in strict_columns(local, keys, refs).items()
                         if all(fits(r["propertyNames"], k) is not False for r in local if "propertyNames" in r)
                         and policy_values(parts, parents | {signature})}
                if pool is not None:
                    # 例：x→y→z で z が禁止なら x と y も最低件数に数えない。
                    # 選択可能な別のキーが残る場合まで禁止しない。
                    requires = []
                    for r in local:
                        for trigger, child in object_dependencies(r, refs):
                            if child is False:
                                valid.discard(trigger)
                            elif isinstance(child, list):
                                requires.append((trigger, set(child)))
                            else:
                                requires.extend((trigger, set(part["required"]))
                                                for part in common(child) if "required" in part)
                    while blocked := {k for k, needed in requires if k in valid and not needed <= valid}:
                        valid.difference_update(blocked)
                if not names <= valid or (pool is not None and len(valid) < minimum):
                    return False
                if pool is not None:
                    maximum = min(r.get("maxProperties", len(valid)) for r in local)
                    if not policy_key_count(valid, names, requires, minimum, maximum):
                        return False
                if pool is not None and len(valid) == minimum:
                    names.update(valid)
                if before == (len(local), len(names)):
                    return True

        # 最上位の文字列にだけ空白禁止を適用する。内部の値は原本の定義に従う。
        return policy_possible(types, rules, accepts, array_check=check_array, object_check=check_object,
                               string_minimum=0 if parents else 1)

    for name, value in zip(VERSION_KEYS, V621):
        need(allowed(name, value), f"{name} の条件が新版の識別子と矛盾します")
    need(allowed("model_version", None), "COLLECT_ONLY の model_version に null を指定できません")
    if role is None:
        need(any(allowed("ai_role", r) for r in ROLES), "ai_role に 1st も 2nd も指定できません")
    else:
        need(allowed("ai_role", role) and allowed("selection_enabled", enabled),
             "ai_role と selection_enabled が両立しません")
        need(allowed("learning_stage", "COLLECT_ONLY"), "learning_stage が COLLECT_ONLY を許可しません")

        # 判定状態を列挙しない原本でも、文字数・パターン・否定や参照先を同じ値で照合する。
        modes = {m for m in FORMAL_MODES if allowed("mode", m)}
        states = {s for s in MODE_STATES if allowed("mode_status", s)}
        if enabled:
            states.discard("UNRESOLVED")
        # S は通常回答には出さない。復旧のみ必須なら、暫定時の null を原本で照合する。
        if "UNKNOWN" not in modes or (recovery and any(
                fits(r, None) is False for r in recovery.get("S", ()))):
            states.discard("PROVISIONAL")
        need(modes and states, "mode と mode_status が正式判定・選出状態と両立しません")
        need(policy_values(fields.get("mode_policy_id", ())),
             "mode_policy_id の型・範囲・長さ・配列要素に共通の候補がありません")

    for name in ("race_id", "snapshot_hash", "input_freeze_at"):
        if name not in fields:
            continue
        rules = layers(name)
        digest = name == "snapshot_hash"
        lo = max([64 if digest else 1] + [r["minLength"] for r in rules if "minLength" in r])
        hi = min([64 if digest else lo] + [r["maxLength"] for r in rules if "maxLength" in r])
        need(lo <= hi, f"{name} の必須文字数と上限が矛盾します")
        # 列挙のない文字列は内容を仮定しない。固定値・列挙のある場合は具体値で照合。
        options = finite_values(rules)
        if options is None:
            continue
        pattern = r"^[0-9a-f]{64}\Z" if digest else content_text()["pattern"]
        valid = {x for x in options if isinstance(x, str) and re.search(pattern, x) and allowed(name, x)}
        need(valid, f"{name} の候補が必須の形式・選出状態・判定と両立しません")

    if role is None:
        return
    # 生成規則と同じ頭数表を使い、目標・本人の枠・両方の配分が同時に成立するか調べる。
    if not enabled:
        need(allowed("quota", None) and allowed("role_quota", None) and allowed("role_cap", 0),
             "選出停止時の枠と上限が両立しません")
    sizes = {n for n in (range(1, 19) if seats is None else seats) if allowed("horses", range(n))}
    alternatives = set()
    for first, last, quotas in STRICT_RANGES:
        valid = sizes.intersection(range(first, last + 1))
        if not valid:
            continue
        goal = sum(quotas[0])
        if not enabled:
            if any(allowed("target_count", n) for n in (goal, 0, None)):
                alternatives.update((n, mode) for mode in (*MODES, None)
                                    if allowed("allocation_mode", mode) for n in valid)
            continue
        cap = min(5, goal) if role == "2nd" else goal
        if not allowed("target_count", goal) or not allowed("role_cap", cap):
            continue
        for mode, counts in zip(MODES, quotas):
            q = dict(zip("ABD", counts))
            own = {**q, "A": q["A"] - (goal - cap)}
            if allowed("allocation_mode", mode) and allowed("quota", q) and allowed("role_quota", own):
                if seats is None:
                    return
                alternatives.update((n, mode) for n in valid)
    if alternatives:
        return alternatives
    raise ValueError("horses の頭数と target_count・role_cap・allocation_mode・quota・role_quota が両立しません")


def check_top_level_count(doc, resources, anchors, refs, recovery, *, strict_refs=None):
    """通常の23欄は選出時・停止時の両方で必要。復旧・部分定義には状態を仮定しない。"""
    full = not recovery and doc["properties"].keys() >= set(NORMAL_KEYS)
    links = {(path, key): (base, ref) for path, key, base, ref in refs}
    bases = {path: base for path, _, base in walk_schema(doc)}
    states = {}
    for enabled, role in (NORMAL_STATES if full else ((None, None),)):
        try:
            states[enabled, role] = _check_top_level_state(
                doc, resources, anchors, links, bases, enabled, role, strict_refs)
        except ValueError as exc:
            if enabled is None:
                raise
            label = "選出時" if enabled else "選出停止時"
            raise ValueError(f"{label}　{role}　{exc}") from exc
    return states


def _check_top_level_state(doc, resources, anchors, links, bases, enabled, role, strict_refs):
    """到達する分岐・必須欄・上限を同じ選出状態の中だけで照合する。"""
    dialect = doc["$schema"].removesuffix("#")
    draft7 = dialect == DRAFT7
    full = enabled is not None
    pending, visited, required, limits = [()], set(), set(), []
    dependencies = {}
    conditions = []
    name_rules = []

    def accepted_names(path, stack=()):
        """確定した必須欄の名前だけを検査する。共有定義や別オブジェクトを書き換えない。"""
        where = pointer(path)
        need(path not in stack, f"{where} の propertyNames が循環しています")
        node = at_path(doc, path)
        if isinstance(node, bool):
            return required.copy() if node else set()
        need(isinstance(node, dict), f"{where} の propertyNames の形式を確認してください")
        stack += (path,)
        allowed = required.copy()
        for keyword in REF_KEYS:
            if keyword not in node:
                continue
            need(keyword == "$ref" or (keyword == "$dynamicRef" and "2020-12" in dialect
                 and node[keyword].startswith("#/")), f"{where} の {keyword} を個別確認してください")
            base, ref = links[path, keyword]
            dest = target_path(resources, anchors, base, ref)
            need(dest is not None, f"{where} の propertyNames の参照 {ref!r} を確認できません")
            allowed.intersection_update(accepted_names(dest, stack))
            if draft7:
                return allowed
        kinds = node.get("type", "string")
        if "string" not in (kinds if isinstance(kinds, list) else [kinds]):
            return set()
        if "enum" in node:
            allowed = {k for k in allowed if k in node["enum"]}
        if "const" in node:
            allowed = {k for k in allowed if k == node["const"]}
        if "pattern" in node:
            rx = re.compile(node["pattern"])
            allowed = {k for k in allowed if rx.search(k)}
        allowed = {k for k in allowed if node.get("minLength", 0) <= len(k)
                   and len(k) <= node.get("maxLength", len(k))}
        if "not" in node:
            allowed.difference_update(accepted_names(path + ("not",), stack))
        for keyword in ("allOf", "anyOf", "oneOf"):
            if keyword in node:
                groups = [accepted_names(path + (keyword, str(i)), stack)
                          for i in range(len(node[keyword]))]
                if keyword == "allOf":
                    allowed.intersection_update(*groups)
                elif keyword == "anyOf":
                    allowed.intersection_update(set().union(*groups))
                else:
                    allowed = {k for k in allowed if sum(k in group for group in groups) == 1}
        if "if" in node:
            match = accepted_names(path + ("if",), stack)
            if "then" in node:
                allowed.difference_update(match - accepted_names(path + ("then",), stack))
            if "else" in node:
                allowed.intersection_update(match | accepted_names(path + ("else",), stack))
        return allowed

    def add_names(keys, path):
        need(isinstance(keys, list) and all(isinstance(k, str) for k in keys)
             and len(set(keys)) == len(keys), f"{pointer(path)} の項目名が不正です")
        if full:
            extra = sorted(set(keys) - set(NORMAL_KEYS))
            need(not extra, f"{pointer(path)} で通常の23項目以外が必須になります。"
                 f"余分な必須欄 {extra} と連動条件を確認してください")
        required.update(keys)

    # 連動して必須になる欄や、連動先スキーマの allOf・参照も順次取り込む。
    # 任意欄が存在する時だけの上限は全体に適用しない。
    while True:
        while pending:
            path = pending.pop()
            if path in visited:
                continue
            visited.add(path)
            node = at_path(doc, path)
            need(node is not False, f"{pointer(path)} の false 条件が" +
                 ("通常回答の必須23項目を同時に許可しません" if full else "回答全体を拒否します"))
            if node is True:
                continue
            need(isinstance(node, dict), f"{pointer(path)} は回答用スキーマではありません")
            if "2019-09" in dialect:
                need("$recursiveRef" not in node, f"{pointer(path)} の回答全体の $recursiveRef は個別確認が必要です")
            for key in (("$ref", "$dynamicRef") if "2020-12" in dialect else ("$ref",)):
                if (path, key) not in links:
                    continue
                base, ref = links[path, key]
                dest = target_path(resources, anchors, base, ref)
                if key == "$dynamicRef":
                    # ローカルのJSON Pointerでは動的アンカーの差し替えが生じない。
                    need(dest is not None and ref.startswith("#/"),
                         f"{pointer(path)} の回答全体の $dynamicRef を解決できません。上限を確認してください")
                need(dest is not None, f"{pointer(path)} の {key} {ref!r} は外部参照または未解決です。"
                     "回答全体の必須欄・件数を確認できません。該当条件を文書内で定義してください")
                pending.append(dest)
            if draft7 and "$ref" in node:
                continue
            add_names(node.get("required", []), path + ("required",))
            if "propertyNames" in node:
                name_rules.append(path + ("propertyNames",))
            if "if" in node and ("then" in node or "else" in node):
                need(path in bases and bases[path] in resources, f"{pointer(path)} の条件の参照基準を確認してください")
                here = at_path(doc, resources[bases[path]])
                if full:
                    match = normal_condition(node["if"], here, dialect, enabled=enabled, role=role)
                    branch = "then" if match is True else "else" if match is False else None
                    if branch in node:
                        pending.append(path + (branch,))
                elif "then" in node:
                    conditions.append((node["if"], here, pointer(path), path + ("then",)))
            if full:
                lower = node.get("minProperties", 0)
                need(type(lower) in (int, Decimal) and 0 <= lower <= len(NORMAL_KEYS) and lower == int(lower),
                     f"{pointer(path)}/minProperties={lower} では通常回答の23項目を確認できません")
                # 共有する別のオブジェクトに影響を与えず、明白な必須欄の禁止も検出する。
                for key, rule in node.get("properties", {}).items():
                    need(key not in NORMAL_KEYS or rule is not False,
                         f"{pointer(path)} の必須欄 {key} が禁止されています")
                if node.get("additionalProperties") is False:
                    missing = set(NORMAL_KEYS) - node.get("properties", {}).keys()
                    patterns = [re.compile(p) for p in node.get("patternProperties", {})]
                    blocked = sorted(k for k in missing if not any(rx.search(k) for rx in patterns))
                    need(not blocked, f"{pointer(path)}/additionalProperties が必須欄 {blocked} を拒否します")
            if "maxProperties" in node:
                limit = node["maxProperties"]
                need((type(limit) is int or (type(limit) is Decimal and limit.is_finite()
                      and limit == limit.to_integral_value())) and limit >= 0,
                     f"{pointer(path)} の maxProperties は0以上の整数が必要です")
                limits.append((limit, path))
            pending.extend(path + ("allOf", str(i)) for i in range(len(node.get("allOf", []))))
            for keyword in (("dependencies",) if draft7 else ("dependentRequired", "dependentSchemas")):
                group = node.get(keyword, {})
                need(isinstance(group, dict), f"{pointer(path)} の {keyword} が不正です")
                for name, value in group.items():
                    subpath = path + (keyword, name)
                    if keyword == "dependentRequired" or (draft7 and isinstance(value, list)):
                        need(isinstance(value, list), f"{pointer(subpath)} の必須条件が不正です")
                        item = (subpath, value)
                    else:
                        need(isinstance(value, (dict, bool)), f"{pointer(subpath)} の依存条件が不正です")
                        item = (subpath, None)
                    dependencies.setdefault(name, []).append(item)
        pending.extend(ready_branches(conditions, required))
        ready = required.intersection(dependencies)
        if not pending and not ready:
            break
        for key in sorted(ready):
            for path, names in dependencies.pop(key):
                if names is None:
                    pending.append(path)
                else:
                    add_names(names, path)
    # then や依存条件によって増えた必須キーも、同じ名前の制限に従う。
    for path in name_rules:
        blocked = sorted(required - accepted_names(path))
        need(not blocked, f"{pointer(path)} が必須欄 {blocked} を拒否します")
    for limit, path in limits:
        need(len(required) <= limit,
             f"移行後の必須項目数 {len(required)} が {pointer(path)}/maxProperties の上限 {limit} を超えます。"
             "必須項目と上限を確認してください")

    entries = ()
    if strict_refs is not None:
        entries = tuple(at_path(doc, p) for p in sorted(visited))
        check_strict_state(entries, required, strict_refs, enabled, role)
    if not full:
        return entries

    # 分岐内でも確定した項目名・配列の条件を検査する。文書内の参照は
    # 各位置の基準URIに従い、入れ子の not 等を評価する前に真偽を求める。
    def presence(path, chain=()):
        if path in chain:
            return None
        node = at_path(doc, path)
        if isinstance(node, bool):
            return node
        if not isinstance(node, dict):
            return None
        states = []
        def child(*parts):
            return presence(path + parts, chain + (path,))
        # Draft 7 では参照の兄弟キーワードを評価しない。JSON の記述順にも依存させない。
        rules = {"$ref": node["$ref"]} if draft7 and "$ref" in node else validation_fields(node)
        for key, value in rules.items():
            if key in ("$id", "$anchor", "$schema", "$defs", "definitions", "then", "else"):
                continue
            if key == "$ref":
                base, ref = links[path, key]
                dest = target_path(resources, anchors, base, ref)
                state = None if dest is None else presence(dest, chain + (path,))
            elif key == "type":
                state = "object" in (value if isinstance(value, list) else [value])
            elif key == "required":
                state = set(value) <= required
            elif key == "maxProperties":
                state = len(required) <= value
            elif key == "minProperties":
                state = len(required) >= value
            elif key == "not":
                match = child(key)
                state = None if match is None else not match
            elif key in ("allOf", "oneOf", "anyOf"):
                tests = [child(key, str(i)) for i in range(len(value))]
                n = tests.count(True)
                if key == "oneOf":
                    state = False if n > 1 else None if None in tests else n == 1
                elif key == "anyOf":
                    state = True if n else None if None in tests else False
                else:
                    state = False if False in tests else None if None in tests else True
            elif key == "if":
                match = child(key)
                yes = child("then") if "then" in node else True
                no = child("else") if "else" in node else True
                state = yes if match is True else no if match is False else yes if yes is no else None
            elif key in ("properties", "patternProperties", "additionalProperties"):
                base = at_path(doc, resources[bases[path]])
                rule = {key: value}
                if key == "additionalProperties":
                    rule["properties"] = dict.fromkeys(node.get("properties", {}), True)
                    rule["patternProperties"] = dict.fromkeys(node.get("patternProperties", {}), True)
                state = normal_condition(rule, base, dialect, enabled=enabled, role=role)
            elif key == "propertyNames":
                state = required <= accepted_names(path + (key,))
            elif key in (("dependencies",) if draft7 else ("dependentRequired", "dependentSchemas")):
                tests = [set(rule) <= required if isinstance(rule, list) else child(key, trigger)
                         for trigger, rule in value.items() if trigger in required]
                state = False if False in tests else None if None in tests else True
            else:
                state = None
            if state is None and key in ("allOf", "anyOf", "oneOf", "not", "if"):
                rule = {k: node[k] for k in (("if","then","else") if key=="if" else (key,)) if k in node}
                state = normal_condition(rule, at_path(doc, resources[bases[path]]), dialect, enabled=enabled, role=role)
            if state is False and path in visited:
                raise ValueError(f"{pointer(path + (key,))} が通常回答の必須23項目を同時に許可しません。"
                                 "診断欄・不足欄を含めた必須欄と排他条件を確認してください")
            states.append(state)
        return False if False in states else None if None in states else True

    presence(())
    return entries


def scope_of(scope, schema):
    """スキーマの位置でのみ $id を調べる。properties 等の名前の辞書は対象外。"""
    if "$id" not in schema:
        return scope
    uri = schema["$id"]
    need(isinstance(uri, str) and not any(c.isspace() for c in uri),
         f"参照元の $id が不正です {uri!r}")
    if uri in ("", "#"):
        return scope
    name = uri.removesuffix("#")
    # 同じ相対表記でも、基準が異なれば別の位置になり得る。
    # 重複の判定は reference_index が親から順に解決した URI で行う。
    need("#" not in name, f"参照元の $id を一意に判定できません {uri!r}")
    # 対応するのはフラグメントだけの参照。新しいリソース内に限って探索し、
    # 同名の定義が外側にあっても流用しない。URLから文書を取得しない。
    return schema


def inline(scope, parent, key, *, allow_true=False):
    """参照元に有効なリソースの中で解決。変更対象の枝だけをコピーする。"""
    value = parent[key]
    seen, notes = set(), {}
    while isinstance(value, dict) and "$ref" in value:
        ref = value["$ref"]
        extra = sorted(value.keys() - NOTES - {"$ref"})
        need(not extra, f"{key} の $ref {ref!r} と {extra} の併記は個別確認してください")
        for name in value:
            if name in NOTES:
                notes.setdefault(name, value[name])
        path = definition_path(ref)
        need(path is not None and path not in seen, f"対応外の参照 {ref!r}")
        seen.add(path)
        value = scope
        for part in path:
            if isinstance(value, list):
                need(part.isascii() and part.isdecimal() and str(int(part)) == part
                     and int(part) < len(value), f"参照先の配列添字が不正です {ref!r}")
                value = value[int(part)]
            else:
                need(isinstance(value, dict) and part in value,
                     f"参照先がありません {ref!r}　参照元 $id={scope.get('$id')!r}")
                value = value[part]
            # 別の $id 配下の枝を切り出すと、その枝の相対参照の基準が失われる。
            need(not (isinstance(value, dict) and isinstance(value.get("$id"), str)),
                 f"参照経路上の別の $id を個別確認してください {ref!r}")
        check_copyable(value, ref)
        value = deepcopy(value)
    need(isinstance(value, dict) or (allow_true and value is True), f"{key} の型が不正です")
    if notes:
        # 参照元の説明を優先。元の定義はそのまま残す。true と空の定義は同じ制約。
        value = {**({} if value is True else value), **deepcopy(notes)}
    if isinstance(value, dict):
        for keyword in ("$dynamicRef", "$recursiveRef"):
            need(keyword not in value, f"移行対象 {key} の {keyword} は自動移行できません")
    parent[key] = value
    return value


def extend_enum(schema, previous, extra):
    """馬行用に切り出した列挙だけを拡張し、旧値への文字列制約を保つ。"""
    field = "horses.items." + {"REF": "band", REFERENCE: "nonselect_reason.code",
                              "NOT_RANKED": "rank_basis"}[extra]
    allowed = {"enum", "type", "minLength", "maxLength", "pattern", "title", "description",
               "examples", "default", "$comment", "deprecated", "readOnly", "writeOnly"}
    unknown = sorted(set(schema) - allowed)
    need(not unknown, f"{field} の追加制約を個別確認してください {unknown}")
    kind = schema.get("type", "string")
    need(kind == "string" or (isinstance(kind, list) and "string" in kind),
         f"{field} に文字列を指定できません")
    values = schema["enum"]
    need(isinstance(values, list) and all(isinstance(v, str) for v in values)
         and len(set(values)) == len(values) and set(values) in (previous, previous | {extra}),
         f"{field} の未対応の列挙 {values}")
    if extra not in values:
        values.append(extra)
    # 例：maxLength=1 や ^[ABD]$ は旧値にだけ適用する。新値の例外は完全一致に限る。
    # 外側の enum は残すので、他の1文字や前方一致の文字列を許可しない。
    limits = {k: schema.pop(k) for k in ("minLength", "maxLength", "pattern") if k in schema}
    if limits:
        schema["anyOf"] = [{"const": extra}, limits]


def single_type(rule, kind):
    """JSON Schema の型名と、型名を一つだけ含む配列を同じ意味で照合する。"""
    return rule.get("type") in (kind, [kind])


def reason_code(scope, schema):
    """非選出理由の2分岐と code だけを同じ形に展開し、変更前の列挙を返す。"""
    choices = [k for k in ("anyOf", "oneOf") if k in schema]
    need(len(choices) == 1, "非選出理由の形式を個別確認してください")
    alternatives = schema[choices[0]]
    need(isinstance(alternatives, list) and len(alternatives) == 2,
         "非選出理由の選択肢を特定できません")
    scope = scope_of(scope, schema)
    branches = [inline(scope, alternatives, i) for i in range(2)]
    objects = [x for x in branches if single_type(x, "object")]
    need(len(objects) == 1 and any(single_type(x, "null") for x in branches),
         "非選出理由の選択肢を特定できません")
    fields = objects[0].get("properties")
    need(isinstance(fields, dict) and "code" in fields, "非選出理由の code がありません")
    return inline(scope_of(scope, objects[0]), fields, "code")


def check_reason_root(scope, rule):
    """本体の2分岐が単一の allOf だけで包まれた場合も必ず書式を確認する。"""
    seen = set()
    while validation_fields(rule).keys() == {"allOf"}:
        layers = rule["allOf"]
        need(isinstance(layers, list) and len(layers) == 1,
             "非選出理由の本体となる2分岐を一意に特定できません")
        if isinstance(layers[0], dict) and "$ref" in layers[0]:
            key = (id(scope), layers[0]["$ref"])
            need(key not in seen, "非選出理由の本体が循環参照です")
            seen.add(key)
        rule = inline(scope, layers, 0)
    reason_code(scope, rule)
    return rule


def reason_keys(scope, rule, dialect):
    """本体で理由がオブジェクトの時に必ず揃うキーだけを、各重複制約にも渡す。"""
    main = check_reason_root(scope, rule)
    branches = main["anyOf"] if "anyOf" in main else main["oneOf"]
    obj = next(x for x in branches if single_type(x, "object"))
    base = scope_of(scope, rule)
    local = scope_of(scope_of(scope, main), obj)
    # 外側の依存条件と object 分岐の依存条件が互いにキーを要求することがある。
    known = frozenset({"code"})
    while True:
        outer = guaranteed_keys(rule, base, dialect, known, "nonselect_reason")
        combined = guaranteed_keys(obj, local, dialect, outer, "nonselect_reason.object")
        if combined == known:
            return known
        known = combined


def constraints_only(schema):
    """馬行・Tier・根拠の比較用コピーで注釈、型表記、必須名と列挙の順をそろえる。"""
    result = deepcopy(schema)
    for _, rule, _ in walk_schema(result):
        for name in NOTES:
            rule.pop(name, None)
        kind = rule.get("type")
        if isinstance(kind, list):
            rule["type"] = kind[0] if len(kind) == 1 else sorted(kind)
        if isinstance(rule.get("required"), list):
            rule["required"].sort()
        # enum は選択肢の集合。各選択肢の内部や const の配列順は変えない。
        if isinstance(rule.get("enum"), list):
            rule["enum"].sort(key=render)
    return result


def tier_copy(scope, fields, name, base):
    """Tier A/B 内で馬行と同じ定義を重ねているときだけ、移行後の定義も反映する。"""
    if name not in fields:
        return False
    # 無制約の true を認めるのは、Tier 側で馬行の定義を重ねる箇所だけ。
    nested = inline(scope, fields, name, allow_true=True)
    if nested is True or not validation_fields(nested):
        return False
    if name == "nonselect_reason" and nested.keys() & {"oneOf", "anyOf", "allOf"}:
        check_reason_root(scope, nested)
    if same_json(constraints_only(nested), constraints_only(base)):
        return True
    # 型だけの制限は新しい値と矛盾しない場合にそのまま維持する。
    if validation_fields(nested).keys() == {"type"}:
        kind = nested["type"]
        types = set(kind) if isinstance(kind, list) else {kind}
        required = {"string"} if name == "band" else {"object", "null"}
        if required <= types:
            return False
    raise ValueError(f"Tier A/B の then.properties.{name} が馬行本体と異なります。独自制約を確認してください")


def props(**values):
    return {"properties": values, "required": list(values)}


def reason(code):
    return {"type": "object", **props(code={"const": code})}


def read_version(doc):
    versions = []
    for name in VERSION_KEYS:
        need(name in doc["required"] and name in doc["properties"], f"必須の{name}がありません")
        field = inline(doc, dict(doc["properties"]), name)
        need(isinstance(field.get("const"), str) and ("type" not in field or single_type(field, "string"))
             and set(field) <= NOTES | {"const", "type", "minLength", "maxLength"},
             f"{name}のconstまたは追加制約を確認してください")
        n = len(field["const"])
        for key in ("minLength", "maxLength"):
            if key in field:
                size = field[key]
                need(type(size) in (int, Decimal) and size >= 0 and size == Decimal(size).to_integral_value()
                     and (size <= n if key == "minLength" else size >= n),
                     f"{name}.{key} が元の版IDの長さ {n} と矛盾します")
        versions.append(field["const"])
    need(tuple(versions) in (R24, V62, V621), "版IDの組合せが不明です")
    return tuple(versions)


def pattern_exception(rule, name, extra, where):
    """既知の制限に限り、診断なし・順位なしまたは新しい所属名を許す。"""
    if rule is True or rule == {}:
        return rule
    message = f"{where} と {name} の重複制約を個別に確認してください"
    need(isinstance(rule, dict), message)
    allowed = {"type", "title", "description", "examples", "default", "$comment",
               "deprecated", "readOnly", "writeOnly"}
    expected = "array" if extra is None else "string"
    kinds = rule.get("type", expected)
    need(kinds == expected or (isinstance(kinds, list) and expected in kinds), message)
    if extra is None:
        need(set(rule) <= allowed | {"minItems", "maxItems", "items", "uniqueItems"}
             and rule.get("items") is not False and rule.get("maxItems", 1) >= 1, message)
        minimum = rule.get("minItems", 0)
        if same_json(minimum, 0):
            return rule
        need(same_json(minimum, 1), message)
        # 順位対象の馬に1件以上を要求する条件は、所属別の then に残してある。
        return {**rule, "minItems": 0}
    if name in VERSION_KEYS and "const" in rule:
        # 最上位の const も新版に固定する。既知の重複指定だけを同時に更新。
        index = VERSION_KEYS.index(name)
        need(rule["const"] in (R24[index], V62[index], V621[index]), message)
        allowed.add("const")
    if name == "code" and "enum" in rule:
        need(isinstance(rule["enum"], list) and all(isinstance(v, str) for v in rule["enum"])
             and set(rule["enum"]) in (PREVIOUS, PREVIOUS | {REFERENCE}), message)
    need(set(rule) <= allowed | {"enum", "pattern", "minLength", "maxLength"}, message)
    if not set(rule).intersection({"const", "enum", "pattern", "minLength", "maxLength"}):
        return rule
    return {"anyOf": [{"const": extra}, rule]}


def migrate_patterns(node, scope, targets, location, dialect):
    """同じオブジェクトの patternProperties だけを処理し、別名の欄は元の検査を保つ。"""
    patterns = node.get("patternProperties", {})
    need(isinstance(patterns, dict), f"{location}.patternProperties の形式が不正です")
    # PythonとJSON Schemaで共通に扱える、単純な名前・接頭辞・接尾辞だけを分割する。
    result, exceptions = {}, {}
    for expr, rule in patterns.items():
        where = f"{location}.patternProperties[{expr!r}]"
        try:
            regex = re.compile(expr)
        except re.error as exc:
            raise ValueError(f"{where} の正規表現を確認してください") from exc
        affected = []
        for name, extra in targets.items():
            if not regex.search(name):
                continue
            adjusted = overlapping_rule(scope, rule, name, extra, where, dialect)
            if adjusted is rule:
                continue
            need(re.fullmatch(r"\^?[a-zA-Z0-9_]+\$?", expr) is not None,
                 f"{where} は {name} と重なります。対象の制約を分けてください")
            check_copyable(rule, where)
            affected.append(name)
            exceptions.setdefault(name, []).append(adjusted)
        if affected:
            # 区別するのは名前の完全一致だけ。改行を含む別名、同じ接尾辞の別欄も元のまま。
            # 名前を除いた後に元の正規表現を検索する。^ と $ の位置は変えない。
            exclude = "|".join(affected)
            expr = rf"^(?!(?:{exclude})(?![\s\S]))[\s\S]*(?:{expr})"
        need(expr not in result, f"{where} の分割後のキーが重複します")
        result[expr] = rule
    for name, rules in exceptions.items():
        exact = rf"^{name}(?![\s\S])"
        need(exact not in result, f"{location} の {name} の完全一致条件が重複します")
        result[exact] = rules[0] if len(rules) == 1 else {"allOf": rules}
    if exceptions:
        node["patternProperties"] = result


def stop_choice(choices, kind, message, scope):
    """null 専用の枝を確定し、選出時の枝にだけ型を付ける。参照は定義元を変更しない。"""
    need(isinstance(choices, list) and len(choices) == 2, message)
    checked = []
    for branch in choices:
        need(isinstance(branch, dict), message)
        if "$ref" in branch:
            need(scope is not None, message)
            branch = inline(scope, {"branch": branch}, "branch")
        checked.append(validation_fields(branch))
    nulls = [i for i, part in enumerate(checked)
             if part and part.keys() <= {"type", "const", "enum"}
             and ("type" not in part or single_type(part, "null")) and part.get("const") is None
             and part.get("enum", [None]) == [None]]
    need(len(nulls) == 1, message)
    idx = 1 - nulls[0]
    part = checked[idx]
    allowed = ({"enum", "minLength", "maxLength", "pattern"} if kind == "string" else
               {"properties", "required", "additionalProperties", "propertyNames",
                "patternProperties", "minProperties", "maxProperties", "dependentRequired",
                "dependencies", "dependentSchemas", "unevaluatedProperties", "$defs", "definitions"})
    need(part.keys() <= allowed | {"type"}, message)
    types = part.get("type", [kind, "null"])
    types = types if isinstance(types, list) else [types]
    need(kind in types and all(t in (kind, "null") for t in types), message)
    if "enum" in part:
        need(all(mode in part["enum"] for mode in MODES), message)
    if "null" not in types:
        return choices
    result = list(choices)
    branch = choices[idx]
    # Draft 7 は $ref と並ぶ type を無視するため、参照を allOf 内に保持する。
    result[idx] = ({"type": kind, "allOf": [branch]} if "$ref" in branch
                   else {**branch, "type": kind})
    return result


def adjust_stop_rule(rule, name, where, *, scope=None):
    """停止時の特例を対象欄だけに加える。選出時の型・最低値は別の分岐で保証する。"""
    if rule is True or rule == {}:
        return rule
    message = f"{where} の {name} は選出時と停止時の値を個別確認してください"
    need(isinstance(rule, dict), message)
    reason = {"title", "description", "$comment", "deprecated", "default", "examples",
              "readOnly", "writeOnly", "type"}
    if name == "role_cap":
        kind = rule.get("type", "integer")
        need(set(rule) <= reason | {"minimum", "maximum", "exclusiveMinimum", "exclusiveMaximum"}
             and (kind in ("number", "integer") or
                  (isinstance(kind, list) and ("number" in kind or "integer" in kind)))
             and rule.get("maximum", 7) >= 7 and rule.get("exclusiveMaximum", 8) > 7, message)
        cap = rule.get("minimum", 0)
        need(not isinstance(cap, bool) and cap <= 1 and rule.get("exclusiveMinimum", -1) <= 0, message)
        if cap > 0 or rule.get("exclusiveMinimum") == 0:
            return {"anyOf": [{"const": 0}, rule]}
        return rule
    kind = "string" if name == "allocation_mode" else "object"
    adjusted = dict(rule)
    # type を外側で広げる前に、oneOf の両側が null と合致するのを防ぐ。
    union = set(rule) & {"anyOf", "oneOf"}
    if union:
        need(len(union) == 1 and set(rule) <= reason | union, message)
        keyword = next(iter(union))
        choices = stop_choice(rule[keyword], kind, message, scope)
        if keyword == "oneOf":
            adjusted[keyword] = choices
    elif kind == "string":
        need(set(rule) <= reason | {"enum", "minLength", "maxLength", "pattern"}, message)
        if "enum" in rule:
            need(set(MODES) <= set(rule["enum"]), message)
    else:
        # オブジェクトの子欄、件数、帯名の検査はそのまま使用する。
        need(set(rule) <= reason | {"properties", "required", "additionalProperties", "propertyNames",
             "patternProperties", "minProperties", "maxProperties", "dependentRequired",
             "dependencies", "dependentSchemas", "unevaluatedProperties", "$defs", "definitions",
             "$id", "$anchor"}, message)
    if "type" in rule:
        kinds = rule["type"] if isinstance(rule["type"], list) else [rule["type"]]
        need(kind in kinds, message)
        if "null" not in kinds:
            adjusted["type"] = [*kinds, "null"]
    if "enum" in rule and None not in rule["enum"]:
        adjusted["enum"] = [*rule["enum"], None]
    return rule if same_json(rule, adjusted) else adjusted


def migrate_reason(rule, scope, dialect, location, required):
    """通常馬の既存理由を保ち、分岐の内側・外側に重なる code の制約をそろえる。"""
    if rule is True or rule == {}:
        return
    need(isinstance(rule, dict), f"{location} の非選出理由の形式を確認してください")
    # null には properties と依存条件が作用しない。理由オブジェクトでは code が必須。
    migrate_layers(rule, scope_of(scope, rule), {"code": REFERENCE}, location,
                   dialect=dialect, required=required, primary=False)


def migrate_reason_choice(node, scope, dialect, location, chain, known):
    """理由の各層で object/null の2分岐を処理。object 直下の code は一度だけ更新。"""
    try:
        code = reason_code(scope, node)
        extend_enum(code, PREVIOUS, REFERENCE)
    except ValueError as exc:
        raise ValueError(f"{location} の理由分岐を確認してください。{exc}") from exc
    keyword = "anyOf" if "anyOf" in node else "oneOf"
    for i, item in enumerate(node[keyword]):
        if single_type(item, "object"):
            path = f"{location}.{keyword}[{i}]"
            # null には連動条件は作用しない。object で必須となる reason 等は外側でも有効。
            local = scope_of(scope, item)
            mandatory = guaranteed_keys(item, local, dialect, known, path)
            migrate_layers(item, local, {"code": REFERENCE}, path, dialect=dialect,
                           primary=True, known=mandatory, chain=chain)
            return mandatory
    raise ValueError(f"{location} の理由オブジェクトを特定できません")


def migrate_issues(scope, rule, where, *, name="validation_issues", branch=False, chain=()):
    """診断・公開・不足配列の allOf と文書内参照に限り、共通の旧下限1件を0件へ移す。"""
    original = rule
    if isinstance(rule, dict) and rule.keys() & set(REF_KEYS):
        token = (id(scope), rule.get("$ref"))
        need(token not in chain, f"{where} の配列が循環参照です")
        chain += (token,)
        rule = resolve_copy(scope, rule, where)
    if rule is True:
        return original
    need(isinstance(rule, dict), f"{where} の配列を確認してください")
    # 配列要素、条件式や部分一致の分岐は別の制約。そこにある minItems は変更しない。
    parts = rule.get("allOf")
    updated = rule
    if "allOf" in rule:
        need(isinstance(parts, list) and parts, f"{where}.allOf の形式を確認してください")
        here = scope_of(scope, rule)
        nested = [migrate_issues(here, part, f"{where}.allOf[{i}]", name=name, branch=branch, chain=chain)
                  for i, part in enumerate(parts)]
        if any(a is not b for a, b in zip(nested, parts)):
            updated = {**rule, "allOf": nested}
    # 選出状態別に明示された空配列専用の規定や、他の件数条件を保つ。
    if not branch or same_json(rule.get("minItems", 0), 1):
        direct = {k: v for k, v in rule.items()
                  if k not in {"allOf", "$id", "$anchor", "$defs", "definitions"}}
        adjusted = pattern_exception(direct, name, None, where)
        if adjusted is not direct:
            updated = {**updated, **adjusted}
    # 共有先を変更せず、実際に移行した箇所だけ参照を展開する。
    return original if updated is rule else updated


def overlapping_rule(scope, rule, name, extra, where, dialect):
    """重なる制約を共有定義から分離してから、既知の例外だけを作る。"""
    if name in ARRAY_FIELDS:
        return migrate_issues(scope, rule, where, name=name, branch=extra is BRANCH_ISSUES)
    source = rule
    if isinstance(rule, dict) and any(key in rule for key in REF_KEYS):
        rule = inline(scope, {name: rule}, name, allow_true=True)
    if name == "horses":
        if rule is True:
            return source
        need(rule is not False, f"{where} で必須欄 horses が禁止されています")
        need(isinstance(rule, dict), f"{where} の出走馬一覧を確認してください")
        fields, mandatory, evidence_parts = extra
        adjusted = deepcopy(rule)
        migrate_layers(adjusted, scope_of(scope, adjusted), fields, where, dialect=dialect,
                       primary=False, item_keys=mandatory, evidence_parts=evidence_parts)
        return source if same_json(adjusted, rule) else adjusted
    if name == "nonselect_reason":
        # 共有元や、同じルールを使っている別名の列を変更しない。
        adjusted = deepcopy(rule)
        migrate_reason(adjusted, scope, dialect, where, extra)
        return source if same_json(adjusted, rule) else adjusted
    if name in STOP_FIELDS:
        adjusted = adjust_stop_rule(rule, name, where, scope=scope)
    else:
        adjusted = pattern_exception(rule, name, extra, where)
    return source if adjusted is rule else adjusted


def adjust_fields(node, scope, targets, location, dialect):
    fields = node.get("properties", {})
    for name, extra in targets.items():
        if name in fields:
            fields[name] = overlapping_rule(scope, fields[name], name, extra,
                                            location + ".properties." + name, dialect)


def eligible_test(condition, location):
    """型や長さ等の条件が重なっても ELIGIBLE に完全一致する場合だけ認める。"""
    if not isinstance(condition, dict):
        return False
    if condition.get("const") != "ELIGIBLE" and condition.get("enum") != ["ELIGIBLE"]:
        return False
    meta = {"description", "title", "default", "examples", "readOnly", "writeOnly",
            "deprecated", "$comment", "$id", "$anchor", "$defs", "definitions"}
    kind = condition.get("type", "string")
    values = condition.get("enum", ["ELIGIBLE"])
    limits = {"minLength", "maxLength", "pattern"}
    need(set(condition) <= meta | {"type", "enum", "const"} | limits
         and all(scalar_test("ELIGIBLE", k, condition[k]) is True for k in condition.keys() & limits)
         and (kind == "string" or isinstance(kind, list) and "string" in kind)
         and condition.get("const", "ELIGIBLE") == "ELIGIBLE"
         and isinstance(values, list) and "ELIGIBLE" in values,
         f"{location}.if の eligibility の追加条件を個別確認してください")
    return True


def layer_reference(node, dialect, location):
    """必須欄の収集と制約の移行で同じ参照を辿る。見落としを成功扱いにしない。"""
    if "$ref" in node:
        link = node
        # Draft 7 は $ref と同階層の件数上限を評価しない。新規格では別途維持する。
        if "maxProperties" in node:
            link = {k: v for k, v in node.items() if k != "maxProperties"}
    elif "$dynamicRef" in node and "2020-12" in dialect:
        # この規格の文書内 JSON Pointer では動的アンカーに置き換わらない。
        link = {("$ref" if k == "$dynamicRef" else k): v for k, v in node.items()}
    else:
        need("$recursiveRef" not in node and "$dynamicRef" not in node,
             f"{location} の動的参照は個別確認してください")
        return None
    ref = link["$ref"]
    need(definition_path(ref) is not None,
         f"{location} の参照 {ref!r} は外部参照または対応外です")
    return link


def resolve_copy(scope, link, location):
    try:
        return inline(scope, {location: link}, location, allow_true=True)
    except ValueError as exc:
        raise ValueError(f"{location} を展開できません。{exc}") from exc


def evidence_shape(rule):
    """動的な参照先を共通の成立条件とみなさない。"""
    result = constraints_only(rule)
    for _, part, _ in walk_schema(result):
        if "$dynamicRef" in part or "$recursiveRef" in part:
            return None
    return result


def predicate_parts(rule, scope, location, chain=(), *, guaranteed=()):
    """判定用コピーだけを展開し、allOf で同時に成立する条件を順に調べる。"""
    if isinstance(rule, dict) and any(k in rule for k in REF_KEYS):
        key = (id(scope), rule.get("$ref"))
        need(key not in chain, f"{location} の循環参照")
        chain += (key,)
        rule = resolve_copy(scope, rule, location)
    if not isinstance(rule, dict):
        yield rule, scope
        return
    here = scope_of(scope, rule)
    # 同じリソース内で全ての根拠に掛かる制約を、判定側が丸ごと繰り返す
    # 場合だけ成立済みとする。配列の items、条件分岐、追加項目の扱いも含め、
    # allOf を分割する前に照合する。判定側の他の枝はこの後も別々に検査する。
    if guaranteed:
        shape = evidence_shape(rule)
        if shape is not None and any(here is base and same_json(shape, evidence_shape(fact))
                                     for fact, base in guaranteed):
            return
    part = {k: v for k, v in rule.items()
            if k not in NOTES and k not in {"allOf", "$id", "$anchor", "$defs", "definitions"}}
    if part:
        yield part, here
    for i, item in enumerate(rule.get("allOf", [])):
        yield from predicate_parts(item, here, f"{location}.allOf[{i}]", chain, guaranteed=guaranteed)


def presence_only(part, scope, known, location):
    """オブジェクト上で成立が確定する型と、値を制限しない properties だけを許す。"""
    kind = part.get("type", "object")
    if (part.keys() - {"required", "type", "properties"}
            or "object" not in (kind if isinstance(kind, list) else [kind])
            or not set(part.get("required", [])) <= known):
        return False
    for name, predicate in part.get("properties", {}).items():
        # {}、true、注釈だけの規則は値の有無・中身を問わない。
        try:
            parts = predicate_parts(predicate, scope, f"{location}.if.properties.{name}")
            if any(rule is not True for rule, _ in parts):
                return False
        except ValueError:
            # 独自の条件を必ず成立するものとみなさない。
            return False
    return True


def applies_to_target(when, scope, known, row, location):
    """必須項目だけで成立する条件、または既知の適格性条件を対象にする。"""
    guaranteed, eligible, row_only = True, False, row
    for part, here in predicate_parts(when, scope, location + ".if"):
        if part is True:
            continue
        if part is False:
            return False
        if not presence_only(part, here, known, location):
            guaranteed = False
        # 必須欄でも値は固定されない。適格性以外の値条件をこの近道で
        # 無視しない。Tier 等の組合せは reference_branches が別途調べる。
        if row:
            others = {k: v for k, v in part.get("properties", {}).items() if k != "eligibility"}
            if not presence_only({**part, "properties": others}, here, known, location):
                row_only = False
        if row and "eligibility" in part.get("properties", {}):
            value = part["properties"]["eligibility"]
            for test, _ in predicate_parts(value, here, location + ".if.properties.eligibility"):
                if eligible_test(test, location):
                    eligible = True
    return guaranteed or (row_only and eligible)


def guaranteed_keys(node, scope, dialect, initial, location):
    """同一オブジェクト内で必ず成立する連動条件・then の必須欄を変化がなくなるまで集める。"""
    required = set(initial)
    pending = [(node, scope, location)]
    waiting = {}
    conditions = []
    seen = set()
    draft7 = dialect == DRAFT7
    while pending or conditions:
        if not pending:
            pending.extend(ready_branches(conditions, required))
            if not pending:
                break
        current, base, path = pending.pop()
        if not isinstance(current, dict):
            continue
        link = layer_reference(current, dialect, path)
        if link is not None:
            key = (id(base), link["$ref"])
            if key not in seen:
                seen.add(key)
                pending.append((resolve_copy(base, link, path), base, path))
            continue
        here = scope_of(base, current)
        required.update(current.get("required", []))
        if "if" in current and "then" in current:
            conditions.append((current["if"], here, path, (current["then"], here, path + ".then")))
        pending.extend((layer, here, f"{path}.allOf[{i}]")
                       for i, layer in enumerate(current.get("allOf", [])))
        for label in (("dependencies",) if draft7 else ("dependentRequired", "dependentSchemas")):
            for trigger, child in current.get(label, {}).items():
                if isinstance(child, list):
                    child = {"required": child}
                waiting.setdefault(trigger, []).append((child, here, f"{path}.{label}.{trigger}"))
        for trigger in required.intersection(waiting):
            pending.extend(waiting.pop(trigger))
    return frozenset(required)


def fixed_test(predicate, scope, known, location, name):
    """同じ欄の allOf を照合する。型だけの条件から真偽値や Tier は推定しない。"""
    if name not in known:
        return None
    tier = name == "tier"
    expected = "string" if tier else "boolean"
    allowed = None
    for part, here in predicate_parts(predicate, scope, location + ".if"):
        if part is True:
            continue
        if (not isinstance(part, dict) or set(part) - {"type", "required", "properties"}
                or ("type" in part and not single_type(part, "object"))
                or not set(part.get("required", [])) <= known):
            return None
        for key, field in part.get("properties", {}).items():
            for rule, _ in predicate_parts(field, here, location + ".if.properties." + key):
                if rule is True:
                    continue
                if key != name:
                    # REF で成立し得る既知の馬行条件のみ。任意欄の制約は変更しない。
                    partner = {"public_candidate": "tier", "tier": "public_candidate"}.get(name)
                    if key not in known or key != partner or not isinstance(rule, dict):
                        return None
                    if key == "tier":
                        if ("type" in rule and not single_type(rule, "string")) or rule.keys() - {"type", "enum", "const"}:
                            return None
                        if "enum" in rule and (not isinstance(rule["enum"], list)
                                or not rule["enum"] or not all(isinstance(v, str) and v in ("A", "B", "C", "UNVERIFIED")
                                                              for v in rule["enum"])):
                            return None
                        if "const" in rule and rule["const"] not in ("A", "B", "C", "UNVERIFIED"):
                            return None
                    elif rule.keys() != {"type"} or not single_type(rule, "boolean"):
                        return None
                    continue
                if (not isinstance(rule, dict)
                        or rule.keys() - {"const", "type", "enum"}
                        or ("type" in rule and not single_type(rule, expected))):
                    return None
                # 1 == True など、Python の型をまたぐ等値判定で条件を緩めない。
                lists = []
                if "enum" in rule:
                    lists.append(rule["enum"])
                if "const" in rule:
                    lists.append([rule["const"]])
                for values in lists:
                    if not isinstance(values, list) or not values or any(
                            type(v) is not (str if tier else bool) for v in values):
                        return None
                    allowed = set(values) if allowed is None else allowed.intersection(values)
    if tier:
        return True if allowed == {"A", "B"} else None
    return next(iter(allowed)) if allowed and len(allowed) == 1 else None


def reference_branches(node, scope, known, location, dialect, evidence_parts=()):
    """参考馬の条件を Tier・好走根拠の件数・監査欄の有無と値に分けて照合する。

    判定できる条件だけを対象にする。元の if は変更しない。監査の真、存在だけを
    条件にした監査、独自の任意欄の明示値には、元の条件をそのまま適用する。
    """
    eligibility = {"A": "ELIGIBLE", "B": "ELIGIBLE", "C": "NO_EVIDENCE", "UNVERIFIED": "UNVERIFIED"}
    # 根拠は最大5系統。A/B の根拠は1件以上、C/未評価は0件。内容は仮定しない。
    cases = {(t, n, a): {"tier": t, "eligibility": status, "public_candidate": False,
                         "evidence": n, "audit": a}
             for t, status in eligibility.items()
             for n in (range(1, 6) if status == "ELIGIBLE" else (0,))
             for a in (None, False, True)}
    all_cases = set(cases)
    tested = set()
    optional = set()

    def count_limit(value):
        return (type(value) is int and value >= 0 or
                isinstance(value, Decimal) and value.is_finite() and value >= 0
                and value == value.to_integral_value())

    # 型が固定された必須欄。型と異なり、特定の値や文字数はここでは決めない。
    row_kinds = {"audit": "boolean", "public_candidate": "boolean", "tier": "string",
                 "eligibility": "string", "evidence": "array", "band": "string",
                 "horse_no": "integer", "family_review": "object", "counterevidence": "array",
                 "rank_reason": "string", "evidence_rank_reason": "string", "score_status": "string",
                 "rank_basis": "string", IDS: "array", "scores": "object", "score_evidence": "object",
                 "observed_sum": "integer", "observed_cap": "integer", "explanation": "string"}
    # 特定の馬番、所属、順位方式を仮定しない。移行後の全候補で成立する
    # 重複条件だけを確定扱いにする。例えば馬番1〜17の独自条件は含めない。
    common_values = {"horse_no": range(1, 19), "band": ("A", "B", "D", "REF"),
                     "rank_basis": ("SCORE", "EVIDENCE", "NOT_RANKED"),
                     "score_status": ("complete", "partial"),
                     "observed_sum": range(87), "observed_cap": range(87)}
    # 7項目は check_seven で、他の欄は全欄版の add_row_contract で保証。
    # 部分定義に合計・反証・説明等の条件を追加で仮定しない。
    full_row = set(ROW_FIELDS) <= known
    exact_keys = {"scores": SCORES, "score_evidence": SCORES}
    if full_row:
        common_values["total_score"] = (None, *range(87))
        exact_keys["family_review"] = set(SUPPORTS)
    matches_value = strict_matcher({})

    def common_member(name, field, rule, base, path):
        """必須の各欄で値に関係なく成立する条件のみを、参考馬にも共通と扱う。"""
        try:
            parts = tuple(predicate_parts(rule, base, path))
        except ValueError:
            return False  # 未対応の参照を全馬共通と判断せず、個別の条件を残す。
        if name == "scores":
            # 0点と欠測は別。上限の1点だけを除く条件や欠測限定は保持する。
            values = (None, *range(SCORE_LIMITS[field] + 1))
            return all(matches_value(test, v) is True for test, _ in parts
                       for v in values)
        if not full_row:
            return rule is True or rule == {}
        # add_row_contract が保証する範囲。各系統の状態や根拠の件数を推定しない。
        common = score_evidence_item() if name == "score_evidence" else {"type": "object"}
        for test, here in parts:
            if test is True:
                continue
            if not isinstance(test, dict):
                return False
            for key, value in test.items():
                if key == "type":
                    if "object" not in (value if isinstance(value, list) else [value]):
                        return False
                elif implied_item(key, value, ((common, here),), dialect, scope=here, context=test) is not True:
                    return False
        return True

    def evaluate(rule, base, path, name=None):
        # 一つの条件を満たす状態の集合を返す。未対応の条件は空集合と区別する。
        matches = all_cases.copy()
        facts = evidence_parts if name == "evidence_item" else ()
        for part, here in predicate_parts(rule, base, path, guaranteed=facts):
            if isinstance(part, bool):
                if not part:
                    matches.clear()
                continue
            if not isinstance(part, dict):
                return None
            if name in common_values and all(matches_value(part, v) is True for v in common_values[name]):
                # 例：anyOf で整数と欠測を分けたときは両方を合わせて確認する。
                continue
            if name == "total_score":
                return None  # 欠測だけ、既知点だけ等の個別条件は維持する。
            for key, value in part.items():
                if key == "not":
                    negative = evaluate(value, here, path + ".not", name)
                    if negative is None:
                        return None
                    matches.difference_update(negative)
                elif key == "if":
                    # 条件の中の if は成立した側だけを適用。監査欄の省略と false を分ける。
                    choice = evaluate(value, here, path + ".if", name)
                    if choice is None:
                        return None
                    for side, subset in (("then", choice), ("else", all_cases - choice)):
                        if side in part and subset:
                            passing = evaluate(part[side], here, path + "." + side, name)
                            if passing is None:
                                return None
                            matches.difference_update(subset - passing)
                elif key in ("then", "else"):
                    continue
                elif key in ("anyOf", "oneOf"):
                    groups = [evaluate(item, here, f"{path}.{key}[{i}]", name)
                              for i, item in enumerate(value)]
                    if not groups or None in groups:
                        return None
                    if key == "anyOf":
                        matches.intersection_update(set().union(*groups))
                    else:
                        matches = {c for c in matches if sum(c in g for g in groups) == 1}
                elif key == "type":
                    kind = "object" if name in (None, "evidence_item") else row_kinds[name]
                    types = value if isinstance(value, list) else [value]
                    if kind not in types and not (kind == "integer" and "number" in types):
                        if name == "evidence_item":
                            matches.clear()
                            continue
                        return None
                elif name == "evidence_item":
                    # 共通の items が実際に保証する条件と一致する場合に限る。
                    # 例：全ての根拠に evidence_id が必須ならその重複指定は件数を変えない。
                    if implied_item(key, value, evidence_parts, dialect, scope=here, context=part) is not True:
                        return None
                elif name is None and key == "required":
                    if set(value) - known - {"audit"}:
                        return None
                    if "audit" in value:
                        tested.add("audit")
                        matches = {c for c in matches if c[2] is not None}
                elif name is None and key in ("properties", "patternProperties"):
                    for field, test in value.items():
                        if key == "patternProperties":
                            # 単独名の完全一致だけを properties と同じように読む。別欄にも
                            # 適用されうる任意の式は、該当欄を推定して条件を緩めない。
                            literal = re.fullmatch(r"\^([A-Za-z_][A-Za-z_0-9]*)\$", field)
                            if not literal:
                                if test is True or test == {}:
                                    continue
                                return None
                            field = literal[1]
                        if field != "audit" and field not in known:
                            if test is not True and test != {}:
                                optional.add(field)
                            continue
                        if field not in row_kinds and field not in common_values:
                            if test is True or test == {}:
                                continue
                            return None
                        if test is True or test == {}:
                            continue
                        tested.add(field)
                        possible = evaluate(test, here, path + "." + key + "." + field, field)
                        if possible is None:
                            return None
                        # properties は省略時にも成立する。required は別に評価する。
                        if field == "audit":
                            possible.update(c for c in all_cases if c[2] is None)
                        matches.intersection_update(possible)
                elif name in exact_keys and key in ("properties", "patternProperties", "additionalProperties"):
                    # 追加欄の扱いは、この層で名前やパターンが実際に一致するかで決まる。
                    for field in exact_keys[name]:
                        if key == "properties":
                            rules = (value[field],) if field in value else ()
                        elif key == "patternProperties":
                            rules = (v for rx, v in value.items() if re.search(rx, field))
                        else:
                            covered = field in part.get("properties", {}) or any(
                                re.search(rx, field) for rx in part.get("patternProperties", {}))
                            rules = () if covered else (value,)
                        if not all(common_member(name, field, r, here, path + "." + key + "." + field)
                                   for r in rules):
                            return None
                elif name in exact_keys and key in ("required", "minProperties", "maxProperties", "propertyNames"):
                    keys = exact_keys[name]
                    if key == "required":
                        if not set(value) <= keys:
                            return None
                    elif key == "propertyNames":
                        if not all(matches_value(value, k) is True for k in keys):
                            return None
                    elif not count_limit(value) or not (len(keys) >= value if key == "minProperties" else len(keys) <= value):
                        return None
                elif full_row and name in ("rank_reason", "evidence_rank_reason", "explanation") and key == "minLength":
                    if not count_limit(value) or value > 1:
                        return None
                elif full_row and name == "counterevidence" and key in ("minItems", "maxItems"):
                    if not count_limit(value) or (value > 0 if key == "minItems" else value < 1):
                        return None
                elif name == "evidence" and key in ("minItems", "maxItems"):
                    if not count_limit(value):
                        return None
                    matches = {c for c in matches if (c[1] >= value if key == "minItems" else c[1] <= value)}
                elif name == "evidence" and key in ("const", "enum"):
                    if not same_json(value, [] if key == "const" else [[]]):
                        return None
                    matches = {c for c in matches if c[1] == 0}
                elif name == "evidence" and key == "uniqueItems" and isinstance(value, bool):
                    # 全ての好走根拠は馬内で一意な evidence_id を持つ。
                    continue
                elif name == "evidence" and key in ("minContains", "maxContains"):
                    # 同じ層の contains に対してだけ有効。Draft 7 では両方とも無効。
                    continue
                elif name == "evidence" and key in ("items", "contains"):
                    # 共通の要素型は確定している。個別の中身に左右される条件は推測しない。
                    supported = evaluate(value, here, path + "." + key, "evidence_item")
                    if supported is None or (supported and supported != all_cases):
                        return None
                    if key == "items":
                        if not supported:
                            matches = {c for c in matches if c[1] == 0}
                    else:
                        low = 1 if dialect == DRAFT7 else part.get("minContains", 1)
                        high = 5 if dialect == DRAFT7 else part.get("maxContains", 5)
                        if not count_limit(low) or not count_limit(high):
                            return None
                        matches = {c for c in matches if low <= (c[1] if supported else 0) <= high}
                elif name in ("tier", "eligibility") and key in ("minLength", "maxLength", "pattern"):
                    matches = {c for c in matches if scalar_test(cases[c][name], key, value) is True}
                elif name in common_values and key in ("const", "enum", "minLength", "maxLength", "pattern",
                                                        "minimum", "maximum", "exclusiveMinimum", "exclusiveMaximum"):
                    if not all(scalar_test(v, key, value) is True for v in common_values[name]):
                        return None
                elif name in ("tier", "eligibility", "public_candidate", "audit") and key in ("const", "enum"):
                    values = [value] if key == "const" else value
                    kind = bool if name in ("audit", "public_candidate") else str
                    if not isinstance(values, list) or not values or any(type(v) is not kind for v in values):
                        return None
                    matches = {c for c in matches if cases[c][name] in values}
                else:
                    return None
        return matches

    def audit_choice(rule, base, path):
        # 内側の判定欄は外側の適用範囲や移行条件に加えない。
        nonlocal tested, optional
        saved = tested, optional
        tested, optional = set(), set()
        try:
            choice = evaluate(rule, base, path)
            return None if optional else choice
        finally:
            tested, optional = saved

    def accepts_empty_ids(rule, base, path, *, row=False, chain=(), case=None, mask=False):
        """監査中の馬行と順位用IDを三値判定。mask 時はIDの中身だけを未知とする。"""
        if isinstance(rule, dict) and "$ref" in rule:
            token = (id(base), rule["$ref"], row)
            if token in chain:
                return None
            chain += (token,)
        verdicts = []
        def nested(child, here, label):
            return accepts_empty_ids(child, here, path + label, row=row, chain=chain,
                                     case=case, mask=mask)

        for part, here in predicate_parts(rule, base, path):
            if isinstance(part, bool):
                verdicts.append(part)
                continue
            for key, value in part.items():
                result = None
                if key == "not":
                    allowed = nested(value, here, ".not")
                    if allowed is not None:
                        result = not allowed
                elif key in ("anyOf", "oneOf"):
                    tests = [nested(item, here, f".{key}[{i}]")
                             for i, item in enumerate(value)]
                    if key == "anyOf":
                        result = True if True in tests else None if None in tests else False
                    else:
                        n = tests.count(True)
                        result = False if n > 1 else None if None in tests else n == 1
                elif key == "if":
                    match = nested(value, here, ".if")
                    if match is not None:
                        side = "then" if match else "else"
                        result = nested(part.get(side, True), here, "." + side)
                    else:
                        # 馬の追加条件が不明でも、両方が [] を許さないなら
                        # その監査は有効。片側でも結論が違えば個別条件として保つ。
                        yes = nested(part.get("then", True), here, ".then")
                        no = nested(part.get("else", True), here, ".else")
                        if yes is no:
                            result = yes
                elif key in ("then", "else"):
                    continue  # 同じ層の if で到達した側だけを使う。
                elif row:
                    # 同じ馬行の Tier・適格性・根拠件数と監査の値を照合する。
                    # 任意欄や rank_basis 等の個別値は、否定の内側でも仮定しない。
                    field = IDS if key == "properties" else "^" + IDS + "$"
                    if key in ("properties", "patternProperties"):
                        others = {k: v for k, v in value.items() if k != field}
                        if others:
                            choice = audit_choice({key: others}, here, path)
                            if choice is None or (case is None and choice != all_cases):
                                verdicts.append(None)
                            else:
                                verdicts.append(case is None or case in choice)
                        if field not in value:
                            continue
                        if not mask:
                            result = accepts_empty_ids(value[field], here, path + "." + key + "." + field,
                                                       chain=chain)
                    elif key == "required" and set(value) <= known | ({"audit"} if case else set()):
                        result = True  # case を指定するのは audit が明示的に真の馬行のみ。
                    elif case and key == ("dependencies" if dialect == DRAFT7 else "dependentSchemas"):
                        for trigger, dependency in value.items():
                            if trigger not in known and trigger != "audit":
                                verdicts.append(None)
                                continue
                            if isinstance(dependency, list):
                                dependency = {"required": dependency}
                            verdicts.append(nested(dependency, here, "." + key + "." + trigger))
                        continue
                    elif key == "type" and "object" in (value if isinstance(value, list) else [value]):
                        result = True
                elif key in ("minItems", "maxItems") and count_limit(value):
                    result = key == "maxItems" or value == 0
                elif key == "type":
                    result = "array" in (value if isinstance(value, list) else [value])
                elif key == "contains":
                    result = dialect != DRAFT7 and same_json(part.get("minContains", 1), 0)
                elif key in ("minContains", "maxContains", "items", "prefixItems",
                             "additionalItems", "unevaluatedItems", "uniqueItems"):
                    result = True
                elif key in ("const", "enum"):
                    # この時点で検査対象は空の順位用ID配列と確定している。
                    # ほかの配列が列挙されていても、[] との完全一致だけで判定できる。
                    result = scalar_test([], key, value)
                elif key in ("minLength", "maxLength", "pattern", "minimum", "maximum", "multipleOf",
                             "exclusiveMinimum", "exclusiveMaximum", "properties", "patternProperties",
                             "required", "additionalProperties", "propertyNames", "minProperties",
                             "maxProperties", "dependencies", "dependentSchemas", "dependentRequired",
                             "unevaluatedProperties"):
                    # オブジェクト・数値・文字列の条件は配列に対して常に成立する。
                    result = True
                verdicts.append(result)
        return False if False in verdicts else None if None in verdicts else True

    def has_audit_limit(rule, base, path, active):
        """監査有効時に順位用 ID の制限が実際に発動する状態だけを返す。"""
        constrained = set()
        if not active:
            return constrained
        for part, here in predicate_parts(rule, base, path):
            if part is False:
                return active.copy()
            if not isinstance(part, dict):
                continue
            # properties と全ての一致パターンは同時に適用される。名前が似た
            # 別の項目や、if の判定だけに現れる件数制限はここに加えない。
            rules = []
            if IDS in part.get("properties", {}):
                rules.append((part["properties"][IDS], path + ".properties." + IDS))
            for expr, test in part.get("patternProperties", {}).items():
                if re.search(expr, IDS):
                    rules.append((test, f"{path}.patternProperties[{expr!r}]"))
            for ids, where in rules:
                if accepts_empty_ids(ids, here, where) is False:
                    return active.copy()
            # 必須の順位用 ID に対する条件が馬行ごと否定・選択された場合も確認する。
            if part.keys() & {"not", "anyOf", "oneOf", "if", "dependencies", "dependentSchemas"}:
                if accepts_empty_ids(part, here, path, row=True) is False:
                    return active.copy()
                # 全馬共通でない場合は同じ馬行の監査だけを対象にする。
                # IDの中身を問わず禁止されるときは、IDの監査とはみなさない。
                for case in active - constrained:
                    if (accepts_empty_ids(part, here, path, row=True, case=case) is False
                            and accepts_empty_ids(part, here, path, row=True, case=case, mask=True) is None):
                        constrained.add(case)
            if "if" in part:
                # 監査有効の同じ馬で実際に到達できる枝だけを判定する。
                # 任意欄の値に依存する分岐からは、監査制限の存在を推測しない。
                choice = audit_choice(part["if"], here, path + ".if")
                if choice is None:
                    continue
                for side, subset in (("then", active & choice), ("else", active - choice)):
                    if side in part and subset:
                        constrained.update(has_audit_limit(part[side], here, path + "." + side, subset))
        return constrained

    def audit_guard(pairs):
        """省略時と、通常側と確定した明示的な偽だけに参考馬の例外を適用する。"""
        absent = {"not": {"required": ["audit"]}}
        if not pairs:
            return absent
        if pairs == {(t, n) for t, n, _ in all_cases}:
            return {"properties": {"audit": {"const": False}}}
        options = []
        for tier in eligibility:
            counts = sorted(n for t, n in pairs if t == tier)
            if not counts:
                continue
            fields = {"tier": {"const": tier}}
            if set(counts) != {n for t, n, _ in all_cases if t == tier}:
                # 件数に飛びがあっても、間にある独自の監査規定は緩めない。
                fields["evidence"] = {"anyOf": [{"minItems": n, "maxItems": n} for n in counts]}
            options.append(props(**fields))
        return {"anyOf": [absent, {**props(audit={"const": False}), "anyOf": options}]}

    positive = evaluate(node["if"], scope, location + ".if")
    if positive is None:
        return {}, None
    if not (tested or optional):
        # 必須名を not で否定した else、oneOf で包んだ then も、
        # 値によらず同じ枝が全馬に適用されるときだけ移行する。
        if positive == all_cases and applies_to_target(node["if"], scope, known, True, location):
            return {}, None
        if positive and positive != all_cases:
            return {}, None
        side = "then" if positive else "else"
        return {side: set(eligibility)}, props(band={"const": "REF"})
    guards = []
    ordinary = all_cases
    if "audit" in tested:
        # 真と偽で行き先が変わる各馬について、同じ Tier・同じ根拠件数で
        # 監査有効側の制限を調べる。別の馬だけにかかる監査からは推定しない。
        switched = {(t, n, True) for t, n, flag in all_cases if flag is False
                    and ((t, n, False) in positive) != ((t, n, True) in positive)}
        pairs = set()
        for side, group in (("then", positive), ("else", all_cases - positive)):
            strict = has_audit_limit(node.get(side, True), scope, location + "." + side, switched & group)
            if not strict:
                continue
            pairs.update((t, n) for t, n, _ in strict)
            # 例「監査有効かつ Tier A なら厳格、ほかは通常」では Tier B は
            # 省略・真・偽の全てで通常側。存在だけで発動する監査は除く。
            pairs.update((t, n) for t, n, flag in all_cases if flag is False
                         and all((t, n, a) not in group for a in (None, False, True)))
        guards.append(audit_guard(pairs))
        ordinary = {c for c in all_cases if (c[2] is None and "audit" not in known)
                    or (c[2] is False and c[:2] in pairs)}
    if optional:
        guards.append({"not": {"anyOf": [{"required": [k]} for k in sorted(optional)]}})
    if guards or "evidence" in tested:
        # 上記の例外は参考馬に閉じ、通常馬や明示した監査の条件を変えない。
        guards.append(props(band={"const": "REF"}))
    branches = {}
    for side, group in (("then", positive), ("else", all_cases - positive)):
        tiers = {t for t, n, flag in group & ordinary}
        if tiers:
            branches[side] = tiers
    return branches, {"allOf": guards} if guards else None


def update_array_items(node, scope, targets, mandatory, path, dialect, chain, evidence_parts):
    """出走馬一覧に重なる items を行単位で変換する。件数を数える条件は別扱い。"""
    def update(container, key, label):
        raw = container[key]
        if raw is True:
            return
        need(isinstance(raw, dict), f"{label} の馬行の制約を確認してください")
        rule = resolve_copy(scope, raw, label)
        if rule is True:
            return
        changed = deepcopy(rule)
        migrate_layers(changed, scope_of(scope, changed), targets, label,
                       dialect=dialect, primary=False, row=True, required=mandatory,
                       chain=chain, evidence_parts=evidence_parts)
        if not same_json(rule, changed):
            container[key] = changed

    if "items" in node:
        if isinstance(node["items"], list):
            need("2020-12" not in dialect, f"{path}.items の形式を確認してください")
            for i in range(len(node["items"])):
                update(node["items"], i, f"{path}.items[{i}]")
            if "additionalItems" in node:
                update(node, "additionalItems", path + ".additionalItems")
        else:
            update(node, "items", path + ".items")
    if "2020-12" in dialect:
        for i in range(len(node.get("prefixItems", []))):
            update(node["prefixItems"], i, f"{path}.prefixItems[{i}]")
    if isinstance(node.get("contains"), dict):
        need(not node["contains"], f"{path}.contains の件数条件は個別確認してください")


def state_guard(states):
    """確定した組だけに移行後の制約を適用する。未確定の組は元の個別条件を維持する。"""
    flags = {on for on, _ in states}
    roles = {role for _, role in states}
    if len(states) == len(flags) * len(roles):
        tests = {}
        if len(flags) == 1:
            tests["selection_enabled"] = {"const": next(iter(flags))}
        if len(roles) == 1:
            tests["ai_role"] = {"const": next(iter(roles))}
        return props(**tests)
    return {"anyOf": [props(selection_enabled={"const": on}, ai_role={"const": role})
                      for on, role in states]}


def migrate_layers(node, scope, targets, location, *, dialect, required=(), primary=True,
                   row=False, chain=(), known=None, item_keys=None, primary_tiers=(), states=NORMAL_STATES,
                   evidence_parts=()):
    """同一対象の allOf・必須項目の連動条件を処理。共有先は変更時だけ展開する。"""
    dialect = dialect.removesuffix("#")
    if item_keys is not None:
        # 主定義の items, prefixItems, contains は patch で個別検査する。
        known = frozenset()
        if not primary:
            update_array_items(node, scope, targets, item_keys, location, dialect, chain, evidence_parts)
    else:
        if known is None:
            known = guaranteed_keys(node, scope, dialect, required, location)
        if "code" in targets and node.keys() & {"anyOf", "oneOf"}:
            known = migrate_reason_choice(node, scope, dialect, location, chain, known)
        if not primary:
            adjust_fields(node, scope, targets, location, dialect)
        migrate_patterns(node, scope, targets, location, dialect)

    branches = {}
    modes = {}
    reference_guard = None
    conditional = False
    if "if" in node and item_keys is None:
        when = node["if"]
        full = not row and "validation_issues" in targets and set(NORMAL_KEYS) <= known
        if full:
            # 選出可否と役割を同時に固定する。入れ子では親から到達する組だけを評価。
            for on, ai in states:
                match = normal_condition(when, scope, dialect, enabled=on, role=ai)
                if match is None:
                    conditional = True
                    continue
                side = "then" if match else "else"
                need(node.get(side) is not False,
                     f"{location}.{side} が {ai} の通常回答の必須23項目を同時に許可しません")
                modes.setdefault(side, []).append((on, ai))
            for side, subset in modes.items():
                # 役割限定の上限や停止専用の欄に通常用の一律補正をかけない。
                branches[side] = targets if tuple(subset) == NORMAL_STATES else {
                    **{k: targets[k] for k in (*VERSION_KEYS, "horses")},
                    "validation_issues": BRANCH_ISSUES}
        elif "then" in node and applies_to_target(when, scope, known, row, location):
            branches["then"] = targets
        if row:
            sides, reference_guard = reference_branches(node, scope, known, location, dialect, evidence_parts)
            for side, tiers in sides.items():
                # 主定義の then は tier_fields と tier_copy が同一性を検査したあとで移す。
                if side == "then" and any(node.get("then") is item for item in primary_tiers):
                    continue
                # C・未評価だけの枝は元から順位対象外。空配列専用・NOT_RANKED専用の
                # 定義はそのまま残し、所属・非選出理由だけを移行する。
                branches[side] = targets if tiers & {"A","B"} else {
                    k: v for k, v in targets.items() if k not in (IDS, "rank_basis")}
        elif (not full and not branches and "horses" in targets
              and fixed_test(when, scope, known, location, "selection_enabled") is not None):
            # 選出の有無で分かれる制約は馬行だけ確認し、個別の枠条件は維持する。
            branches = {k: {"horses": targets["horses"]} for k in ("then", "else")}
    for branch, affected in branches.items():
        if branch not in node:
            continue
        path = location + "." + branch
        trail = chain
        raw = node[branch]
        if row and raw is False and reference_guard is not None:
            # 明示的に禁止した監査の枝に移行対象の制約はない。
            continue
        if isinstance(raw, dict) and "$ref" in raw:
            key = (id(scope), raw["$ref"])
            need(key not in chain, f"{path} の循環参照")
            trail = chain + (key,)
        original = resolve_copy(scope, raw, path)
        if original is not True:
            changed = deepcopy(original)
            migrate_layers(changed, scope_of(scope, changed), affected, path, dialect=dialect,
                           required=known, primary=False, row=row, chain=trail, primary_tiers=primary_tiers,
                           states=modes.get(branch, states), evidence_parts=evidence_parts)
            if not same_json(original, changed):
                if conditional:
                    # 他方で件数・内容に依存する診断や馬行の条件を緩めない。
                    # 共通の版IDだけは同じ旧制限を移行し、旧版への逆戻りを避ける。
                    fallback = deepcopy(original)
                    migrate_layers(fallback, scope_of(scope, fallback),
                                   {k: targets[k] for k in VERSION_KEYS}, path,
                                   dialect=dialect, required=known, primary=False, chain=trail)
                    if not same_json(changed, fallback):
                        check_copyable(original, path)
                        guard = state_guard(modes[branch])
                        changed = {"if": guard, "then": changed,
                                   "else": raw if same_json(original, fallback) else fallback}
                elif reference_guard is not None:
                    check_copyable(raw, path)
                    changed = {"if": reference_guard, "then": changed, "else": raw}
                node[branch] = changed
    layers = node.get("allOf", [])
    children = [(layers, i, f"{location}.allOf[{i}]") for i in range(len(layers))]
    # 任意欄だけで発動するスキーマや、必須キー名を列挙した配列には手を加えない。
    keyword = "dependencies" if dialect == DRAFT7 else "dependentSchemas"
    table = node.get(keyword, {})
    for key, child in table.items():
        if key in known and isinstance(child, (dict, bool)):
            children.append((table, key, f"{location}.{keyword}.{key}"))
    for container, index, path in children:
        child = container[index]
        if isinstance(child, bool):
            need(child, f"{path} の false 条件が全件を拒否します")
            continue
        link = layer_reference(child, dialect, path)
        if link is not None:
            key = (id(scope), link["$ref"])
            need(key not in chain, f"{path} の循環参照 {link['$ref']}")
            copied = resolve_copy(scope, link, path)
            if copied is True:
                continue
            migrated = deepcopy(copied)
            migrate_layers(migrated, scope, targets, path, dialect=dialect,
                           primary=False, row=row, chain=chain + (key,), known=known,
                           item_keys=item_keys, primary_tiers=primary_tiers, states=states,
                           evidence_parts=evidence_parts)
            if not same_json(copied, migrated):
                if dialect != DRAFT7 and "maxProperties" in child:
                    migrated = {"maxProperties": child["maxProperties"], "allOf": [migrated]}
                container[index] = migrated
            continue
        migrate_layers(child, scope_of(scope, child), targets, path, dialect=dialect,
                       primary=False, row=row, chain=chain, known=known,
                       item_keys=item_keys, primary_tiers=primary_tiers, states=states,
                       evidence_parts=evidence_parts)


def normal_fields(doc):
    fields = doc["properties"]
    targets = {name: None for name in ARRAY_FIELDS if name in fields}
    targets.update({name: value for name, value in STOP_FIELDS.items() if name in fields})
    need("validation_issues" in fields, "通常出力のvalidation_issues定義がありません")
    # 型のない部分定義にも配列を明記する。配列要素と上限の検査は維持する。
    for name in ARRAY_FIELDS:
        if name not in fields:
            continue
        old = inline(doc, fields, name, allow_true=True)
        if old is True:
            old = {}
        where = "通常回答.properties." + name
        adjusted = migrate_issues(doc, old, where, name=name)
        fields[name] = {**adjusted, "type": "array", "minItems": 0}
    adjust_fields(doc, doc, {key: val for key, val in targets.items() if key in STOP_FIELDS}, "通常回答", doc["$schema"])
    if "validation_issues" not in doc["required"]:
        doc["required"].append("validation_issues")
    if fields.keys() >= set(NORMAL_KEYS):
        doc["required"].extend(name for name in NORMAL_KEYS if name not in doc["required"])
    return targets


# 旧設定が欄名だけを定義していても、版6.2.1の値域・出力構造を守る。
SCORE_LIMITS = {"H1": 26, "H2": 17, "H3": 12, "H4": 11, "H5": 6, "V2": 10, "V5": 4}
ROW_FIELDS = ("horse_no,band,tier,eligibility,family_review,evidence,counterevidence,scores,"
              "score_evidence,score_status,total_score,observed_sum,observed_cap,rank_basis,"
              "rank_reason,evidence_rank_evidence_ids,evidence_rank_reason,explanation").split(",")
PUBLIC_FIELDS = ["public_candidate", "nonselect_reason"]
SUPPORTS = ["ability", "market", "gap", "win_place", "similar_value"]
ACCEL_METRICS = ("win_odds", "place_min", "place_max")
ACCEL_OBSERVATION = "支持加速（12→9→6分）"
OTHER_OBSERVATION = "市場比較（支持加速を根拠にしない）"


# yellow_621._race_id_valid と PHP の TEXT_CONTENT に合わせ、文字列を変更せず検査。
# Unicode 15.0.0 の Z・M・Cc・Cf と空白字5種を連続区間にまとめた。
# Python re と JSON Schema の共通部分を使用。出力は実行環境の Unicode 版に依存しない。
_TEXT_PATTERN = (
    "[^\u0000-\u0020\u007f-\u00a0\u00ad\u0300-\u036f\u0483-\u0489\u0591-\u05bd\u05bf\u05c1-\u05c2"
    "\u05c4-\u05c5\u05c7\u0600-\u0605\u0610-\u061a\u061c\u064b-\u065f\u0670\u06d6-\u06dd"
    "\u06df-\u06e4\u06e7-\u06e8\u06ea-\u06ed\u070f\u0711\u0730-\u074a\u07a6-\u07b0\u07eb-\u07f3"
    "\u07fd\u0816-\u0819\u081b-\u0823\u0825-\u0827\u0829-\u082d\u0859-\u085b\u0890-\u0891"
    "\u0898-\u089f\u08ca-\u0903\u093a-\u093c\u093e-\u094f\u0951-\u0957\u0962-\u0963\u0981-\u0983"
    "\u09bc\u09be-\u09c4\u09c7-\u09c8\u09cb-\u09cd\u09d7\u09e2-\u09e3\u09fe\u0a01-\u0a03"
    "\u0a3c\u0a3e-\u0a42\u0a47-\u0a48\u0a4b-\u0a4d\u0a51\u0a70-\u0a71\u0a75\u0a81-\u0a83"
    "\u0abc\u0abe-\u0ac5\u0ac7-\u0ac9\u0acb-\u0acd\u0ae2-\u0ae3\u0afa-\u0aff\u0b01-\u0b03"
    "\u0b3c\u0b3e-\u0b44\u0b47-\u0b48\u0b4b-\u0b4d\u0b55-\u0b57\u0b62-\u0b63\u0b82\u0bbe-\u0bc2"
    "\u0bc6-\u0bc8\u0bca-\u0bcd\u0bd7\u0c00-\u0c04\u0c3c\u0c3e-\u0c44\u0c46-\u0c48\u0c4a-\u0c4d"
    "\u0c55-\u0c56\u0c62-\u0c63\u0c81-\u0c83\u0cbc\u0cbe-\u0cc4\u0cc6-\u0cc8\u0cca-\u0ccd"
    "\u0cd5-\u0cd6\u0ce2-\u0ce3\u0cf3\u0d00-\u0d03\u0d3b-\u0d3c\u0d3e-\u0d44\u0d46-\u0d48"
    "\u0d4a-\u0d4d\u0d57\u0d62-\u0d63\u0d81-\u0d83\u0dca\u0dcf-\u0dd4\u0dd6\u0dd8-\u0ddf"
    "\u0df2-\u0df3\u0e31\u0e34-\u0e3a\u0e47-\u0e4e\u0eb1\u0eb4-\u0ebc\u0ec8-\u0ece\u0f18-\u0f19"
    "\u0f35\u0f37\u0f39\u0f3e-\u0f3f\u0f71-\u0f84\u0f86-\u0f87\u0f8d-\u0f97\u0f99-\u0fbc"
    "\u0fc6\u102b-\u103e\u1056-\u1059\u105e-\u1060\u1062-\u1064\u1067-\u106d\u1071-\u1074"
    "\u1082-\u108d\u108f\u109a-\u109d\u115f-\u1160\u135d-\u135f\u1680\u1712-\u1715\u1732-\u1734"
    "\u1752-\u1753\u1772-\u1773\u17b4-\u17d3\u17dd\u180b-\u180f\u1885-\u1886\u18a9\u1920-\u192b"
    "\u1930-\u193b\u1a17-\u1a1b\u1a55-\u1a5e\u1a60-\u1a7c\u1a7f\u1ab0-\u1ace\u1b00-\u1b04"
    "\u1b34-\u1b44\u1b6b-\u1b73\u1b80-\u1b82\u1ba1-\u1bad\u1be6-\u1bf3\u1c24-\u1c37\u1cd0-\u1cd2"
    "\u1cd4-\u1ce8\u1ced\u1cf4\u1cf7-\u1cf9\u1dc0-\u1dff\u2000-\u200f\u2028-\u202f\u205f-\u2064"
    "\u2066-\u206f\u20d0-\u20f0\u2800\u2cef-\u2cf1\u2d7f\u2de0-\u2dff\u3000\u302a-\u302f"
    "\u3099-\u309a\u3164\ua66f-\ua672\ua674-\ua67d\ua69e-\ua69f\ua6f0-\ua6f1\ua802\ua806"
    "\ua80b\ua823-\ua827\ua82c\ua880-\ua881\ua8b4-\ua8c5\ua8e0-\ua8f1\ua8ff\ua926-\ua92d"
    "\ua947-\ua953\ua980-\ua983\ua9b3-\ua9c0\ua9e5\uaa29-\uaa36\uaa43\uaa4c-\uaa4d\uaa7b-\uaa7d"
    "\uaab0\uaab2-\uaab4\uaab7-\uaab8\uaabe-\uaabf\uaac1\uaaeb-\uaaef\uaaf5-\uaaf6\uabe3-\uabea"
    "\uabec-\uabed\ufb1e\ufe00-\ufe0f\ufe20-\ufe2f\ufeff\uffa0\ufff9-\ufffb\U000101fd\U000102e0"
    "\U00010376-\U0001037a\U00010a01-\U00010a03\U00010a05-\U00010a06\U00010a0c-\U00010a0f"
    "\U00010a38-\U00010a3a\U00010a3f\U00010ae5-\U00010ae6\U00010d24-\U00010d27\U00010eab-\U00010eac"
    "\U00010efd-\U00010eff\U00010f46-\U00010f50\U00010f82-\U00010f85\U00011000-\U00011002"
    "\U00011038-\U00011046\U00011070\U00011073-\U00011074\U0001107f-\U00011082\U000110b0-\U000110ba"
    "\U000110bd\U000110c2\U000110cd\U00011100-\U00011102\U00011127-\U00011134\U00011145-\U00011146"
    "\U00011173\U00011180-\U00011182\U000111b3-\U000111c0\U000111c9-\U000111cc\U000111ce-\U000111cf"
    "\U0001122c-\U00011237\U0001123e\U00011241\U000112df-\U000112ea\U00011300-\U00011303"
    "\U0001133b-\U0001133c\U0001133e-\U00011344\U00011347-\U00011348\U0001134b-\U0001134d"
    "\U00011357\U00011362-\U00011363\U00011366-\U0001136c\U00011370-\U00011374\U00011435-\U00011446"
    "\U0001145e\U000114b0-\U000114c3\U000115af-\U000115b5\U000115b8-\U000115c0\U000115dc-\U000115dd"
    "\U00011630-\U00011640\U000116ab-\U000116b7\U0001171d-\U0001172b\U0001182c-\U0001183a"
    "\U00011930-\U00011935\U00011937-\U00011938\U0001193b-\U0001193e\U00011940\U00011942-\U00011943"
    "\U000119d1-\U000119d7\U000119da-\U000119e0\U000119e4\U00011a01-\U00011a0a\U00011a33-\U00011a39"
    "\U00011a3b-\U00011a3e\U00011a47\U00011a51-\U00011a5b\U00011a8a-\U00011a99\U00011c2f-\U00011c36"
    "\U00011c38-\U00011c3f\U00011c92-\U00011ca7\U00011ca9-\U00011cb6\U00011d31-\U00011d36"
    "\U00011d3a\U00011d3c-\U00011d3d\U00011d3f-\U00011d45\U00011d47\U00011d8a-\U00011d8e"
    "\U00011d90-\U00011d91\U00011d93-\U00011d97\U00011ef3-\U00011ef6\U00011f00-\U00011f01"
    "\U00011f03\U00011f34-\U00011f3a\U00011f3e-\U00011f42\U00013430-\U00013440\U00013447-\U00013455"
    "\U00016af0-\U00016af4\U00016b30-\U00016b36\U00016f4f\U00016f51-\U00016f87\U00016f8f-\U00016f92"
    "\U00016fe4\U00016ff0-\U00016ff1\U0001bc9d-\U0001bc9e\U0001bca0-\U0001bca3\U0001cf00-\U0001cf2d"
    "\U0001cf30-\U0001cf46\U0001d165-\U0001d169\U0001d16d-\U0001d182\U0001d185-\U0001d18b"
    "\U0001d1aa-\U0001d1ad\U0001d242-\U0001d244\U0001da00-\U0001da36\U0001da3b-\U0001da6c"
    "\U0001da75\U0001da84\U0001da9b-\U0001da9f\U0001daa1-\U0001daaf\U0001e000-\U0001e006"
    "\U0001e008-\U0001e018\U0001e01b-\U0001e021\U0001e023-\U0001e024\U0001e026-\U0001e02a"
    "\U0001e08f\U0001e130-\U0001e136\U0001e2ae\U0001e2ec-\U0001e2ef\U0001e4ec-\U0001e4ef"
    "\U0001e8d0-\U0001e8d6\U0001e944-\U0001e94a\U000e0001\U000e0020-\U000e007f\U000e0100-\U000e01ef"
    "]"
)


def content_text():
    return {"type": "string", "minLength": 1, "pattern": _TEXT_PATTERN}


def integer(least, most, *, nullable=False):
    return {"type": ["integer", "null"] if nullable else "integer", "minimum": least, "maximum": most}


def record(columns, *, sparse=False):
    obj = {"type": "object", "properties": columns, "additionalProperties": False}
    if not sparse:
        obj["required"] = list(columns)
    return obj


def rank_table_rule(*, recovery=False):
    """順位は公開枠で切らない。復旧用でのみ元定義が許す帯の欠落とnullを残す。"""
    cols = {b: {"type": ["array", "null"] if recovery else "array", "maxItems": cap,
                "uniqueItems": True, "items": integer(1, 18)} for b, cap in zip("ABD", (6, 6, 4))}
    return record(cols, sparse=recovery)


def constrain(**fields):
    """既存の項目だけを制約する。props は全キーを必須にするので抜粋と復旧では区別する。"""
    return {"properties": fields}


def recovery_rule(fields):
    rule = constrain(base_ranks=rank_table_rule(recovery=True))
    rule["required"] = ["base_ranks"]
    if "rank_sources" in fields:
        # 復旧で基礎順位を申告しない帯は、順位の出典もnull。出典の独自形式は維持する。
        rule["properties"]["rank_sources"] = record(dict.fromkeys("ABD", True))
        rule["required"].append("rank_sources")
        rule["allOf"] = [
            {"if": constrain(base_ranks=constrain(**{b: {"type": "null"}})),
             "then": constrain(rank_sources=constrain(**{b: {"type": "null"}}))} for b in "ABD"
        ]
    return rule


def review_rule(full):
    # 旧試験用の抜粋にだけ空の辞書がある。全馬行の定義を持つ場合は必ず3帯を返す。
    idx = integer(1, 18, nullable=True)
    decision = {"enum": ["SELECTION_DISABLED", "NO_BOUNDARY", "TIER_MISMATCH", "EVIDENCE_BASIS",
                         "YELLOW_UNAVAILABLE", "KEEP", "SWAP"]}
    entry = record({"incumbent": idx, "challenger": idx, "decision": decision})
    entry.update({"if": constrain(decision={"enum": ["SELECTION_DISABLED", "NO_BOUNDARY"]}),
                  "then": constrain(incumbent={"type": "null"}, challenger={"type": "null"}),
                  "else": constrain(incumbent={"type": "integer"}, challenger={"type": "integer"})})
    table = record({b: entry for b in "ABD"})
    return table if full else {"anyOf": [table, {"type": "object", "maxProperties": 0}]}


def normal_contract(full):
    counts = record({b: integer(0, cap) for b, cap in zip("ABD", (6, 6, 4))})
    counts["type"] = ["object", "null"]
    out = constrain(quota=counts, role_quota=counts, yellow_reviews=review_rule(full),
                snapshot_hash={"type": "string", "minLength": 64, "maxLength": 64,
                               "pattern": "^[0-9a-f]{64}$"},
                target_count=integer(0, 7, nullable=True),
                shortfalls={"maxItems": 3, "items": constrain(band={"enum": list("ABD")})})
    on = constrain(target_count=integer(1, 7))
    off = constrain(yellow_reviews=constrain(**{b: constrain(decision={"const": "SELECTION_DISABLED"}) for b in "ABD"}))
    on["properties"]["yellow_reviews"] = constrain(**{
        b: constrain(decision={"not": {"const": "SELECTION_DISABLED"}}) for b in "ABD"})
    out["allOf"] = [
        {"if": constrain(ai_role={"const": "2nd"}),
         "then": constrain(role_cap={"maximum": 5}, public_candidates={"maxItems": 5})},
        {"if": constrain(selection_enabled={"const": True}), "then": on, "else": off}
    ]
    # 選出停止時に目標の値が残っていても、役割枠の上限は常に0。
    on["allOf"] = [
        {"if": props(target_count={"const": goal}),
         "then": {"if": props(ai_role={"const": "2nd"}),
                  "then": constrain(role_cap={"const": min(5, goal)}, public_candidates={"maxItems": min(5, goal)}),
                  "else": constrain(role_cap={"const": goal}, public_candidates={"maxItems": goal})}}
        for goal in range(1, 8)
    ]
    if full:
        text = content_text()
        issue = record({"horse_no": integer(1, 18, nullable=True), "field": {"type": ["string", "null"]},
                        "code": text, "reason": text, "severity": {"enum": ["INFO", "WARNING", "ERROR"]}})
        missing = record({"band": {"enum": list("ABD")}, "requested": integer(1, 6),
                          "eligible": integer(0, 5), "missing": integer(1, 6), "reason": text})
        out["properties"].update(validation_issues={"items": issue},
                                 shortfalls={"maxItems": 3, "items": missing})
    return out


def score_evidence_item():
    text = content_text()
    return record({"source_refs": {"type": "array", "items": text}, "reason": text})


def add_row_contract(row, recovery, full):
    # 直接のpropertiesを置換しない。共有定義、元の上限、個別の監査条件を同時に適用する。
    values = {name: integer(0, cap, nullable=True) for name, cap in SCORE_LIMITS.items()}
    check = constrain(scores=constrain(**values), horse_no=integer(1, 18))
    row["allOf"].append(check)
    if not full:
        return
    required = ROW_FIELDS if recovery else ROW_FIELDS + PUBLIC_FIELDS
    need(not set(row["required"]) - set(required), "horses.items に本文外の必須欄があります")
    need(row.get("minProperties", 0) <= len(required) <= row.get("maxProperties", len(required)),
         "horses.items の件数制限が必須欄と矛盾します")
    need(all(row["properties"][key] is not False for key in required), "horses.items の必須欄が禁止されています")
    check.update(required=required, maxProperties=len(required))
    text = content_text()
    evidence = score_evidence_item()
    check["properties"].update(
        rank_reason=text, evidence_rank_reason=text, explanation=text,
        family_review=record({key: {"type": "object"} for key in SUPPORTS}),
        score_evidence=record({key: evidence for key in SCORE_LIMITS}),
        counterevidence={"type": "array", "maxItems": 1, "items": {"type": "object"}},
        observed_sum=integer(0, 86), observed_cap=integer(0, 86), total_score=integer(0, 86, nullable=True))
    complete = constrain(scores=constrain(**{k: {"type": "integer"} for k in SCORE_LIMITS}))
    check.update({"if": complete,
                  "then": constrain(score_status={"const": "complete"}, observed_cap={"const": 86},
                                total_score={"type": "integer"}),
                  "else": constrain(score_status={"const": "partial"}, observed_cap={"maximum": 85},
                                total_score={"type": "null"})})
    check["allOf"] = [
        {"if": constrain(scores=constrain(**{key: {"type": "integer"}})),
         "then": constrain(score_evidence=constrain(**{key: constrain(source_refs={"minItems": 1})}))}
        for key in SCORE_LIMITS
    ]


def strict_supports():
    """根拠と5系統の対応を検査。参照の本人性や独立数の確認は正本側で行う。"""
    from itertools import combinations
    rules = []
    for family in SUPPORTS:
        present = {"contains": constrain(family={"const": family})}
        supported = constrain(**{family: constrain(status={"const": "SUPPORTED"})})
        rules.append({"if": constrain(family_review=supported),
                      "then": constrain(evidence=present), "else": constrain(evidence={"not": present})})
    # Draft 7 では maxContains が使えない。n件の根拠がn-1系統だけで構成されれば重複。
    for n in range(2, len(SUPPORTS) + 1):
        duplicate = [{"items": constrain(family={"enum": list(group)})}
                     for group in combinations(SUPPORTS, n - 1)]
        rules.append({"if": constrain(evidence={"minItems": n, "maxItems": n}),
                      "then": constrain(evidence={"not": {"anyOf": duplicate}})})
    for n in range(1, len(SUPPORTS) + 1):
        rules.append({"if": constrain(evidence={"maxItems": n}),
                      "then": constrain(**{IDS: {"maxItems": n}})})
    no_support = constrain(**{k: constrain(status={"const": "NO_SUPPORT"}) for k in SUPPORTS})
    rules.append({"if": constrain(evidence={"maxItems": 0}),
                  "then": {"if": constrain(family_review=no_support),
                           "then": constrain(tier={"const": "C"}),
                           "else": constrain(tier={"const": "UNVERIFIED"})}})
    return rules


def strict_basis(recovery=False):
    """適格馬だけで帯の方式を決め、参考馬・不適格馬の欠測を持ち込まない。"""
    rules = []
    for band in "ABD":
        eligible = dict(band={"const": band}, eligibility={"const": "ELIGIBLE"})
        partial = constrain(**eligible, score_status={"const": "partial"})
        def basis(method):
            item = {"if": constrain(**eligible), "then": constrain(rank_basis={"const": method})}
            rule = constrain(horses={"items": item})
            if not recovery:
                # 停止、末席なし、Tier相違を先に判定する。欠測時の比較・完了時の根拠順位扱いは不可。
                verdict = ({"enum": ["SELECTION_DISABLED", "NO_BOUNDARY", "TIER_MISMATCH", "EVIDENCE_BASIS"]}
                           if method == "EVIDENCE" else {"not": {"const": "EVIDENCE_BASIS"}})
                rule["properties"]["yellow_reviews"] = constrain(**{band: constrain(decision=verdict)})
            return rule
        rules.append({"if": constrain(horses={"contains": partial}),
                      "then": basis("EVIDENCE"), "else": basis("SCORE")})
    return rules


# 最少頭数、最多頭数、FIRM・MIXED・VOLATILE の A/B/D。独立した配分検算とも照合する。
STRICT_RANGES = (
    (1, 1, [(1, 0, 0)] * 3), (2, 2, [(2, 0, 0)] * 3), (3, 3, [(3, 0, 0)] * 3),
    (4, 6, [(4, 0, 0)] * 3), (7, 7, [(3, 1, 0)] * 3),
    (8, 8, [(3, 1, 0), (2, 2, 0), (2, 2, 0)]),
    (9, 12, [(4, 1, 0), (3, 2, 0), (2, 3, 0)]),
    (13, 13, [(4, 1, 0), (3, 2, 0), (2, 2, 1)]),
    (14, 15, [(4, 2, 0), (3, 2, 1), (3, 2, 1)]),
    (16, 18, [(5, 2, 0), (3, 3, 1), (3, 3, 1)]),
)


def strict_allocation():
    """仕様1.2の固定時の実在頭数調整後。固定後の取消は凍結済み回答に反映しない。"""
    rules = []
    for lo, hi, rows in STRICT_RANGES:
        goal = sum(rows[0])
        active = constrain(target_count={"const": goal})
        active["allOf"] = []
        for row in dict.fromkeys(rows):
            modes = [m for m, q in zip(MODES, rows) if q == row]
            quota = dict(zip("ABD", row))
            second = {**quota, "A": quota["A"] - max(0, goal - 5)}
            limits = constrain(quota={"const": quota})
            limits.update({"if": constrain(ai_role={"const": "2nd"}),
                           "then": constrain(role_quota={"const": second}),
                           "else": constrain(role_quota={"const": quota})})
            active["allOf"].append({"if": constrain(allocation_mode={"enum": modes}), "then": limits})
        rules.append({"if": constrain(horses={"minItems": lo, "maxItems": hi}),
                      "then": {"if": constrain(selection_enabled={"const": True}), "then": active,
                               "else": constrain(target_count={"enum": [goal, 0, None]})}})
    return rules


def strict_points():
    """7段の分岐で既知満点を求める。0点は既知、nullだけを除く。"""
    fields = list(SCORE_LIMITS.items())

    def known(i, cap):
        if i == len(fields):
            return constrain(observed_cap={"const": cap}, observed_sum={"maximum": cap})
        name, maximum = fields[i]
        return {"if": constrain(scores=constrain(**{name: {"type": "null"}})),
                "then": known(i + 1, cap), "else": known(i + 1, cap + maximum)}

    # complete の2つの合計欄を0〜86の7ビットで照合。個々の点の合算はPHPでも行う。
    full = sum(SCORE_LIMITS.values())
    same = []
    for bit in range(full.bit_length()):
        group = {"enum": [n for n in range(full + 1) if n & (1 << bit)]}
        same.append({"if": constrain(observed_sum=group), "then": constrain(total_score=group),
                     "else": constrain(total_score={"not": group})})
    return {"if": constrain(score_status={"const": "complete"}),
            "then": {"allOf": same}, "else": known(0, 0)}


def strict_roster(dialect):
    """全馬行の馬番を一意にし、非適格・参考を含む凍結頭数と帯の内訳を照合する。"""
    legacy = dialect.removesuffix("#") == DRAFT7
    rules = []
    if legacy:
        # Draft 7 は maxContains を使えない。各位置の馬番が後続に再登場しないこと。
        for i in range(17):
            later = []
            for h in range(1, 19):
                number = constrain(horse_no={"const": h})
                later.append({"if": {"items": [True] * i + [number]},
                              "then": {"items": [True] * (i + 1), "additionalItems": {"not": number}}})
            rules.append({"if": {"minItems": i+2}, "then": {"allOf": later}})
    else:
        rules.extend({"contains": constrain(horse_no={"const": h}), "minContains": 0, "maxContains": 1}
                     for h in range(1, 19))

    def at_least(test, lo, hi, k):
        # Draft 7 用。区間 [lo,hi) を二分する。合計が k 未満なら、
        # ある i で左が i 未満かつ右が k-i+1 未満になる（不足位置は数えない）。
        width = hi - lo
        if k == 1:
            return {"not": {"items": [True] * lo + [{"not": test}] * width}}
        if k == width:
            return {"minItems": hi, "items": [True] * lo + [test] * width}
        mid = (lo + hi) // 2
        parts = []
        for i in range(1, k+1):
            either = []
            if i <= mid - lo:
                either.append(at_least(test, lo, mid, i))
            if k-i+1 <= hi - mid:
                either.append(at_least(test, mid, hi, k-i+1))
            parts.append(either[0] if len(either) == 1 else {"anyOf": either})
        return {"allOf": parts}

    # 例：13～16頭なら A6、B6 が確定し、残りは全て D。馬行の記載順は問わない。
    for band, cap, end, next_band in (("A", 6, 6, "B"), ("B", 6, 12, "D"), ("D", 4, 16, "REF")):
        member = constrain(band={"const": band})
        if legacy:
            exact = {"allOf": [at_least(member, 0, 18, cap), {"not": at_least(member, 0, 18, cap+1)}]}
        else:
            exact = {"contains": member, "minContains": cap, "maxContains": cap}
        rules.append({"if": {"minItems": end+1}, "then": exact,
                      "else": {"not": {"contains": constrain(band={"const": next_band})}}})
    return constrain(horses={"allOf": rules})


def strict_positions(recovery):
    """馬番は1〜18。各表の順位順はここでは拘束せず、集合だけを照合する。"""
    tables = ("base_ranks",) if recovery else ("band_ranks", "evidence_band_ranks", "selection_ranks")
    rules = []
    for b in "ABD":
        band_rules = []
        for h in range(1, 19):
            member = constrain(horse_no={"const": h}, band={"const": b}, eligibility={"const": "ELIGIBLE"})
            present = {"contains": {"const": h}}
            def every(test):
                return constrain(**{name: constrain(**{b: test}) for name in tables})
            band_rules.append({"if": constrain(horses={"contains": member}),
                               "then": every(present), "else": every({"not": present})})
        if recovery:
            # 復旧は申告された配列だけを検査し、省略・nullの帯は再構築へ渡す。
            rules.append({"if": props(base_ranks=props(**{b: {"type": "array"}})),
                          "then": {"allOf": band_rules}})
        else:
            rules.extend(band_rules)
    if not recovery:
        for h in range(1, 19):
            picked = constrain(horse_no={"const": h}, public_candidate={"const": True})
            present = {"contains": {"const": h}}
            rules.append({"if": constrain(horses={"contains": picked}),
                          "then": constrain(public_candidates=present),
                          "else": constrain(public_candidates={"not": present})})
    return rules


def strict_order(dialect):
    """同じ順位集合の中で、末席の2頭だけを入れ替える。配列の添字は0始まり。"""
    prefix = "prefixItems" if "2020-12" in dialect else "items"
    rules = []
    # 1～18の馬番を5ビットで照合。一方だけ否定したoneOfで、各桁が等しいことを確認。
    bits = [{"enum": [n for n in range(1, 19) if n & (1 << bit)]} for bit in range(5)]

    def slot(index, test):
        return {prefix: [True] * index + [test]}

    def enough(band, n):
        return constrain(role_quota=constrain(**{band: {"minimum": n}}),
                         band_ranks=constrain(**{band: {"minItems": n}}))

    def count(band, n):
        # 公開頭数は min(自分の枠, 適格頭数)。不足があれば次の帯は詰めて連結する。
        return {**enough(band, n), "not": enough(band, n+1)}

    publication = []
    for b, size, seats in zip("ABD", (6, 6, 4), (5, 3, 1)):
        def at(table, index, test):
            return constrain(**{table: constrain(**{b: slot(index, test)})})

        def review(**tests):
            return constrain(yellow_reviews=constrain(**{b: constrain(**tests)}))

        def quota(n):
            return constrain(role_quota=constrain(**{b: {"const": n}}))

        def tier_a(key):
            # 末席・次点は適格馬。Tier A に該当する方が一方だけなら相違。
            return {"anyOf": [{"allOf": [review(**{key: {"const": h}}),
                              constrain(horses={"contains": constrain(horse_no={"const": h},
                                                                      tier={"const": "A"})})]}
                              for h in range(1, 19)]}

        mismatch = review(decision={"const": "TIER_MISMATCH"})
        rules.append({"if": review(incumbent={"type": "integer"}),
                      "then": {"if": {"oneOf": [tier_a("incumbent"), tier_a("challenger")]},
                               "then": mismatch, "else": {"not": mismatch}}})

        def equal(index, other, table="band_ranks"):
            return {"allOf": [{"oneOf": [at(table, index, bit), {"not": other(bit)}]} for bit in bits]}

        partial = constrain(band={"const": b}, eligibility={"const": "ELIGIBLE"}, score_status={"const": "partial"})
        evidence = []
        for i in range(size):
            same = equal(i, lambda bit: at("selection_ranks", i, bit))
            evidence.append(equal(i, lambda bit: at("evidence_band_ranks", i, bit)))
            # 末席・次点でない部分は常にそのまま。枠外を含む全順位を残す。
            swap = review(decision={"const": "SWAP"})
            swap["properties"]["role_quota"] = constrain(**{b: {"enum": [i, i+1]}})
            rules.append({"if": swap, "else": same} if i <= seats else same)
        rules.append({"if": constrain(horses={"contains": partial}), "then": {"allOf": evidence}})
        for q in range(1, seats + 1):
            check = quota(q)
            check["properties"].update(band_ranks=constrain(**{b: {"minItems": q+1}}), selection_enabled={"const": True})
            rules.append({"if": check, "then": {"allOf": [
                equal(q-1, lambda bit: review(incumbent=bit)),
                equal(q, lambda bit: review(challenger=bit)),
                # 選出順位の全馬が重複なしで同じ集合。末席が次点に替われば残り1頭も決まる。
                {"if": review(decision={"const": "SWAP"}),
                 "then": equal(q, lambda bit: at("selection_ranks", q-1, bit))}
            ]}})
        # A→B→D。Dの枠は最大1で、Dの末尾が公開候補全体の末尾になる。
        for offset in range({"A": 1, "B": 6, "D": 8}[b]):
            if b == "A":
                start = True
            elif b == "B":
                start = count("A", offset)
            else:
                start = {"anyOf": [{"allOf": [count("A", a), count("B", offset-a)]}
                                   for a in range(6) if 0 <= offset-a <= 3]}
            group = []
            for i in range(min(seats, 7-offset)):
                match = equal(i, lambda bit: constrain(public_candidates=slot(offset+i, bit)), "selection_ranks")
                match.update(constrain(public_candidates={"minItems": offset+i+1}))
                group.append({"if": enough(b, i+1), "then": match})
            if b == "D":
                group.append({"if": enough("D", 1), "then": constrain(public_candidates={"maxItems": offset+1}),
                              "else": constrain(public_candidates={"maxItems": offset})})
            publication.append({"if": start, "then": {"allOf": group}})
    rules.append({"if": constrain(selection_enabled={"const": True}), "then": {"allOf": publication}})
    return rules


def strict_seats():
    """役割別の枠と適格頭数から、末席の有無、不足の要否・内訳を照合。"""
    rules = []
    for b, cap in zip("ABD", (5, 3, 1)):
        def review(decision):
            return constrain(yellow_reviews=constrain(**{b: constrain(decision=decision)}))
        def ranks(test):
            return constrain(band_ranks=constrain(**{b: test}))
        none = {"const": "NO_BOUNDARY"}
        short = {"contains": constrain(band={"const": b})}
        for q in range(cap + 1):
            boundary = {"if": ranks({"minItems": q + 1}),
                        "then": review({"not": none}), "else": review(none)} if q else review(none)
            tests = [boundary, {"if": ranks({"minItems": q}), "then": constrain(shortfalls={"not": short}),
                                "else": constrain(shortfalls=short)}]
            for e in range(q):
                missing = constrain(requested={"const": q}, eligible={"const": e}, missing={"const": q - e})
                tests.append({"if": ranks({"minItems": e, "maxItems": e}),
                              "then": constrain(shortfalls={"items": {
                                  "if": constrain(band={"const": b}), "then": missing}})})
            rules.append({"if": constrain(role_quota=constrain(**{b: {"const": q}})),
                          "then": {"allOf": tests}})
    # 同じ帯を理由だけ変えて重複申告できない。配列の順序は自由。
    for b in "ABD":
        rules.append({"if": constrain(shortfalls={"minItems": 3}),
                      "then": constrain(shortfalls={"contains": constrain(band={"const": b})}),
                      "else": constrain(shortfalls={"not": {"minItems": 2, "items": constrain(band={"const": b})}})})
    for cap in ROLE_CAPS:
        rules.append({"if": constrain(role_cap={"const": cap}),
                      "then": {"if": constrain(shortfalls={"maxItems": 0}),
                               "then": constrain(public_candidates={"minItems": cap}),
                               "else": constrain(public_candidates={"maxItems": cap - 1})}})
    return {"if": constrain(selection_enabled={"const": True}), "then": {"allOf": rules}}


def recovery_controls():
    """復旧で原本が許す転記欄だけを照合。省略欄を配分の推測で埋めない。"""
    state = constrain(mode={"enum": list(FORMAL_MODES)}, mode_status={"enum": list(MODE_STATES)},
                      mode_policy_id={"if": {"type": "string"}, "then": content_text()},
                      learning_stage={"const": "COLLECT_ONLY"}, model_version={"type": "null"})
    state["allOf"] = [
        {"if": props(mode_status={"const": "PROVISIONAL"}),
         "then": constrain(mode={"const": "UNKNOWN"}, S={"type": "null"})}
    ]
    for lo, hi, rows in STRICT_RANGES:
        goal = sum(rows[0])
        # 申告された全項目が同じモード・同じ役割で成立しなければならない。
        cases = [constrain(selection_enabled={"const": False}, target_count={"enum": [goal, 0, None]},
                           role_cap={"const": 0}, quota={"type": "null"}, role_quota={"type": "null"},
                           allocation_mode={"enum": [*MODES, None]})]
        for row in dict.fromkeys(rows):
            options = [m for m, q in zip(MODES, rows) if q == row]
            quota = dict(zip("ABD", row))
            for role in ROLES:
                cap = min(goal, 5) if role == "2nd" else goal
                own = {**quota, "A": quota["A"] - (goal - cap)}
                cases.append(constrain(selection_enabled={"const": True}, ai_role={"const": role},
                                       mode_status={"not": {"const": "UNRESOLVED"}},
                                       target_count={"const": goal}, role_cap={"const": cap},
                                       allocation_mode={"enum": options}, quota={"const": quota},
                                       role_quota={"const": own}))
        state["allOf"].append({"if": constrain(horses={"minItems": lo, "maxItems": hi}),
                               "then": {"anyOf": cases}})
    # 追加規則の評価で、原本の unevaluatedProperties が禁止した任意欄を解禁しない。
    return {"not": {"not": state}}


def strict_contract(keys, recovery, full_row, dialect):
    """運用向け。過去の構造試験用の抜粋を入力として採用しない。"""
    need(full_row, "運用用の馬行定義が不足しています。通常20欄・復旧18欄の原本を確認してください")
    need("rank_sources" in keys if recovery else set(NORMAL_KEYS) <= keys.keys(),
         "復旧用のrank_sourcesまたは通常23欄の定義が不足しています")
    text = content_text()
    refs = {"type": "array", "minItems": 1, "maxItems": 4, "uniqueItems": True, "items": text}
    fact = record({"source_ref": text, "value": {"type": ["string", "number", "boolean"]}})
    market = {"type": "object", "oneOf": [
        record({"kind": {"const": "OTHER"}, "metric": {"type": "null"}}),
        record({"kind": {"const": "ACCELERATION"}, "metric": {"enum": list(ACCEL_METRICS)}})]}
    support = record({"evidence_id": text, "family": {"enum": SUPPORTS}, "dependency_group": text,
                      "source_refs": refs, "facts": {"type": "array", "minItems": 1, "maxItems": 4,
                                                      "uniqueItems": True, "items": fact},
                      "observation": text, "interpretation": text})
    support["properties"]["market_claim"] = market
    support["if"] = props(family={"const": "market"})
    support["then"] = {"required": ["market_claim"],
                       "if": props(market_claim=props(kind={"const": "ACCELERATION"})),
                       "then": props(observation={"const": ACCEL_OBSERVATION},
                                     source_refs={"minItems": 3}, facts={"minItems": 3}),
                       "else": props(observation={"const": OTHER_OBSERVATION})}
    support["else"] = {"not": {"required": ["market_claim"]},
                       **constrain(observation={"maxLength": 20})}
    support["allOf"] = [{"if": props(source_refs={"minItems": n, "maxItems": n}),
                         "then": props(facts={"minItems": n, "maxItems": n})} for n in range(1, 5)]
    support["allOf"].append({"if": props(family={"const": "gap"}),
                             "then": props(source_refs={"minItems": 2})})
    item = record({"status": {"enum": ["SUPPORTED", "NO_SUPPORT", "DATA_MISSING"]},
                   "reason": text, "source_refs": {"type": "array", "items": text},
                   "evidence_ids": {"type": "array", "items": text, "uniqueItems": True}})
    item.update({"if": props(status={"const": "SUPPORTED"}),
                 "then": props(evidence_ids={"minItems": 1, "maxItems": 1}, source_refs={"minItems": 1}),
                 "else": {"properties": {"evidence_ids": {"const": []}},
                          "if": props(status={"const": "NO_SUPPORT"}), "then": props(source_refs={"minItems": 1})}})
    horse = props(evidence={"items": support}, family_review=record({k: item for k in SUPPORTS}),
                  counterevidence={"items": record({"reason": text, "source_refs": {"type": "array",
                                                                                     "items": text, "minItems": 1}})})
    horse.update({"if": props(tier={"const": "A"}), "then": props(evidence={"minItems": 2})})
    horse["allOf"] = [*strict_supports(), strict_points()]
    horse["properties"][IDS] = {"items": text}
    result = props(horses={"items": horse})
    result["allOf"] = [strict_roster(dialect), *strict_basis(recovery), *strict_positions(recovery)]
    # 復旧で省略可能な識別欄は追加しない。存在する場合の値域は通常と同じ。
    result["properties"].update(race_id=text, ai_role={"enum": list(ROLES)},
                                 snapshot_hash={"type": "string", "minLength": 64, "maxLength": 64,
                                                "pattern": "^[0-9a-f]{64}$"})
    if not recovery:
        # 転記する判定方針IDの型は原本に従う。文字列のときだけ空白を拒否。
        result["properties"]["mode_policy_id"] = {"if": {"type": "string"}, "then": text}
        for h in range(1, 19):
            ref = constrain(horse_no={"const": h})
            result["allOf"].append({"if": constrain(validation_issues={"contains": ref}),
                                    "then": constrain(horses={"contains": ref})})
        horse["properties"]["nonselect_reason"] = {"anyOf": [{"type": "null"}, record({"code": text, "reason": text})]}
        result["properties"].update(mode={"enum": list(FORMAL_MODES)}, mode_status={"enum": list(MODE_STATES)},
                                    learning_stage={"const": "COLLECT_ONLY"})
        result["allOf"].extend([
            {"if": constrain(mode_status={"const": "UNRESOLVED"}),
             "then": constrain(selection_enabled={"const": False})},
            {"if": constrain(mode_status={"const": "PROVISIONAL"}),
             "then": constrain(mode={"const": "UNKNOWN"})},
        ])
        result["allOf"].extend(strict_allocation())
        result["allOf"].append(strict_seats())
        result["allOf"].extend(strict_order(dialect))
    else:
        # 復旧では公開・購入関連欄は扱わない。原本が頭数・時刻の省略を許せば維持する。
        result["properties"].update(public_candidates=False, public_candidate=False, nonselect_reason=False,
                                    buy_recommended=False, input_freeze_at=text)
        result["allOf"].append(recovery_controls())
        for n in range(1, 19):
            result["allOf"].append({"if": constrain(horses={"minItems": n, "maxItems": n}),
                                    "then": constrain(N={"const": n})})
    return result


def selection_rule(fields, running, stopped):
    active = {"quota": {"type": "object"}, "role_quota": {"type": "object"},
              "role_cap": {"type": "integer", "minimum": ROLE_CAPS[0], "maximum": ROLE_CAPS[-1]},
              "allocation_mode": {"enum": list(MODES)}}
    disabled = {key: {"const": val} for key, val in STOP_FIELDS.items()}
    disabled["allocation_mode"] = {"enum": [*MODES, None]}
    disabled.update({name: {"const": []} for name in STOP_EMPTY})
    # 部分定義には通常専用の必須欄を増やさない。選出可否は必須の真偽値。
    def branch(horse, controls):
        return {"properties": {"horses": {"items": horse},
                               **{k: v for k, v in controls.items() if k in fields}}}
    result = {"properties": {"selection_enabled": {"type": "boolean"}},
              "if": props(selection_enabled={"const": True}),
              "then": branch(running, active), "else": branch(stopped, disabled)}
    if fields.keys() >= set(NORMAL_KEYS):
        # 既存の上限値は変えず、通常本文にない追加キーを許さない。
        result["maxProperties"] = len(NORMAL_KEYS)
        for name in ("band_ranks", "evidence_band_ranks", "selection_ranks"):
            result["properties"][name] = rank_table_rule()
        result["properties"].update({
            "ai_role": {"enum": list(ROLES)},
            "public_candidates": {"maxItems": 7, "uniqueItems": True,
                                  "items": {"type": "integer", "minimum": 1, "maximum": 18}},
            "shortfalls": {"items": {"type": "object"}},
            "validation_issues": {"items": {"type": "object"}},
        })
    return result


def tier_fields(scope, row, mandatory=()):
    """同じ Tier A/B 条件が並ぶ場合も、制約を照合して各利用箇所を個別に更新する。"""
    matches = []
    for index, rule in enumerate(row["allOf"]):
        if not isinstance(rule, dict) or not isinstance(rule.get("if"), dict):
            continue
        when = rule["if"]
        if set(when.get("properties", {})) != {"tier"}:
            continue
        for suffix, node in (("", rule), (".if", when)):
            for key in REF_KEYS:
                need(key not in node,
                     f"horses.items.allOf[{index}]{suffix} の {key} と判定条件の併記は移行できません")
        if set(when) - NOTES - {
            "properties", "required", "type", "$id", "$defs", "definitions"
        } or ("type" in when and not single_type(when, "object")):
            continue
        current = scope_of(scope, rule)
        if not isinstance(when["properties"]["tier"], dict):
            continue
        tier = inline(scope_of(current, when), dict(when["properties"]), "tier")
        if not fixed_test({"properties": {"tier": tier}}, scope_of(current, when),
                          {"tier"}, f"horses.items.allOf[{index}]", "tier"):
            continue
        # if 直下に別の $id がある場合も検査器によって判定が変わらないよう、
        # 特定できた A/B 条件の参照だけを展開して保持する。
        when["properties"]["tier"] = tier
        condition = when.get("required", [])
        need(isinstance(condition, list) and all(isinstance(k, str) for k in condition)
             and set(condition) <= set(row["required"]).union(mandatory),
             "Tier A/B の if.required に馬行の必須項目以外が含まれています")
        then = inline(current, rule, "then")
        matches.append((scope_of(current, then), then))
    need(matches, "Tier A/B条件を特定できません")
    baseline = None
    for current, then in matches:
        fields = then.get("properties", {})
        check = dict(fields)
        need({"eligibility", "evidence", IDS} <= check.keys(), "Tier A/B に必要な制約がありません")
        eligibility = inline(current, check, "eligibility")
        evidence = inline(current, check, "evidence")
        ids = inline(current, check, IDS)
        # 馬行本体で配列型が必須。重ねて指定された同じ型は比較時だけ除く。
        if single_type(ids, "array"):
            check[IDS] = ids = {k: v for k, v in ids.items() if k != "type"}
        need(eligibility.get("const") == "ELIGIBLE" and evidence.get("minItems") == 1
             and validation_fields(ids) == {"minItems": 1} and not isinstance(evidence["minItems"], bool)
             and not isinstance(ids["minItems"], bool), "Tier A/Bの既存制約を個別確認してください")
        if len(matches) > 1:
            shape = constraints_only({**then, "properties": check})
            need(baseline is None or same_json(baseline, shape),
                 "Tier A/B の複数の then に異なる制約があります。定義を確認してください")
            baseline = shape
    return matches

def migrate_basis(scope, fields, *, tier=False):
    """Tier 側の旧2値制限と共通欄を揃え、実際の許可値は所属別に制限する。"""
    if tier and "rank_basis" not in fields:
        return
    basis = inline(scope, fields, "rank_basis", allow_true=tier)
    if tier and (basis is True or validation_fields(basis) in ({}, {"type": "string"}, {"type": ["string"]})):
        return
    need("enum" in basis, "rank_basis の独自制約を確認してください")
    extend_enum(basis, {"SCORE", "EVIDENCE"}, "NOT_RANKED")


def row_dialect(doc, row):
    """馬行の規格を判定する。規格の切り替えは独立した Draft 7 の馬行だけに限る。"""
    outer = doc["$schema"].removesuffix("#")
    uri = row.get("$schema", outer)
    need(isinstance(uri, str) and uri.removesuffix("#") in DIALECTS,
         f"horses.items の $schema が未登録です {uri!r}")
    inner = uri.removesuffix("#")
    if inner != outer:
        ident = row.get("$id")
        need(inner == DRAFT7 and isinstance(ident, str)
             and re.match(r"^[A-Za-z][A-Za-z0-9+.-]*:.+", ident),
             "horses.items で $schema が切り替わります。独立した絶対 $id を持つ Draft 7 馬行か確認してください")
    # 対象の参照を展開した文書を調べる。examples や const の値は走査しない。
    for path, node, _ in walk_schema(doc):
        if not path or "$schema" not in node:
            continue
        expected = inner if path[:3] == ("properties", "horses", "items") else outer
        actual = node["$schema"]
        need(isinstance(actual, str) and actual.removesuffix("#") == expected,
             f"{pointer(path)} の $schema が異なります。複数規格の参照と適用位置を確認してください")
    return inner


def migrate_ids(scope, fields, dialect):
    """空配列に矛盾する既知の contains だけを順位対象馬の検査に移す。"""
    ids = inline(scope, fields, IDS)
    allowed = {"type", "items", "prefixItems", "additionalItems", "unevaluatedItems",
               "minItems", "maxItems", "uniqueItems", "contains", "minContains", "maxContains",
               "title", "description", "$comment", "default", "examples", "deprecated",
               "readOnly", "writeOnly", "$id", "$anchor", "$defs", "definitions"}
    need(single_type(ids, "array") and any(same_json(ids.get("minItems", 0), m) for m in (0, 1))
         and type(ids.get("maxItems", 1)) in (int, Decimal) and ids.get("maxItems", 1) >= 1
         and set(ids) <= allowed, f"{IDS} の全馬共通制約を個別確認してください")
    if "minItems" in ids:
        ids["minItems"] = 0
    ranked = {"minItems": 1, "uniqueItems": True, "items": {"type": "string", "minLength": 1}}
    if "contains" not in ids:
        return ranked
    newer = dialect.removesuffix("#") != DRAFT7
    if newer and same_json(ids.get("minContains"), 0):
        return ranked  # 元から [] を許す。元の要素制約も保つ。
    # 順位ID「文字列が少なくとも1つ」の既知条件だけに限定する。
    # 評価済み要素に依存する独自制約や、より強い件数条件は自動で変更しない。
    item = inline(scope_of(scope, ids), ids, "contains", allow_true=True)
    # Draft 7 は minContains=0 を解釈しない。contains の暗黙の下限は1のまま。
    minimum = ids.get("minContains", 1)
    need(isinstance(item, dict) and single_type(item, "string") and set(validation_fields(item)) == {"type"}
         and "unevaluatedItems" not in ids
         and (same_json(minimum, 1) or (not newer and same_json(minimum, 0)))
         and "maxContains" not in ids, f"{IDS} の contains 条件を個別確認してください")
    ranked["contains"] = ids.pop("contains")
    ids.pop("minContains", None)
    return ranked


def matching_prefix(horses, scope, row, dialect):
    """2020-12 では prefixItems が検査する先頭の要素に items が適用されない。"""
    if "prefixItems" not in horses or "2020-12" not in dialect:
        return []
    prefix = horses["prefixItems"]
    need(isinstance(prefix, list) and prefix,
         "horses.prefixItems の規格または形式を確認してください")
    check_copyable(row, "horses.items")
    for index in range(len(prefix)):
        other = inline(scope, prefix, index)
        need(same_json(other, row),
             f"horses.prefixItems[{index}] と items が異なります。位置別の条件を確認してください")
    return prefix


def matching_contains(horses, scope, row):
    """馬行自体を数える定義だけを同時に移行する。別用途の件数検査は緩めない。"""
    if "contains" not in horses or isinstance(horses["contains"], bool):
        return False
    # 判定用のコピーだけを展開し、無制約の参照は書き換えない。
    other = inline(scope, dict(horses), "contains", allow_true=True)
    if other is True or other == {}:
        return False
    need(same_json(other, row),
         "horses.contains と items が異なります。件数検査の対象と参照先を確認してください")
    check_copyable(row, "horses.items")
    return True


def migrate_r24_ranks(doc, recovery):
    """第24稿の全適格順位に限り、旧人気帯の配列上限を新しい帯の頭数に合わせる。"""
    tables = ("base_ranks",) if recovery else ("band_ranks", "evidence_band_ranks", "selection_ranks")
    # 公開枠・採点・根拠IDの配列には適用しない。馬番の上限も動かさない。
    limits = {"A": (None, 6), "B": (4, 6), "D": (8, 4)}
    draft7 = doc["$schema"].removesuffix("#") == DRAFT7

    def visit(node, scope, path=(), *, certain=True, chain=()):
        if not isinstance(node, dict):
            return False
        where = ".".join(path) or "最上位"
        msg = f"第24稿 {where} の順位配列の上限 maxItems を個別確認してください"
        if any(k in node for k in REF_KEYS):
            # 一つの定義を帯間やほかの欄で共有する場合、移行する利用箇所だけを展開する。
            link = layer_reference(node, doc["$schema"], where)
            key = (id(scope), link["$ref"])
            need(key not in chain, f"{where} の順位定義が循環参照です")
            copy = resolve_copy(scope, link, where)
            if not visit(copy, scope, path, certain=certain, chain=chain + (key,)):
                return False
            if not draft7 and "maxProperties" in node:
                copy = {"maxProperties": node["maxProperties"], "allOf": [copy]}
            node.clear()
            node.update(copy)
            return True

        here = scope_of(scope, node)
        changed = False
        if len(path) == 2:
            old, new = limits[path[1]]
            # 旧版の配列下限1は適格馬がいない帯の [] と両立しない。
            # 単なる共通下限だけを移す。個別条件や2件以上の下限は推測しない。
            if "minItems" in node:
                floor = node["minItems"]
                need(type(floor) in (int, Decimal) and (floor == 0 or (floor == 1 and certain)),
                     f"第24稿 {where} の順位配列の下限 minItems を個別確認してください")
                if floor == 1:
                    node["minItems"] = 0
                    changed = True
            # not(minItems=k+1) と maxItems=k は配列に対して同じ上限。
            excluded = node.get("not")
            if isinstance(excluded, dict) and "minItems" in excluded:
                size = excluded["minItems"]
                need(type(size) in (int, Decimal) and size >= 1 and size == Decimal(size).to_integral_value(), msg)
                if old is not None and size == old + 1:
                    need(certain and set(excluded) <= NOTES | {"type", "minItems"}
                         and ("type" not in excluded or single_type(excluded, "array")), msg)
                    excluded["minItems"] = new + 1
                    changed = True
                else:
                    need(size > new, msg)
            if "maxItems" in node:
                bound = node["maxItems"]
                need(type(bound) in (int, Decimal) and bound == Decimal(bound).to_integral_value()
                     and (bound >= new or bound == old), msg)
                if bound == old:
                    # 条件付き・複数の名前に掛かる上限は、帯の大きさと断定しない。
                    need(certain, msg)
                    node["maxItems"] = new
                    changed = True
        else:
            fields = node.get("properties", {})
            patterns = node.get("patternProperties", {})
            for name in (tables if not path else limits):
                matched = False
                if name in fields:
                    changed |= visit(fields[name], here, path + (name,), certain=certain, chain=chain)
                    matched = True
                for pattern, rule in patterns.items():
                    if re.search(pattern, name):
                        visit(rule, here, path + (name,), certain=False, chain=chain)
                        matched = True
                if not matched and isinstance(node.get("additionalProperties"), dict):
                    visit(node["additionalProperties"], here, path + (name,), certain=False, chain=chain)

        for sub in node.get("allOf", ()):
            changed |= visit(sub, here, path, certain=certain, chain=chain)
        for keyword in ("anyOf", "oneOf"):
            choices = node.get(keyword, ())
            # 配列（または順位表）と null の二択なら、配列に対する上限は無条件。
            nullable = bool(path) and len(choices) == 2 and any(
                isinstance(c, dict) and single_type(c, "null") for c in choices)
            for sub in choices:
                if nullable and isinstance(sub, dict) and single_type(sub, "null"):
                    continue
                changed |= visit(sub, here, path, certain=certain and nullable, chain=chain)
        # 固有の監査規則を全馬共通の上限とみなして緩めない。if の条件自体も変更しない。
        if "if" in node:
            for key in ("then", "else"):
                visit(node.get(key), here, path, certain=False, chain=chain)
        keyword = "dependencies" if draft7 else "dependentSchemas"
        for sub in node.get(keyword, {}).values():
            visit(sub, here, path, certain=False, chain=chain)
        return changed

    visit(doc, doc)


def require_container(rule, kind, path):
    """required / properties / items は対象の型以外には効かないため、型も固定する。"""
    kinds = rule.get("type", kind)
    need(kinds == kind or (isinstance(kinds, list) and kind in kinds),
         f"{path} の type が {kind} を許可しません")
    if not single_type(rule, kind):
        rule["type"] = kind


def check_seven(comp, name, scope, dialect):
    where = f"horses.items.{name}"
    require_container(comp, "object", where)
    fields, required = comp["properties"], comp["required"]
    need(isinstance(fields, dict) and isinstance(required, list) and len(required) == len(SCORES)
         and set(fields) == SCORES == set(required), f"{where} は旧採点形式または7項目不足です")
    need(all(rule is not False for rule in fields.values()), f"{where} で必須の採点欄が禁止されています")
    # 共有のallOf内にある上限・必須欄や禁止条件も、全ての採点に掛かる。
    for part, _ in common_parts(comp, scope, dialect):
        need(set(part.get("required", [])) <= SCORES and False not in part.get("allOf", []),
             f"{where} の必須7項目と共通条件が矛盾します")
        for key in ("minProperties", "maxProperties"):
            limit = part.get(key, 7)
            need(type(limit) in (int, Decimal) and 0 <= limit == Decimal(limit).to_integral_value()
                 and (limit <= 7 if key == "minProperties" else limit >= 7),
                 f"{where}.{key} と必須7項目が矛盾します")
        for k in SCORES:
            matched = [x for rx, x in part.get("patternProperties", {}).items() if re.search(rx, k)]
            fs = part.get("properties", {})
            need(fs.get(k) is not False and False not in matched
                 and (k in fs or matched or part.get("additionalProperties") is not False),
                 f"{where} の必須項目 {k} が禁止されています")
    # 追加キーの許可された旧形式でも、7項目の外に旧採点を混入させない。
    comp["maxProperties"] = len(SCORES)


def score_summary_possible(row, allowed):
    """7欄の許容点から到達可能な既知満点・合計を求め、同じ馬行の4欄と照合する。"""
    full = sum(SCORE_LIMITS.values())
    scores = row["scores"]
    partial = allowed(row["score_status"], "partial") and allowed(row["total_score"], None)
    complete = allowed(row["score_status"], "complete") and allowed(row["observed_cap"], full)
    if not (partial or complete):
        return False
    missing = {k for k in SCORE_LIMITS if allowed(scores[k], None)} if partial else set()
    if (len(missing) == len(SCORE_LIMITS) and allowed(row["observed_cap"], 0)
            and allowed(row["observed_sum"], 0)):
        return True
    # 既知満点ごとに、到達できる合計 s を第 s ビットで表す。整数0点は満点を
    # 加算する。null の場合だけ直前の満点・合計をそのまま引き継ぐ。
    reachable = {0: 1}
    for name, limit in SCORE_LIMITS.items():
        points = [p for p in range(limit + 1) if allowed(scores[name], p)]
        updated = reachable.copy() if name in missing else {}
        for cap, sums in reachable.items():
            for p in points:
                updated[cap + limit] = updated.get(cap + limit, 0) | (sums << p)
        reachable = updated
    partial_sums = 0
    for cap, sums in reachable.items():
        if cap < full and allowed(row["observed_cap"], cap):
            partial_sums |= sums
    complete_sums = reachable.get(full, 0) if complete else 0
    for s in range(full + 1):
        bit = 1 << s
        if ((partial_sums & bit or (complete_sums & bit and allowed(row["total_score"], s)))
                and allowed(row["observed_sum"], s)):
            return True
    return False


def check_fixed_layout(doc, refs, recovery, entries=()):
    """生成後に必ず通る欄だけを検査する。個別の監査や回答に依存する枝は推定しない。"""
    dialect = doc["$schema"].removesuffix("#")
    kinds = {"object", "array", "string", "boolean", "integer", "number", "null"}
    columns, positions = {}, []
    seats = set(range(1, 19))

    def layers(rules, where):
        todo, seen = list(rules), set()
        while todo:
            rule = todo.pop()
            need(rule is not False, f"{where} は必須ですが禁止されています")
            if rule is True or id(rule) in seen:
                continue
            seen.add(id(rule))
            if id(rule) in refs:
                target, draft = refs[id(rule)]
                todo.append(target)
                if draft == DRAFT7:
                    continue
            todo.extend(rule.get("allOf", ()))
            yield rule

    fits = strict_matcher(refs)

    def allowed(rules, x):
        return all(fits(rule, x) is not False for rule in rules)

    def member(rules, key):
        for rule in rules:
            props = rule.get("properties", {})
            matched = key in props
            if matched:
                yield props[key]
            for rx, sub in rule.get("patternProperties", {}).items():
                if re.search(rx, key):
                    matched = True
                    yield sub
            if not matched and "additionalProperties" in rule:
                yield rule["additionalProperties"]

    def bounds(rules, kind, low, high, minimum, maximum=None):
        # 対象が配列または文字列と確定している場合の単純な否定だけを反転。
        # 「型かつ別条件」の否定を型全体の禁止と扱わない。
        for r in rules:
            t = r.get("type", kind)
            if kind not in ([t] if isinstance(t, str) else t):
                return None
            minimum = max(minimum, r.get(low, 0))
            if high in r:
                maximum = r[high] if maximum is None else min(maximum, r[high])
            inner = r.get("not")
            if not isinstance(inner, dict):
                continue
            denied = validation_fields(inner)
            t = denied.pop("type", kind)
            if kind not in ([t] if isinstance(t, str) else t):
                continue
            if not denied:
                return None
            if denied.keys() == {low}:
                limit = denied[low] - 1
                maximum = limit if maximum is None else min(maximum, limit)
            elif denied.keys() == {high}:
                minimum = max(minimum, denied[high] + 1)
        if maximum is None or minimum <= maximum:
            return minimum, maximum

    def text_domain(parts, maximum=None):
        # None は列挙で絞れない位置。空集合は置ける文字列がない位置。
        try:
            local = list(layers(parts, "文字列"))
        except ValueError:
            return set()
        if bounds(local, "string", "minLength", "maxLength", 1, maximum) is None:
            return set()
        for part in local:
            if "const" in part or "enum" in part:
                values = [part["const"]] if "const" in part else part["enum"]
                return {v for v in values if isinstance(v, str) and (maximum is None or len(v) <= maximum)
                        and allowed(local, v)}
        return None

    def can_cite(rules, maximum=None, minimum=1):
        # 0点も既知。1件以上の出典を記録できない項目に残せるのは欠測だけ。
        interval = bounds(rules, "array", "minItems", "maxItems", minimum, maximum)
        if interval is None:
            return False
        minimum, limit = interval
        for rule in rules:
            if "const" in rule or "enum" in rule:
                choices = [rule["const"]] if "const" in rule else rule["enum"]
                return any(isinstance(x, list) and len(x) >= minimum and (limit is None or len(x) <= limit)
                           and allowed(rules, x) for x in choices)

        if limit is not None:
            rules = [*rules, {"maxItems": limit}]
        if not policy_array_possible(rules, refs, minimum, lambda p: text_domain(p) != set()):
            return False
        if not any(r.get("uniqueItems") for r in rules):
            return True
        # 位置ごとの許容値に重なりがあるため、各位置が単独で埋まるだけでは足りない。
        minimum = max([minimum] + [1 if refs.get(("array", id(r))) == DRAFT7 else r.get("minContains", 1)
                                   for r in rules if "contains" in r])
        if minimum <= 1:
            return True
        layouts = [array_layout(r, refs) for r in rules]
        tail = max(len(prefix) for prefix, _ in layouts)
        domains = []
        for i in range(tail + 1):
            if i >= minimum:
                break
            choices = text_domain([p[i] if i < len(p) else rest for p, rest in layouts])
            if choices is None:
                continue
            copies = minimum - i if i == tail else 1
            if copies > len(choices):
                return False
            if len(domains) + copies > 256:
                return True  # 極端に長い個別の配列は移行後にも検証する。
            domains.extend([choices] * int(copies))
        return distinct(domains)

    def distinct(domains):
        owner = {}

        def assign(index, seen):
            for value in domains[index]:
                if value in seen:
                    continue
                seen.add(value)
                if value not in owner or assign(owner[value], seen):
                    owner[value] = index
                    return True
            return False

        return all(assign(index, set()) for index in range(len(domains)))

    def record_possible(rules, keys):
        # strict_contract の追加キー禁止と必須キーを、実際に使う系統に合わせて確認。
        size = len(keys)
        return (bounds(rules, "object", "minProperties", "maxProperties", size, size) is not None
                and all(keys.issuperset(r.get("required", ())) and
                        ("propertyNames" not in r or all(allowed([r["propertyNames"]], k) for k in keys))
                        for r in rules))

    def fact_possible(parts):
        # facts の各位置は source_ref と元値の2欄。元値には空文字や真偽値もあり得る。
        try:
            rules = list(layers(parts, "evidence.facts.items"))
            values = list(layers(member(rules, "value"), "evidence.facts.value"))
        except ValueError:
            return False
        if not record_possible(rules, {"source_ref", "value"}) or text_domain(member(rules, "source_ref")) == set():
            return False
        possible = {"string", "boolean", "integer", "number"}
        for rule in values:
            if "const" in rule or "enum" in rule:
                choices = [rule["const"]] if "const" in rule else rule["enum"]
                return any(isinstance(x, (str, bool, int, float, Decimal)) and allowed(values, x)
                           for x in choices)
            if "type" in rule:
                possible &= expanded_types(rule["type"])
            denied = rule.get("not")
            if isinstance(denied, dict) and validation_fields(denied).keys() == {"type"}:
                possible -= expanded_types(denied["type"])
        return policy_possible(possible, values, lambda value: allowed(values, value),
                               array_check=None, object_check=None, string_minimum=0)

    def fixed_choices(rules):
        # 先頭の列挙を候補とし、他の列挙や項目制約も候補全体に適用する。
        for rule in rules:
            if "const" in rule or "enum" in rule:
                options = [rule["const"]] if "const" in rule else rule["enum"]
                return [v for v in options if allowed(rules, v)]
        return None

    def forced_items(rules, size):
        # contains の必要件数が配列の長さに等しければ全位置に必要。
        # 長さに余裕があるときは補助出典や別系統だけで満たせる場合がある。
        for rule in rules:
            if "contains" not in rule:
                continue
            old = refs.get(("array", id(rule))) == DRAFT7
            minimum = 1 if old else rule.get("minContains", 1)
            if minimum > size:
                yield False
            elif minimum == size:
                yield rule["contains"]
            elif not old and rule.get("maxContains") == 0:
                yield {"not": rule["contains"]}

    def item_parts(rules, index, size):
        # 固定配列と位置指定の条件を併用する。列挙の別候補との相関は断定しない。
        yield from forced_items(rules, size)
        for rule in rules:
            prefix, rest = array_layout(rule, refs)
            yield prefix[index] if index < len(prefix) else rest
            if "const" in rule or "enum" in rule:
                values = [rule["const"]] if "const" in rule else rule["enum"]
                yield {"enum": [v[index] for v in values
                                if isinstance(v, list) and len(v) == size and allowed(rules, v)]}

    def fact_ref(parts):
        rules = list(layers(parts, "evidence.facts.items"))
        yield from member(rules, "source_ref")
        for rule in rules:
            if "const" in rule or "enum" in rule:
                values = [rule["const"]] if "const" in rule else rule["enum"]
                yield {"enum": [v["source_ref"] for v in values
                                if isinstance(v, dict) and "source_ref" in v and allowed(rules, v)]}

    def fixed_refs(rules, n, *, facts=False, review=False):
        # 配列全体を列挙している場合、別の候補から1件ずつ取り出して組み合わせない。
        # 各候補を元の順序で検査してから、3欄の照合には出典の集合を使う。
        for rule in rules:
            if "const" not in rule and "enum" not in rule:
                continue
            values = [rule["const"]] if "const" in rule else rule["enum"]
            choices = set()
            for array in values:
                if not isinstance(array, list) or len(array) < n or (not review and len(array) != n):
                    continue
                if not allowed(rules, array):
                    continue
                names = [v.get("source_ref") if isinstance(v, dict) else None for v in array] if facts else array
                if all(isinstance(x, str) for x in names) and len(set(names)) >= n:
                    choices.add(frozenset(names))
            return choices
        return None

    def references_match(sources, facts, review, n):
        # 同じ出典を1回ずつ使う。根拠・事実は1～4件。確認欄は追加の出典と別順を許可する。
        interval = bounds(review, "array", "minItems", "maxItems", n, None)
        if interval is None:
            return False
        minimum, maximum = interval
        if maximum is not None:
            review = [*review, *({"items": r} for r in forced_items(review, maximum))]
        src_sets = fixed_refs(sources, n)
        fact_sets = fixed_refs(facts, n, facts=True)
        review_sets = fixed_refs(review, n, review=True)
        if any(x == set() for x in (src_sets, fact_sets, review_sets)):
            return False

        def paired():
            # どちらかが固定なら、その集合の全要素を相手の各位置に重複なく割り当てる。
            src = [list(item_parts(sources, i, n)) for i in range(n)] if src_sets is None else []
            fact = [list(fact_ref(item_parts(facts, i, n))) for i in range(n)] if fact_sets is None else []
            if src_sets is not None or fact_sets is not None:
                options = src_sets if fact_sets is None else fact_sets
                if src_sets is not None and fact_sets is not None:
                    options = src_sets & fact_sets
                for names in options:
                    restriction = {"enum": sorted(names)}
                    yield [[*slot, restriction] for slot in (src or fact or [[]] * n)]
            else:
                for order in permutations(fact):
                    yield [a + b for a, b in zip(src, order)]

        def compatible(domains):
            return distinct([d for d in domains if d is not None])

        layouts = [array_layout(rule, refs) for rule in review]
        prefix = max((len(p) for p, _ in layouts), default=0)
        if review_sets is not None or not prefix:
            # 固定候補内の並びと個々の位置条件は fixed_refs で照合済み。
            options = ([[{"enum": sorted(names)}] for names in review_sets] if review_sets is not None
                       else [[rest for _, rest in layouts]])
            return any(compatible(text_domain(rules + extra) for rules in pair)
                       for pair in paired() for extra in options)

        # 位置を指定した確認欄。共通末尾は必要な出典数までで十分。
        # 途中の位置が禁止なら、その先の位置で出典を補うことはできない。
        length = int(min(prefix + n, maximum)) if maximum is not None else prefix + n
        slots, domains = [], []
        for i in range(length):
            part = [p[i] if i < len(p) else rest for p, rest in layouts]
            domain = text_domain(part)
            if domain == set():
                break
            slots.append(part)
            domains.append(domain)
        if len(slots) < min(length, minimum):
            return False
        unique = any(r.get("uniqueItems") for r in review)
        # 極端に長い独自の位置制約では探索上限だけを理由に不成立としない。
        budget = 4096
        shared = [rest for p, rest in layouts if not p]
        for pair in paired():
            if not compatible(text_domain(a + shared) for a in pair):
                continue
            for order in permutations(range(len(slots)), n):
                if not budget:
                    return True
                budget -= 1
                choices = [text_domain(a + slots[i]) for a, i in zip(pair, order)]
                if unique:
                    # 後ろの出典を使うには、その前の補助出典も必要。既存の上限と同じ
                    # 256位置まで、必要な末尾も含めて重複なく割り当てられるか照合する。
                    end = int(min(256, max(minimum, max(order) + 1)))
                    choices.extend(domains[min(i, prefix)] for i in range(end) if i not in order)
                if compatible(choices):
                    return True
        return False

    def counter_possible(rules):
        # 反証は0件でもよい。1件が必須なら、理由と1件以上の出典を同時に置けること。
        if allowed(rules, []):
            return True
        if not allowed(rules, range(1)):
            return False
        try:
            items = list(layers(item_parts(rules, 0, 1), "counterevidence.items"))
            fixed = fixed_choices(items)
            if fixed is not None:
                return any(allowed(rules, [v]) for v in fixed)
            cites = list(layers(member(items, "source_refs"), "counterevidence.source_refs"))
        except ValueError:
            return False
        return (record_possible(items, {"reason", "source_refs"}) and
                text_domain(member(items, "reason")) != set() and can_cite(cites))

    def support_families(rules, sources, facts, reviews):
        # 文字列制約は実際に根拠が必要な位置にだけ適用する。支持なしの空配列は許す。
        keys = {"evidence_id", "family", "dependency_group", "source_refs", "facts",
                "observation", "interpretation"}
        if any(text_domain(member(rules, key)) == set()
               for key in ("dependency_group", "interpretation")):
            return {}
        families = list(member(rules, "family"))
        observation = list(member(rules, "observation"))
        minimum = {}
        if record_possible(rules, keys) and text_domain(observation, 20) != set():
            minimum.update((f, 2 if f == "gap" else 1) for f in SUPPORTS
                           if f != "market" and allowed(families, f))
        if record_possible(rules, keys | {"market_claim"}) and allowed(families, "market"):
            claims = list(member(rules, "market_claim"))
            if (allowed(claims, {"kind": "OTHER", "metric": None})
                    and allowed(observation, OTHER_OBSERVATION)):
                minimum["market"] = 1
            elif (allowed(observation, ACCEL_OBSERVATION)
                  and any(allowed(claims, {"kind": "ACCELERATION", "metric": metric})
                          for metric in ACCEL_METRICS)):
                minimum["market"] = 3

        # 同じ系統の根拠IDは1件。出典の上限と候補は系統ごとに異なる。
        possible = {}
        ids = list(member(rules, "evidence_id"))
        for n in range(1, 5):
            pending = [f for f in minimum if f not in possible and minimum[f] <= n]
            if not pending or not (allowed(facts, range(n)) and can_cite(sources, maximum=n, minimum=n)
                                   and policy_array_possible([*facts, {"maxItems": n}], refs, n, fact_possible)):
                continue
            for name in pending:
                review = reviews[name]
                cites = review["source_refs"]
                id_rules = [*ids, *item_parts(review["evidence_ids"], 0, 1)]
                if (text_domain(id_rules) != set() and can_cite(cites, minimum=n)
                        and references_match(sources, facts, cites, n)):
                    possible[name] = id_rules
        return possible

    def rank_options(row, *, partial_only=False):
        # 系統ごとの支持、根拠ID、参照の件数を同時に照合する。独立性は推定しない。
        # PHP checkFamilyScores と同じ状態・点数の組合せを調べる。
        # 欠測と0点を分け、出典のない項目に既知点を再び許可しない。
        direct = {"ability": "H1", "market": "H2", "gap": "H3", "win_place": "H5"}
        points = {k: {x for x in (None, *range(cap + 1)) if allowed(row["scores"][k], x)}
                  for k, cap in SCORE_LIMITS.items()}
        options = {}
        for name in SUPPORTS:
            review = row["family_review"][name]
            ids, sources = review["evidence_ids"], review["source_refs"]
            cited = can_cite(sources)
            choices = []
            if cited and can_cite(ids, 1) and allowed(review["status"], "SUPPORTED"):
                choices.append("SUPPORTED")
            if allowed(ids, []):
                if cited and allowed(review["status"], "NO_SUPPORT"):
                    choices.append("NO_SUPPORT")
                if (cited or allowed(sources, [])) and allowed(review["status"], "DATA_MISSING"):
                    choices.append("DATA_MISSING")
            options[name] = choices
            if not choices:
                return set()

        # 先に系統・Tier・根拠IDを検査し、実現可能な組にだけ合計の検算を行う。
        # 同じ支持系統でも、残りの欄の欠測によって既知満点・許容合計が異なる。
        candidates = {}
        for states in product(*options.values()):
            statuses = dict(zip(options, states))
            group = frozenset(k for k, v in statuses.items() if v == "SUPPORTED")
            missing = not group and "DATA_MISSING" in states
            candidates.setdefault((group, missing), []).append(statuses)

        summary = {}
        def scores_fit(statuses, status=None):
            scores = points.copy()
            for name, key in direct.items():
                state = statuses[name]
                if state == "DATA_MISSING":
                    scores[key] = scores[key] & {None}
                elif state == "NO_SUPPORT":
                    scores[key] = scores[key] & {0}
                else:
                    scores[key] = scores[key] - {None}
            if statuses["ability"] == "DATA_MISSING":
                scores["V2"] = scores["V2"] & {None}
            if statuses["similar_value"] == "DATA_MISSING":
                scores["H4"] = scores["H4"] & {None}
            if not all(scores.values()):
                return False
            if not summary:
                for key in ("observed_sum", "observed_cap", "total_score", "score_status"):
                    values = ("complete", "partial") if key == "score_status" else (None, *range(87))
                    summary[key] = {v for v in values if allowed(row[key], v)}

            selected = summary
            if status:
                if status not in summary["score_status"]:
                    return False
                selected = dict(summary, score_status={status})
            # H4が既知ならV5も既知。H4が欠測でも複勝両端だけでV5を採点できる。
            for h4, v5 in ((scores["H4"] & {None}, scores["V5"]),
                           (scores["H4"] - {None}, scores["V5"] - {None})):
                if h4 and v5 and score_summary_possible(
                        dict(selected, scores=dict(scores, H4=h4, V5=v5)), lambda domain, x: x in domain):
                    return True
            return False

        # 根拠は支持系統ごとに1件。各位置で記録できる系統を求め、順序を固定せず割り当てる。
        evidence = row["evidence"]
        fixed = fixed_choices(evidence)
        available = {}

        def at(index, size, array):
            # 配列全体の候補を先に分け、同一候補の各位置だけを組み合わせる。
            # 個別行の列挙も、系統・ID・出典・事実を1件単位で照合してからIDを集める。
            extra = list(forced_items(evidence, size))
            cache = (index, size if extra else None, id(array))
            if cache in available:
                return available[cache]
            layouts = (array_layout(rule, refs) for rule in evidence)
            parts = [p[index] if index < len(p) else rest for p, rest in layouts]
            try:
                rules = list(layers([*parts, *extra], "evidence"))
                sources = list(layers(member(rules, "source_refs"), "evidence.source_refs"))
                facts = list(layers(member(rules, "facts"), "evidence.facts"))
            except ValueError:
                available[cache] = {}
                return {}
            entries = [array[index]] if array is not None else fixed_choices(rules)
            if entries is None:
                result = support_families(rules, sources, facts, row["family_review"])
            else:
                ids = {}
                for entry in entries:
                    if not isinstance(entry, dict) or not allowed(rules, entry):
                        continue
                    fields = {k: {"const": v} for k, v in entry.items()}
                    supported = support_families([*rules, constrain(**fields)],
                                                 [*sources, fields["source_refs"]],
                                                 [*facts, fields["facts"]], row["family_review"])
                    for family in supported:
                        ids.setdefault(family, []).append(entry["evidence_id"])
                result = {family: [{"enum": values}] for family, values in ids.items()}
            available[cache] = result
            return result

        def family_counts(group):
            # 系統だけに掛かる包含条件は、支持系統が決まれば一致件数も分かる。
            # 他の項目を使う条件は、未確定の欄を省いた仮の行で判定しない。
            for rule in evidence:
                test = rule.get("contains")
                if not isinstance(test, dict):
                    continue
                if (validation_fields(test).keys() - {"type", "required", "properties"}
                        or set(test.get("required", ())) - {"family"}
                        or test.get("properties", {}).keys() - {"family"}):
                    continue
                old = refs.get(("array", id(rule))) == DRAFT7
                low = 1 if old else rule.get("minContains", 1)
                high = len(group) if old else rule.get("maxContains", len(group))
                matches = [fits(test, {"family": f}) for f in group]
                if low > high or len(group) - matches.count(False) < low or matches.count(True) > high:
                    return False
            return True

        # 1頭の根拠は最大5件。系統と位置を対応させ、同じ馬の根拠IDが
        # 重複しないことを同時に検査する。未確定のIDを同一と決めつけない。
        def assignments(group):
            n = len(group)
            for array in ([None] if fixed is None else fixed):
                if array is not None and (not isinstance(array, list) or len(array) != n):
                    continue
                slots = [at(i, n, array) for i in range(n)]
                for order in permutations(sorted(group)):
                    if any(f not in slot for slot, f in zip(slots, order)):
                        continue
                    parts = [slot[f] for slot, f in zip(slots, order)]
                    domains = [text_domain(rules) for rules in parts]
                    if distinct([d for d in domains if d is not None]):
                        yield parts, domains

        def ranked(parts, domains):
            # 順位説明に使うIDは、同じ馬の根拠から重複なく選べること。
            # 根拠の並びには依存しない。候補を絞れない条件は実回答で確認する。
            ids = row[IDS]
            for n in range(1, len(parts) + 1):
                if not can_cite(ids, minimum=n, maximum=n):
                    continue
                candidates = [[text_domain([*rules, *item_parts(ids, j, n)]) for rules in parts]
                              for j in range(n)]
                for order in permutations(range(len(parts)), n):
                    choices = domains.copy()
                    for j, i in enumerate(order):
                        choices[i] = candidates[j][i]
                    if distinct([c for c in choices if c is not None]):
                        return True
            return False

        unranked = not partial_only and allowed(row["rank_basis"], "NOT_RANKED") and allowed(row[IDS], [])
        score = (not partial_only and allowed(row["rank_basis"], "SCORE")
                 and allowed(row["score_status"], "complete")
                 and all(values - {None} for values in points.values()))
        by_evidence = allowed(row["rank_basis"], "EVIDENCE")
        if not (unranked or score or by_evidence):
            return set()
        modes = set()
        for group, missing in sorted(candidates, key=lambda item: len(item[0])):
            n = len(group)
            if not allowed(evidence, range(n) if n else []) or not family_counts(group):
                continue
            states = candidates[group, missing]
            if not n:
                tier, status = ("UNVERIFIED", "UNVERIFIED") if missing else ("C", "NO_EVIDENCE")
                if (unranked and allowed(row["tier"], tier) and allowed(row["eligibility"], status)
                        and any(map(scores_fit, states))):
                    # 非適格ならどの帯にも置ける。別の適格馬の欠測が必要な場合にのみ再検査。
                    return {"NOT_RANKED"}
            elif (allowed(row["eligibility"], "ELIGIBLE") and
                  (allowed(row["tier"], "B") or n >= 2 and allowed(row["tier"], "A"))):
                # ID の並びを入れ替えても対応する採点状態は同じ。組ごとに1回だけ求める。
                checked = False
                for parts, domains in assignments(group):
                    if not checked:
                        complete = score and any(scores_fit(s, "complete") for s in states)
                        status = "partial" if partial_only else None
                        if not complete and not ((unranked or by_evidence)
                                                 and any(scores_fit(s, status) for s in states)):
                            break
                        checked = True
                        if unranked:
                            modes.add("REF")
                        if not (complete or by_evidence):
                            if not score:
                                return modes
                            break
                    if ranked(parts, domains):
                        if by_evidence:
                            modes.add("EVIDENCE")
                        if complete:
                            modes.add("SCORE")
                        if complete or not score:
                            return modes
                        break
        return modes

    def rank_sizes():
        # SCORE は帯内の適格馬全員の完了が必要。EVIDENCE は同じ帯に適格な
        # 部分欠測馬を最低1頭必要とする。非適格馬・参考馬は方式を変えない。
        required = next((i for i, (_, _, modes, _) in enumerate(positions)
                         if "EVIDENCE" in modes and "SCORE" not in modes), None)
        if required is None:
            return
        partial = {}
        rows = []
        for _, ranks, modes, row in positions:
            if id(row) not in partial:
                partial[id(row)] = bool(rank_options(row, partial_only=True))
            choices = []
            for b, rank in enumerate((1, 7, 13, 17)):
                if rank not in ranks:
                    continue
                if b == 3 or "NOT_RANKED" in modes:
                    choices.append((b, ""))
                elif "SCORE" in modes:
                    choices.append((b, "SCORE"))
                if b != 3 and partial[id(row)]:
                    choices.append((b, "partial"))
                elif b != 3 and "EVIDENCE" in modes:
                    choices.append((b, "complete"))
            rows.append(choices)

        def possible(n):
            if n <= required:
                return True
            ordered = sorted(rows[:n], key=len)

            @lru_cache(None)
            def assign(i, free, methods):
                if i == n:
                    return "complete" not in methods
                for b, mode in ordered[i]:
                    if not free[b]:
                        continue
                    old = methods[b]
                    if old and mode and (old == "SCORE") != (mode == "SCORE"):
                        continue
                    # partial が1頭入るまでは complete のみの根拠順位を未確定にする。
                    new = "partial" if "partial" in (old, mode) else old or mode
                    room = free[:b] + (free[b]-1,) + free[b+1:]
                    if not room[b] and new == "complete":
                        continue
                    if assign(i+1, room, methods[:b] + (new,) + methods[b+1:]):
                        return True
                return False

            capacity = tuple(max(0, min(n, end)-start) for start, end in ((0,6),(6,12),(12,16),(16,18)))
            return assign(0, capacity, ("",)*4)

        seats.intersection_update({n for n in seats if possible(n)})
        need(seats, "horses.items の rank_basis と score_status が両立しません。"
                    "EVIDENCE には同じ帯の適格馬に一部欠測が必要です")

    def inspect(rules, path):
        where = ".".join(path) or "回答"
        rules = list(layers(rules, where))
        possible = kinds.copy()
        for rule in rules:
            names = rule.get("type", kinds)
            types = {names} if isinstance(names, str) else set(names)
            if "number" in types:
                types.add("integer")
            possible &= types
        need(possible, f"{where} の必須欄の型が両立しません")
        if possible == {"string"}:
            low = max((r.get("minLength", 0) for r in rules), default=0)
            need(all(low <= r.get("maxLength", low) for r in rules),
                 f"{where} の minLength と maxLength が矛盾します")
            if (path[:2] == ("horses", "items") and low >= 1
                    and any("const" in r or "enum" in r for r in rules)):
                need(text_domain(rules) != set(), f"{where} に有効な文字列を記載できません")
        if path[:2] == ("horses", "items") and len(path) == 3:
            name = path[-1]
            if name == "horse_no":
                need(any(allowed(rules, i) for i in range(1, 19)), f"{where} は馬番1〜18を許可しません")
            elif name in ("observed_sum", "observed_cap", "total_score"):
                need((name == "total_score" and allowed(rules, None))
                     or any(allowed(rules, i) for i in range(87)), f"{where} の点数範囲が矛盾します")
                return rules
            elif name == "score_status":
                need(any(allowed(rules, v) for v in ("complete", "partial")),
                     f"{where} の許可値が矛盾します")
                return rules
            elif name in ("band", "tier", "eligibility", "rank_basis"):
                options = {"band": ("A", "B", "D", "REF"), "tier": ("A", "B", "C", "UNVERIFIED"),
                           "eligibility": ("ELIGIBLE", "NO_EVIDENCE", "UNVERIFIED"),
                           "rank_basis": ("SCORE", "EVIDENCE", "NOT_RANKED")}
                need(any(allowed(rules, v) for v in options[name]),
                     f"{where} の許可値が矛盾します")
                return rules
        elif path[:3] == ("horses", "items", "scores") and len(path) == 4:
            # 単独の矛盾は先に当該欄の名前で診断する。その後で合計との連動を調べる。
            need(allowed(rules, None) or
                 any(allowed(rules, i) for i in range(SCORE_LIMITS[path[-1]]+1)),
                 f"{where} に点数も欠測も記録できません")
            return rules
        elif path[:3] == ("horses", "items", "family_review") and len(path) == 5 and path[-1] == "status":
            return rules
        if possible == {"array"}:
            lo = max((r.get("minItems", 0) for r in rules), default=0)
            need(all(lo <= r.get("maxItems", lo) for r in rules),
                 f"{where} の minItems と maxItems が矛盾します")
            if path == ("horses",):
                # 最低頭数までの各位置を独立に確認する。任意の後続位置には広げない。
                def item(rule, index):
                    items = rule.get("items", True)
                    if "2020-12" in dialect and index < len(rule.get("prefixItems", ())):
                        return rule["prefixItems"][index]
                    if isinstance(items, list):
                        return items[index] if index < len(items) else rule.get("additionalItems", True)
                    return items
                # 位置制約は実際にその頭数を使うときだけ適用する。例えば通常で
                # 任意の5行目も、復旧で5頭以上が必須なら両立の検査に必要になる。
                seats.intersection_update(n for n in range(1, 19) if allowed(rules, range(n)))
                need(seats, "horses で1〜18頭のどの件数も指定できません")
                choices = {}
                for index in range(max(seats)):
                    parts = [item(r, index) for r in rules]
                    signature = tuple(map(id, parts))
                    if signature not in choices:
                        try:
                            choices[signature] = inspect(parts, path + ("items",))
                        except ValueError:
                            # この行が存在できない場合、それ以前で終了できる頭数だけを残す。
                            seats.intersection_update(range(1, index + 1))
                            if not seats:
                                raise
                            break
                    positions.append(choices[signature])
            return rules
        if possible != {"object"} or len(path) > 5:
            return
        required = set().union(*(r.get("required", ()) for r in rules))
        if recovery and not path:
            # 移行した復旧用の依存条件は必須の horses（または版ID）から発火する。
            required.update(("base_ranks", "rank_sources"))
        # 発火することが確定した依存だけ加える。任意の項目には波及させない。
        visited = set()
        while True:
            before = (len(rules), len(required))
            for rule in list(rules):
                for keyword in (("dependencies",) if dialect == DRAFT7 else ("dependentRequired", "dependentSchemas")):
                    for key, child in rule.get(keyword, {}).items():
                        if key not in required or (id(rule), keyword, key) in visited:
                            continue
                        visited.add((id(rule), keyword, key))
                        if isinstance(child, list):
                            required.update(child)
                        else:
                            for part in layers([child], where):
                                rules.append(part)
                                required.update(part.get("required", ()))
            if before == (len(rules), len(required)):
                break
        floor = max([len(required)] + [r.get("minProperties", 0) for r in rules])
        for rule in rules:
            need(floor <= rule.get("maxProperties", floor),
                 f"{where} の必須欄と maxProperties が矛盾します")
            if "propertyNames" in rule and required:
                restrictions = list(layers([rule["propertyNames"]], where + ".propertyNames"))
                for k in sorted(required):
                    need(allowed(restrictions, k), f"{where} の propertyNames が {k} を禁止します")
        children = {}
        for k in sorted(required):
            if not path:
                # 必須欄の依存を展開した後で記録し、任意の識別欄を強制しない。
                columns[k] = tuple(member(rules, k))
            children[k] = inspect(member(rules, k), path + (k,))
        if path[:2] == ("horses", "items") and len(path) >= 3 and path[2] in (
                "scores", "score_evidence", "family_review"):
            return children
        if path == ("horses", "items"):
            for key, entry in children["score_evidence"].items():
                refs_here = entry["source_refs"]
                if not can_cite(refs_here):
                    need(allowed(refs_here, []) and allowed(children["scores"][key], None),
                         f"{where}.scores.{key} と score_evidence.{key}.source_refs が両立しません")
                    children["scores"][key].append({"type": "null"})
            need(score_summary_possible(children, allowed),
                 f"{where} の scores・score_evidence と score_status・observed_cap・observed_sum・total_score が両立しません")
            need(counter_possible(children["counterevidence"]),
                 f"{where} の counterevidence に理由と出典を記録できません")
            modes = rank_options(children)
            available_bands = {"REF"} if modes & {"REF", "NOT_RANKED"} else set()
            if modes & {"SCORE", "EVIDENCE", "NOT_RANKED"}:
                available_bands.update(BANDS)
            need(available_bands,
                 f"{where} の tier・eligibility・family_review・scores・score_evidence・evidence・順位用根拠ID・rank_basis が両立しません")
            # 馬番と人気順位は別の軸。所属から許可される人気順位だけを求める。
            numbers = list(member(rules, "horse_no"))
            bands = list(member(rules, "band"))
            ranks = ("A",) * 6 + ("B",) * 6 + ("D",) * 4 + ("REF",) * 2
            return (frozenset(i for i in range(1, 19) if allowed(numbers, i)),
                    frozenset(i for i, band in enumerate(ranks, 1)
                              if band in available_bands and allowed(bands, band)), modes, children)

    inspect([doc, *entries], ())
    rank_sizes()
    positions = [(numbers, ranks) for numbers, ranks, _, _ in positions]
    # REFだけが成立しても、1頭以上の回答から全ての順位対象帯はなくならない。
    need(any(i <= 16 for _, ranks in positions for i in ranks),
         "horses.items の所属と evidence・順位用根拠ID・rank_basis・score_status が両立せず、A・B・D帯を記録できません")
    return columns, seats, positions


def patch(schema, recovery=False, *, strict=False, _pair=None):
    if strict:
        check_schema_input(schema)
    doc = deepcopy(schema)
    # Draft 7 の標準URIには末尾の # がある。照合時だけ末尾の空フラグメントを外す。
    # 元の $schema を維持し、非空フラグメントや重複した # は拒否する。
    uri = doc.get("$schema")
    need(isinstance(uri, str) and uri.removesuffix("#") in DIALECTS,
         f"未登録の $schema {uri!r}。末尾の / は取り除かず、規格と識別子を確認してください")
    for key in REF_KEYS:
        need(key not in doc, f"文書直下の {key} と判定条件の併記は移行できません")
    keys = doc["properties"]
    require_container(doc, "object", "回答")
    if read_version(doc) == R24:
        migrate_r24_ranks(doc, recovery)
    for name, version in zip(VERSION_KEYS, V621):
        field = inline(doc, keys, name)
        # 元の const が満たしていた長さだけを引き継ぐ。新版の許可値は const 1つに限定。
        if "maxLength" in field:
            field["maxLength"] = max(field["maxLength"], len(version))
        field["const"] = version
    need("horses" in doc["required"], "horsesが必須ではありません")
    top = dict(zip(VERSION_KEYS, V621))
    if recovery:
        need("base_ranks" in keys, "復旧用のbase_ranksがありません")
    else:
        top.update(normal_fields(doc))
        need("yellow_reviews" in doc["required"] and "selection_enabled" in doc["required"] and
             "expected_reviews" not in keys, "7項目黄色版の通常出力が必要です")
    horses = inline(doc, keys, "horses")
    horses_scope = scope_of(doc, horses)
    row = inline(horses_scope, horses, "items")
    dialect = row_dialect(doc, row)
    prefix = matching_prefix(horses, horses_scope, row, uri)
    copy_contains = matching_contains(horses, horses_scope, row)
    require_container(horses, "array", "horses")
    require_container(row, "object", "horses.items")
    row_scope = scope_of(horses_scope, row)
    p = row["properties"]
    required = {"band", "tier", "eligibility", "evidence", "rank_basis", IDS, "scores", "score_evidence"}
    if not recovery:
        required.update({"nonselect_reason", "public_candidate"})
    else:
        need(not {"nonselect_reason", "public_candidate"}.intersection(p),
             "公開欄を持つ復旧形式は個別対応が必要です")
    need(required <= set(row["required"]), "馬行の必須項目を確認してください")
    for name in ("scores", "score_evidence"):
        comp = inline(row_scope, p, name)
        check_seven(comp, name, row_scope, dialect)
    ranked_ids = migrate_ids(row_scope, p, dialect)
    migrate_basis(row_scope, p)
    rules = row["allOf"]
    need(not any(isinstance(r, dict) and r.get("$comment") == MARK for r in rules), "REF修正済みです")
    # 全欄版では add_row_contract で必ず揃う欄も、移行後の条件判定に含める。
    # 原本で任意だった馬番などの存在に連動して旧下限が残るのを防ぐ。
    expected = ROW_FIELDS if recovery else ROW_FIELDS + PUBLIC_FIELDS
    full_row = p.keys() >= set(expected)
    mandatory = expected if full_row else ()
    tiers = tier_fields(row_scope, row, mandatory)
    targets = {"band": "REF", IDS: None, "rank_basis": "NOT_RANKED"}
    if not recovery:
        nr = inline(row_scope, p, "nonselect_reason")
        targets["nonselect_reason"] = reason_keys(row_scope, nr, dialect)
    row_keys = guaranteed_keys(row, row_scope, dialect, mandatory, "horses.items")
    # 同じ馬行に掛かる主定義に基づく。追加の if や contains が自分自身を
    # 無条件に成立させることはない。通常・復旧の定義は別々に取り出す。
    common_row = tuple(common_parts(row, row_scope, dialect))
    if dialect == uri.removesuffix("#"):
        # 最上位の allOf 等から horses.items に常時掛かる制約も、全行共通。
        # 同じ位置の if、contains、位置限定の prefixItems は根拠に使わない。
        arrays = member_parts(common_parts(doc, doc, dialect), "horses", dialect)
        common_row += universal_items(arrays, dialect)
    evidence_parts = universal_items(member_parts(common_row, "evidence", dialect), dialect)
    top["horses"] = (targets, row_keys, evidence_parts)
    fixed_keys = frozenset(NORMAL_KEYS) if not recovery and keys.keys() >= set(NORMAL_KEYS) else None
    migrate_layers(doc, doc, top, "復旧回答" if recovery else "通常回答", dialect=uri, known=fixed_keys)
    migrate_layers(horses, horses_scope, targets, "horses", dialect=uri, item_keys=row_keys,
                   evidence_parts=evidence_parts)
    migrate_layers(row, row_scope, targets, "horses.items", row=True, dialect=dialect,
                   known=row_keys, primary_tiers=tuple(t for _, t in tiers), evidence_parts=evidence_parts)
    band = inline(row_scope, p, "band")
    for then_scope, tier_then in tiers:
        original = tier_then["properties"]
        migrate_layers(tier_then, then_scope, targets, "Tier A/B.then", row=True,
                       dialect=dialect, required=row_keys, evidence_parts=evidence_parts)
        migrate_basis(then_scope, original, tier=True)
        # unevaluatedProperties の評価記録を保ち、最低件数は所属別の条件へ移す。
        original[IDS] = {}
        if tier_copy(then_scope, original, "band", band):
            extend_enum(original["band"], BANDS, "REF")
        if not recovery and tier_copy(then_scope, original, "nonselect_reason", nr):
            migrate_reason(original["nonselect_reason"], then_scope, dialect,
                           "Tier A/B.then.properties.nonselect_reason", targets["nonselect_reason"])
    extend_enum(band, BANDS, "REF")
    unranked = props(rank_basis={"const": "NOT_RANKED"}, **{IDS: {"const": []}})
    ref = props(band={"const": "REF"})
    ranked = props(band={"enum": ["A", "B", "D"]}, eligibility={"const": "ELIGIBLE"})
    # minItems 単独では null 等の非配列を拒否できない。共有元には手を加えない。
    rules.append({"$comment": MARK, "if": ranked,
                  "properties": {"evidence": {"type": "array", "maxItems": 5},
                                 "tier": {"enum": ["A", "B", "C", "UNVERIFIED"]}},
                  "then": props(rank_basis={"enum": ["SCORE", "EVIDENCE"]}, **{IDS: ranked_ids}),
                  "else": unranked})
    # Tier A/B の既存ルールに加え、根拠なし・未確認の行も所属によらず照合する。
    for tier, status in (("C", "NO_EVIDENCE"), ("UNVERIFIED", "UNVERIFIED")):
        rules.append({"if": props(tier={"const": tier}),
                      "then": props(eligibility={"const": status}, evidence={"const": []})})
    if not recovery:
        migrate_reason(nr, row_scope, dialect, "nonselect_reason", targets["nonselect_reason"])
        rules.append({"if": ref, "then": props(public_candidate={"const": False},
                       nonselect_reason={"anyOf": [reason(REFERENCE), reason("SELECTION_DISABLED")]}),
                      "else": {"not": props(nonselect_reason=reason(REFERENCE))}})
        # 選出候補なら適格で理由は null。非選出理由は参考、枠外、根拠なし、未確認を分ける。
        unselected = {"if": ref, "then": props(nonselect_reason=reason(REFERENCE)),
                      "else": {"allOf": [
                          {"if": props(eligibility={"const": status}),
                           "then": props(nonselect_reason=reason(code))}
                          for status, code in (("ELIGIBLE", "BAND_QUOTA"),
                                               ("NO_EVIDENCE", "NO_EVIDENCE"),
                                               ("UNVERIFIED", "UNVERIFIED"))]}}
        running = {"properties": {"public_candidate": {"type": "boolean"}},
                   "if": props(public_candidate={"const": True}),
                   "then": props(eligibility={"const": "ELIGIBLE"}, nonselect_reason={"type": "null"}),
                   "else": unselected}
        stopped = props(public_candidate={"const": False}, nonselect_reason=reason("SELECTION_DISABLED"))
        doc.setdefault("allOf", []).append(selection_rule(keys, running, stopped))

    # 馬行を別の位置へ複製する前に通常・復旧の両方へ同じ基礎検査を加える。
    add_row_contract(row, recovery, full_row)
    need(1 <= horses.get("maxItems", 18) and horses.get("minItems", 0) <= 18
         and horses.get("minItems", 0) <= horses.get("maxItems", 18), "horses の件数が1〜18頭と矛盾します")
    horses["minItems"] = max(1, horses.get("minItems", 0))
    horses["maxItems"] = min(18, horses.get("maxItems", 18))
    for index in range(len(prefix)):
        prefix[index] = deepcopy(row)
    if copy_contains:
        horses["contains"] = deepcopy(row)
    # 既存の allOf の参照位置や注釈は保つ。復旧の順位・出典の対応は、
    # 必須の horses が存在する時に回答全体へ適用する。既存の依存条件は上書きしない。
    if recovery:
        dep = "dependencies" if uri.removesuffix("#") == DRAFT7 else "dependentSchemas"
        relations = doc.setdefault(dep, {})
        for trigger in ("horses", *VERSION_KEYS):
            if trigger not in relations:
                relations[trigger] = recovery_rule(keys)
                break
        else:
            doc.setdefault("allOf", []).append(recovery_rule(keys))
    refs, states = check_other_uses(schema, doc, recovery, strict=strict)
    if fixed_keys:
        # 通常出力に新設した選出規則の内側に置き、移行元の共通条件の推定に使わない。
        doc["allOf"][-1]["allOf"] = [normal_contract(full_row)]
    if strict:
        doc.setdefault("allOf", []).append(strict_contract(keys, recovery, full_row, uri))
        layout = check_fixed_layout(doc, refs, recovery, states.get((None, None), ()))
        if _pair is not None:
            _pair.append((layout, refs, states, doc))
    return doc


def shared_roster(left, right):
    """通常と復旧で行順を固定せず、同一の重複しない馬番を全位置に割り当てる。"""
    n = len(left)
    if not n or len(right) != n:
        return False
    if len(set(left)) == len(set(right)) == 1:
        return len(left[0] & right[0]) >= n
    # 通常行 → 馬番入口 → 馬番出口 → 復旧行。各辺の容量は1。
    # 入口と出口を分けることで同一馬番の再利用を禁止する。
    graph = {}
    def edge(start, end):
        graph.setdefault(start, set()).add(end)
        graph.setdefault(end, set())

    for i in range(n):
        edge("start", ("normal", i))
        for h in left[i]:
            edge(("normal", i), ("in", h))
        for h in right[i]:
            edge(("out", h), ("recovery", i))
        edge(("recovery", i), "end")
    for h in range(1, 19):
        edge(("in", h), ("out", h))

    def augment(start, seen):
        if start == "end":
            return True
        seen.add(start)
        for nxt in graph[start]:
            if nxt not in seen and augment(nxt, seen):
                graph[start].remove(nxt)
                graph[nxt].add(start)
                return True
        return False

    return all(augment("start", set()) for _ in range(n))


def compatible_rows(left, right, third=None):
    """共通の馬番・帯を候補に残し、馬番と人気順位の重複をそれぞれ検査する。"""
    if third is not None:
        # 同一の行制約が二つあれば、同じ解を再使用できる。三者の行順は固定しない。
        if left == right:
            return compatible_rows(left, third)
        if third == left or third == right:
            return compatible_rows(left, right)
        if not compatible_rows(left, third) or not compatible_rows(right, third):
            return False
    ranks = frozenset(range(1, len(left) + 1))

    def supported(rows, other):
        # 相手側で馬番が確定していれば、他の自由な行で同じ馬番を使う余地はない。
        fixed = frozenset(h for ns, _ in other if len(ns) == 1 for h in ns)
        possible = [(ns if len(ns) == 1 else ns - fixed, rs) for ns, rs in other]
        for numbers, positions in rows:
            available = positions & ranks
            hs, ps = set(), set()
            for ns, rs in possible:
                if not numbers.isdisjoint(ns) and not available.isdisjoint(rs):
                    hs.update(numbers & ns)
                    ps.update(available & rs)
            yield frozenset(hs), frozenset(ps)

    a = list(supported(left, right))
    b = list(supported(right, left))

    def feasible(rows, others):
        return all(shared_roster([row[i] for row in rows], [row[i] for row in others]) for i in (0, 1))

    if not feasible(a, b):
        return False
    # 片方で馬番か所属が全行共通なら、反対側の割当てに合わせて順を決められる。
    if a == b:
        return third is None or compatible_rows(a, third)
    if third is None and any(len({row[i] for row in side}) == 1 for side in (a, b) for i in (0, 1)):
        return True

    # 馬番と帯を別々に割り当てると、それぞれ違う行の組でだけ成立することがある。
    # 通常と復旧で対応する行をひと組ずつ決め、その共通範囲に同一の馬番・人気を
    # 割り当てられるか検査する。決定した行は両側で同じ条件なので順を問わない。
    def options(row, rows):
        ns, rs = row
        for key in dict.fromkeys(rows):
            hs, ps = ns & key[0], rs & key[1]
            if hs and ps:
                yield key, (hs, ps)

    def joint(rows, others, fixed):
        if not rows:
            return True
        # 両側から対応先の少ない行を優先。同じ条件の行を入れ替えるだけの
        # 組合せは繰り返さない。候補のない行がひとつでもあれば両立しない。
        best = None
        for side, opposite in ((rows, others), (others, rows)):
            for candidate in dict.fromkeys(side):
                group = list(options(candidate, opposite))
                if not group:
                    return False
                size = (len(group), len(candidate[0]) * len(candidate[1]))
                if best is None or size < best:
                    best = size
                    rows, others, row, choices = side, opposite, candidate, group
        remaining = rows.copy()
        remaining.remove(row)
        for other, merged in choices:
            rest = others.copy()
            rest.remove(other)
            paired = fixed + [merged]
            if not feasible(paired + remaining, paired + rest):
                continue
            # 三者のうち二者の行を合わせた共通範囲で、復旧も同じ馬番・帯を使えるか。
            if third is not None and (not compatible_rows(paired + remaining, third)
                                      or (rest and not compatible_rows(paired + rest, third))):
                continue
            if joint(remaining, rest, paired):
                return True
        return False

    return joint(a, b, [])


def fixed_branches(entries, required, refs, enabled, role):
    """必須の役割・選出状態から一意になる分岐だけを照合対象に加える。"""
    facts = {"ai_role": role, "selection_enabled": enabled}
    fits = strict_matcher(refs)
    names = set(required)
    result = list(entries)
    seen = set(map(id, entries))

    def match(rule):
        if isinstance(rule, bool):
            return rule
        status = []
        if id(rule) in refs:
            target, dialect = refs[id(rule)]
            status.append(match(target))
            if dialect == DRAFT7:
                return status[0]
        for key, value in rule.items():
            if key in NOTES or key in ("$id", "$schema", "$anchor", "$defs", "definitions", "then", "else"):
                continue
            if key == "$ref" and id(rule) in refs:
                continue
            if key == "properties":
                status.extend(fits(sub, facts[k]) if k in names and k in facts else None
                              for k, sub in value.items())
            elif key == "required":
                status.append(True if set(value) <= names else None)
            elif key == "allOf":
                status.extend(match(part) for part in value)
            elif key == "not":
                test = match(value)
                status.append(None if test is None else not test)
            elif key == "type":
                status.append("object" in (value if isinstance(value, list) else (value,)))
            else:
                status.append(None)
        return False if False in status else None if None in status else True

    def add(rule):
        need(rule is not False, "役割・選出状態の確定条件が回答を禁止しています")
        if rule is True or id(rule) in seen:
            return
        seen.add(id(rule))
        result.append(rule)
        if id(rule) in refs:
            target, dialect = refs[id(rule)]
            add(target)
            if dialect == DRAFT7:
                return
        names.update(rule.get("required", ()))
        for child in rule.get("allOf", ()):
            add(child)

    # entries は既に必須の参照・allOf・依存を含む。確定した枝で新しく必須に
    # なる欄は次の周回から利用。任意の復旧欄の値や存在は仮定しない。
    before = -1
    while before != len(result):
        before = len(result)
        for rule in result:
            if not isinstance(rule, dict) or (id(rule) in refs and refs[id(rule)][1] == DRAFT7):
                continue
            if "if" in rule:
                test = match(rule["if"])
                if test is not None:
                    add(rule.get("then" if test else "else", True))
            for key in ("oneOf", "anyOf"):
                if key in rule:
                    viable = [part for part in rule[key] if match(part) is not False]
                    need(viable, f"役割・選出状態に合う {key} の分岐がありません")
                    if len(viable) == 1:
                        add(viable[0])
    return tuple(result) if len(result) != len(entries) else entries


def check_shared_input(pair):
    """同じレース・役割・凍結入力を両設定で扱えるための必要条件を照合。"""
    ((normal, ns, _), a, states, doc), (base, b, rec_states, rec_doc) = pair
    links = {**a, **b}
    fits = strict_matcher(links)
    original = rec_states[None, None]
    reasons = set()
    matched = False
    for enabled in (True, False):
        # 通常の両役は、選出中と停止時のどちらも必要。復旧を一方の状態だけで
        # 使用する場合も、通常のもう一方の検査を省略しない。
        by_role = {r: fixed_branches(states[enabled, r], normal, a, enabled, r) for r in ROLES}
        pairs = [(role, by_role[role], by_role[other]) for role, other in (ROLES, ROLES[::-1])]
        (_, s1, left), (_, s2, other_rows) = (
            check_fixed_layout(doc, a, False, entries) for _, entries, _ in pairs)
        sizes = {n for n in s1 & s2 if compatible_rows(left[:n], other_rows[:n])}
        need(sizes, "1st と 2nd で同じ馬番・所属帯を重複なく記録できません")
        first, second = (check_strict_state(entries, normal.keys(), links, enabled, role,
                                            seats=sizes, partner=other) for role, entries, other in pairs)
        common = first & second
        need(common, "1st と 2nd で同じ頭数・配分モードの枠を記録できません")
        if matched:
            continue
        recovery_possible = False
        for role, entries, other in pairs:
            try:
                # 復旧の役割が必須なら、役割ごとの条件を同じ役割の通常回答と照合する。
                branch = fixed_branches(original, base[0], b, enabled, role)
                recovery, rs, right = (base if branch is original else
                                       check_fixed_layout(rec_doc, b, True, branch))
                seats = {n for n in ns & rs if all(fits(rule, n) is not False
                                                   for rule in recovery.get("N", ()))}
                need(seats, "通常・復旧の horses と必須の N に共通の頭数がありません")
                rules = tuple(constrain(**{k: rule}) for k, column in recovery.items() for rule in column)
                allowed = check_strict_state(rules, recovery.keys(), links, enabled, role,
                                             seats=seats, recovery=recovery)
                recovery_possible = True
                available = {n for n in {size for size, _ in common & allowed}
                             if compatible_rows(left[:n], other_rows[:n], right[:n])}
                need(available, "通常・復旧で共通の頭数・馬番・所属帯・配分がありません")
                shared = normal.keys() & (recovery.keys() - {"horses"})
                extra = tuple(constrain(**{k: rule}) for k in sorted(shared) for rule in recovery[k])
                choices = check_strict_state(entries + extra, normal.keys(), links, enabled, role,
                                             seats=available, recovery=recovery, partner=other)
                need(common & choices, "通常・復旧で同じ役割の枠を記録できません")
            except ValueError as exc:
                reasons.add(str(exc))
                continue
            matched = True
            break
        # 選出時に復旧できる設定なら、停止時だけの偶然の一致では通さない。
        if enabled and recovery_possible:
            need(matched, "選出時の復旧条件が通常と両立しません。" + "。".join(sorted(reasons)))
    need(matched, "同じ役割・選出状態で必須の凍結条件を記録できません。" + "。".join(sorted(reasons)))


def write_pair(source, target, *, require_full=False, strict=False):
    need(source.is_dir() and target.parent.is_dir(), "入力または出力先の親ディレクトリがありません")
    need(not target.exists() and not target.is_symlink(), "出力先は新規ディレクトリを指定してください")
    result = {}
    versions = []
    pair = []
    for i, filename in enumerate(FILES):
        try:
            original = load(source / filename)
            versions.append(read_version(original))
            if not i and require_full:
                missing = sorted(set(NORMAL_KEYS) - original["properties"].keys())
                need(not missing, f"通常回答の23項目に必要な定義がありません {missing}")
            item = patch(original, recovery=bool(i), strict=strict, _pair=pair)
            result[filename] = render(item, compact=item["allOf"][-1] if strict else None) + "\n"
            need(same_json(json.loads(result[filename], parse_float=Decimal), item),
                 "再読込で数値または定義が変化しました")
        except (ValueError, KeyError, TypeError, IndexError, AttributeError, RecursionError, re.error) as exc:
            raise ValueError(f"{filename}　{exc}") from exc
    need(versions[0] == versions[1], "通常・復旧の版が不一致です")
    if strict:
        try:
            check_shared_input(pair)
        except (ValueError, KeyError, TypeError, IndexError, AttributeError, RecursionError, re.error) as exc:
            raise ValueError(f"{FILES[0]} と {FILES[1]} の共通条件　{exc}") from exc
    with tempfile.TemporaryDirectory(dir=target.parent) as temp:
        bundle = Path(temp) / "pair"
        bundle.mkdir()
        for filename, contents in result.items():
            (bundle / filename).write_text(contents, encoding="utf-8")
        need(not target.exists() and not target.is_symlink(), "出力先が既に存在します")
        bundle.rename(target)


if __name__ == "__main__":
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("source", type=Path, help="7項目版スキーマ2ファイルのあるフォルダ")
    ap.add_argument("target", type=Path, help="未使用の出力フォルダ名")
    ap.add_argument("--strict", action="store_true", help="運用向け。抜粋を拒否し、市場根拠・5系統を追加検査")
    args = ap.parse_args()
    try:
        write_pair(args.source, args.target, require_full=True, strict=args.strict)
    except (ValueError, KeyError, TypeError, IndexError, AttributeError, OSError) as exc:
        ap.error(f"作成中止。入力を変更していません。{exc}")
    print("通常・復旧の設定を作成しました。実際の検証器で選出時・停止時・訂正・復旧の回答を照合してください。")
