"""Per-call analytics for the post-call UI, all local (no AI): DSP stats from the stored energy json, sentiment per quarter from the
stored 30 s windows, keyword/phrase categories matched against the transcript. Every function is idempotent (replace per call)."""
import json
import dsp, toneextras
from common import q, one, new_uuid, norm_text, log, channel_default

TREND_DELTA = 0.4   # customer Q4 - Q1 on the -5..+5 scale


# ---------- DSP ------------------------------------------------------------------------------------
def update_dsp(conn, call_uuid, agent_channel=0):
    tone = one(conn, "select uuid, data from v_pbx_ci_tone where call_uuid=%s order by insert_date desc limit 1", (call_uuid,))
    if not tone:
        return None
    energy = (tone["data"] or {}).get("energy")
    agent_channel = toneextras.call_agent_channel(conn, call_uuid, agent_channel)     # per call, not the global setting
    act = dsp.call_activity(energy, agent_channel)
    if not act:
        return None
    loud = dsp.loudness_per_second(energy, agent_channel)
    q(conn, "update v_pbx_ci_tone set loudness_db=%s, nontalk_s=%s, nontalk_pct=%s, interruptions_count=%s, interruptions_s=%s, "
            "interruptions=%s, talk_agent_s=%s, talk_customer_s=%s, talk_agent_pct=%s, talk_customer_pct=%s, update_date=now() where uuid=%s",
      (json.dumps(loud) if loud else None, act["nontalk_s"], act["nontalk_pct"], act["interruptions_count"], act["interruptions_s"],
       json.dumps(act["interruptions"]) if act["interruptions"] is not None else None, act["talk_agent_s"], act["talk_customer_s"],
       act["talk_agent_pct"], act["talk_customer_pct"], tone["uuid"]))
    return act


# ---------- sentiment per quarter ------------------------------------------------------------------
def sentiment_quarters(entries, duration):
    """entries: [{'t','t_end','spk','s'}] (s in -1..1). -> dict on the -5..+5 scale, or None when there is no sentiment.
    A window belongs to the quarter holding its midpoint."""
    if not entries:
        return None
    dur = float(duration or 0) or max(float(e["t_end"]) for e in entries)
    out = {"agent": {"q": [None] * 4, "overall": None}, "customer": {"q": [None] * 4, "overall": None}}
    for spk, role in (("a", "agent"), ("c", "customer")):
        es = [e for e in entries if e["spk"] == spk]
        if not es:
            continue
        buckets = [[] for _ in range(4)]
        for e in es:
            mid = (float(e["t"]) + float(e["t_end"])) / 2.0
            buckets[min(3, max(0, int(4 * mid / dur)))].append(float(e["s"]) * 5.0)
        out[role]["q"] = [round(sum(b) / len(b), 2) if b else None for b in buckets]
        out[role]["overall"] = round(sum(float(e["s"]) for e in es) * 5.0 / len(es), 2)
    cq = out["customer"]["q"]
    delta = round(cq[3] - cq[0], 2) if cq[0] is not None and cq[3] is not None else None
    trend = None if delta is None else ("up" if delta >= TREND_DELTA else "down" if delta <= -TREND_DELTA else "flat")
    out["trend"], out["trend_delta"] = trend, delta
    return out


def update_sentiment_quarters(conn, call):
    q(conn, "delete from v_pbx_ci_sentiment_q where call_uuid=%s", (call["uuid"],))
    rows = q(conn, "select speaker spk, t_start t, t_end, score s from v_pbx_ci_sentiment where call_uuid=%s order by t_start", (call["uuid"],))
    r = sentiment_quarters([dict(x) for x in rows], call.get("duration_s"))
    if not r:
        return None
    a, c = r["agent"], r["customer"]
    q(conn, "insert into v_pbx_ci_sentiment_q (uuid, domain_uuid, call_uuid, agent_q1, agent_q2, agent_q3, agent_q4, agent_overall,"
            " customer_q1, customer_q2, customer_q3, customer_q4, customer_overall, trend, trend_delta)"
            " values (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
      (new_uuid(), call["domain_uuid"], call["uuid"], *a["q"], a["overall"], *c["q"], c["overall"], r["trend"], r["trend_delta"]))
    return r


# ---------- categories -----------------------------------------------------------------------------
def parse_terms(terms):
    return [t.strip() for t in (terms or "").replace("\n", ",").split(",") if t.strip()]


def match_category(cat, toks, idx, words, roles):
    """toks/idx: normalised tokens and the index of the word each came from. keyword: whole word (trailing * = prefix);
    phrase: the term's words in a row. -> [{'t','term','spk'}] ordered by time."""
    out = []
    for term in parse_terms(cat["terms"]):
        prefix = cat["match_type"] == "keyword" and term.endswith("*")
        tt = norm_text(term.rstrip("*")).split()
        if not tt:
            continue
        if cat["match_type"] == "keyword":
            tt = tt[:1]
        n = len(tt)
        for i in range(0, len(toks) - n + 1):
            seg = toks[i:i + n]
            if (prefix and seg[0].startswith(tt[0])) or (not prefix and seg == tt):
                w = idx[i]
                out.append({"t": round(float(words[w].get("s", 0)), 2), "term": term, "spk": roles[w] or "unknown"})
    out.sort(key=lambda m: m["t"])
    return out


def categorise(cats, words, roles):
    toks, idx = [], []
    for i, w in enumerate(words):
        if roles[i] == "ivr":
            continue
        for t in norm_text(w.get("w", "")).split():
            toks.append(t); idx.append(i)
    res = []
    for c in cats:
        m = match_category(c, toks, idx, words, roles)
        if m:
            res.append((c, m))
    return res


def update_categories(conn, call, agent_channel=0):
    q(conn, "delete from v_pbx_ci_call_categories where call_uuid=%s", (call["uuid"],))
    tr = one(conn, "select words, speaker_map from v_pbx_ci_transcripts where call_uuid=%s order by insert_date desc limit 1", (call["uuid"],))
    cats = q(conn, "select * from v_pbx_ci_categories where domain_uuid=%s and enabled order by name", (call["domain_uuid"],))
    if not tr or not cats:
        return 0
    words = tr["words"] or []
    tone = one(conn, "select data from v_pbx_ci_tone where call_uuid=%s order by insert_date desc limit 1", (call["uuid"],))
    energy = ((tone or {}).get("data") or {}).get("energy")
    roles = toneextras.word_roles(words, tr["speaker_map"] or {}, energy, toneextras.call_agent_channel(conn, call["uuid"], agent_channel))
    found = categorise(cats, words, roles)
    for c, m in found:
        q(conn, "insert into v_pbx_ci_call_categories (uuid, domain_uuid, call_uuid, category_uuid, name, alert, match_count, matches)"
                " values (%s,%s,%s,%s,%s,%s,%s,%s)",
          (new_uuid(), call["domain_uuid"], call["uuid"], c["uuid"], c["name"], bool(c["alert"]), len(m), json.dumps(m[:50])))
    return len(found)


# ---------- entry points ---------------------------------------------------------------------------
def update_after_score(conn, call, settings):
    """sentiment quarters + categories (needs the transcript and the stored sentiment windows). Never raises."""
    ch = channel_default((settings or {}).get("agent_channel"))
    for name, fn in (("dsp", lambda: update_dsp(conn, call["uuid"], ch)), ("sentiment_q", lambda: update_sentiment_quarters(conn, call)), ("categories", lambda: update_categories(conn, call, ch))):
        try:
            fn()
        except Exception as e:      # noqa  - analytics must never cost a score
            log.warning("analytics %s failed for %s: %s", name, str(call["uuid"])[:8], type(e).__name__)


def recompute_all(conn, call, agent_channel=0):
    """everything local for one stored call (backfill / after editing the category rules)"""
    out = {"dsp": bool(update_dsp(conn, call["uuid"], agent_channel))}
    out["sentiment_q"] = bool(update_sentiment_quarters(conn, call))
    out["categories"] = update_categories(conn, call, agent_channel)
    return out
