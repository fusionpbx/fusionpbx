"""ffmpeg-based DSP: EBU R128 loudness, silence, per-channel energy -> talk ratio. (pitch is out of scope)"""
import math, re, subprocess

STEP = 0.1          # seconds per energy frame
ACTIVE_DB = -45.0   # frame counts as speech above this RMS level


def _ff(args):
    return subprocess.run(["ffmpeg", "-nostats", "-hide_banner"] + args, capture_output=True, text=True).stderr


def loudness(path):
    err = _ff(["-i", path, "-filter_complex", "ebur128", "-f", "null", "-"])
    tail = err[err.rfind("Summary:"):] if "Summary:" in err else err
    i = re.search(r"\bI:\s+(-?[\d.]+)\s+LUFS", tail)
    lra = re.search(r"\bLRA:\s+(-?[\d.]+)\s+LU", tail)
    return (float(i.group(1)) if i else None, float(lra.group(1)) if lra else None)


def silences(path, duration, noise_db=-35, min_len=2.0):
    err = _ff(["-i", path, "-af", "silencedetect=noise=%ddB:d=%s" % (noise_db, min_len), "-f", "null", "-"])
    out, start = [], None
    for line in err.splitlines():
        m = re.search(r"silence_start:\s*(-?[\d.]+)", line)
        if m:
            start = max(0.0, float(m.group(1))); continue
        m = re.search(r"silence_end:\s*(-?[\d.]+)\s*\|\s*silence_duration:\s*([\d.]+)", line)
        if m:
            out.append([round(float(m.group(1)) - float(m.group(2)), 2), round(float(m.group(1)), 2)]); start = None
    if start is not None:
        out.append([round(start, 2), round(duration, 2)])
    total = sum(e - s for s, e in out)
    return out, (100.0 * total / duration if duration else 0.0)


def channel_energy(path, channels):
    """Per-channel RMS level in dB for each STEP-second frame -> list per channel of ints (dB)."""
    n = int(8000 * STEP)
    af = ("aresample=8000,asetnsamples=n=%d:p=0,astats=metadata=1:reset=1:measure_overall=none:measure_perchannel=RMS_level,"
          "ametadata=mode=print:file=-" % n)
    res = subprocess.run(["ffmpeg", "-nostats", "-hide_banner", "-v", "error", "-i", path, "-af", af, "-f", "null", "-"],
                         capture_output=True, text=True)
    chans = [[] for _ in range(max(1, channels))]
    for line in res.stdout.splitlines():
        m = re.match(r"lavfi\.astats\.(\d+)\.RMS_level=(\S+)", line)
        if m:
            c = int(m.group(1)) - 1
            if 0 <= c < len(chans):
                v = m.group(2)
                chans[c].append(-90 if v in ("-inf", "inf", "nan") else max(-90, int(round(float(v)))))
    return chans


def talk_ratio(chans):
    act = [sum(1 for v in ch if v > ACTIVE_DB) for ch in chans]
    tot = sum(act)
    return {("ch%d" % i): (round(a / tot, 3) if tot else 0.0) for i, a in enumerate(act)}


def analyse(path, duration, channels):
    lufs, lra = loudness(path)
    sil, pct = silences(path, duration)
    en = channel_energy(path, channels)
    return {"loudness_lufs": lufs, "loudness_range": lra, "silence_pct": round(pct, 2),
            "talk_ratio": talk_ratio(en), "data": {"silences": sil, "energy": {"step": STEP, "ch": en}}}


# ---- call analytics derived from the stored per-channel energy (no audio pass) --------------------------------
BRIDGE_S = 0.3          # gaps shorter than this inside one channel do not end a speaking segment
INTERRUPT_MIN_S = 0.5   # overlap longer than this, started by the second speaker, counts as an interruption


def loudness_per_second(energy, agent_channel=0):
    """{'step':1,'agent':[dB per second], 'customer':[...]} - power mean of the STEP frames in each second, whole dB.
    Needs two channels (stereo recording); otherwise None."""
    chans = (energy or {}).get("ch") or []
    if len(chans) < 2:
        return None
    step = float((energy or {}).get("step") or STEP)
    per = max(1, int(round(1.0 / step)))
    out = {}
    for name, c in (("agent", chans[agent_channel]), ("customer", chans[1 - agent_channel])):
        row = []
        for i in range(0, len(c), per):
            fr = c[i:i + per]
            p = sum(10 ** (v / 10.0) for v in fr) / len(fr)
            row.append(max(-90, int(round(10 * math.log10(p)))) if p > 0 else -90)
        out[name] = row
    out["step"] = 1
    return out


def _segments(active, step):
    """active: list of bool per frame -> [[start_s, end_s]] with short gaps bridged."""
    segs, i, n = [], 0, len(active)
    bridge = int(round(BRIDGE_S / step))
    while i < n:
        if not active[i]:
            i += 1; continue
        j = i
        while j < n and active[j]:
            j += 1
        if segs and (i - segs[-1][1]) <= bridge:
            segs[-1][1] = j
        else:
            segs.append([i, j])
        i = j
    return [[a * step, b * step] for a, b in segs]


def call_activity(energy, agent_channel=0):
    """Non-talk time, interruptions and talk time per role from the per-channel energy.
    nontalk: frames where every channel is below ACTIVE_DB. Interruption: a speaking segment of one channel starts while the
    other channel is already in a segment and both talk together for more than INTERRUPT_MIN_S; t = start of the interrupter,
    s = length of that overlap. Role fields are None on mono recordings."""
    chans = (energy or {}).get("ch") or []
    if not chans or not chans[0]:
        return None
    step = float((energy or {}).get("step") or STEP)
    n = min(len(c) for c in chans)
    act = [[v > ACTIVE_DB for v in c[:n]] for c in chans]
    quiet = sum(1 for i in range(n) if not any(a[i] for a in act))
    res = {"nontalk_s": round(quiet * step, 1), "nontalk_pct": round(100.0 * quiet / n, 1) if n else 0.0,
           "interruptions_count": None, "interruptions_s": None, "interruptions": None,
           "talk_agent_s": None, "talk_customer_s": None, "talk_agent_pct": None, "talk_customer_pct": None}
    if len(chans) < 2:
        return res
    roles = {"agent": agent_channel, "customer": 1 - agent_channel}
    segs = {r: _segments(act[c], step) for r, c in roles.items()}
    talk = {r: round(sum(1 for v in act[c] if v) * step, 1) for r, c in roles.items()}
    tot = talk["agent"] + talk["customer"]
    res.update(talk_agent_s=talk["agent"], talk_customer_s=talk["customer"],
               talk_agent_pct=round(100.0 * talk["agent"] / tot, 1) if tot else None,
               talk_customer_pct=round(100.0 * talk["customer"] / tot, 1) if tot else None)
    ints = []
    for who, other in (("agent", "customer"), ("customer", "agent")):
        for s0, e0 in segs[who]:
            for s1, e1 in segs[other]:
                if s1 < s0 < e1:                       # the other speaker was already talking when this one started
                    ov = min(e0, e1) - s0
                    if ov > INTERRUPT_MIN_S:
                        ints.append({"t": round(s0, 1), "by": who, "s": round(ov, 1)})
                    break
    ints.sort(key=lambda x: x["t"])
    res.update(interruptions_count=len(ints), interruptions_s=round(sum(x["s"] for x in ints), 1), interruptions=ints)
    return res


def speaker_map(segments, energy, agent_channel=0, words=None):
    """Map diarized speaker label -> 'agent'/'customer' by which stereo channel carries more of the energy of that
    label's OWN words (segments when no words). Labels without a clear channel (share 0.4-0.6) stay unmapped.
    Several labels may share a role. Mono (<2 channels) -> {}."""
    chans = (energy or {}).get("ch") or []
    if len(chans) < 2:
        return {}
    step = (energy or {}).get("step", STEP)
    acc = {}
    for sg in (words if words else segments):
        spk = sg.get("spk")
        if spk is None:
            continue
        s0 = sg.get("s", 0); e0 = sg.get("e", s0)
        a = int(s0 / step); b = max(a + 1, int(math.ceil(e0 / step)))
        e = acc.setdefault(spk, [0.0, 0.0])
        for c in (0, 1):
            e[c] += sum(10 ** (v / 10.0) for v in chans[c][a:b])
    out = {}
    for spk, e in acc.items():
        tot = e[0] + e[1]
        if tot <= 0:
            continue
        share_agent = e[agent_channel] / tot
        if share_agent >= 0.6:
            out[str(spk)] = "agent"
        elif share_agent <= 0.4:
            out[str(spk)] = "customer"
    return out


IVR_RE = re.compile(
    r"thanks? you for calling|thanks for calling|\bpress (?:one|two|three|four|five|six|seven|eight|nine|zero|star|pound|\d)\b|\bpressed\b|"
    r"\btransferred\b|hold music|please hold|\bwelcome to\b|main menu|enter the extension|\bfor [a-z ]{1,40},? press\b|"
    r"\bcalls? (?:may|will) be (?:recorded|monitored)|\bplease listen carefully|\boptions have changed", re.I)
SENT_END = re.compile(r"[.?!]+[\"')\]]*$")
IVR_GAP_S = 1.5


def ivr_phrase(text):
    """True when the text looks like an IVR / auto-attendant prompt."""
    return bool(IVR_RE.search((text or "").replace("-", " ")))


def _bracket(w):
    t = str(w.get("w", "")).strip()
    return t.startswith("[") and t.endswith("]")


def _in_bracket(words):
    """Per word: inside a [bracketed annotation], which may span several words ([on-hold music])."""
    out, inside = [], False
    for w in words:
        t = str(w.get("w", "")).strip()
        if t.startswith("["):
            inside = True
        out.append(inside)
        if t.endswith("]"):
            inside = False
    return out


def ivr_prefix_flags(words, roles):
    """Per-word booleans: contiguous IVR-phrase sentences before the first agent word, whatever the speaker cluster.
    roles: per-word 'agent'/'customer'/... (None allowed). The first agent word is the first non-bracketed 'agent' word;
    with no agent word nothing is flagged. Sentences end on . ? ! or a gap over 1.5 s or after a [bracketed annotation]; the flagged
    run spans the first to the last IVR-phrase sentence of the prefix; [bracketed] annotations (e.g. [on-hold music]) in that
    stretch count as IVR."""
    n = len(words)
    out = [False] * n
    br = _in_bracket(words)
    first = next((i for i in range(n) if roles[i] == "agent" and not br[i]), None)
    if first is None:
        return out
    sents, cur = [], []
    for i in range(first):
        if cur and (float(words[i].get("s", 0)) - float(words[cur[-1]].get("e", words[cur[-1]].get("s", 0))) > IVR_GAP_S or br[i] != br[cur[-1]]):
            sents.append(cur); cur = []
        cur.append(i)
        if SENT_END.search(str(words[i].get("w", "")).strip()):
            sents.append(cur); cur = []
    if cur:
        sents.append(cur)
    hit = [k for k, sn in enumerate(sents) if ivr_phrase(" ".join(str(words[i].get("w", "")) for i in sn))]
    if not hit:
        return out
    last = hit[-1]
    while last + 1 < len(sents) and all(br[i] for i in sents[last + 1]):
        last += 1                       # a [hold music] annotation right after the prompts
    for sn in sents[hit[0]:last + 1]:
        for i in sn:
            out[i] = True
    return out


def mark_ivr(m, words, segments=None):
    """A non-agent label is IVR only if an agent label exists AND the label's words all end before the first agent word AND its
    text looks like an IVR prompt. With no agent label the map is left as it is (never all-IVR)."""
    items = words if words else (segments or [])
    agent = {k for k, v in m.items() if v == "agent"}
    if not agent:
        return dict(m)
    first_agent = min((x["s"] for x in items if str(x.get("spk")) in agent and not _bracket(x)), default=None)
    out = dict(m)
    if first_agent is None:
        return out
    labels = {str(x.get("spk")) for x in items if x.get("spk") is not None}
    for lab in labels:
        if lab in agent:
            continue
        mine = [x for x in items if str(x.get("spk")) == lab]
        if max(x.get("e", x["s"]) for x in mine) <= first_agent and ivr_phrase(" ".join(str(x.get("w", x.get("text", ""))) for x in mine)):
            out[lab] = "ivr"
    return out


def checked_speaker_map(segments, energy, agent_channel=0, words=None):
    """-> (map, note). Per-label mapping (see speaker_map), IVR labelled. Labels with no clear channel are left out of the map
    (shown as 'Speaker N'); a note records it. Mono / no energy -> ({}, note)."""
    m = speaker_map(segments, energy, agent_channel, words)
    if not m:
        return {}, "no stereo energy mapping"
    m = mark_ivr(m, words, segments)
    labels = {str(sg["spk"]) for sg in (words or segments) if sg.get("spk") is not None}
    note = None
    if len(labels) != len(m):
        note = "partial: %d of %d speaker labels mapped" % (len(m), len(labels))
    return m, note
