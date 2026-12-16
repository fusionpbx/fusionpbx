"""Re-score ALL done, non-internal calls of at least 60 s from their STORED transcripts (no STT), resumable and within a spend limit.
A call is skipped when its score row is newer than --since (so a re-run after a stop continues where it left off). A failed
re-score keeps the old score; reviewed_at / reviewed_by are kept by score.process().
Usage: rescore_all.py --since "2026-12-15 10:00:00+00" [--limit-usd 3]     (needs OPENROUTER_API_KEY in the env)"""
import argparse, os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import common, score, alerts, classify
from common import q, one


def spent(conn, since):
    return float(one(conn, "select coalesce(sum(cost_usd),0) s from v_pbx_ci_usage where kind='score' and insert_date >= %s", (since,))["s"])


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--since", required=True)
    ap.add_argument("--limit-usd", type=float, default=3.0)
    a = ap.parse_args()
    key = os.environ.get("OPENROUTER_API_KEY")
    if not key:
        sys.exit("OPENROUTER_API_KEY not set")
    conn = common.connect()
    calls = q(conn, "select c.* from v_pbx_ci_calls c where c.status='done' and not c.internal and c.duration_s >= %s and not exists "
                    "(select 1 from v_pbx_ci_scores s where s.call_uuid=c.uuid and s.insert_date >= %s) order by c.start_stamp desc",
              (classify.MIN_CALL_S, a.since))
    n = {"todo": len(calls), "ok": 0, "failed": 0, "stopped_at_limit": False}
    for c in calls:
        if spent(conn, a.since) >= a.limit_usd:
            n["stopped_at_limit"] = True; break
        s = one(conn, "select * from v_pbx_ci_settings where domain_uuid=%s", (c["domain_uuid"],))
        try:
            r = score.process(conn, c, s, key, rescore=True)
            alerts.generate(conn, c["uuid"])
            n["ok"] += 1; print("ok", str(c["uuid"])[:8], r, flush=True)
        except Exception as e:           # noqa
            n["failed"] += 1; print("FAIL", str(c["uuid"])[:8], type(e).__name__, str(e)[:120], flush=True)
    n["spend_usd"] = round(spent(conn, a.since), 4)
    print(n)


if __name__ == "__main__":
    main()
