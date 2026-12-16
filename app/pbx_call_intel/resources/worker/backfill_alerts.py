"""Evaluate the alert rules for every done call (idempotent; keeps ack/close state). Usage: backfill_alerts.py"""
import sys, os
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import common, alerts

if __name__ == "__main__":
    print("alerts for done calls:", alerts.backfill(common.connect()))
