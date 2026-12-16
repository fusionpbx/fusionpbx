"""Manager alerts (in-app inbox): rules evaluated for done, non-internal calls of at least 60 s. One row per (call, rule)."""
import json
from common import q, one, new_uuid

LOW_GRADE = "F"
UNRESOLVED_SENT = -0.4      # customer overall sentiment (-5..+5 scale, as shown in the app)
NEGATIVE_SENT = -0.6
SEVERITY = {"low_score": "high", "unresolved_negative": "high", "alert_category": "medium", "negative_customer": "medium"}


def evaluate(call, score, ins, sq, cats):
    """Pure. -> {rule: detail}. call: dict(status, internal, duration_s); score: dict(grade,total_score)|None; ins: dict(resolved)|None;
    sq: dict(customer_overall)|None; cats: list of dict(name, alert, match_count)."""
    if call.get("status") != "done" or call.get("internal") or float(call.get("duration_s") or 0) < 60:
        return {}
    out = {}
    cust = None if not sq or sq.get("customer_overall") is None else float(sq["customer_overall"])
    if score and score.get("total_score") is not None and score.get("grade") == LOW_GRADE:
        out["low_score"] = {"grade": score["grade"], "score": float(score["total_score"])}
    if ins and ins.get("resolved") == "no" and cust is not None and cust <= UNRESOLVED_SENT:
        out["unresolved_negative"] = {"resolved": "no", "customer_sentiment": cust}
    hit = [c for c in cats if c.get("alert")]
    if hit:
        out["alert_category"] = {"categories": [{"name": c["name"], "matches": int(c.get("match_count") or 0)} for c in hit]}
    if cust is not None and cust <= NEGATIVE_SENT:
        out["negative_customer"] = {"customer_sentiment": cust}
    return out


def generate(conn, call_uuid):
    """(Re)evaluate one call. Existing alerts keep their state; alerts whose rule no longer applies are removed unless handled. -> rules"""
    call = one(conn, "select uuid, domain_uuid, status, internal, duration_s from v_pbx_ci_calls where uuid=%s", (call_uuid,))
    if not call:
        return {}
    score = one(conn, "select grade, total_score from v_pbx_ci_scores where call_uuid=%s order by insert_date desc limit 1", (call_uuid,))
    ins = one(conn, "select resolved from v_pbx_ci_insights where call_uuid=%s limit 1", (call_uuid,))
    sq = one(conn, "select customer_overall from v_pbx_ci_sentiment_q where call_uuid=%s limit 1", (call_uuid,))
    cats = q(conn, "select name, alert, match_count from v_pbx_ci_call_categories where call_uuid=%s", (call_uuid,))
    rules = evaluate(call, score, ins, sq, cats)
    for rule, detail in rules.items():
        q(conn, "insert into v_pbx_ci_alerts (uuid, domain_uuid, call_uuid, rule, severity, detail) values (%s,%s,%s,%s,%s,%s) "
                "on conflict (call_uuid, rule) do update set detail=excluded.detail, severity=excluded.severity, updated_at=now()",
          (new_uuid(), call["domain_uuid"], call_uuid, rule, SEVERITY[rule], json.dumps(detail)))
    q(conn, "delete from v_pbx_ci_alerts where call_uuid=%s and state='new' and not (rule = any(%s))", (call_uuid, list(rules)))
    return rules


def backfill(conn):
    n = 0
    for r in q(conn, "select uuid from v_pbx_ci_calls where status='done'"):
        n += len(generate(conn, r["uuid"]))
    return n
