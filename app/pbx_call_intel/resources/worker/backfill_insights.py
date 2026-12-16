"""Backfill of the post-call analytics for stored calls.
  python3 backfill_insights.py local                 recompute DSP stats, sentiment quarters and categories for every done call (no AI)
  python3 backfill_insights.py ai [--limit-usd 3]    re-score done, non-internal calls from the STORED transcripts (no re-transcription);
                                                     stops when this run's spend reaches the limit. Needs OPENROUTER_API_KEY in the env.
A failed re-score keeps the old score. Newest calls first, so a stop leaves only the oldest without insights."""
import argparse, os, sys, time, traceback
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import common, analytics, score
from common import q, one


def run_local(conn):
    n = {"calls": 0, "dsp": 0, "sentiment_q": 0, "with_categories": 0, "failed": 0}
    for c in q(conn, "select c.*, s.agent_channel from v_pbx_ci_calls c join v_pbx_ci_settings s using(domain_uuid) where c.status='done' order by c.start_stamp desc"):
        n["calls"] += 1
        try:
            r = analytics.recompute_all(conn, c, common.channel_default(c["agent_channel"]))
            n["dsp"] += bool(r["dsp"]); n["sentiment_q"] += bool(r["sentiment_q"]); n["with_categories"] += bool(r["categories"])
        except Exception as e:           # noqa
            n["failed"] += 1; print("FAIL", str(c["uuid"])[:8], type(e).__name__, flush=True)
    return n


def run_ai(conn, limit):
    key = os.environ.get("OPENROUTER_API_KEY")
    if not key:
        sys.exit("OPENROUTER_API_KEY not set")
    t0 = one(conn, "select now() t")["t"]
    calls = q(conn, "select c.* from v_pbx_ci_calls c where c.status='done' and not c.internal "
                    "and not exists (select 1 from v_pbx_ci_insights i where i.call_uuid=c.uuid) order by c.start_stamp desc")
    n = {"todo": len(calls), "ok": 0, "failed": 0, "stopped_at_limit": False, "spend_usd": 0.0}
    for c in calls:
        spent = float(one(conn, "select coalesce(sum(cost_usd),0) s from v_pbx_ci_usage where kind='score' and insert_date >= %s", (t0,))["s"])
        n["spend_usd"] = round(spent, 4)
        if spent >= limit:
            n["stopped_at_limit"] = True; break
        s = one(conn, "select * from v_pbx_ci_settings where domain_uuid=%s", (c["domain_uuid"],))
        try:
            r = score.process(conn, c, s, key, rescore=True)
            n["ok"] += 1
            print("ok", str(c["uuid"])[:8], r, flush=True)
        except Exception as e:           # noqa
            n["failed"] += 1
            print("FAIL", str(c["uuid"])[:8], type(e).__name__, str(e)[:120], flush=True)
    n["spend_usd"] = round(float(one(conn, "select coalesce(sum(cost_usd),0) s from v_pbx_ci_usage where kind='score' and insert_date >= %s", (t0,))["s"]), 4)
    return n


if __name__ == "__main__":
    ap = argparse.ArgumentParser()
    ap.add_argument("mode", choices=["local", "ai"])
    ap.add_argument("--limit-usd", type=float, default=3.0)
    a = ap.parse_args()
    conn = common.connect()
    print(run_local(conn) if a.mode == "local" else run_ai(conn, a.limit_usd), flush=True)
