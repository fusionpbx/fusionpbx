"""Local agent voice profiles (no cloud). Agent side per recording: consensus at enrolment, closest side at check time. MFCC + deltas -> mean/std over voiced frames -> L2-normalised 52-dim vector.
The original recording is only ever opened read-only by ffmpeg. Stored as float32 little-endian bytes."""
import argparse, logging, os, subprocess, sys
import numpy as np
from scipy.fft import dct
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from common import q, one, new_uuid, audit, log, channel_default

SR, FRAME, HOP, NFFT, NMEL, NCEP = 16000, 400, 160, 512, 26, 13   # 25 ms / 10 ms
ENROLL_MAX = 10
ENROLL_MIN_S = 60
DIMS = 4 * NCEP
# Population background (mean/std of the raw vectors over many agents), built by `voiceprint.py background`.
# Raw mean/std-MFCC vectors are all alike in direction (cosine ~0.97 between different people); subtracting the
# background and scaling per dimension is what makes the cosine discriminate. Without the file: plain L2.
BG_PATH = os.environ.get("PCI_VOICE_BG", os.path.join(os.path.dirname(os.path.abspath(__file__)), "voice_background.npz"))
_BG = {}


def background():
    if "bg" not in _BG:
        try:
            z = np.load(BG_PATH)
            _BG["bg"] = (z["mu"].astype(np.float64), z["sd"].astype(np.float64))
        except Exception:                       # noqa  - missing file = no background
            _BG["bg"] = None
    return _BG["bg"]


def load_channel(path, channel, max_s=600):
    """Decode one channel of a stereo file to 16 kHz mono float32 (ffmpeg, read-only)."""
    ch = 1 if int(channel) == 1 else 0
    out = subprocess.run(["ffmpeg", "-v", "error", "-nostdin", "-i", path, "-vn", "-t", str(max_s),
                          "-af", "pan=mono|c0=c%d" % ch, "-ar", str(SR), "-f", "s16le", "-"],
                         capture_output=True, check=True).stdout
    return np.frombuffer(out, dtype="<i2").astype(np.float32) / 32768.0


def _mel(f): return 2595.0 * np.log10(1.0 + f / 700.0)
def _imel(m): return 700.0 * (10.0 ** (m / 2595.0) - 1.0)


def mel_bank(nmel=NMEL, nfft=NFFT, sr=SR, fmin=100.0, fmax=4000.0):
    pts = _imel(np.linspace(_mel(fmin), _mel(fmax), nmel + 2))
    bins = np.floor((nfft + 1) * pts / sr).astype(int)
    fb = np.zeros((nmel, nfft // 2 + 1))
    for m in range(1, nmel + 1):
        l, c, r = bins[m - 1], bins[m], bins[m + 1]
        for k in range(l, c):
            fb[m - 1, k] = (k - l) / max(1, c - l)
        for k in range(c, r):
            fb[m - 1, k] = (r - k) / max(1, r - c)
    return fb


_FB = mel_bank()
_WIN = np.hamming(FRAME)


def deltas(x, n=2):
    pad = np.pad(x, ((n, n), (0, 0)), mode="edge")
    den = 2 * sum(i * i for i in range(1, n + 1))
    return sum(i * (pad[n + i:len(x) + n + i] - pad[n - i:len(x) + n - i]) for i in range(1, n + 1)) / den


def voiceprint(sig, floor_db=-55.0, range_db=30.0, raw=False):
    """Return a L2-normalised float32 vector (DIMS,) (raw=True: the un-normalised mean/std vector), or None when there is too little voiced audio."""
    sig = np.asarray(sig, dtype=np.float64)
    if len(sig) < FRAME * 20:
        return None
    sig = np.append(sig[0], sig[1:] - 0.97 * sig[:-1])                  # pre-emphasis
    n = 1 + (len(sig) - FRAME) // HOP
    idx = np.arange(FRAME)[None, :] + HOP * np.arange(n)[:, None]
    fr = sig[idx] * _WIN
    edb = 10 * np.log10(np.mean(fr ** 2, axis=1) + 1e-12)
    spec = np.abs(np.fft.rfft(fr, NFFT)) ** 2 / NFFT
    ceps = dct(np.log(spec @ _FB.T + 1e-10), type=2, axis=1, norm="ortho")[:, 1:NCEP + 1]   # c1..c13 (c0 = level, dropped)
    feat = np.hstack([ceps, deltas(ceps)])
    voiced = edb > max(floor_db, edb.max() - range_db)
    if voiced.sum() < 300:                                              # < 3 s of speech
        return None
    f = feat[voiced]
    v = np.concatenate([f.mean(axis=0), f.std(axis=0)])
    if raw:
        return v
    bg = background()
    if bg is not None:
        v = (v - bg[0]) / bg[1]
    return (v / (np.linalg.norm(v) or 1.0)).astype(np.float32)


def to_bytes(v): return np.asarray(v, dtype="<f4").tobytes()
def from_bytes(b): return np.frombuffer(bytes(b), dtype="<f4").astype(np.float32)


def cosine(a, b):
    a, b = np.asarray(a, dtype=np.float64), np.asarray(b, dtype=np.float64)
    d = np.linalg.norm(a) * np.linalg.norm(b)
    return float(a @ b / d) if d else 0.0


def embed_call(path, channel):
    return voiceprint(load_channel(path, channel))


def agent_channel(conn, domain_uuid):
    r = one(conn, "select agent_channel from v_pbx_ci_settings where domain_uuid=%s", (domain_uuid,))
    return channel_default((r or {}).get("agent_channel"))


def _stereo_ok(c):
    return bool(c.get("source_path")) and os.path.isfile(c["source_path"])


def consensus(pairs):
    """The agent's channel is not the same side in every recording (the channel order can vary per call), and the other side is a different
    customer each time. Pick the voice that recurs across calls: the candidate with the best summed best-channel
    similarity to the other calls is the seed; each call then contributes the channel closest to the seed."""
    if len(pairs) < 2:
        return [p[0] for p in pairs]
    def score(i, k):
        return sum(max(float(pairs[i][k] @ pairs[j][m]) for m in (0, 1)) for j in range(len(pairs)) if j != i)
    _, i, k = max(((score(i, k), i, k) for i in range(len(pairs)) for k in (0, 1)), key=lambda t: t[0])
    seed = pairs[i][k]
    return [max(p, key=lambda v: float(v @ seed)) for p in pairs]


def enroll(conn, domain_uuid, ext, actor="pbx-ci-worker"):
    s = one(conn, "select voice_min_samples from v_pbx_ci_settings where domain_uuid=%s", (domain_uuid,))
    need = int((s or {}).get("voice_min_samples") or 3)
    ch = agent_channel(conn, domain_uuid)
    calls = q(conn, "select uuid, source_path from v_pbx_ci_calls where domain_uuid=%s and agent_extension=%s and status='done' "
                    "and coalesce(internal_override, internal, false)=false and duration_s>=%s and agent_source='record_name' "
                    "and source_channels=2 and source_path is not null order by start_stamp desc limit 40", (domain_uuid, ext, ENROLL_MIN_S))
    pairs = []                                  # per call: [vector ch0, vector ch1]
    for c in calls:
        if len(pairs) >= ENROLL_MAX:
            break
        if not _stereo_ok(c):
            continue
        try:
            p = [voiceprint(load_channel(c["source_path"], k)) for k in (0, 1)]
        except Exception as e:                  # noqa
            log.warning("voiceprint failed for %s: %s", str(c["uuid"])[:8], type(e).__name__)
            continue
        if p[0] is not None and p[1] is not None:
            pairs.append(p)
    vecs = consensus(pairs)
    ex = one(conn, "select extension_uuid from v_extensions where domain_uuid=%s and extension=%s limit 1", (domain_uuid, ext))
    euuid = ex["extension_uuid"] if ex else None
    if len(vecs) < need:
        status, emb, detail = "insufficient", None, "%d usable calls, need %d" % (len(vecs), need)
    else:
        m = np.mean(vecs, axis=0)
        emb, status, detail = to_bytes(m / (np.linalg.norm(m) or 1.0)), "ready", None
    q(conn, "insert into v_pbx_ci_voice_profiles (uuid, domain_uuid, extension_uuid, extension, embedding, samples, status, detail) "
            "values (%s,%s,%s,%s,%s,%s,%s,%s) on conflict (domain_uuid, extension) do update set extension_uuid=excluded.extension_uuid, "
            "embedding=excluded.embedding, samples=excluded.samples, status=excluded.status, detail=excluded.detail, update_date=now()",
      (new_uuid(), domain_uuid, euuid, ext, emb, len(vecs), status, detail))
    audit(conn, domain_uuid, "voice_profile_build", ext, {"samples": len(vecs), "status": status}, actor=actor)
    return status, len(vecs)


def process_requests(conn):
    """Profiles the settings page marked 'requested' (www-data cannot run ffmpeg on the originals)."""
    out = []
    for r in q(conn, "select domain_uuid, extension from v_pbx_ci_voice_profiles where status='requested'"):
        try:
            out.append((r["extension"],) + enroll(conn, r["domain_uuid"], r["extension"]))
        except Exception as e:                  # noqa
            log.warning("voice enroll %s failed: %s", r["extension"], type(e).__name__)
            q(conn, "update v_pbx_ci_voice_profiles set status='error', detail=%s, update_date=now() where domain_uuid=%s and extension=%s",
              (type(e).__name__, r["domain_uuid"], r["extension"]))
    return out


def check(conn, call_uuid, force=False):
    """Similarity of a call's agent channel to the agent's profile; stored in v_pbx_ci_voice_checks. Returns (sim, matched) or None."""
    c = one(conn, "select c.*, s.voice_match_threshold thr, s.agent_channel ach from v_pbx_ci_calls c join v_pbx_ci_settings s using(domain_uuid) where c.uuid=%s", (call_uuid,))
    if not c or not c["agent_extension"] or int(c["source_channels"] or 0) != 2 or not _stereo_ok(c):
        return None
    p = one(conn, "select embedding from v_pbx_ci_voice_profiles where domain_uuid=%s and extension=%s and status='ready' and embedding is not null",
            (c["domain_uuid"], c["agent_extension"]))
    if not p:
        return None
    prof = from_bytes(p["embedding"])
    sims = []
    for k in (0, 1):                            # agent side differs between recordings: take the side closest to the profile
        v = embed_call(c["source_path"], k)
        if v is not None:
            sims.append(cosine(v, prof))
    if not sims:
        return None
    sim = round(max(sims), 4)
    matched = sim >= float(c["thr"] or 0.8)
    q(conn, "insert into v_pbx_ci_voice_checks (uuid, domain_uuid, call_uuid, extension, similarity, matched) values (%s,%s,%s,%s,%s,%s) "
            "on conflict (call_uuid) do update set similarity=excluded.similarity, matched=excluded.matched, extension=excluded.extension, created_at=now()",
      (new_uuid(), c["domain_uuid"], call_uuid, c["agent_extension"], sim, matched))
    return sim, matched


def after_done(conn, call_uuid):
    """Worker hook: never raises, does nothing while the feature is off."""
    try:
        r = one(conn, "select s.voice_profiles_enabled e from v_pbx_ci_calls c join v_pbx_ci_settings s using(domain_uuid) where c.uuid=%s", (call_uuid,))
        if r and r["e"]:
            check(conn, call_uuid)
    except Exception as e:                      # noqa
        log.warning("voice check failed for %s: %s", str(call_uuid)[:8], type(e).__name__)


def build_background(conn, per_ext=6):
    """Mean/std of raw vectors from stereo agent calls of every extension (read-only on the originals)."""
    vecs = []
    for e in q(conn, "select distinct domain_uuid, agent_extension from v_pbx_ci_calls where agent_extension is not null and source_channels=2"):
        ch = agent_channel(conn, e["domain_uuid"])
        n = 0
        for c in q(conn, "select source_path from v_pbx_ci_calls where domain_uuid=%s and agent_extension=%s and status='done' and agent_source='record_name' "
                         "and source_channels=2 and duration_s>=%s and coalesce(internal_override, internal, false)=false and source_path is not null "
                         "order by start_stamp desc limit 20", (e["domain_uuid"], e["agent_extension"], ENROLL_MIN_S)):
            if n >= per_ext:
                break
            try:
                if _stereo_ok(c):
                    v = voiceprint(load_channel(c["source_path"], ch), raw=True)
                    if v is not None:
                        vecs.append(v); n += 1
            except Exception as ex:             # noqa
                log.warning("background: %s", type(ex).__name__)
    if len(vecs) < 10:
        raise RuntimeError("only %d samples for the background" % len(vecs))
    a = np.array(vecs)
    np.savez(BG_PATH, mu=a.mean(axis=0), sd=np.maximum(a.std(axis=0), 1e-3))
    _BG.clear()
    return len(vecs)


def main():
    ap = argparse.ArgumentParser(description="agent voice profiles")
    sp = ap.add_subparsers(dest="cmd", required=True)
    for n in ("enroll", "delete"):
        sp.add_parser(n).add_argument("extension")
    sp.add_parser("check").add_argument("call_uuid")
    sp.add_parser("check-all")
    sp.add_parser("background")
    a = ap.parse_args()
    logging.basicConfig(level=logging.INFO, format="%(message)s")
    import common
    conn = common.connect()
    if a.cmd in ("enroll", "delete"):
        rows = q(conn, "select domain_uuid from v_pbx_ci_settings where enabled")
        d = rows[0]["domain_uuid"]
        if a.cmd == "enroll":
            print(a.extension, *enroll(conn, d, a.extension, actor="cli"))
        else:
            q(conn, "delete from v_pbx_ci_voice_profiles where domain_uuid=%s and extension=%s", (d, a.extension))
            q(conn, "delete from v_pbx_ci_voice_checks where domain_uuid=%s and extension=%s", (d, a.extension))
            audit(conn, d, "voice_profile_delete", a.extension, {}, actor="cli")
            print("deleted", a.extension)
    elif a.cmd == "background":
        print("background built from", build_background(conn), "calls ->", BG_PATH)
    elif a.cmd == "check":
        print(check(conn, a.call_uuid))
    else:
        for c in q(conn, "select c.uuid, c.agent_extension from v_pbx_ci_calls c where c.status='done' and c.source_channels=2 "
                         "and exists (select 1 from v_pbx_ci_voice_profiles p where p.domain_uuid=c.domain_uuid and p.extension=c.agent_extension and p.status='ready') order by c.start_stamp desc"):
            try:
                print(str(c["uuid"])[:8], c["agent_extension"], check(conn, c["uuid"]), flush=True)
            except Exception as e:              # noqa
                print(str(c["uuid"])[:8], "error", type(e).__name__)


if __name__ == "__main__":
    main()
