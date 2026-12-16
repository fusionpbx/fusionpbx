"""Markdown summary of the last N days from stored v_pbx_ci_* data (read only). No caller numbers, no secrets.
Usage: report10.py [days] > report.md"""
import sys, os
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from common import q, one, connect, channel_default

K = 10
def grade(x):
    return "A" if x >= 90 else "B" if x >= 80 else "C" if x >= 70 else "D" if x >= 60 else "F"

def main(days=10):
    c = connect()
    st = one(c, "select domain_uuid from v_pbx_ci_settings order by insert_date limit 1")
    D = st["domain_uuid"]
    dn = one(c, "select domain_name from v_domains where domain_uuid=%s", (D,))
    dom_name = dn["domain_name"] if dn else ""
    ch = channel_default((one(c, "select agent_channel from v_pbx_ci_settings where domain_uuid=%s", (D,)) or {}).get("agent_channel"))
    rows = q(c, """select s.call_uuid, s.agent_extension ext, s.total_score sc, s.grade g, s.sentiment_agent_avg sa, s.sentiment_cust_avg sc_,
        t.talk_ratio tr, t.overlap_pct ov, k.cost_usd, (select x.agent_channel from v_pbx_ci_transcripts x where x.call_uuid=s.call_uuid order by x.insert_date desc limit 1) ach
        from v_pbx_ci_scores s join v_pbx_ci_calls k on k.uuid=s.call_uuid left join v_pbx_ci_tone t on t.call_uuid=s.call_uuid
        where s.domain_uuid=%s and s.total_score is not null and k.status='done' and k.start_stamp > now() - make_interval(days => %s)""", (D, days))
    names = {r["extension"]: (r["effective_caller_id_name"] or r["description"] or "") for r in
             q(c, "select extension, effective_caller_id_name, description from v_extensions where domain_uuid=%s", (D,))}
    n = len(rows)
    dom = sum(float(r["sc"]) for r in rows) / n
    ag = {}
    for r in rows:
        ag.setdefault(r["ext"] or "?", []).append(r)
    out = []
    st = {}
    for e, rs in ag.items():
        scs = [float(r["sc"]) for r in rs]; av = sum(scs) / len(scs)
        sh = (len(scs) * av + K * dom) / (len(scs) + K)
        def mean(vals):
            vals = [float(v) for v in vals if v is not None]
            return sum(vals) / len(vals) if vals else None
        tr = []
        for r in rs:
            t = r["tr"]
            cc = r["ach"] if r["ach"] in (0, 1) else ch      # per-call agent channel
            if isinstance(t, dict) and ("ch%d" % cc) in t: tr.append(t["ch%d" % cc])
        gl = {g: sum(1 for r in rs if r["g"] == g) for g in "ABCDF"}
        out.append(dict(e=e, name=names.get(e, ""), n=len(scs), av=av, sh=sh, gl=gl,
                        ab=sum(gl[g] for g in "AB") / len(scs), f=gl["F"] / len(scs),
                        sa=mean(r["sa"] for r in rs), sc=mean(r["sc_"] for r in rs), tr=mean(tr), ov=mean(r["ov"] for r in rs)))
    out.sort(key=lambda a: -a["sh"])
    f = lambda v, d=1: "-" if v is None else ("%.*f" % (d, v))
    L = ["# Call intelligence: last %d days (%s)" % (days, dom_name), "",
         "Scored calls: **%d** over **%d** extensions; domain average **%.1f** (grade %s)." % (n, len(out), dom, grade(dom)),
         "Cost of these calls: $%.2f." % sum(float(r["cost_usd"] or 0) for r in rows), ""]
    gd = {g: sum(1 for r in rows if r["g"] == g) for g in "ABCDF"}
    L += ["Grades: " + ", ".join("%s %d" % (g, gd[g]) for g in "ABCDF"), "",
          "## Agents ranked by shrunk average (k=%d, prior = domain average)" % K, "",
          "| # | Ext | Name | Calls | Raw avg | Shrunk | Grade (shrunk) | A | B | C | D | F | A/B share | F share |", "|---|---|---|---|---|---|---|---|---|---|---|---|---|---|"]
    for i, a in enumerate(out, 1):
        L.append("| %d | %s | %s | %d | %.1f | %.1f | %s | %d | %d | %d | %d | %d | %.0f%% | %.0f%% |" % (
            i, a["e"], a["name"], a["n"], a["av"], a["sh"], grade(a["sh"]), *[a["gl"][g] for g in "ABCDF"], a["ab"] * 100, a["f"] * 100))
    L += ["", "## Sentiment, talk ratio and overlap per agent", "",
          "Sentiment is -1..+1 averaged over 30 s windows. Talk ratio is the agent's share of speech (channel %d). Overlap is the share of time both speak." % ch, "",
          "| Ext | Name | Calls | Agent sentiment | Customer sentiment | Avg talk ratio (agent) | Avg overlap % |", "|---|---|---|---|---|---|---|"]
    for a in out:
        L.append("| %s | %s | %d | %s | %s | %s | %s |" % (a["e"], a["name"], a["n"], f(a["sa"], 2), f(a["sc"], 2),
                 f(a["tr"] * 100, 0) + "%" if a["tr"] is not None else "-", f(a["ov"])))
    it = q(c, """select i.item_key k, count(*) filter (where i.applicable) n, count(*) filter (where not i.applicable) na,
        sum((100-i.points)*i.weight) filter (where i.applicable) lost, avg(i.points) filter (where i.applicable) pts
        from v_pbx_ci_score_items i join v_pbx_ci_calls k on k.uuid=i.call_uuid
        where i.domain_uuid=%s and k.status='done' and k.start_stamp > now() - make_interval(days => %s) group by 1 order by lost desc nulls last""", (D, days))
    L += ["", "## Where points are lost (questionnaire items)", "", "Lost = sum over applicable answers of (100 - points) x weight.", "",
          "| Item | Applicable | N/A | Avg points | Total lost |", "|---|---|---|---|---|"]
    for r in it:
        L.append("| %s | %d | %d | %s | %s |" % (r["k"], r["n"], r["na"], f(r["pts"] and float(r["pts"])), f(r["lost"] and float(r["lost"]), 0)))
    L += ["", "Top 3 losers: " + ", ".join(r["k"] for r in it[:3]), "", "Least points lost: " + ", ".join(r["k"] for r in it[::-1][:3]) + (" (the questionnaire has only %d items, so the lists overlap)" % len(it) if len(it) < 6 else ""), ""]
    print("\n".join(L))

if __name__ == "__main__":
    main(int(sys.argv[1]) if len(sys.argv) > 1 else 10)
