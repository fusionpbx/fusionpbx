"""Transcription orchestration: primary model, fallback model on long audio / no speaker segments / error (after one retry)."""
import json
from common import q, one, new_uuid, record_usage, log, channel_default
from providers import openrouter
import dsp, toneextras

LONG_S = 3600


def normalise(resp):
    """verbose_json -> {words:[{w,s,e,spk}], segments:[{s,e,text,spk}], text, language}. Speaker labels -> 0..n by first appearance."""
    labels = {}

    def idx(v):
        if v is None or v == "":
            return None
        return labels.setdefault(str(v), len(labels))

    segs = []
    for sg in resp.get("segments") or []:
        segs.append({"s": float(sg.get("start", 0)), "e": float(sg.get("end", 0)), "text": (sg.get("text") or "").strip(),
                     "spk": idx(sg.get("speaker", sg.get("speaker_id", sg.get("speaker_label"))))})
    words = []
    for w in resp.get("words") or []:
        words.append({"w": w.get("word", w.get("text", "")).strip(), "s": float(w.get("start", 0)), "e": float(w.get("end", 0)),
                      "spk": idx(w.get("speaker", w.get("speaker_id")))})
    if not words:                       # some models only return segments with nested words
        for sg in resp.get("segments") or []:
            for w in sg.get("words") or []:
                words.append({"w": w.get("word", "").strip(), "s": float(w.get("start", 0)), "e": float(w.get("end", 0)),
                              "spk": idx(w.get("speaker", sg.get("speaker")))})
    for w in words:                     # inherit the speaker from the containing segment
        if w["spk"] is None:
            mid = (w["s"] + w["e"]) / 2
            for sg in segs:
                if sg["s"] <= mid <= sg["e"]:
                    w["spk"] = sg["spk"]; break
    has_spk = any(w["spk"] is not None for w in words) or any(sg["spk"] is not None for sg in segs)
    for w in words:
        if w["spk"] is None:
            w["spk"] = 0
    text = resp.get("text") or " ".join(s["text"] for s in segs)
    return {"words": words, "segments": segs, "text": text, "language": resp.get("language") or "en",
            "has_speakers": has_spk, "usage": resp.get("usage") or {}}


def transcribe_cost(usage, model, duration_s, price_fn=openrouter.model_price_per_second):
    """Real cost: usage.cost if present, else seconds * per-second price (response usage.price_per_second, else /models table)."""
    usage = usage or {}
    if usage.get("cost") is not None:
        return float(usage["cost"])
    secs = float(usage.get("seconds") or usage.get("audio_seconds") or duration_s or 0)
    price = usage.get("price_per_second")
    if price is None:
        price = price_fn(model)
    return round(secs * float(price), 6) if price else 0.0


def run_model(key, path, model, call_fn):
    """one attempt + one retry"""
    last = None
    for attempt in (1, 2):
        try:
            return call_fn(key, path, model)
        except Exception as e:           # noqa
            last = e
            log.warning("transcribe %s attempt %d failed: %s", model, attempt, type(e).__name__)
    raise last


def transcribe_audio(key, path, duration_s, settings, call_fn=openrouter.transcribe):
    """Returns (normalised, model, fallback_reason). Pure function over call_fn so it is unit-testable."""
    primary, secondary = settings["transcribe_model_primary"], settings["transcribe_model_secondary"]
    if duration_s > LONG_S and secondary:
        return normalise(run_model(key, path, secondary, call_fn)), secondary, "duration>%d" % LONG_S
    reason = None
    try:
        n = normalise(run_model(key, path, primary, call_fn))
        if n["has_speakers"] and n["words"]:
            return n, primary, None
        reason = "no_speaker_segments"
    except Exception as e:               # noqa
        reason = "error:%s" % type(e).__name__
    if not secondary:
        raise RuntimeError("primary failed (%s) and no secondary model" % reason)
    return normalise(run_model(key, path, secondary, call_fn)), secondary, reason


def process(conn, call, settings, key, call_fn=openrouter.transcribe):
    n, model, reason = transcribe_audio(key, call["local_path"], float(call["duration_s"] or 0), settings, call_fn)
    tone = one(conn, "select data from v_pbx_ci_tone where call_uuid=%s order by insert_date desc limit 1", (call["uuid"],))
    energy = ((tone or {}).get("data") or {}).get("energy")
    smap, note = {}, None
    if int(call.get("source_channels") or 1) >= 2:
        smap, note = dsp.checked_speaker_map(n["segments"], energy, channel_default(settings.get("agent_channel")), n["words"])
    ach, asrc = None, None
    chs = toneextras.word_channels(n["words"], energy) if int(call.get("source_channels") or 1) >= 2 else None
    if chs is not None:        # per-word roles on the settings channel for now; score.py replaces them with the per-call agent channel
        ach, asrc = channel_default(settings.get("agent_channel")), "settings"
        smap, note = toneextras.apply_roles(n["words"], chs, ach), "roles per word from stereo channels"
    q(conn, "delete from v_pbx_ci_transcripts where call_uuid=%s", (call["uuid"],))   # our own table: replace on re-run
    q(conn, "insert into v_pbx_ci_transcripts (uuid, domain_uuid, call_uuid, words, segments, speaker_map, text, language, model, provider, fallback_reason, speaker_map_note, agent_channel, agent_channel_source)"
            " values (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
      (new_uuid(), call["domain_uuid"], call["uuid"], json.dumps(n["words"]), json.dumps(n["segments"]), json.dumps(smap),
       n["text"], n["language"], model, "openrouter", reason, note, ach, asrc))
    cost = transcribe_cost(n.get("usage"), model, float(call["duration_s"] or 0))
    record_usage(conn, call["domain_uuid"], call["uuid"], "transcribe", model, "openrouter",
                 audio_seconds=float(call["duration_s"] or 0), cost=cost)
    q(conn, "update v_pbx_ci_calls set cost_usd = (select coalesce(sum(cost_usd),0) from v_pbx_ci_usage where call_uuid=%s) where uuid=%s",
      (call["uuid"], call["uuid"]))
    return {"model": model, "fallback_reason": reason, "words": len(n["words"]),
            "speakers": len({w["spk"] for w in n["words"]}), "mapped": bool(smap)}
