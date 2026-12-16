"""Tone extras from data we already have (no new audio pass): overlap and longest silence from the per-channel energy json,
words-per-minute per role from word timestamps. Pitch is intentionally not computed (optional, off by default)."""
import difflib, json, math, os, re, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from common import q, one, channel_default
import dsp

ACTIVE_DB = -45.0
MIN_OVERLAP_FRAMES = 3      # ignore <0.3 s of simultaneous energy (bleed, clicks)
GAP = 1.0                   # words closer than this belong to one speaking run


def overlap_and_silence(energy):
    chans = (energy or {}).get("ch") or []
    step = float((energy or {}).get("step") or 0.1)
    if len(chans) < 2:
        return None, None
    n = min(len(c) for c in chans)
    act = [[chans[c][i] > ACTIVE_DB for c in range(len(chans))] for i in range(n)]
    either = sum(1 for a in act if any(a))
    both, run = 0, 0
    longest, cur = 0, 0
    for a in act:
        if sum(a) >= 2:
            run += 1
        else:
            if run >= MIN_OVERLAP_FRAMES:
                both += run
            run = 0
        if not any(a):
            cur += 1; longest = max(longest, cur)
        else:
            cur = 0
    if run >= MIN_OVERLAP_FRAMES:
        both += run
    return (round(100.0 * both / either, 2) if either else 0.0), round(longest * step, 1)


def word_roles(words, smap, energy, agent_channel=0):
    """Role per word, then IVR-phrase words before the first agent word flagged 'ivr' (see dsp.ivr_prefix_flags). Role ('agent'/'customer') per word. A consistent diarization map wins; otherwise, on stereo recordings
    (agent and customer on separate channels) the louder channel inside the word's time span decides."""
    if words and all(w.get("r") in ("agent", "customer", "ivr") for w in words):
        return [w["r"] for w in words]                    # stored per-word roles (stereo channel + per-call agent channel)
    roles = _word_roles(words, smap, energy, agent_channel)
    for i, f in enumerate(dsp.ivr_prefix_flags(words, roles)):
        if f:
            roles[i] = "ivr"
    return roles


def _word_roles(words, smap, energy, agent_channel=0):
    if smap:
        return [smap.get(str(w.get("spk"))) for w in words]
    chans = (energy or {}).get("ch") or []
    if len(chans) < 2:
        return [None] * len(words)
    step = float(energy.get("step") or 0.1)
    other = 1 - agent_channel
    out, prev = [], None
    for w in words:
        a = int(w["s"] / step)
        b = max(a + 1, int(math.ceil(w["e"] / step)))
        pa = sum(10 ** (v / 10.0) for v in chans[agent_channel][a:b])
        po = sum(10 ** (v / 10.0) for v in chans[other][a:b])
        if pa == po:
            role = prev
        else:
            role = "agent" if pa > po else "customer"
        out.append(role); prev = role if role else prev
    return out


# ---- per-word stereo channel, per-call agent channel -------------------------------------------------------------
def word_channels(words, energy):
    """Stereo channel (0/1) that carries each word: the channel with the larger summed power inside the word's time span.
    A tie (silence) keeps the previous word's channel; an isolated one-word flip between two equal neighbours is smoothed away.
    Mono / no energy -> None."""
    chans = (energy or {}).get("ch") or []
    if len(chans) < 2 or not words:
        return None
    step = float(energy.get("step") or 0.1)
    out = []
    for w in words:
        a = int(float(w["s"]) / step)
        b = max(a + 1, int(math.ceil(float(w.get("e", w["s"])) / step)))
        p = [sum(10 ** (v / 10.0) for v in chans[c][a:b]) for c in (0, 1)]
        out.append(None if p[0] == p[1] else (0 if p[0] > p[1] else 1))
    first = next((c for c in out if c is not None), 0)
    prev = first
    for i, c in enumerate(out):
        if c is None:
            out[i] = prev
        prev = out[i]
    sm = list(out)
    for i in range(1, len(out) - 1):
        if out[i - 1] == out[i + 1] != out[i]:
            sm[i] = out[i - 1]
    return sm


LEAD_GLITCH_S = 4.0


def _fix_lead_glitch(words, roles):
    """At call setup the first words of an IVR greeting can sit on the other stereo channel for a moment ('Thank you for calling X' on
    the agent channel, the rest of the sentence on the customer channel). A leading run of 'agent' words that is short, does not end its
    sentence, continues on the other channel into an IVR-phrase sentence and has no company mention is that glitch: it becomes 'customer'."""
    n = len(words)
    lead = 0
    while lead < n and roles[lead] == "agent":
        lead += 1
    if lead == 0 or lead >= n or float(words[lead - 1].get("e", 0)) - float(words[0].get("s", 0)) > LEAD_GLITCH_S:
        return
    if dsp.SENT_END.search(str(words[lead - 1].get("w", "")).strip()):
        return
    end = lead
    while end < n and not dsp.SENT_END.search(str(words[end].get("w", "")).strip()) and end - lead < 40:
        end += 1
    text = " ".join(str(w.get("w", "")) for w in words[:end + 1])
    if dsp.ivr_phrase(text) and not ORG_RE.search(text):
        for i in range(lead):
            roles[i] = "customer"


def roles_from_channels(words, chs, agent_channel):
    """'agent' if the word is on the call's agent channel else 'customer'; IVR-prompt words before the first agent word -> 'ivr'."""
    roles = ["agent" if c == agent_channel else "customer" for c in chs]
    _fix_lead_glitch(words, roles)
    for i, f in enumerate(dsp.ivr_prefix_flags(words, roles)):
        if f:
            roles[i] = "ivr"
    return roles


def derive_speaker_map(words):
    """diarization label -> majority role of that label's words (compatibility summary only; roles live on the words)."""
    cnt = {}
    for w in words:
        if w.get("spk") is None or not w.get("r"):
            continue
        cnt.setdefault(str(w["spk"]), {}).setdefault(w["r"], 0)
        cnt[str(w["spk"])][w["r"]] += 1
    return {k: max(v.items(), key=lambda kv: kv[1])[0] for k, v in cnt.items()}


def apply_roles(words, chs, agent_channel):
    """Set w['c'] (channel) and w['r'] (role) on every word in place; returns the derived speaker_map."""
    for w, c, r in zip(words, chs, roles_from_channels(words, chs, agent_channel)):
        w["c"], w["r"] = c, r
    return derive_speaker_map(words)


ORG_RE = re.compile(r"\b(?:our|the|this)\s+(?:company|organisation|organization|business)\b", re.I)
_INTRO = (("my", "name", "is"), ("this", "is"), ("its",), ("im",), ("name", "is"))


def _tok(w):
    return re.sub(r"[^a-z0-9]+", "", str(w).lower().replace("'", "").replace("\u2019", ""))


def _name_like(tok, first):
    if not tok or not first:
        return False
    if len(tok) == 1:
        return tok == first[0]
    if tok[0] != first[0] or len(first) < 2:
        return False
    return difflib.SequenceMatcher(None, tok, first).ratio() >= 0.65


def detect_agent_channel(words, chs, agent_name=None, default=0):
    """Fallback when the model gives no usable agent_channel. Self-identification wins: the agent's first name (fuzzy, or just
    its initial) after 'this is / it's / I'm / my name is' and company mentions raise that channel; an IVR / auto-attendant
    prompt ('thank you for calling', 'press one') is the customer side and raises the other channel. A tie -> default.
    -> (channel, source, [score ch0, score ch1])"""
    sc = [0.0, 0.0]
    first = _tok((agent_name or "").split(" ")[0]) if agent_name else ""
    toks = [_tok(w["w"]) for w in words]
    for i, t in enumerate(toks):
        if not t:
            continue
        for pat in _INTRO:
            n = len(pat)
            if tuple(toks[i:i + n]) == pat and i + n < len(toks) and _name_like(toks[i + n], first):
                sc[chs[i]] += 3
                break
    runs, cur = [], []
    for i, w in enumerate(words):
        if cur and (chs[i] != chs[cur[-1]] or float(w["s"]) - float(words[cur[-1]].get("e", words[cur[-1]]["s"])) > 1.5):
            runs.append(cur); cur = []
        cur.append(i)
    if cur:
        runs.append(cur)
    for run in runs:
        text = " ".join(str(words[i]["w"]) for i in run)
        c = chs[run[0]]
        if ORG_RE.search(text):
            sc[c] += 2
        elif dsp.ivr_phrase(text):
            sc[1 - c] += 2
    if sc[0] == sc[1]:
        return (1 if int(default) == 1 else 0), "settings", sc
    return (0 if sc[0] > sc[1] else 1), "heuristic", sc


def call_agent_channel(conn, call_uuid, default=0):
    """Per-call agent channel from the stored transcript; the settings value only when the call has none."""
    r = one(conn, "select agent_channel from v_pbx_ci_transcripts where call_uuid=%s order by insert_date desc limit 1", (call_uuid,))
    v = (r or {}).get("agent_channel")
    if v in (0, 1):
        return int(v)
    return 1 if int(default or 0) == 1 else 0


def save_call_roles(conn, tr_uuid, words, energy, agent_channel, source):
    """Rebuild word roles for a stored transcript and store them with the per-call agent channel. Returns the speaker_map
    (None when the recording has no stereo energy: nothing is changed then)."""
    chs = word_channels(words, energy)
    if chs is None:
        return None
    smap = apply_roles(words, chs, agent_channel)
    q(conn, "update v_pbx_ci_transcripts set words=%s, speaker_map=%s, agent_channel=%s, agent_channel_source=%s, update_date=now() where uuid=%s",
      (json.dumps(words), json.dumps(smap), agent_channel, source, tr_uuid))
    return smap


def turns_from(words, roles, gap=0.8):
    """Merged speaking runs [start, end, 'a'|'c'] for the timeline strip."""
    out = []
    for w, r in zip(words, roles):
        if not r:
            continue
        if r == "ivr":
            continue
        k = "a" if r == "agent" else "c"
        if out and out[-1][2] == k and w["s"] - out[-1][1] <= gap:
            out[-1][1] = round(max(out[-1][1], w["e"]), 2)
        else:
            out.append([round(w["s"], 2), round(w["e"], 2), k])
    return out


def wpm_by_role(words, roles):
    """{'agent': wpm|None, 'customer': wpm|None}: words / minutes of speaking runs (gaps over 1 s excluded)."""
    out = {"agent": None, "customer": None}
    for role in ("agent", "customer"):
        ws = sorted((w for w, r in zip(words, roles) if r == role), key=lambda w: w["s"])
        if not ws:
            continue
        t, start, end = 0.0, ws[0]["s"], ws[0]["e"]
        for w in ws[1:]:
            if w["s"] - end > GAP:
                t += end - start; start = w["s"]
            end = max(end, w["e"])
        t += end - start
        out[role] = round(len(ws) / (t / 60.0), 1) if t >= 5 else None
    return out


def update(conn, call_uuid):
    tone = one(conn, "select uuid, data from v_pbx_ci_tone where call_uuid=%s order by insert_date desc limit 1", (call_uuid,))
    if not tone:
        return None
    energy = (tone["data"] or {}).get("energy")
    ov, ls = overlap_and_silence(energy)
    tr = one(conn, "select words, speaker_map from v_pbx_ci_transcripts where call_uuid=%s order by insert_date desc limit 1", (call_uuid,))
    st = one(conn, "select s.agent_channel from v_pbx_ci_settings s join v_pbx_ci_calls c on c.domain_uuid=s.domain_uuid where c.uuid=%s", (call_uuid,))
    words = (tr or {}).get("words") or []
    ach = call_agent_channel(conn, call_uuid, channel_default((st or {}).get("agent_channel")))
    roles = word_roles(words, (tr or {}).get("speaker_map") or {}, energy, ach)
    w = wpm_by_role(words, roles)
    q(conn, "update v_pbx_ci_tone set overlap_pct=%s, longest_silence_s=%s, agent_wpm=%s, cust_wpm=%s, "
            "data=coalesce(data,'{}'::jsonb) || cast(%s as jsonb), update_date=now() where uuid=%s",
      (ov, ls, w["agent"], w["customer"], json.dumps({"turns": turns_from(words, roles)}), tone["uuid"]))
    return {"overlap_pct": ov, "longest_silence_s": ls, "agent_wpm": w["agent"], "cust_wpm": w["customer"]}
