"""Grade, per-item points, evidence timing and tone extras. Pure functions + small DB helpers."""
import hashlib, json
from common import q, one, new_uuid, norm_text

GRADES = [(90, "A"), (80, "B"), (70, "C"), (60, "D")]


def grade_for(score):
    if score is None:
        return None
    s = round(float(score), 1)
    for lo, g in GRADES:
        if s >= lo:
            return g
    return "F"


def item_points(answer, qtype):
    """0..100 points for one answer."""
    if qtype == "scale_1_5":
        return round(max(0.0, min(1.0, (float(answer) - 1) / 4.0)) * 100.0, 2)
    return 100.0 if float(answer) >= 1 else 0.0


def rubric_version(questionnaire):
    blob = json.dumps(questionnaire.get("questions", []), sort_keys=True)
    return "%s:%s" % (questionnaire.get("name", "q"), hashlib.md5(blob.encode()).hexdigest()[:8])


def recompute(items):
    """Weighted mean of applicable items' points, rounded like worker/score.py total_score."""
    num = den = 0.0
    for it in items:
        if it["applicable"] and it["points"] is not None:
            num += float(it["weight"]) * float(it["points"]); den += float(it["weight"])
    return round(num / den, 1) if den else None


def quote_time(words, quote):
    """Start time (s) of the first word of `quote` in the word list, or None. Token-wise match on normalised text."""
    qt = norm_text(quote).split()
    if not qt:
        return None
    toks, idx = [], []
    for i, w in enumerate(words):
        for t in norm_text(w.get("w", "")).split():
            toks.append(t); idx.append(i)
    for n in sorted({len(qt), min(len(qt), 6), min(len(qt), 4)}, reverse=True):   # full quote, then its opening words
        for i in range(0, len(toks) - n + 1):
            if toks[i:i + n] == qt[:n]:
                return round(float(words[idx[i]].get("s", 0)), 2)
    return None


def build_items(result, questionnaire, words):
    """One dict per questionnaire item (items the model skipped are not-applicable)."""
    ans = {a.get("id"): a for a in (result or {}).get("answers", [])}
    out = []
    for x in questionnaire["questions"]:
        a = ans.get(x["id"])
        w = float(x.get("weight", 1))
        if a is None or not a.get("applicable", True):
            out.append({"item_key": x["id"], "answer": (a or {}).get("answer"), "points": None, "weight": w,
                        "applicable": False, "evidence": None, "evidence_t": None})
            continue
        ev = next((e for e in a.get("evidence", []) if e and e.strip()), None)
        out.append({"item_key": x["id"], "answer": a["answer"], "points": item_points(a["answer"], x.get("type")),
                    "weight": w, "applicable": True, "evidence": ev,
                    "evidence_t": quote_time(words, ev) if ev else None})
    return out


def save_items(conn, score_uuid, call, items):
    q(conn, "delete from v_pbx_ci_score_items where score_uuid=%s", (score_uuid,))
    for it in items:
        q(conn, "insert into v_pbx_ci_score_items (uuid, domain_uuid, score_uuid, call_uuid, item_key, answer, points, weight, applicable, evidence, evidence_t)"
                " values (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
          (new_uuid(), call["domain_uuid"], score_uuid, call["uuid"], it["item_key"], it["answer"], it["points"], it["weight"],
           it["applicable"], it["evidence"], it["evidence_t"]))


# ---------- sentiment -------------------------------------------------------------------------------
def sentiment_averages(entries):
    """(agent_avg, cust_avg, cust_delta). delta = mean of last third minus mean of first third of the customer's windows."""
    def mean(v): return round(sum(v) / len(v), 3) if v else None
    a = [e["s"] for e in entries if e["spk"] == "a"]
    c = [e["s"] for e in sorted((e for e in entries if e["spk"] == "c"), key=lambda e: e["t"])]
    delta = None
    if len(c) >= 2:
        k = max(1, len(c) // 3)
        delta = round(sum(c[-k:]) / k - sum(c[:k]) / k, 3)
    return mean(a), mean(c), delta


def save_sentiment(conn, call, entries, duration, win=30):
    q(conn, "delete from v_pbx_ci_sentiment where call_uuid=%s", (call["uuid"],))
    for e in entries:
        t_end = min(e["t"] + win, float(duration)) if duration else e["t"] + win
        q(conn, "insert into v_pbx_ci_sentiment (uuid, domain_uuid, call_uuid, speaker, t_start, t_end, score, label) values (%s,%s,%s,%s,%s,%s,%s,%s)",
          (new_uuid(), call["domain_uuid"], call["uuid"], e["spk"], e["t"], max(t_end, e["t"]), e["s"], e["l"]))
