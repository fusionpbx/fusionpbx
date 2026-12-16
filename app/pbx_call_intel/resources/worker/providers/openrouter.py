"""OpenRouter transcription (multipart) and chat completions. data_collection=deny on every call."""
import json, os, requests

BASE = "https://openrouter.ai/api/v1"
PROVIDER = json.dumps({"data_collection": "deny"})


def transcribe(api_key, path, model, timeout=900, session=None):
    s = session or requests
    with open(path, "rb") as fh:
        r = s.post(BASE + "/audio/transcriptions",
                   headers={"Authorization": "Bearer " + api_key},
                   files={"file": (os.path.basename(path), fh, "audio/mpeg")},
                   data=[("model", model), ("response_format", "verbose_json"),
                         ("timestamp_granularities[]", "segment"), ("timestamp_granularities[]", "word"),
                         ("diarize", "true"), ("language", "en"), ("provider", PROVIDER)],
                   timeout=timeout)
    r.raise_for_status()
    return r.json()


def chat(api_key, body, timeout=300, session=None):
    s = session or requests
    body = dict(body)
    body["provider"] = {"data_collection": "deny"}
    r = s.post(BASE + "/chat/completions", headers={"Authorization": "Bearer " + api_key, "Content-Type": "application/json"},
               json=body, timeout=timeout)
    r.raise_for_status()
    return r.json()


_PRICES = {}


def model_price_per_second(model, session=None):
    """Per-second price (USD) of a transcription model from GET /api/v1/models; None if unknown."""
    if model not in _PRICES:
        try:
            r = (session or requests).get(BASE + "/models", params={"output_modalities": "transcription"}, timeout=30)
            r.raise_for_status()
            for m in r.json().get("data", []):
                _PRICES[m["id"]] = float((m.get("pricing") or {}).get("prompt") or 0)
        except Exception:        # noqa
            return None
    return _PRICES.get(model)
