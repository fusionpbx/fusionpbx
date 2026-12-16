"""Re-queue done, non-internal calls (billsec>=60) of the last N days for re-transcription and re-scoring.
Only updates status on our own v_pbx_ci_calls; old transcript/score rows are replaced by the worker on success.
Usage: requeue_done.py [days=10]"""
import sys, os
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from common import q, connect

def main(days=10):
    c = connect()
    r = q(c, "update v_pbx_ci_calls set status='queued', error=null, update_date=now() where status='done' and not internal "
             "and coalesce(duration_s,0) >= 60 and start_stamp > now() - make_interval(days => %s) returning uuid", (int(days),))
    print("requeued", len(r))

if __name__ == "__main__":
    main(int(sys.argv[1]) if len(sys.argv) > 1 else 10)
