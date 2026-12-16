"""Idempotent backfill of v_pbx_ci_score_items and the new scores columns from the stored result json; verifies totals.
Usage: python3 backfill.py   (DB creds read at runtime from /etc/fusionpbx/config.conf)"""
import json, sys, os
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import common, grading, toneextras
from common import q, one


def backfill(conn):
    rows = q(conn, "select s.*, qn.definition from v_pbx_ci_scores s left join v_pbx_ci_questionnaires qn on qn.uuid=s.questionnaire_uuid")
    out = []
    for s in rows:
        call = one(conn, "select * from v_pbx_ci_calls where uuid=%s", (s["call_uuid"],))
        tr = one(conn, "select words from v_pbx_ci_transcripts where call_uuid=%s order by insert_date desc limit 1", (s["call_uuid"],))
        words = (tr or {}).get("words") or []
        qn = s["definition"]
        if not qn or not call:
            out.append((str(s["call_uuid"])[:8], "skip", None, None)); continue
        items = grading.build_items(s["result"] or {}, qn, words)
        grading.save_items(conn, s["uuid"], call, items)
        q(conn, "update v_pbx_ci_scores set grade=%s, rubric_version=%s, agent_extension=%s, call_start=%s where uuid=%s",
          (grading.grade_for(s["total_score"]), grading.rubric_version(qn), call["agent_extension"], call["start_stamp"], s["uuid"]))
        out.append((str(s["call_uuid"])[:8], "ok", s["total_score"], grading.recompute(items)))
    return out


if __name__ == "__main__":
    conn = common.connect()
    for c in q(conn, "select call_uuid from v_pbx_ci_tone"):
        print(str(c["call_uuid"])[:8], "tone", toneextras.update(conn, c["call_uuid"]))
    bad = 0
    for tag, st, stored, rec in backfill(conn):
        match = (stored is None and rec is None) or (stored is not None and rec is not None and abs(float(stored) - rec) < 0.05)
        bad += 0 if (st == "ok" and match) else 1
        print(tag, st, "stored", stored, "recomputed", rec, "MATCH" if match else "MISMATCH")
    sys.exit(1 if bad else 0)
