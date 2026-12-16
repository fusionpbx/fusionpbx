"""pbx-ci-worker: poll every 60 s; heartbeat to v_pbx_ci_worker_state."""
import argparse, json, logging, os, sys, time, traceback
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import common, discover, media, dsp, transcribe, score, analytics, classify, alerts, voiceprint
from common import q, one, log

POLL = 60


def heartbeat(conn, extra=None):
    state = {"pid": os.getpid(), "keys": {"OPENROUTER_API_KEY": bool(os.environ.get("OPENROUTER_API_KEY"))}, "version": "0.1"}
    state.update(extra or {})
    q(conn, "insert into v_pbx_ci_worker_state (uuid, name, state, heartbeat) values (%s,'worker',%s,now()) "
            "on conflict (name) do update set state=excluded.state, heartbeat=now(), update_date=now()",
      (common.new_uuid(), json.dumps(state)))


def settings_for(conn, domain_uuid):
    return one(conn, "select s.*, d.domain_name from v_pbx_ci_settings s join v_domains d using(domain_uuid) where s.domain_uuid=%s", (domain_uuid,))


def set_status(conn, call_uuid, status, err=None):
    q(conn, "update v_pbx_ci_calls set status=%s, error=%s, update_date=now() where uuid=%s", (status, err, call_uuid))


def stage_dsp(conn, call, s):
    info = media.make_copy(call["source_path"], s["domain_name"], str(call["uuid"]))
    res = dsp.analyse(call["source_path"], info["duration"], info["channels"])
    q(conn, "delete from v_pbx_ci_tone where call_uuid=%s", (call["uuid"],))
    q(conn, "insert into v_pbx_ci_tone (uuid, domain_uuid, call_uuid, loudness_lufs, loudness_range, silence_pct, talk_ratio, data) values (%s,%s,%s,%s,%s,%s,%s,%s)",
      (common.new_uuid(), call["domain_uuid"], call["uuid"], res["loudness_lufs"], res["loudness_range"], res["silence_pct"],
       json.dumps(res["talk_ratio"]), json.dumps(res["data"])))
    q(conn, "update v_pbx_ci_calls set local_path=%s, source_channels=%s, duration_s=%s where uuid=%s",
      (info["dest"], info["channels"], round(info["duration"], 2), call["uuid"]))
    try:
        analytics.update_dsp(conn, call["uuid"], common.channel_default(s.get("agent_channel")))
    except Exception as e:                # noqa  - local analytics never block the pipeline
        log.warning("dsp analytics failed for %s: %s", str(call["uuid"])[:8], type(e).__name__)
    set_status(conn, call["uuid"], "dsp_done")
    return {"channels": info["channels"], "duration": round(info["duration"]), "lufs": res["loudness_lufs"]}


def process_pending(conn, only=None):
    out = []
    rows = q(conn, "select c.* from v_pbx_ci_calls c where c.status in ('queued','dsp_done','transcribed') order by c.start_stamp limit 50")
    for call in rows:
        if only and str(call["xml_cdr_uuid"]) not in only:
            continue
        s = settings_for(conn, call["domain_uuid"])
        if not s or not s["enabled"]:
            continue
        tag = str(call["xml_cdr_uuid"])[:8]
        try:
            if call["status"] == "queued":
                out.append((tag, "dsp", stage_dsp(conn, call, s)))
                call = one(conn, "select * from v_pbx_ci_calls where uuid=%s", (call["uuid"],))
            if float(call["duration_s"] or 0) < classify.MIN_CALL_S:      # real duration known after the DSP stage
                classify.skip_short(conn)
                out.append((tag, "skipped", "shorter than 60s"))
                continue
            key = common.api_key(s)
            if not key or common.cap_reached(conn, s):
                continue                      # no key / cap reached: stay at dsp_done
            if call["status"] == "dsp_done":
                out.append((tag, "transcribe", transcribe.process(conn, call, s, key)))
                set_status(conn, call["uuid"], "transcribed")
                call = one(conn, "select * from v_pbx_ci_calls where uuid=%s", (call["uuid"],))
            if call["status"] == "transcribed":
                out.append((tag, "score", score.process(conn, call, s, key)))
                set_status(conn, call["uuid"], "done")
                try:
                    alerts.generate(conn, call["uuid"])
                except Exception as e:        # noqa  - alerts never block the pipeline
                    log.warning("alerts failed for %s: %s", tag, type(e).__name__)
                voiceprint.after_done(conn, call["uuid"])      # no-op while voice_profiles_enabled is false; never raises
        except Exception as e:                # noqa
            log.exception("call %s failed: %s", tag, type(e).__name__)
            set_status(conn, call["uuid"], "error", "%s: %s" % (type(e).__name__, str(e)[:300]))
            out.append((tag, "error", type(e).__name__))
    return out


def cycle(conn, only=None):
    heartbeat(conn)
    classify.skip_short(conn)                 # 60 s floor, always
    for s in q(conn, "select * from v_pbx_ci_settings where enabled"):
        classify.reclassify(conn, s)          # extensions + internal_numbers (manual overrides are kept)
    q_ = discover.discover(conn, only=only)
    done = process_pending(conn, only=only)
    try:
        voiceprint.process_requests(conn)     # builds requested in the web UI
    except Exception as e:                    # noqa
        log.warning("voice requests failed: %s", type(e).__name__)
    return q_, done


if __name__ == "__main__":
    ap = argparse.ArgumentParser()
    ap.add_argument("--once", action="store_true")
    ap.add_argument("--only", help="comma separated xml_cdr uuids (test selection)")
    a = ap.parse_args()
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
    only = [x for x in (a.only or "").split(",") if x] or None
    conn = common.connect()
    while True:
        try:
            if conn.closed:
                conn = common.connect()
            qd, done = cycle(conn, only)
            for d in done:
                print(json.dumps(d), flush=True)
            if qd:
                log.info("queued %d", len(qd))
        except Exception:
            log.error("cycle failed\n%s", traceback.format_exc(limit=3))
            try:
                conn = common.connect()
            except Exception:
                pass
        if a.once:
            break
        time.sleep(POLL)
