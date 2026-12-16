"""Shared helpers: config, DB (bluecloud creds read at runtime from FusionPBX config, memory only), audit, usage."""
import json, logging, os, re, uuid
import psycopg2, psycopg2.extras

DATA_ROOT = "/var/lib/pbx_call_intel"
CONF = "/etc/fusionpbx/config.conf"
log = logging.getLogger("pci")


def read_conf(path=CONF):
    c = {}
    with open(path) as f:
        for line in f:
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            k, v = line.split("=", 1)
            c[k.strip()] = v.strip()
    return c


def manual_channel(v):
    """agent_channel setting: -1 = AI Analysis (per-call detection decides), 0 / 1 = manual override. -> 0, 1 or None (AI)."""
    try:
        v = int(v)
    except (TypeError, ValueError):
        return None
    return v if v in (0, 1) else None


def channel_default(v):
    """Neutral channel for the code paths that need one before / without a per-call decision: the manual value, else 0. Never negative."""
    m = manual_channel(v)
    return 0 if m is None else m


def connect(conf=None):
    c = conf or read_conf()
    conn = psycopg2.connect(host=c["database.0.host"], port=c.get("database.0.port", "5432") or "5432",
                            dbname=c["database.0.name"], user=c["database.0.username"],
                            password=c["database.0.password"], connect_timeout=10)
    conn.autocommit = True
    return conn


def q(conn, sql, args=None):
    with conn.cursor(cursor_factory=psycopg2.extras.RealDictCursor) as cur:
        cur.execute(sql, args)
        return cur.fetchall() if cur.description else []


def one(conn, sql, args=None):
    r = q(conn, sql, args)
    return r[0] if r else None


def new_uuid():
    return str(uuid.uuid4())


def audit(conn, domain_uuid, action, obj, detail=None, actor="pbx-ci-worker"):
    q(conn, "insert into v_pbx_ci_audit (uuid, domain_uuid, actor, action, object, detail) values (%s,%s,%s,%s,%s,%s)",
      (new_uuid(), domain_uuid, actor, action, obj, json.dumps(detail or {})))


def record_usage(conn, domain_uuid, call_uuid, kind, model, provider, tokens_in=None, tokens_out=None,
                 audio_seconds=None, cost=0.0):
    q(conn, "insert into v_pbx_ci_usage (uuid, domain_uuid, call_uuid, kind, model, provider, tokens_in, tokens_out, audio_seconds, cost_usd)"
            " values (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
      (new_uuid(), domain_uuid, call_uuid, kind, model, provider, tokens_in, tokens_out, audio_seconds, cost or 0))


def month_cost(conn, domain_uuid):
    r = one(conn, "select coalesce(sum(cost_usd),0) c from v_pbx_ci_usage where domain_uuid=%s and insert_date >= date_trunc('month', now())", (domain_uuid,))
    return float(r["c"])


def cap_reached(conn, settings):
    cap = float(settings.get("monthly_cost_cap_usd") or 0)
    return cap > 0 and month_cost(conn, settings["domain_uuid"]) >= cap


def api_key(settings):
    """Key comes from the worker's environment, by the NAME stored in settings. Never stored anywhere."""
    return os.environ.get(settings.get("api_key_ref") or "OPENROUTER_API_KEY") or None


def safe_under_root(path):
    """True only for an existing-or-not path whose real location is inside DATA_ROOT."""
    if not path:
        return False
    real = os.path.realpath(path)
    return real.startswith(DATA_ROOT + os.sep)


def norm_text(s):
    return re.sub(r"\s+", " ", re.sub(r"[^a-z0-9]+", " ", (s or "").lower())).strip()
