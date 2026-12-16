"""Call classification rules that are not AI: the 60 s floor and internal (staff-to-staff) calls. Idempotent; touches only v_pbx_ci_* rows."""
import os, re
from common import q, one, audit, safe_under_root, log

MIN_CALL_S = 60
# both legs are extensions of the domain (same rule as discover.py)
EXT_INTERNAL_SQL = ("((x.direction <> 'inbound' and e.extension is not null or exists (select 1 from v_extensions a where a.domain_uuid = x.domain_uuid and a.extension = x.caller_id_number)) "
                    "and exists (select 1 from v_extensions b where b.domain_uuid = x.domain_uuid and b.extension = x.destination_number))")
DERIVED = ("v_pbx_ci_transcripts", "v_pbx_ci_tone", "v_pbx_ci_sentiment", "v_pbx_ci_sentiment_q", "v_pbx_ci_insights", "v_pbx_ci_call_categories",
           "v_pbx_ci_alerts")


def last10(s):
    d = re.sub(r"\D", "", s or "")
    return d[-10:]


def number_set(internal_numbers):
    return {last10(n) for n in re.split(r"[,;\r\n]+", internal_numbers or "") if last10(n)}


def number_match(nums, *values):
    return any(last10(v) in nums for v in values if last10(v))


def drop_scores(conn, call_uuid):
    q(conn, "delete from v_pbx_ci_score_items where call_uuid=%s", (call_uuid,))
    q(conn, "delete from v_pbx_ci_scores where call_uuid=%s", (call_uuid,))


def drop_derived(conn, call_uuid):
    drop_scores(conn, call_uuid)
    for t in DERIVED:
        q(conn, "delete from %s where call_uuid=%%s" % t, (call_uuid,))


def skip_short(conn, only_done=False):
    """Calls under 60 s are never analysed: drop what was derived, delete our audio copy, status 'skipped'. -> count"""
    sts = "('done')" if only_done else "('done','queued','dsp_done','transcribed','error')"
    rows = q(conn, "select uuid, domain_uuid, status, duration_s, local_path from v_pbx_ci_calls where duration_s < %s and status in " + sts, (MIN_CALL_S,))
    for r in rows:
        drop_derived(conn, r["uuid"])
        removed = False
        p = r["local_path"]
        if p and safe_under_root(p) and os.path.isfile(p):
            os.remove(p); removed = True
        q(conn, "update v_pbx_ci_calls set status='skipped', error='shorter than 60s', local_path=null, update_date=now() where uuid=%s", (r["uuid"],))
        audit(conn, r["domain_uuid"], "call_skipped_short", "v_pbx_ci_calls:%s" % r["uuid"],
              {"was": r["status"], "duration_s": float(r["duration_s"]), "audio_deleted": removed})
    return len(rows)


def set_internal(conn, call, actor="pbx-ci-worker", reason="internal"):
    """Mark internal: keep the rows, drop the scores (no grade), status 'internal'."""
    drop_scores(conn, call["uuid"])
    q(conn, "delete from v_pbx_ci_alerts where call_uuid=%s", (call["uuid"],))
    q(conn, "update v_pbx_ci_calls set internal=true, status=case when status='skipped' then status else 'internal' end, update_date=now() where uuid=%s", (call["uuid"],))


def set_external(conn, call):
    """Back to an ordinary call: re-enter the pipeline at the right stage (a stored transcript is reused, no new transcription)."""
    if call["status"] != "internal":
        q(conn, "update v_pbx_ci_calls set internal=false, update_date=now() where uuid=%s", (call["uuid"],))
        return
    has_tr = one(conn, "select 1 x from v_pbx_ci_transcripts where call_uuid=%s limit 1", (call["uuid"],))
    st = "skipped" if float(call["duration_s"] or 0) < MIN_CALL_S else ("transcribed" if has_tr else "queued")
    q(conn, "update v_pbx_ci_calls set internal=false, status=%s, error=%s, update_date=now() where uuid=%s",
      (st, "shorter than 60s" if st == "skipped" else None, call["uuid"]))


def reclassify(conn, settings):
    """Apply extension + internal_numbers rules to every call without a manual override. -> list of (uuid, 'internal'|'external')"""
    nums = number_set(settings.get("internal_numbers"))
    rows = q(conn, "select c.uuid, c.domain_uuid, c.status, c.internal, c.duration_s, x.caller_id_number, x.destination_number, " + EXT_INTERNAL_SQL + " ext_internal "
                   "from v_pbx_ci_calls c join v_xml_cdr x on x.xml_cdr_uuid = c.xml_cdr_uuid left join v_extensions e on e.extension_uuid = x.extension_uuid "
                   "where c.domain_uuid=%s and c.internal_override is null", (settings["domain_uuid"],))
    changed = []
    for r in rows:
        want = bool(r["ext_internal"]) or number_match(nums, r["caller_id_number"], r["destination_number"])
        if want and (not r["internal"] or r["status"] == "done"):
            set_internal(conn, r)
            audit(conn, r["domain_uuid"], "call_reclassified", "v_pbx_ci_calls:%s" % r["uuid"], {"to": "internal"})
            changed.append((str(r["uuid"]), "internal"))
        elif not want and r["internal"]:
            set_external(conn, r)
            audit(conn, r["domain_uuid"], "call_reclassified", "v_pbx_ci_calls:%s" % r["uuid"], {"to": "external"})
            changed.append((str(r["uuid"]), "external"))
    return changed
