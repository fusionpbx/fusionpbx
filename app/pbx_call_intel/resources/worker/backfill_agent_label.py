"""Backfill agent_label for every done, non-internal call of at least 60 s from the STORED words (no AI, no STT).
Usage: backfill_agent_label.py [--only uuid,uuid]"""
import argparse, json, os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import common, classify, agent_label
from common import q


def main():
    ap = argparse.ArgumentParser(); ap.add_argument("--only", default=""); a = ap.parse_args()
    only = [u for u in a.only.split(",") if u]
    conn = common.connect()
    calls = q(conn, "select * from v_pbx_ci_calls where status='done' and not internal and duration_s >= %s and (%s or uuid = any(%s::uuid[])) "
                    "order by start_stamp desc", (classify.MIN_CALL_S, not only, only))
    n = {"todo": len(calls), "source": {}}
    for c in calls:
        r = agent_label.apply(conn, c)
        if r:
            n["source"][r["source"]] = n["source"].get(r["source"], 0) + 1
            if r["spoken"]:
                print(str(c["uuid"])[:8], "ext", c.get("agent_extension"), "spoken=%s" % r["spoken"], "->", r["label"], "(%s)" % r["source"], flush=True)
    print(json.dumps(n))


if __name__ == "__main__":
    main()
