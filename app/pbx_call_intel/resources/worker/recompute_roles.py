"""Backfill: for every done, non-internal call of at least 60 s, re-score from the STORED transcript (no STT) with the
channel-labelled prompt to get the per-call agent_channel, rebuild word roles / speaker_map, tone + local analytics (dsp activity,
loudness, sentiment quarters, categories, talk / WPM / overlap), score items and insights. reviewed_at / reviewed_by are kept.
If the model call fails twice the old score is kept and the roles are rebuilt from the words (heuristic) so the page is still right.
Usage: recompute_roles.py [--limit-usd 3] [--only uuid,uuid]      (needs OPENROUTER_API_KEY in the env)"""
import argparse, json, os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import common, score, alerts, classify, toneextras, analytics, agent_label
from common import q, one


def old_roles(tr):
    return toneextras.word_roles(tr["words"] or [], tr["speaker_map"] or {}, None, 0)      # what the page used to show


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--limit-usd", type=float, default=3.0)
    ap.add_argument("--only", default="")
    ap.add_argument("--roles-only", action="store_true", help="no AI: rebuild word roles + local analytics from the stored agent channel")
    a = ap.parse_args()
    key = os.environ.get("OPENROUTER_API_KEY")
    if not key and not a.roles_only:
        sys.exit("OPENROUTER_API_KEY not set")
    conn = common.connect()
    t0 = one(conn, "select now() t")["t"]
    spend = lambda: float(one(conn, "select coalesce(sum(cost_usd),0) s from v_pbx_ci_usage where kind='score' and insert_date >= %s", (t0,))["s"])
    only = [u for u in a.only.split(",") if u]
    calls = q(conn, "select * from v_pbx_ci_calls where status='done' and not internal and duration_s >= %s and (%s or uuid = any(%s::uuid[])) "
                    "order by start_stamp desc", (classify.MIN_CALL_S, not only, only))
    n = {"todo": len(calls), "ok": 0, "failed": 0, "fallback": 0, "stopped_at_limit": False,
         "agent_ch": {"0": 0, "1": 0}, "source": {}, "changed_5pct": 0, "changed_50pct": 0, "heur_disagree": 0}
    if a.roles_only:
        for c in calls:
            t = one(conn, "select * from v_pbx_ci_transcripts where call_uuid=%s order by insert_date desc limit 1", (c["uuid"],))
            tone = one(conn, "select data from v_pbx_ci_tone where call_uuid=%s order by insert_date desc limit 1", (c["uuid"],))
            energy = ((tone or {}).get("data") or {}).get("energy")
            if t and t.get("agent_channel") in (0, 1) and toneextras.save_call_roles(conn, t["uuid"], t["words"], energy, t["agent_channel"], t["agent_channel_source"]) is not None:
                agent_label.apply(conn, c, t["uuid"])
                toneextras.update(conn, c["uuid"]); analytics.recompute_all(conn, c)
                print("roles", str(c["uuid"])[:8], flush=True)
        return
    for c in calls:
        if spend() >= a.limit_usd:
            n["stopped_at_limit"] = True; break
        s = one(conn, "select * from v_pbx_ci_settings where domain_uuid=%s", (c["domain_uuid"],))
        tr = one(conn, "select * from v_pbx_ci_transcripts where call_uuid=%s order by insert_date desc limit 1", (c["uuid"],))
        before = old_roles(tr)
        tag = str(c["uuid"])[:8]
        ok = False
        for attempt in (1, 2):
            try:
                score.process(conn, c, s, key, rescore=True)
                alerts.generate(conn, c["uuid"]); ok = True; break
            except Exception as e:           # noqa
                print("retry" if attempt == 1 else "FAIL", tag, type(e).__name__, str(e)[:100], flush=True)
        t2 = one(conn, "select * from v_pbx_ci_transcripts where call_uuid=%s order by insert_date desc limit 1", (c["uuid"],))
        tone = one(conn, "select data from v_pbx_ci_tone where call_uuid=%s order by insert_date desc limit 1", (c["uuid"],))
        energy = ((tone or {}).get("data") or {}).get("energy")
        if ok:
            n["ok"] += 1
        else:
            n["failed"] += 1
            chs = toneextras.word_channels(t2["words"], energy)
            if chs is not None:
                ch, src, _ = toneextras.detect_agent_channel(t2["words"], chs, score.agent_name_for(conn, c), common.channel_default(s.get("agent_channel")))
                toneextras.save_call_roles(conn, t2["uuid"], t2["words"], energy, ch, src)
                agent_label.apply(conn, c, t2["uuid"])
                toneextras.update(conn, c["uuid"]); analytics.recompute_all(conn, c)
                t2 = one(conn, "select * from v_pbx_ci_transcripts where call_uuid=%s order by insert_date desc limit 1", (c["uuid"],))
                n["fallback"] += 1
        words = t2["words"] or []
        after = [w.get("r") for w in words]
        diff = sum(1 for x, y in zip(before, after) if x != y and y != "ivr") / max(1, len(words))
        n["changed_5pct"] += diff >= 0.05; n["changed_50pct"] += diff >= 0.5
        if t2.get("agent_channel") in (0, 1):
            n["agent_ch"][str(t2["agent_channel"])] += 1
        n["source"][t2.get("agent_channel_source")] = n["source"].get(t2.get("agent_channel_source"), 0) + 1
        chs = toneextras.word_channels(words, energy)
        if chs is not None and t2.get("agent_channel") in (0, 1):
            h, hs, sc = toneextras.detect_agent_channel(words, chs, score.agent_name_for(conn, c), -1)
            if hs == "heuristic" and h != t2["agent_channel"]:
                n["heur_disagree"] += 1
        print("ok" if ok else "FALLBACK", tag, "ch=%s/%s" % (t2.get("agent_channel"), t2.get("agent_channel_source")), "changed=%.0f%%" % (100 * diff), flush=True)
    n["spend_usd"] = round(spend(), 4)
    print(json.dumps(n))


if __name__ == "__main__":
    main()
