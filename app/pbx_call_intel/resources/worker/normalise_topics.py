"""Clean up call topics into a shared 1-2 word vocabulary and apply it to stored calls.

Usage:
  normalise_topics.py plan --out /tmp/topic_map.json     ask the scoring model for a mapping (no database writes)
  normalise_topics.py apply /tmp/topic_map.json          validate and apply the mapping to v_pbx_ci_insights

New calls reuse an existing 1-2 word topic whenever one fits (see score.py TOPIC rule); this script fixes the
calls that were scored before that rule existed. Needs OPENROUTER_API_KEY in the environment for 'plan'."""
import argparse
import datetime
import json
import os
import re
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import common
from common import q, one, audit, record_usage
from providers import openrouter

SYSTEM = (
    "You assign call topics to a compact reusable vocabulary of ONE or TWO word title-style labels for a phone support "
    "centre. For every input topic return the best label. Rules: "
    "1) Every label MUST be ONE or TWO words (never three or more), title case, and describe the actual subject concretely. "
    "2) ALWAYS reuse a label from 'Labels already in use' (exact spelling) when it fits the topic. Only if none fits, create "
    "a new one- or two-word label. Do not create near-duplicates that differ only in wording (for example 'Auction bid issue' "
    "and 'Auction image problem' both belong under 'Auction'). "
    "3) Do not use vague labels such as 'Support', 'Issue', 'General', 'Other', 'Help', 'Misc' or 'Call'. "
    "4) The input is a JSON object with 'labels_in_use' and 'topics' (each has topic, calls and an example summary). "
    "Return ONLY a JSON object whose keys are the exact 'topic' strings from the input and whose values are the labels; every "
    "input topic must be present as a key, with no extra keys.")
BATCH = 15


def fetch_topics(conn):
    return q(conn, "select trim(i.topic) topic, count(*) calls, coalesce(min(i.summary), '') summary "
                   "from v_pbx_ci_insights i where i.topic is not null and trim(i.topic) <> '' "
                   "group by 1 order by 2 desc, 1")


def validate_map(raw, topics):
    if isinstance(raw, dict) and isinstance(raw.get("map"), dict):
        raw = raw["map"]
    if not isinstance(raw, dict):
        raise ValueError("response is not a JSON object")
    missing = [t for t in topics if t not in raw]
    extra = [k for k in raw if k not in topics]
    out, errors = {}, []
    for t in topics:
        if t not in raw:
            continue
        v = raw[t]
        if not isinstance(v, str):
            errors.append("%r -> not a string" % t)
            continue
        v = " ".join(v.split()).strip(" .,;:")
        if not v or len(v.split()) > 2:
            errors.append("%r -> %r is not 1-2 words" % (t, v))
            continue
        out[t] = v
    if missing:
        raise ValueError("%d input topic(s) missing from the map, e.g. %r (got keys: %r)" %
                         (len(missing), missing[:5], list(raw.keys())[:5]))
    if extra:
        raise ValueError("%d unknown topic(s) in the map, e.g. %r" % (len(extra), extra[:5]))
    if errors:
        raise ValueError("invalid labels: " + "; ".join(errors[:8]))
    return out


def call_map(model, key, rows, labels):
    payload = {
        "labels_in_use": labels,
        "topics": [
            {"topic": r["topic"], "calls": int(r["calls"]),
             "example_summary": " ".join((r["summary"] or "").split())[:200]}
            for r in rows
        ],
    }
    user = json.dumps(payload, ensure_ascii=False)
    body = {"model": model, "temperature": 0, "max_tokens": 4000,
            "response_format": {"type": "json_object"},
            "messages": [{"role": "system", "content": SYSTEM}, {"role": "user", "content": user}]}
    resp = openrouter.chat(key, body)
    content = resp["choices"][0]["message"]["content"]
    raw = json.loads(content)
    try:
        mapping = validate_map(raw, [r["topic"] for r in rows])
    except ValueError:
        with open("/tmp/topic_map_debug.txt", "a") as fh:
            fh.write("ROWS=%r\nCONTENT=%s\n\n" % ([r["topic"] for r in rows], content[:3000]))
        raise
    return mapping, resp.get("usage") or {}


def plan(conn, out_path):
    key = os.environ.get("OPENROUTER_API_KEY")
    if not key:
        sys.exit("OPENROUTER_API_KEY not set")
    settings = one(conn, "select * from v_pbx_ci_settings order by insert_date limit 1")
    model = settings["score_model_primary"]
    rows = fetch_topics(conn)
    topics = [r["topic"] for r in rows]
    if not topics:
        sys.exit("no topics to clean up")
    mapping, labels = {}, []
    by_low = {}
    usage_total = {"prompt_tokens": 0, "completion_tokens": 0, "cost": 0.0}
    queue = [rows[i:i + BATCH] for i in range(0, len(rows), BATCH)]
    while queue:
        chunk = queue.pop(0)
        try:
            m, u = call_map(model, key, chunk, labels)
        except Exception as e:                    # noqa - smaller batch if the response is truncated / invalid
            if len(chunk) > 1:
                mid = len(chunk) // 2
                queue = [chunk[:mid], chunk[mid:]] + queue
                print("retry split %d -> %d+%d (%s)" % (len(chunk), mid, len(chunk) - mid, str(e)[:80]), flush=True)
                continue
            raise
        for k in usage_total:
            usage_total[k] += float(u.get(k) or 0)
        for r in chunk:
            t = r["topic"]
            lab = m[t]
            low = lab.lower()
            if low in by_low:
                lab = by_low[low]
            else:
                labels.append(lab); by_low[low] = lab
            mapping[t] = lab
        print("mapped %d/%d topics, labels=%d" % (len(mapping), len(topics), len(labels)), flush=True)
    labels = sorted(labels, key=lambda x: (x.lower(), x))
    doc = {"meta": {"model": model, "usage": usage_total,
                    "generated_at": datetime.datetime.now(datetime.timezone.utc).isoformat(),
                    "input_topics": len(topics), "labels": len(labels)},
           "map": mapping}
    with open(out_path, "w") as fh:
        json.dump(doc, fh, indent=1, sort_keys=True)
    counts = {}
    for r in rows:
        lab = mapping[r["topic"]]
        c = counts.setdefault(lab, {"input_topics": 0, "calls": 0})
        c["input_topics"] += 1
        c["calls"] += int(r["calls"])
    print("topics in=%d -> labels=%d  saved %s" % (len(topics), len(labels), out_path))
    print("usage: %s" % json.dumps({k: round(v, 5) if k == "cost" else int(v) for k, v in usage_total.items()}))
    for lab in sorted(counts, key=lambda x: (-counts[x]["calls"], x.lower())):
        print("%3d calls / %2d topics  %s" % (counts[lab]["calls"], counts[lab]["input_topics"], lab))


def apply(conn, path):
    with open(path) as fh:
        doc = json.load(fh)
    meta = doc.get("meta") if isinstance(doc, dict) else None
    raw = doc.get("map") if meta is not None else doc
    rows = fetch_topics(conn)
    topics = [r["topic"] for r in rows]
    mapping = validate_map(raw, topics)
    before = len(topics)
    backup_dir = common.DATA_ROOT
    os.makedirs(backup_dir, exist_ok=True)
    backup = os.path.join(backup_dir, "topics_backup_%d.tsv" % int(time.time()))
    with open(backup, "w") as fh:
        for r in q(conn, "select call_uuid, topic from v_pbx_ci_insights order by call_uuid"):
            fh.write("%s\t%s\n" % (r["call_uuid"], r["topic"] if r["topic"] is not None else ""))
    changed = 0
    with conn.cursor() as cur:
        for orig, lab in mapping.items():
            if orig == lab:
                continue
            cur.execute("update v_pbx_ci_insights set topic=%s where trim(topic)=%s", (lab, orig))
            changed += cur.rowcount
    after = q(conn, "select trim(topic) t, count(*) n from v_pbx_ci_insights where topic is not null and trim(topic)<>'' group by 1 order by 2 desc, 1")
    bad = [r["t"] for r in after if len(r["t"].split()) > 2]
    for dom in q(conn, "select domain_uuid from v_pbx_ci_settings"):
        audit(conn, dom["domain_uuid"], "topics_normalised", "domain",
              {"input_topics": before, "labels": len(set(mapping.values())), "rows_changed": changed, "backup": backup})
        if meta and meta.get("usage"):
            u = meta["usage"]
            record_usage(conn, dom["domain_uuid"], None, "topic_cleanup", meta.get("model") or "unknown", "openrouter",
                         u.get("prompt_tokens"), u.get("completion_tokens"), None, u.get("cost") or 0)
    print("topics before=%d labels=%d rows_changed=%d backup=%s" % (before, len(set(mapping.values())), changed, backup))
    print("topics after=%d; labels over 2 words: %s" % (len(after), bad if bad else "none"))
    for r in after:
        print("%3d  %s" % (int(r["n"]), r["t"]))


def main():
    ap = argparse.ArgumentParser()
    sub = ap.add_subparsers(dest="cmd", required=True)
    p = sub.add_parser("plan")
    p.add_argument("--out", default="/tmp/topic_map.json")
    a = sub.add_parser("apply")
    a.add_argument("path")
    args = ap.parse_args()
    conn = common.connect()
    if args.cmd == "plan":
        plan(conn, args.out)
    else:
        apply(conn, args.path)


if __name__ == "__main__":
    main()
