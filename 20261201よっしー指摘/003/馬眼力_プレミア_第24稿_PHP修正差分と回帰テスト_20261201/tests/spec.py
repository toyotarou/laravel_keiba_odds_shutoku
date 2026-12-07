"""Check the extracted Premium TXT contract. Run: python spec.py PROMPT.txt [--self-test]

Uses only the Python standard library. The finite arithmetic checks test the published
90/10 contract and the constants in the document. This does not exercise an AI, a
production serializer, an API call, Laravel, a database, or any live publication.
"""
import argparse
from collections import Counter
from fractions import Fraction
from itertools import product
from pathlib import Path
import re

BANDS = ("A", "B", "D")
CAPS = {"H1": 26, "H2": 17, "H3": 12, "H4": 11, "H5": 6, "V2": 10, "V5": 4}
FAMILIES = ("ability", "market", "gap", "win_place", "similar_value")
TOP = ("schema_version,prompt_version,ai_role,race_id,snapshot_hash,selection_enabled,"
       "mode,mode_status,allocation_mode,mode_policy_id,target_count,role_cap,quota,"
       "role_quota,learning_stage,horses,band_ranks,evidence_band_ranks,selection_ranks,"
       "yellow_reviews,public_candidates,shortfalls,validation_issues").split(",")
HORSE = ("horse_no,band,tier,eligibility,family_review,evidence,counterevidence,scores,"
         "score_evidence,score_status,total_score,observed_sum,observed_cap,rank_basis,"
         "rank_reason,evidence_rank_evidence_ids,evidence_rank_reason,public_candidate,"
         "nonselect_reason,explanation").split(",")
STATUSES = ("SELECTION_DISABLED", "NO_BOUNDARY", "TIER_MISMATCH", "EVIDENCE_BASIS",
            "YELLOW_UNAVAILABLE", "SWAP", "KEEP")
WIRE = ("SOURCE_DICT_V3", "SOURCE_TABLE_V1")
BEGIN = "<<<BAGANRIKI_V041_R8_BEGIN>>>"
END = "<<<BAGANRIKI_V041_R8_END>>>"

def one(pattern, text):
    found = re.findall(pattern, text, re.M)
    if len(found) != 1:
        raise ValueError(f"expected exactly one match for {pattern!r}, found {len(found)}")
    return found[0]

def need(predicate, label):
    if not predicate:
        raise ValueError(label)

def section(text, start, end):
    a = text.index(start)
    return text[a:text.index(end, a + len(start))]

def listed_keys(text, label, expected):
    keys = one(r"^" + label + r"：([a-zA-Z0-9_,]+)。$", text).split(",")
    need(Counter(keys) == Counter(expected), label)

def role_contract(document, role, wire, revision, schema, version):
    marker = r"^────────── " + role + r" プロンプト%s ──────────$"
    one(marker % "開始", document)
    one(marker % "終了", document)
    body = one(marker % "開始" + r"\n([\s\S]*?)\n" + marker % "終了", document)
    need(body.startswith("あなたは" + role + " AI。"), role + " ownership")
    need(one(r"^【送信形式 (\w+)】$", body) == wire, role + " appendix")
    need(body.count("\n"+BEGIN+"\n{JSON}\n"+END+"\n") == 1, role + " response envelope")
    need(one(r'^schema_version="([^"]+)"。$', body) == schema, role+" output schema")
    need(one(r'^prompt_version="([^"]+)"。$', body) == version, role+" output prompt version")
    listed_keys(body, "トップレベル必須", TOP)
    listed_keys(body, "各horses必須", HORSE)
    score_decl = one(r"^(H1 能力・条件再現.*)。$", body)
    cap_pairs = re.findall(r"([HV][1-5]) [^、0-9]*([0-9]+)", score_decl)
    need(len(cap_pairs) == 7 and dict((k,int(v)) for k,v in cap_pairs) == CAPS, role+" item caps")
    score_keys = one(r"scores/score_evidenceは([A-Z0-9,]+)の7キー", body)
    need(Counter(score_keys.split(","))==Counter(CAPS.keys()),role+" score keys")
    need(sum(list(CAPS.values())[:5])==72 and sum(CAPS.values())==86, "base score denominator")
    need("H小計72、V小計14、合計86点満点" in body, role+" subtotals")
    fam_keys = re.findall(r"^(ability|market|gap|win_place|similar_value)：",body,re.M)
    need(Counter(fam_keys)==Counter(FAMILIES),role+" families")
    for rule in ("馬眼力指数、補正OPI、推定確定単勝", "similar_valueとV2のみ",
                 "旧指数を逆算しない", "黄色は境界比較専用", "COLLECT_ONLY",
                 "学習へ足さず", "同じ役割の凍結入力", "yellow_expected_v2は独立フィールドのまま"):
        need(rule in body,role+" rule "+rule)
    if role == "1st":
        need("role_cap=target_count、role_quota=quota" in body,role+" quota")
        for rule in ("v=value", "ah=applicable_horse_nos", "field_auto[field].os[s]",
                     "field_auto[field].as[s]", "entries のキー（source_ref）",
                     "UTF-8", "先頭9バイト", "h1_能力_6"):
            need(rule in body,role+" dictionary "+rule)
    else:
        need("role_cap=min(5,target_count)" in body,role+" quota")
        for rule in ("source_table.columns", "source_table.time_dict", "rows の行番号（0始まり）",
                     "source_table.field_defaults[field]", "UTF-8", "先頭9バイト", "h1_能力_6"):
            need(rule in body,role+" table "+rule)
    need("h1_能力_6".encode()[:9].decode()=="h1_能力",role+" Unicode prefix")
    yellow = section(body,"【黄色期待値数による最後の1枠の比較】","【公開】")
    seq = re.findall(r"^[1-5]\. .*? → ([A-Z_]+)",yellow,re.M)
    need(tuple(seq)==STATUSES[:5],role+" decision precedence")
    enum = one(r"decisionは ([A-Z_ /]+) のいずれか",yellow)
    need(tuple(enum.split(" / "))==STATUSES,role+" review enum")
    for band in BANDS:
        need(band+":{incumbent,challenger,decision}" in yellow,role+" "+band+" review fields")
    for rule in ("有効なWかPのいずれかが2.00以上なら支持",
                 "両方が有効で2.00未満ならNO_SUPPORT/H3=0",
                 "一方が未達でもう一方が不明", "gap=DATA_MISSING・H3=null",
                 "marketのevidenceだけmarket_claim={kind,metric}",
                 'observation="支持加速（12→9→6分）"', "kind=OTHER、metric=null",
                 "同時点の単勝と複勝", "有効な組が一つあればV5は既知",
                 "全5系統がNO_SUPPORTの場合だけC/NO_EVIDENCE",
                 "全N頭を含む完全なJSON",
                 "当該帯の3順位", "同role入力"):
        need(rule in body,role+" evidence/correction contract "+rule)
    need("J(j)>J(i)ならSWAP、それ以外はKEEP" in yellow,role+" tie")
    need("丸めず、同値ならiを維持" in yellow,role+" rounding")
    need("有効6頭または帯全体が利用不能" in yellow and "適格馬だけに絞って" in yellow,
         role+" population")
    need("A:CAL_3IN_14_18,B:SCREEN_MEDIAN,D:SCREEN_MEDIAN" in yellow and "13頭以下なら3帯ともSCREEN_MEDIAN" in yellow,role+" routing")
    need("2n−rank_x2(h)" in yellow and "2×(n−1)" in yellow,role+" rank normalisation")
    j = one(r"J\(h\)=([0-9]+)×\(n−1\)×total_score\(h\)＋([0-9]+)×\[2n−rank_x2\(h\)\]",yellow)
    need(j==("18","86"),role+" integer comparison coefficients")
    need("0.90×B(h)＋0.10×Y(h)" in yellow and "100×total_score(h)÷86" in yellow,role+" mix")
    return section(body,"【目的】","【送信形式 ")

def verify(text):
    revision=one(r"^\d{4}年\d{1,2}月\d{1,2}日[ 　]+第(\d+)稿（",text)
    schema, prompt, textrev=one(r"schema_version=([a-z0-9-]+)、prompt_version=([a-z0-9-]+)、prompt_text_revision=([A-Z0-9_]+)。",text)
    need(schema=="baganriki-v041-r12-2-w2-score7-yellow-v2", "schema family")
    need(prompt==schema+"-20261201-r"+revision and textrev=="SCORE7_YELLOW_V2_20261201_"+revision,"edition identifiers")
    common1=role_contract(text,"1st",WIRE[0],revision,schema,prompt)
    common2=role_contract(text,"2nd",WIRE[1],revision,schema,prompt)
    need(common1==common2,"shared role text differs")
    return revision

def arithmetic():
    ncases = 0
    for n in range(2,9):
        for score_gap, rank_i, rank_j in product(range(87),range(2,2*n+1),range(2,2*n+1)):
            raw = Fraction(-90*score_gap,86)+Fraction(10*(rank_i-rank_j),2*(n-1))
            integer=-18*(n-1)*score_gap+86*(rank_i-rank_j)
            need((raw>0,raw==0)==(integer>0,integer==0),"90/10 comparison mismatch")
            ncases+=1
    return ncases

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("prompt",type=Path)
    parser.add_argument("--self-test",action="store_true")
    args=parser.parse_args()
    raw=args.prompt.read_bytes()
    need(not raw.startswith(b"\xef\xbb\xbf"),"unexpected BOM")
    text=raw.decode("utf-8")
    revision=verify(text)
    ncases=arithmetic()
    if args.self_test:
        # Break the 2nd role only: no outside narrative or earlier historical claim can mask it.
        sep="────────── 2nd プロンプト開始 ──────────"
        pre,role=text.split(sep)
        mutations=[('J(j)>J(i)','J(j)>=J(i)'),('H2 同馬の支持推移17','H2 同馬の支持推移18'),
                   ('【送信形式 SOURCE_TABLE_V1】','【送信形式 SOURCE_DICT_V3】'),
                   (BEGIN,"<<<WRONG_BEGIN>>>"),('evidence_rank_evidence_ids,','unexpected_id,')]
        for before,after in mutations:
            need(before in role,"self-test mutation target "+before)
            try:
                verify(pre+sep+role.replace(before,after))
            except ValueError:
                continue
            raise AssertionError("undetected mutation "+before)
        print(f"detected {len(mutations)} deliberately broken prompt variants")
    print(f"PASS R{revision}: both role contracts and wire appendices, declared keys and caps, precedence, version and markers; {ncases} arithmetic comparisons.")

if __name__ == "__main__":
    main()
