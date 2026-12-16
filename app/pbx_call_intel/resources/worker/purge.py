"""Retention purge. Deletes ONLY our 16 kHz copy and our transcript/tone/score rows for a call, together.
Refuses any path outside /var/lib/pbx_call_intel. Never touches record_path or any FusionPBX table."""
import argparse, json, logging, os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from common import connect, q, audit, safe_under_root, DATA_ROOT, log


def purge(conn, execute=False, retention_override=None):
    report = []
    for s in q(conn, "select domain_uuid, retention_days from v_pbx_ci_settings"):
        days = s["retention_days"] if retention_override is None else retention_override
        calls = q(conn, "select uuid, local_path, start_stamp from v_pbx_ci_calls where domain_uuid=%s and status <> 'purged' "
                        "and start_stamp < now() - make_interval(days => %s)", (s["domain_uuid"], days))
        for c in calls:
            p = c["local_path"]
            if p and not safe_under_root(p):
                log.error("REFUSED path outside data root for call %s", str(c["uuid"])[:8])
                report.append({"call": str(c["uuid"])[:8], "action": "refused"}); continue
            report.append({"call": str(c["uuid"])[:8], "file": p, "start": str(c["start_stamp"]), "action": "delete" if execute else "would_delete"})
            if not execute:
                continue
            if p and os.path.isfile(p):
                os.remove(p)
            with conn.cursor() as cur:
                conn.autocommit = False
                try:
                    for t in ("v_pbx_ci_transcripts", "v_pbx_ci_tone", "v_pbx_ci_scores"):
                        cur.execute("delete from %s where call_uuid=%%s" % t, (c["uuid"],))
                    cur.execute("update v_pbx_ci_calls set status='purged', local_path=null, update_date=now() where uuid=%s", (c["uuid"],))
                    conn.commit()
                except Exception:
                    conn.rollback(); raise
                finally:
                    conn.autocommit = True
            audit(conn, s["domain_uuid"], "purge", str(c["uuid"]), {"file": p, "retention_days": days})
    return report


if __name__ == "__main__":
    ap = argparse.ArgumentParser()
    ap.add_argument("--execute", action="store_true", help="really delete (default is dry-run)")
    ap.add_argument("--retention-days-override", type=int, help="DRY-RUN ONLY: pretend retention is N days")
    a = ap.parse_args()
    if a.execute and a.retention_days_override is not None:
        sys.exit("override is only allowed in dry-run mode")
    logging.basicConfig(level=logging.INFO)
    for r in purge(connect(), a.execute, a.retention_days_override):
        print(json.dumps(r))
