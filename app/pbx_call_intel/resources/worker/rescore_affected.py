"""Re-score given calls from their STORED transcripts (no re-transcription), within a spend limit.
Only done, non-internal calls of at least 60 s are touched. A failed re-score keeps the old score. Alerts are re-evaluated.
Usage: rescore_affected.py <uuid,uuid,...> [--limit-usd 1.5]     (needs OPENROUTER_API_KEY in the env)"""
import argparse, os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import common, score, alerts, classify
from common import q, one


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("uuids")
    ap.add_argument("--limit-usd", type=float, default=1.5)
    a = ap.parse_args()
    key = os.environ.get("OPENROUTER_API_KEY")
    if not key:
        sys.exit("OPENROUTER_API_KEY not set")
    conn = common.connect()
    ids = [u for u in a.uuids.split(",") if u]
    t0 = one(conn, "select now() t")["t"]
    calls = q(conn, "select * from v_pbx_ci_calls where uuid = any(%s::uuid[]) and status='done' and not internal and duration_s >= %s order by start_stamp desc",
              (ids, classify.MIN_CALL_S))
    n = {"todo": len(calls), "ok": 0, "failed": 0, "stopped_at_limit": False}
    for c in calls:
        spent = float(one(conn, "select coalesce(sum(cost_usd),0) s from v_pbx_ci_usage where kind='score' and insert_date >= %s", (t0,))["s"])
        if spent >= a.limit_usd:
            n["stopped_at_limit"] = True; break
        s = one(conn, "select * from v_pbx_ci_settings where domain_uuid=%s", (c["domain_uuid"],))
        try:
            r = score.process(conn, c, s, key, rescore=True)
            alerts.generate(conn, c["uuid"])
            n["ok"] += 1; print("ok", str(c["uuid"])[:8], r, flush=True)
        except Exception as e:           # noqa
            n["failed"] += 1; print("FAIL", str(c["uuid"])[:8], type(e).__name__, str(e)[:120], flush=True)
    n["spend_usd"] = round(float(one(conn, "select coalesce(sum(cost_usd),0) s from v_pbx_ci_usage where kind='score' and insert_date >= %s", (t0,))["s"]), 4)
    print(n)


if __name__ == "__main__":
    main()
