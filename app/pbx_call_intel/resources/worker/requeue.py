"""Re-queue our own failed calls (status=error) so the worker retries them. Touches only v_pbx_ci_calls.
Usage: requeue.py [days]   (default: all error rows)"""
import sys, os
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from common import q, connect

def main(days=None):
    c = connect()
    sql = "update v_pbx_ci_calls set status='queued', error=null, update_date=now() where status='error'"
    args = ()
    if days:
        sql += " and start_stamp > now() - make_interval(days => %s)"; args = (int(days),)
    r = q(c, sql + " returning uuid", args)
    print("requeued", len(r))

if __name__ == "__main__":
    main(sys.argv[1] if len(sys.argv) > 1 else None)
